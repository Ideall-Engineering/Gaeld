<?php

namespace App\Domains\Projects\Services;

use App\Domains\Payroll\Models\SalarySlip;
use App\Support\Money;

/**
 * What the salaries of a year cost the company, by person: booked so far
 * from the salary slips, and what the payroll preview still expects. The
 * salary (gross and reimbursed allowances) and the employer's contributions
 * are kept apart.
 */
class SalaryCostsService
{
    public function __construct(private ExpectedExpensesService $expected) {}

    /**
     * @param  list<array<string, mixed>>  $expectedRows  rows of {@see ExpectedExpensesService::forYear()}
     * @param  list<string>  $blockAccounts  account codes a cost block carries: what is posted there counts in the block
     * @return list<array{kind: string, booked: bool, months: list<int>, thirteenth: bool, date: string|null, parts: array<string, string>}>
     */
    public function forYear(string $organizationId, int $year, array $expectedRows, array $blockAccounts = []): array
    {
        $accountsOf = $this->expected->slipAccounts($organizationId);
        $booked = [];
        $slips = SalarySlip::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('period_year', $year)
            // Only slips that count: posted here, or booked elsewhere.
            ->where(fn ($q) => $q->whereNotNull('posted_at')->orWhere('booked_externally', true))
            ->get(['id', 'employee_id', 'period_month', 'gross_salary', 'deductions', 'adjustments']);
        foreach ($slips as $slip) {
            $booked[] = [
                'employee_id' => $slip->employee_id,
                'month' => $slip->period_month,
                'date' => null,
                'thirteenth' => Money::isPositive((string) (((array) $slip->adjustments)['thirteenth_salary'] ?? '0')),
                ...$accountsOf($slip),
            ];
        }

        $expected = [];
        foreach ($expectedRows as $row) {
            if ($row['source'] !== 'salary' || ! isset($row['employee_id'])) {
                continue;
            }
            $expected[] = [
                'employee_id' => (string) $row['employee_id'],
                'month' => (int) substr((string) $row['date'], 5, 2),
                'date' => (string) $row['date'],
                'thirteenth' => (bool) ($row['thirteenth'] ?? false),
                'salary' => $row['accounts'] ?? [],
                'employer' => $row['employer_accounts'] ?? [],
            ];
        }

        return array_values(array_filter([
            $this->group('salary', true, $booked, $blockAccounts),
            $this->group('social', true, $booked, $blockAccounts),
            $this->group('salary', false, $expected, $blockAccounts),
            $this->group('social', false, $expected, $blockAccounts),
        ]));
    }

    /**
     * One line of the list: the salary or the contributions of all slips
     * given, by person; null when there is nothing to show.
     *
     * @param  list<array{employee_id: string, month: int, date: string|null, thirteenth: bool, salary: array<array-key, string>, employer: array<array-key, string>}>  $slips
     * @param  list<string>  $blockAccounts
     * @return array{kind: string, booked: bool, months: list<int>, thirteenth: bool, date: string|null, parts: array<string, string>}|null
     */
    private function group(string $kind, bool $booked, array $slips, array $blockAccounts): ?array
    {
        $parts = [];
        $months = [];
        $thirteenth = false;
        $date = null;
        foreach ($slips as $slip) {
            $amount = '0.00';
            foreach ($kind === 'salary' ? $slip['salary'] : $slip['employer'] as $account => $part) {
                if (! in_array((string) $account, $blockAccounts, true)) {
                    $amount = Money::add($amount, (string) $part);
                }
            }
            if (! Money::isPositive($amount)) {
                continue;
            }
            $parts[$slip['employee_id']] = Money::add($parts[$slip['employee_id']] ?? '0.00', $amount);
            $months[] = $slip['month'];
            $thirteenth = $thirteenth || ($kind === 'salary' && $slip['thirteenth']);
            // The first day still to come.
            if ($slip['date'] !== null && ($date === null || $slip['date'] < $date)) {
                $date = $slip['date'];
            }
        }
        if ($parts === []) {
            return null;
        }
        $months = array_unique($months);
        sort($months);

        return ['kind' => $kind, 'booked' => $booked, 'months' => $months, 'thirteenth' => $thirteenth, 'date' => $date, 'parts' => $parts];
    }
}
