<?php

namespace App\Domains\Projects\Services;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Services\LedgerQueryService;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * The result of a whole year, as the steering page shows it: what the year
 * opened with, what is booked, what is still expected, and what is left once
 * the performance pay is paid out.
 *
 * The outlook only knows the rest of the year. The profit of the year is
 * what is booked plus that rest, and the play of all people is what would be
 * paid out of it. What stays after that is the profit to steer towards zero;
 * it differs from zero by every cost no person bears and by what the plan
 * items of the people miss of their real salary cost.
 */
class YearResultService
{
    public function __construct(
        private LedgerQueryService $ledger,
        private ExpectedExpensesService $expected,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $openPayments  payments of the year not invoiced yet
     * @param  array<string, mixed>  $expected  result of ExpectedExpensesService::forYear()
     * @param  string  $play  what is left to all people together
     * @param  array{bank_today: string, months: list<array<string, mixed>>}|null  $outlook
     * @return array<string, string|null>
     */
    public function forYear(string $organizationId, int $year, array $openPayments, array $expected, string $play, ?array $outlook): array
    {
        $booked = $this->ledger->periodTotals($organizationId, "{$year}-01-01", "{$year}-12-31");
        $bookedResult = Money::subtract($booked['revenue'], $booked['expenses']);

        // Equity at the start: the net assets at the end of the year as far
        // as booked, less the result the year itself brought. This holds
        // whether or not earlier years are closed into equity.
        $netAssets = Money::subtract(
            $this->ledger->groupBalance($organizationId, AccountType::Asset, [''], "{$year}-12-31"),
            $this->ledger->groupBalance($organizationId, AccountType::Liability, [''], "{$year}-12-31"),
        );
        $openingEquity = Money::subtract($netAssets, $bookedResult);

        $income = array_reduce($openPayments, fn (string $sum, array $p) => Money::add($sum, (string) $p['expected']), '0.00');
        $expenses = (string) $expected['total'];
        $before = Money::subtract(Money::add($bookedResult, $income), $expenses);
        $after = Money::subtract($before, $play);

        $december = collect($outlook['months'] ?? [])->firstWhere('key', "{$year}-12");
        $bankEnd = $december === null ? null : (string) $december['bank'];

        return [
            'opening_equity' => $openingEquity,
            // The opening is booked on the first day of the year.
            'opening_bank' => $this->expected->bankBalance($organizationId, Carbon::create($year, 1, 1)),
            'booked_revenue' => $booked['revenue'],
            'booked_expenses' => $booked['expenses'],
            'booked_result' => $bookedResult,
            'expected_income' => $income,
            'expected_expenses' => $expenses,
            'profit_before' => $before,
            'play' => $play,
            'profit_after' => $after,
            'equity_end' => Money::add($openingEquity, $after),
            'bank_end' => $bankEnd,
            'bank_end_after' => $bankEnd === null ? null : Money::subtract($bankEnd, $play),
        ];
    }
}
