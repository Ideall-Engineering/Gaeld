<?php

namespace App\Domains\Projects\Services;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Projects\Enums\ProjectKind;
use App\Domains\Projects\Enums\ProjectStatus;
use App\Domains\Projects\Models\Acquisition;
use App\Domains\Projects\Models\Project;
use App\Support\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Whether every receipt of a year has its place (spec 010, US1).
 *
 * Each posted revenue and expense line of the year falls into one category:
 *
 * - assigned: allocated to a job (an internal one counts as general);
 * - acquisition: a cost on the receipt of an acquisition, or the
 *             write-off of a fixed asset on an account outside every cost
 *             block; the acquisition list charges it;
 * - person:   a cost allocated to a person without a job, charged to them;
 * - general:  its account belongs to a cost block of the year, so the block
 *             says who bears it;
 * - payroll:  personnel expense (account class 5) without a cost block,
 *             which comes from the payroll and is left out;
 * - open:     everything else, to be dealt with.
 *
 * Both halves of every reversal and of every posted correction are left out
 * altogether, as the journal does with "hide corrections" (and also older
 * reversals linked only by their REV- reference), and so are year-end
 * closing entries.
 */
class AllocationCoverageService
{
    /** Code of the internal job that takes single general receipts. */
    public const GENERAL_CODE = 'ALLG';

    /** Account class of personnel expense in the Swiss SME chart. */
    public const PAYROLL_CLASS = '5';

    /** Reference prefix LedgerService gives every reversal. */
    private const REVERSAL_PREFIX = 'REV-';

    public const ASSIGNED = 'assigned';

    public const GENERAL = 'general';

    public const PAYROLL = 'payroll';

    public const OPEN = 'open';

    public const ACQUISITION = 'acquisition';

    public const PERSON = 'person';

    /** Fixed assets: an expense against them is a write-off. */
    private const ASSET_PREFIXES = ['15', '16', '17'];

    /**
     * Counts and amounts per side and category, plus how many lines were
     * left out as reversals or corrections.
     *
     * @return array{
     *     year: int,
     *     revenue: array<string, array{count: int, amount: string}>,
     *     expense: array<string, array{count: int, amount: string}>,
     *     open: int,
     *     done: int,
     *     total: int,
     *     corrections: int,
     * }
     */
    public function forYear(string $organizationId, int $year): array
    {
        $lines = $this->lines($organizationId, $year);
        $summary = [];
        foreach (['revenue' => AccountType::Revenue->value, 'expense' => AccountType::Expense->value] as $side => $type) {
            foreach ([self::ASSIGNED, self::GENERAL, self::ACQUISITION, self::PERSON, self::PAYROLL, self::OPEN] as $category) {
                $matching = $lines->filter(fn (\stdClass $line) => $line->type === $type && $line->category === $category);
                $summary[$side][$category] = [
                    'count' => $matching->count(),
                    'amount' => $matching->reduce(fn (string $sum, \stdClass $line) => Money::add($sum, (string) $line->amount), '0.00'),
                ];
            }
        }

        $open = $lines->filter(fn (\stdClass $line) => $line->category === self::OPEN)->count();
        $done = $lines->filter(fn (\stdClass $line) => in_array($line->category, [self::ASSIGNED, self::GENERAL, self::ACQUISITION, self::PERSON], true))->count();

        $corrections = $this->base($organizationId, $year)->count() - $lines->count();

        return [
            'year' => $year,
            ...$summary,
            'open' => $open,
            'done' => $done,
            'total' => $open + $done,
            'corrections' => $corrections,
        ];
    }

    /**
     * Every counted line of the year with its category and amount (positive
     * is income for revenue and a cost for expenses), oldest first.
     *
     * @return Collection<int, \stdClass>
     */
    public function lines(string $organizationId, int $year): Collection
    {
        $internal = Project::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('kind', ProjectKind::Internal->value)
            ->pluck('id')
            ->all();

        $query = $this->base($organizationId, $year);
        $this->withoutCorrections($query);

        return $query
            ->orderBy('journal_entries.date')
            ->orderBy('transaction_lines.id')
            ->get([
                'transaction_lines.id',
                'transaction_lines.journal_entry_id',
                'transaction_lines.account_id',
                'transaction_lines.debit',
                'transaction_lines.credit',
                'transaction_lines.description AS line_description',
                'journal_entries.date',
                'journal_entries.reference',
                'journal_entries.description',
                'journal_entries.document_url',
                'journal_entries.revision',
                'accounts.code',
                'accounts.name',
                'accounts.type',
            ])
            ->map(function ($line) {
                $line->amount = $line->type === AccountType::Revenue->value
                    ? Money::subtract((string) $line->credit, (string) $line->debit)
                    : Money::subtract((string) $line->debit, (string) $line->credit);

                return $line;
            })
            ->pipe(fn (Collection $lines) => $this->categorize($lines, $organizationId, $year, $internal));
    }

    /**
     * The internal job "General", created on first use.
     */
    public function generalProject(string $organizationId): Project
    {
        $project = Project::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', self::GENERAL_CODE)
            ->first();

        if ($project !== null) {
            if (! $project->is_active) {
                $project->update(['is_active' => true]);
            }

            return $project;
        }

        return Project::withoutGlobalScopes()->create([
            'organization_id' => $organizationId,
            'code' => self::GENERAL_CODE,
            'name' => __('app.general_project_name'),
            'kind' => ProjectKind::Internal->value,
            'status' => ProjectStatus::InProgress->value,
            'is_active' => true,
        ]);
    }

    /**
     * Account ids that belong to a cost block of the year.
     *
     * @return array<int, bool>
     */
    public function blockAccounts(string $organizationId, int $year): array
    {
        return DB::table('budget_group_accounts')
            ->join('budget_groups', 'budget_groups.id', '=', 'budget_group_accounts.budget_group_id')
            ->where('budget_groups.organization_id', $organizationId)
            ->where('budget_groups.year', $year)
            ->pluck('budget_group_accounts.account_id')
            ->mapWithKeys(fn ($id): array => [(int) $id => true])
            ->all();
    }

    /**
     * @param  Collection<int, \stdClass>  $lines
     * @param  array<int, int>  $internal
     * @return Collection<int, \stdClass>
     */
    private function categorize(Collection $lines, string $organizationId, int $year, array $internal): Collection
    {
        $blocks = $this->blockAccounts($organizationId, $year);

        $allocations = DB::table('line_allocations')
            ->whereIn('transaction_line_id', $lines->pluck('id'))
            ->get(['transaction_line_id', 'cost_center_id', 'employee_id'])
            ->groupBy('transaction_line_id');

        // Receipts of acquisitions, and entries writing off a fixed asset. An
        // acquisition on one line (spec 015) stands for that line only.
        $acquisitionEntries = Acquisition::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereNotNull('journal_entry_id')
            ->whereNull('transaction_line_id')
            ->pluck('journal_entry_id')
            ->flip();
        $acquisitionLines = Acquisition::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereNotNull('transaction_line_id')
            ->pluck('transaction_line_id')
            ->map(fn ($id) => (int) $id)
            ->flip();
        $assetEntries = DB::table('transaction_lines')
            ->join('accounts', 'accounts.id', '=', 'transaction_lines.account_id')
            ->whereIn('transaction_lines.journal_entry_id', $lines->pluck('journal_entry_id')->unique()->values())
            ->where(fn (Builder $q) => collect(self::ASSET_PREFIXES)->each(fn (string $prefix) => $q->orWhere('accounts.code', 'like', $prefix.'%')))
            ->pluck('transaction_lines.journal_entry_id')
            ->flip();

        return $lines->map(function ($line) use ($blocks, $allocations, $internal, $acquisitionEntries, $acquisitionLines, $assetEntries) {
            $own = $allocations->get($line->id, collect());
            $projects = $own->whereNotNull('cost_center_id')->pluck('cost_center_id')->map(fn ($id) => (int) $id);
            $isCost = $line->type === AccountType::Expense->value;
            $onlyInternal = $projects->every(fn (int $id) => in_array($id, $internal, true));
            $payroll = str_starts_with((string) $line->code, self::PAYROLL_CLASS);

            $line->category = match (true) {
                $projects->isNotEmpty() && ! $onlyInternal => self::ASSIGNED,
                $isCost && ! $payroll && (isset($acquisitionEntries[$line->journal_entry_id]) || isset($acquisitionLines[(int) $line->id])) => self::ACQUISITION,
                $isCost && ! $payroll && $own->whereNotNull('employee_id')->isNotEmpty() => self::PERSON,
                $projects->isNotEmpty() => self::GENERAL,
                isset($blocks[(int) $line->account_id]) => self::GENERAL,
                // A write-off outside every block: the acquisition list bears it.
                $isCost && ! $payroll && isset($assetEntries[$line->journal_entry_id]) => self::ACQUISITION,
                $payroll => self::PAYROLL,
                default => self::OPEN,
            };

            return $line;
        });
    }

    /**
     * Posted revenue and expense lines of the year, without year-end closing.
     */
    private function base(string $organizationId, int $year): Builder
    {
        return DB::table('transaction_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'transaction_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'transaction_lines.account_id')
            ->where('journal_entries.organization_id', $organizationId)
            ->where('journal_entries.is_posted', true)
            ->whereBetween('journal_entries.date', ["{$year}-01-01", "{$year}-12-31"])
            ->where(fn (Builder $q) => $q->whereNull('journal_entries.type')->orWhere('journal_entries.type', '<>', 'year_end_closing'))
            ->whereIn('accounts.type', [AccountType::Revenue->value, AccountType::Expense->value]);
    }

    /**
     * Leaves out both halves of every reversal pair and the original and
     * storno of each posted correction, as the journal's "hide corrections"
     * filter does (AccountingController).
     */
    private function withoutCorrections(Builder $query): Builder
    {
        // Older reversals (imports, the Notion catch-up) carry no structured
        // link, only the readable "REV-<reference>" label LedgerService gives
        // every reversal. Such a pair is left out too, both halves of it.
        $legacyReversal = fn (Builder $q, string $reversal, string $original) => $q->selectRaw('1')
            ->from("journal_entries as {$reversal}")
            ->join("journal_entries as {$original}", fn ($join) => $join
                ->on("{$original}.organization_id", '=', "{$reversal}.organization_id")
                ->whereRaw("{$reversal}.reference = ? || {$original}.reference", [self::REVERSAL_PREFIX]))
            ->where("{$reversal}.type", 'reversal')
            ->whereNull("{$reversal}.reversal_of_entry_id")
            ->where("{$reversal}.is_posted", true);

        return $query
            ->whereNotExists(fn (Builder $q) => $legacyReversal($q, 'legacy_rev', 'legacy_orig')->whereColumn('legacy_rev.id', 'journal_entries.id'))
            ->whereNotExists(fn (Builder $q) => $legacyReversal($q, 'legacy_rev2', 'legacy_orig2')->whereColumn('legacy_orig2.id', 'journal_entries.id'))
            ->whereNull('journal_entries.reversal_of_entry_id')
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')
                ->from('journal_entries as reversals')
                ->whereColumn('reversals.reversal_of_entry_id', 'journal_entries.id')
                ->where('reversals.is_posted', true))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')
                ->from('journal_corrections')
                ->where('journal_corrections.status', 'posted')
                ->where(fn (Builder $inner) => $inner
                    ->whereColumn('journal_corrections.original_journal_entry_id', 'journal_entries.id')
                    ->orWhereColumn('journal_corrections.reversal_journal_entry_id', 'journal_entries.id')));
    }
}
