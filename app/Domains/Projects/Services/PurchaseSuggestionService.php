<?php

namespace App\Domains\Projects\Services;

use App\Domains\Payroll\Models\Employee;
use App\Domains\Projects\Models\BudgetGroup;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Models\PurchaseSuggestion;
use App\Domains\Projects\Support\Carrier;
use Illuminate\Support\Collection;

/**
 * Who probably bears an open purchase line (spec 014, per line since spec
 * 015), first valid wins:
 *
 * 1. a suggestion stored for the line, else for its whole receipt, with its
 *    reason;
 * 2. the carrier of the latest decided purchase with the same accounts and
 *    receipt text (numbers and dates aside), this year or the one before;
 * 3. the first or last name of exactly one active person in the text;
 * 4. everyone, when all its accounts are running costs (6) in a cost block
 *    of the year. Material and services (4) often belong to a job, so the
 *    block alone never suggests everyone for them.
 *
 * A suggestion for a job that is closed, a person who left, or a job on a
 * receipt for equipment is passed over. Nothing is applied from here.
 */
class PurchaseSuggestionService
{
    /** Names shorter than this are not looked for in a text. */
    private const MIN_NAME = 3;

    public function __construct(
        private PurchaseCarrierService $carriers,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $open  open purchase lines (accounts, line_text, description, journal_entry_id, transaction_line_id)
     * @return array<int, array{carrier: string, label: string, source: string, reason: string|null, author: string|null}> by transaction line id
     */
    public function forOpen(string $organizationId, int $year, array $open): array
    {
        if ($open === []) {
            return [];
        }

        $stored = PurchaseSuggestion::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereIn('journal_entry_id', array_values(array_unique(array_column($open, 'journal_entry_id'))))
            ->get();
        $storedLine = $stored->whereNotNull('transaction_line_id')->keyBy('transaction_line_id');
        $storedWhole = $stored->whereNull('transaction_line_id')->keyBy('journal_entry_id');
        $history = $this->history($organizationId, $year);
        $jobs = Project::withoutGlobalScopes()->where('organization_id', $organizationId)->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->flip();
        $people = $this->present($organizationId);
        $blockAccounts = BudgetGroup::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('year', $year)
            ->with('accounts:id,code')
            ->get()
            ->flatMap(fn (BudgetGroup $g) => $g->accounts->pluck('code'))
            ->flip();

        $found = [];
        foreach ($open as $row) {
            /** @var list<string> $accounts */
            $accounts = $row['accounts'];
            $hasAssets = collect($accounts)->contains(fn (string $code) => preg_match('/^1[5-7]/', $code) === 1);
            $valid = fn (?Carrier $c): bool => $c !== null && match ($c->type) {
                Carrier::JOB => ! $hasAssets && isset($jobs[$c->id]),
                Carrier::PERSON => $people->has($c->id),
                Carrier::GENERAL => true,
                default => false,
            };
            $own = $storedLine->get((int) $row['transaction_line_id']) ?? $storedWhole->get($row['journal_entry_id']);
            $fromHistory = $history[AllocationSuggestionService::textKey($this->accountsKey($accounts), self::textOf($row))] ?? null;
            $named = $this->named(trim(($row['line_text'] ?? '').' '.($row['description'] ?? '')), $people);

            $suggestion = match (true) {
                $own !== null && $valid($own->carrier()) => [$own->carrier(), 'stored', $own->reason, $own->author],
                $fromHistory !== null && $valid($fromHistory) => [$fromHistory, 'history', null, null],
                $named !== null => [Carrier::person($named), 'name', null, null],
                ! $hasAssets && collect($accounts)->every(fn (string $code) => isset($blockAccounts[$code]) && str_starts_with($code, '6')) => [Carrier::general(), 'block', null, null],
                default => null,
            };
            if ($suggestion !== null) {
                $found[(int) $row['transaction_line_id']] = ['carrier' => $suggestion[0]->value(), 'source' => $suggestion[1], 'reason' => $suggestion[2], 'author' => $suggestion[3]];
            }
        }

        $labels = $this->carriers->labels($organizationId, array_values(array_unique(array_column($found, 'carrier'))));

        return array_map(fn (array $s) => ['carrier' => $s['carrier'], 'label' => $labels[$s['carrier']]['label'], 'source' => $s['source'], 'reason' => $s['reason'], 'author' => $s['author']], $found);
    }

    /**
     * Whether a carrier may be suggested for a purchase.
     *
     * @param  array<string, mixed>  $row
     */
    public function allows(string $organizationId, array $row, Carrier $carrier): bool
    {
        return match ($carrier->type) {
            Carrier::JOB => ! $row['has_assets'] && Project::withoutGlobalScopes()->where('organization_id', $organizationId)->where('is_active', true)->whereKey($carrier->id)->exists(),
            Carrier::PERSON => $this->present($organizationId)->has($carrier->id),
            Carrier::GENERAL => true,
            default => false,
        };
    }

    /**
     * The carrier of the latest decided purchase per accounts and text.
     *
     * @return array<string, Carrier>
     */
    private function history(string $organizationId, int $year): array
    {
        $rows = $this->carriers->purchases($organizationId, ($year - 1).'-01-01', "{$year}-12-31");
        $history = [];
        foreach ($rows as $row) {
            $carrier = Carrier::parse($row['carrier']);
            if ($carrier !== null && in_array($carrier->type, [Carrier::JOB, Carrier::PERSON, Carrier::GENERAL], true)) {
                // Rows run by date: the latest decision wins.
                $history[AllocationSuggestionService::textKey($this->accountsKey($row['accounts']), self::textOf($row))] = $carrier;
            }
        }

        return $history;
    }

    /**
     * The text a line is known by: its own, else its receipt's.
     *
     * @param  array<string, mixed>  $row
     */
    private static function textOf(array $row): string
    {
        $own = trim((string) ($row['line_text'] ?? ''));

        return $own !== '' ? $own : (string) ($row['description'] ?? '');
    }

    /** @param  list<string>  $accounts */
    private function accountsKey(array $accounts): string
    {
        $sorted = $accounts;
        sort($sorted);

        return implode('+', $sorted);
    }

    /**
     * Active people who have not left, by id, with their names in lower case.
     *
     * @return Collection<array-key, list<string>>
     */
    private function present(string $organizationId): Collection
    {
        return Employee::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('exit_date')->orWhereDate('exit_date', '>=', now()->toDateString()))
            ->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(function (Employee $e): array {
                /** @var list<string> $names */
                $names = array_values(array_filter(
                    [mb_strtolower(trim((string) $e->first_name)), mb_strtolower(trim((string) $e->last_name))],
                    fn (string $name) => mb_strlen($name) >= self::MIN_NAME,
                ));

                return [$e->id => $names];
            });
    }

    /**
     * The one person whose first or last name stands in the text as a word.
     *
     * @param  Collection<array-key, list<string>>  $people
     */
    private function named(string $text, Collection $people): ?string
    {
        $text = mb_strtolower($text);
        $hits = $people->filter(fn (array $names) => collect($names)->contains(
            fn (string $name) => preg_match('/(?<!\pL)'.preg_quote($name, '/').'(?!\pL)/u', $text) === 1,
        ));

        return $hits->count() === 1 ? (string) $hits->keys()->first() : null;
    }
}
