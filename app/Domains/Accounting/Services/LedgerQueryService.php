<?php

namespace App\Domains\Accounting\Services;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Enums\JournalEntryRevisionKind;
use App\Domains\Accounting\Enums\StatementBasis;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\FiscalYear;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\JournalEntryRevision;
use App\Support\ChartCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Read-only ledger queries: balances, trial balance, account lookups.
 *
 * Separated from LedgerService (which handles writes) so that
 * reporting, dashboard, and reconciliation code can depend on
 * queries without pulling in the full posting contract.
 */
class LedgerQueryService
{
    /**
     * Get the balance for an account within a date range.
     *
     * Asset and expense accounts return debit-normal balances (debits − credits).
     * Liability, equity, and revenue accounts return credit-normal (credits − debits).
     * Only posted entries are included.
     * Cumulative balances start at the latest full opening entry, which
     * replaces the preceding ledger history. Explicit ranges return movements.
     *
     * Computed over the same query the account statement walks, so a statement
     * opened from a report that rests on this method adds up to the figure that
     * was clicked — provided both are asked for the same basis.
     *
     * The default is {@see StatementBasis::Ledger}: every posted entry, which is
     * what a balance sheet needs, since the year-end closing is what moves a
     * result into equity and leaving it out would lose it. A report about
     * trading rather than about position asks for the operational basis instead.
     *
     * Results are cached per account + basis + date range (tag: org:{orgId}:ledger).
     *
     * @param  int  $accountId  The account's primary key
     * @param  string|null  $fromDate  Start date (inclusive, Y-m-d)
     * @param  string|null  $toDate  End date (inclusive, Y-m-d)
     * @param  StatementBasis  $basis  Which set of postings to count
     * @return string The calculated balance (bcmath-compatible string, 2 decimal places)
     */
    public function accountBalance(
        int $accountId,
        ?string $fromDate = null,
        ?string $toDate = null,
        StatementBasis $basis = StatementBasis::Ledger,
    ): string {
        $account = Account::findOrFail($accountId);
        // The basis belongs in the key: the same account over the same dates has
        // two different answers, and they must not overwrite one another.
        $cacheKey = "account_balance:v2:{$basis->value}:{$accountId}:{$fromDate}:{$toDate}";
        $orgTag = "org:{$account->organization_id}:ledger";

        $calculateBalance = function () use ($account, $fromDate, $toDate, $basis): string {
            // A cumulative balance starts at the latest full opening that was
            // posted by hand or imported (upstream). Openings Gäld carries
            // forward itself are left out by accountLines() instead, since
            // their history is still in the ledger.
            $balanceFrom = $fromDate ?? $this->openingBalanceDate($account->organization_id, $toDate, withoutCarryForward: true);
            $totals = $this->accountLines($account, $balanceFrom, $toDate, $basis)
                ->selectRaw('COALESCE(SUM(transaction_lines.debit), 0) AS total_debit, COALESCE(SUM(transaction_lines.credit), 0) AS total_credit')
                ->first();

            /** @var numeric-string $debits */
            $debits = (string) $totals->total_debit;
            /** @var numeric-string $credits */
            $credits = (string) $totals->total_credit;

            return $this->signedAmount($account->type, $debits, $credits);
        };

        // Inside a transaction the figure may rest on uncommitted postings,
        // so it must not land in the shared cache (upstream v3.9.0).
        if ($account->getConnection()->transactionLevel() > 0) {
            return $calculateBalance();
        }

        return Cache::tags([$orgTag])->remember($cacheKey, now()->addHour(), $calculateBalance);
    }

    /**
     * Get the most recent posted journal entries for an organization.
     *
     * @return Collection<int, JournalEntry>
     */
    public function recentEntries(string $organizationId, int $limit = 10): Collection
    {
        return JournalEntry::where('organization_id', $organizationId)
            ->with('lines.account')
            ->orderByDesc('date')
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();
    }

    /**
     * Return the date string of the most recent posted journal entry, or null when none exist.
     */
    public function latestPostedEntryDate(string $organizationId): ?string
    {
        return JournalEntry::where('organization_id', $organizationId)
            ->where('is_posted', true)
            ->orderByDesc('date')
            ->value('date');
    }

    /**
     * Journal entry types that record structural bookkeeping rather than
     * business activity.
     *
     * Year-end closing entries transfer revenue and expense balances to
     * equity, and historical summaries carry opening balances forward.
     * Counting either as operational revenue or expense doubles the figures
     * and - because a closing entry is dated in the following calendar year -
     * can make the dashboard resolve to an otherwise empty year.
     *
     * @var list<string>
     */
    public const STRUCTURAL_ENTRY_TYPES = ['year_end_closing', 'historical_summary'];

    /**
     * The date the dashboard chart places a line by: a reversal, and the
     * replacement a correction posts with it, take the date of the entry they
     * correct.
     */
    private const CHART_DATE = 'COALESCE(reversed_entries.date, corrected_entries.date, journal_entries.date)';

    /**
     * Opening entries the year-end closing posts restate balances whose
     * history stays in the ledger. Balances summed over that history leave
     * them out, or every year-end would count the balance sheet twice.
     */
    public const CARRY_FORWARD_TYPE = 'opening_carry_forward';

    /** Accounts listed per month in a chart tooltip before folding into an overflow row. */
    private const TOOLTIP_ITEM_LIMIT = 8;

    /**
     * Total posted revenue and expense for a date range.
     *
     * Both figures come back positive and natural-signed: revenue
     * credit-normal, expenses debit-normal. Structural entries are excluded.
     *
     * Results are cached per organization + range (tag: org:{orgId}:ledger).
     *
     * @return array{revenue: string, expenses: string}
     */
    public function periodTotals(string $organizationId, string $fromDate, string $toDate): array
    {
        $cacheKey = "period_totals:{$organizationId}:{$fromDate}:{$toDate}";

        return Cache::tags(["org:{$organizationId}:ledger"])->remember(
            $cacheKey,
            now()->addMinutes(30),
            function () use ($organizationId, $fromDate, $toDate) {
                $rows = $this->operationalLines($organizationId, $fromDate, $toDate)
                    ->groupBy('accounts.type')
                    ->selectRaw('accounts.type AS account_type, COALESCE(SUM(transaction_lines.debit), 0) AS total_debit, COALESCE(SUM(transaction_lines.credit), 0) AS total_credit')
                    ->get();

                return [
                    'revenue' => $this->naturalBalance($rows, AccountType::Revenue),
                    'expenses' => $this->naturalBalance($rows, AccountType::Expense),
                ];
            }
        );
    }

    /**
     * Posted revenue and expense totals per calendar month of a year.
     *
     * Both arrays are keyed 1-12 with every month present, so callers can
     * plot them without filling the gaps themselves.
     *
     * @return array{revenue: array<int, string>, expenses: array<int, string>}
     */
    public function monthlyTotals(string $organizationId, int $year): array
    {
        $cacheKey = "monthly_totals:{$organizationId}:{$year}";

        return Cache::tags(["org:{$organizationId}:ledger"])->remember(
            $cacheKey,
            now()->addMinutes(30),
            function () use ($organizationId, $year) {
                $rows = $this->chartLines($organizationId, "{$year}-01-01", "{$year}-12-31")
                    ->groupBy('accounts.type')
                    ->groupByRaw('EXTRACT(MONTH FROM '.self::CHART_DATE.')')
                    ->selectRaw('accounts.type AS account_type, EXTRACT(MONTH FROM '.self::CHART_DATE.') AS month, COALESCE(SUM(transaction_lines.debit), 0) AS total_debit, COALESCE(SUM(transaction_lines.credit), 0) AS total_credit')
                    ->get()
                    ->groupBy(fn ($row) => (int) $row->month);

                $revenue = [];
                $expenses = [];

                foreach (range(1, 12) as $month) {
                    $monthRows = $rows->get($month, collect());
                    $revenue[$month] = $this->naturalBalance($monthRows, AccountType::Revenue);
                    $expenses[$month] = $this->naturalBalance($monthRows, AccountType::Expense);
                }

                return ['revenue' => $revenue, 'expenses' => $expenses];
            }
        );
    }

    /**
     * Every revenue and expense account that moved, month by month, with its
     * natural-signed total and the id needed to link to it.
     *
     * Aggregating by account rather than by journal entry keeps a month with
     * dozens of bookings readable: one "Loehne: 18'790.97" instead of twelve
     * separate wage lines. Nothing is capped here — the dashboard's month view
     * shows the whole month, and {@see monthlyTotalsByAccount()} folds these
     * same rows into its shorter tooltip shape, so one query serves both.
     *
     * @return array{revenue: array<int, list<array{uuid: string, code: string, name: string, amount: string}>>, expenses: array<int, list<array{uuid: string, code: string, name: string, amount: string}>>}
     */
    public function monthlyAccountTotals(string $organizationId, int $year): array
    {
        $cacheKey = "monthly_account_totals:{$organizationId}:{$year}";

        return Cache::tags(["org:{$organizationId}:ledger"])->remember(
            $cacheKey,
            now()->addMinutes(30),
            function () use ($organizationId, $year) {
                $rows = $this->chartLines($organizationId, "{$year}-01-01", "{$year}-12-31")
                    ->groupBy('accounts.uuid', 'accounts.type', 'accounts.code', 'accounts.name')
                    ->groupByRaw('EXTRACT(MONTH FROM '.self::CHART_DATE.')')
                    ->selectRaw('accounts.uuid AS account_uuid, accounts.type AS account_type, accounts.code, accounts.name, EXTRACT(MONTH FROM '.self::CHART_DATE.') AS month, COALESCE(SUM(transaction_lines.debit), 0) AS total_debit, COALESCE(SUM(transaction_lines.credit), 0) AS total_credit')
                    ->get()
                    ->groupBy(fn ($row) => (int) $row->month);

                $revenue = [];
                $expenses = [];

                foreach (range(1, 12) as $month) {
                    $monthRows = $rows->get($month, collect());
                    $revenue[$month] = $this->accountMovements($monthRows, AccountType::Revenue);
                    $expenses[$month] = $this->accountMovements($monthRows, AccountType::Expense);
                }

                return ['revenue' => $revenue, 'expenses' => $expenses];
            }
        );
    }

    /**
     * Per-month revenue and expense breakdown by account, for chart tooltips.
     *
     * Each month lists at most {@see self::TOOLTIP_ITEM_LIMIT} accounts and
     * folds the rest into a single overflow row.
     *
     * @return array{revenue: array<int, list<array{label: string, amount: string, overflow?: int}>>, expenses: array<int, list<array{label: string, amount: string, overflow?: int}>>}
     */
    public function monthlyTotalsByAccount(string $organizationId, int $year): array
    {
        $totals = $this->monthlyAccountTotals($organizationId, $year);

        return [
            'revenue' => array_map([$this, 'cappedAccountItems'], $totals['revenue']),
            'expenses' => array_map([$this, 'cappedAccountItems'], $totals['expenses']),
        ];
    }

    /**
     * Every revenue and expense line booked in one month, on the basis of the
     * dashboard chart (posted, structural entries left out), so the lists add
     * up to the bar the reader clicked. Amounts are natural-signed.
     *
     * @return array{revenue: list<array{entry_id: string, date: string, reference: string|null, description: string|null, account_uuid: string, account_code: string, account_name: string, amount: string, category: string}>, expenses: list<array{entry_id: string, date: string, reference: string|null, description: string|null, account_uuid: string, account_code: string, account_name: string, amount: string, category: string}>}
     */
    public function monthLines(string $organizationId, int $year, int $month): array
    {
        $from = Carbon::create($year, $month, 1)->startOfMonth();

        $rows = $this->chartLines($organizationId, $from->toDateString(), $from->copy()->endOfMonth()->toDateString())
            ->orderBy('journal_entries.date')
            ->orderBy('journal_entries.reference')
            ->orderBy('transaction_lines.id')
            ->get([
                'transaction_lines.journal_entry_id',
                'transaction_lines.debit',
                'transaction_lines.credit',
                'transaction_lines.description AS line_description',
                'journal_entries.date',
                'journal_entries.reference',
                'journal_entries.description AS entry_description',
                'accounts.uuid AS account_uuid',
                'accounts.code AS account_code',
                'accounts.name AS account_name',
                'accounts.type AS account_type',
            ]);

        $lists = ['revenue' => [], 'expenses' => []];
        foreach ($rows as $row) {
            $type = AccountType::from((string) $row->account_type);
            /** @var numeric-string $debit */
            $debit = (string) $row->debit;
            /** @var numeric-string $credit */
            $credit = (string) $row->credit;
            $isRevenue = $type === AccountType::Revenue;
            $lists[$isRevenue ? 'revenue' : 'expenses'][] = [
                'entry_id' => (string) $row->journal_entry_id,
                'date' => Carbon::parse($row->date)->toDateString(),
                'reference' => $row->reference,
                'description' => $row->line_description ?: $row->entry_description,
                'account_uuid' => (string) $row->account_uuid,
                'account_code' => (string) $row->account_code,
                'account_name' => (string) $row->account_name,
                'amount' => $this->signedAmount($type, $debit, $credit),
                // The chart category, so the month view can filter by it.
                'category' => $isRevenue
                    ? ChartCategory::revenue((string) $row->account_code)
                    : ChartCategory::expense((string) $row->account_code),
            ];
        }

        return $lists;
    }

    /**
     * One account's movements inside a month, on the same basis as the
     * dashboard's month view: posted entries, structural ones left out — so the
     * total here is the figure the dashboard showed, not a near miss.
     *
     * @return array{from: string, to: string, basis: string, openingBalance: numeric-string|null, total: numeric-string, closingBalance: numeric-string|null, lines: list<array{entry_id: string, date: string, reference: string|null, description: string|null, debit: numeric-string, credit: numeric-string, amount: numeric-string, balance: numeric-string|null, counterAccounts: list<string>}>}
     */
    public function accountStatementForMonth(Account $account, int $year, int $month): array
    {
        $from = Carbon::create($year, $month, 1)->startOfMonth();

        return $this->accountStatementForPeriod(
            $account,
            $from,
            $from->copy()->endOfMonth(),
            StatementBasis::Operational,
        );
    }

    /**
     * One account's movements inside a period, on the basis the caller reports on.
     *
     * The basis is not a detail: a report that rests on {@see StatementBasis::Ledger}
     * counts the year-end closing into its figures, so a statement explaining one
     * of those figures has to count it too. Passing the report's own basis is what
     * makes `total` equal the figure the reader clicked.
     *
     * The opening balance is what the account carried into the period. For a
     * revenue or expense account that means since the start of its fiscal year,
     * because the year-end closing empties it; for a balance sheet account it
     * means everything booked before the period. A period spanning more than one
     * fiscal year gets none: a running balance carried across a closing entry
     * states something untrue, so only the period's own movement is reported.
     *
     * @return array{from: string, to: string, basis: string, openingBalance: numeric-string|null, total: numeric-string, closingBalance: numeric-string|null, lines: list<array{entry_id: string, date: string, reference: string|null, description: string|null, debit: numeric-string, credit: numeric-string, amount: numeric-string, balance: numeric-string|null, counterAccounts: list<string>}>}
     */
    public function accountStatementForPeriod(Account $account, Carbon $from, Carbon $to, StatementBasis $basis): array
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->startOfDay();

        $openingBalance = $this->statementOpeningBalance($account, $from, $to, $basis);

        $rows = $this->accountLines($account, $from->toDateString(), $to->toDateString(), $basis)
            ->orderBy('journal_entries.date')
            ->orderBy('journal_entries.reference')
            ->orderBy('transaction_lines.id')
            ->get([
                'transaction_lines.id',
                'transaction_lines.journal_entry_id',
                'transaction_lines.debit',
                'transaction_lines.credit',
                'transaction_lines.description AS line_description',
                'journal_entries.date',
                'journal_entries.reference',
                'journal_entries.description AS entry_description',
            ]);

        $counterAccounts = $this->counterAccounts($account, array_values(array_unique(
            $rows->pluck('journal_entry_id')->map(fn ($id): string => (string) $id)->all(),
        )));

        $balance = $openingBalance;
        $total = '0.00';
        $lines = [];

        foreach ($rows as $row) {
            /** @var numeric-string $debit */
            $debit = (string) $row->debit;
            /** @var numeric-string $credit */
            $credit = (string) $row->credit;

            $amount = $this->signedAmount($account->type, $debit, $credit);

            $balance = $balance === null ? null : bcadd($balance, $amount, 2);
            $total = bcadd($total, $amount, 2);

            $lines[] = [
                'entry_id' => (string) $row->journal_entry_id,
                'date' => Carbon::parse($row->date)->toDateString(),
                'reference' => $row->reference,
                // The line's own text when it has one: on a salary run every
                // line names its employee, while the entry above says "Payroll".
                'description' => $row->line_description ?: $row->entry_description,
                'debit' => $debit,
                'credit' => $credit,
                'amount' => $amount,
                'balance' => $balance,
                'counterAccounts' => $counterAccounts[(string) $row->journal_entry_id] ?? [],
            ];
        }

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'basis' => $basis->value,
            'openingBalance' => $openingBalance,
            'total' => $total,
            'closingBalance' => $balance,
            'lines' => $lines,
        ];
    }

    /**
     * What the account carried into the period, or null when the period spans
     * more than one fiscal year and no single carried figure is truthful.
     *
     * @return numeric-string|null
     */
    private function statementOpeningBalance(Account $account, Carbon $from, Carbon $to, StatementBasis $basis): ?string
    {
        $fiscalYearStart = $this->fiscalYearStart($account->organization_id, $from);

        if (! $fiscalYearStart->equalTo($this->fiscalYearStart($account->organization_id, $to))) {
            return null;
        }

        $carriesOverYearEnd = ! in_array($account->type, [AccountType::Revenue, AccountType::Expense], true);

        $opening = $this->accountLines(
            $account,
            $carriesOverYearEnd ? null : $fiscalYearStart->toDateString(),
            $from->copy()->subDay()->toDateString(),
            $basis,
        )
            ->selectRaw('COALESCE(SUM(transaction_lines.debit), 0) AS total_debit, COALESCE(SUM(transaction_lines.credit), 0) AS total_credit')
            ->first();

        /** @var numeric-string $openingDebit */
        $openingDebit = (string) $opening->total_debit;
        /** @var numeric-string $openingCredit */
        $openingCredit = (string) $opening->total_credit;

        return $this->signedAmount($account->type, $openingDebit, $openingCredit);
    }

    /**
     * Posted lines of one account on the given basis, optionally bounded by date.
     *
     * The single place the basis turns into a filter, so a balance and the
     * statement that explains it cannot drift apart.
     */
    private function accountLines(Account $account, ?string $fromDate, ?string $toDate, StatementBasis $basis): QueryBuilder
    {
        return DB::table('transaction_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'transaction_lines.journal_entry_id')
            ->where('transaction_lines.account_id', $account->id)
            ->where('journal_entries.organization_id', $account->organization_id)
            ->where('journal_entries.is_posted', true)
            ->when($basis->excludesStructuralEntries(), fn ($query) => $query
                ->where(fn ($inner) => $inner
                    ->whereNull('journal_entries.type')
                    ->orWhereNotIn('journal_entries.type', self::STRUCTURAL_ENTRY_TYPES)))
            ->where(fn ($query) => self::withoutCarryForward($query))
            ->when($fromDate, fn ($query, $date) => $query->where('journal_entries.date', '>=', $date))
            ->when($toDate, fn ($query, $date) => $query->where('journal_entries.date', '<=', $date));
    }

    /**
     * Leaves out the carry-forward openings (see {@see CARRY_FORWARD_TYPE}).
     *
     * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder<*>  $query
     */
    public static function withoutCarryForward($query, string $table = 'journal_entries'): void
    {
        $query->whereNull("{$table}.type")->orWhere("{$table}.type", '<>', self::CARRY_FORWARD_TYPE);
    }

    /**
     * The other side of each entry: what a booking on this account was against.
     *
     * @param  list<string>  $entryIds
     * @return array<string, list<string>>
     */
    private function counterAccounts(Account $account, array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }

        $rows = DB::table('transaction_lines')
            ->join('accounts', 'accounts.id', '=', 'transaction_lines.account_id')
            ->whereIn('transaction_lines.journal_entry_id', $entryIds)
            ->where('transaction_lines.account_id', '!=', $account->id)
            ->orderBy('accounts.code')
            ->get(['transaction_lines.journal_entry_id', 'accounts.code', 'accounts.name']);

        $byEntry = [];

        foreach ($rows as $row) {
            $entryId = (string) $row->journal_entry_id;
            $label = $row->code.' '.$row->name;

            if (! in_array($label, $byEntry[$entryId] ?? [], true)) {
                $byEntry[$entryId][] = $label;
            }
        }

        return $byEntry;
    }

    /**
     * The start of the fiscal year a date falls into.
     */
    private function fiscalYearStart(string $organizationId, Carbon $date): Carbon
    {
        $fiscalYear = FiscalYear::query()
            ->where('organization_id', $organizationId)
            ->forDate($date->toDateString())
            ->first();

        if ($fiscalYear) {
            return Carbon::parse($fiscalYear->start_date)->startOfDay();
        }

        // Nothing on record, so derive the boundary from the configured start
        // day — an organization running July to June still gets a balance that
        // begins where its year does.
        [$month, $day] = array_pad(explode('-', (string) config('accounting.fiscal_year_start', '01-01')), 2, '01');
        $start = Carbon::create($date->year, (int) $month, (int) $day)->startOfDay();

        return $start->greaterThan($date) ? $start->subYear() : $start;
    }

    /**
     * @param  numeric-string  $debit
     * @param  numeric-string  $credit
     * @return numeric-string
     */
    private function signedAmount(AccountType $type, string $debit, string $credit): string
    {
        return $type->isDebitNormal()
            ? bcsub($debit, $credit, 2)
            : bcsub($credit, $debit, 2);
    }

    /**
     * Date of the most recent posted entry that reflects business activity.
     *
     * Unlike {@see latestPostedEntryDate()} this skips structural entries, so
     * a year-end closing booked into January does not make the dashboard jump
     * to a year that holds no actual bookkeeping yet.
     *
     * @return string|null A Y-m-d date, or null when nothing is posted.
     */
    public function latestOperationalEntryDate(string $organizationId): ?string
    {
        $date = JournalEntry::where('organization_id', $organizationId)
            ->where('is_posted', true)
            ->where(fn ($query) => $query
                ->whereNull('type')
                ->orWhereNotIn('type', self::STRUCTURAL_ENTRY_TYPES))
            ->orderByDesc('date')
            ->value('date');

        return $date?->toDateString();
    }

    /**
     * Whether the organization posted any revenue or expense line in a year.
     */
    public function hasOperationalActivityInYear(string $organizationId, int $year): bool
    {
        return $this->operationalLines($organizationId, "{$year}-01-01", "{$year}-12-31")->exists();
    }

    /**
     * Natural-signed balance of an account group, selected by code prefix.
     *
     * Summing a whole group rather than named accounts keeps this working on
     * customised charts of accounts: an organisation that books wages through
     * a payroll clearing account in the 10xx group has that clearing balance
     * netted off its liquid assets automatically, without the caller needing
     * to know the account exists.
     *
     * @param  list<string>  $codePrefixes
     */
    public function groupBalance(string $organizationId, AccountType $type, array $codePrefixes, ?string $asOfDate = null): string
    {
        $cacheKey = "group_balance:{$organizationId}:{$type->value}:".implode(',', $codePrefixes).":{$asOfDate}";

        return Cache::tags(["org:{$organizationId}:ledger"])->remember(
            $cacheKey,
            now()->addMinutes(30),
            function () use ($organizationId, $type, $codePrefixes, $asOfDate) {
                $row = DB::table('transaction_lines')
                    ->join('accounts', 'accounts.id', '=', 'transaction_lines.account_id')
                    ->join('journal_entries', 'journal_entries.id', '=', 'transaction_lines.journal_entry_id')
                    ->where('journal_entries.organization_id', $organizationId)
                    ->where('journal_entries.is_posted', true)
                    ->when($asOfDate, fn ($query, $date) => $query->where('journal_entries.date', '<=', $date))
                    ->where(fn ($query) => self::withoutCarryForward($query))
                    ->where('accounts.type', $type->value)
                    ->where(fn ($query) => $this->applyCodePrefixes($query, $codePrefixes))
                    ->selectRaw('COALESCE(SUM(transaction_lines.debit), 0) AS total_debit, COALESCE(SUM(transaction_lines.credit), 0) AS total_credit')
                    ->first();

                /** @var numeric-string $debit */
                $debit = (string) ($row->total_debit ?? '0');
                /** @var numeric-string $credit */
                $credit = (string) ($row->total_credit ?? '0');

                return $type->isDebitNormal()
                    ? bcsub($debit, $credit, 2)
                    : bcsub($credit, $debit, 2);
            }
        );
    }

    /**
     * Monthly natural-signed totals for one account type over an arbitrary
     * window, keyed "Y-m" with every month in the window present.
     *
     * The exclusion lists let a caller drop accounts it already accounts for
     * from another source, so a figure taken from master data is not counted a
     * second time from its own bookings.
     *
     * @param  list<string>  $excludeCodePrefixes
     * @param  list<string>  $excludeCodes
     * @param  list<string>  $onlyCodePrefixes  when given, restrict to these groups
     * @return array<string, string>
     */
    public function monthlyTotalsInWindow(
        string $organizationId,
        AccountType $type,
        string $fromDate,
        string $toDate,
        array $excludeCodePrefixes = [],
        array $excludeCodes = [],
        array $onlyCodePrefixes = [],
    ): array {
        $rows = $this->operationalLines($organizationId, $fromDate, $toDate)
            ->where('accounts.type', $type->value)
            ->when($onlyCodePrefixes, fn ($query) => $query->where(
                fn ($inner) => $this->applyCodePrefixes($inner, $onlyCodePrefixes)
            ))
            ->when($excludeCodePrefixes, fn ($query) => $query->where(
                fn ($inner) => $this->applyCodePrefixes($inner, $excludeCodePrefixes, negate: true)
            ))
            ->when($excludeCodes, fn ($query) => $query->whereNotIn('accounts.code', $excludeCodes))
            ->groupByRaw("TO_CHAR(journal_entries.date, 'YYYY-MM')")
            ->selectRaw("TO_CHAR(journal_entries.date, 'YYYY-MM') AS period, COALESCE(SUM(transaction_lines.debit), 0) AS total_debit, COALESCE(SUM(transaction_lines.credit), 0) AS total_credit")
            ->get()
            ->keyBy('period');

        $totals = [];
        $cursor = Carbon::parse($fromDate)->startOfMonth();
        $last = Carbon::parse($toDate)->startOfMonth();

        while ($cursor->lessThanOrEqualTo($last)) {
            $key = $cursor->format('Y-m');
            $row = $rows->get($key);

            /** @var numeric-string $debit */
            $debit = (string) ($row->total_debit ?? '0');
            /** @var numeric-string $credit */
            $credit = (string) ($row->total_credit ?? '0');

            $totals[$key] = $type->isDebitNormal()
                ? bcsub($debit, $credit, 2)
                : bcsub($credit, $debit, 2);

            $cursor->addMonth();
        }

        return $totals;
    }

    /**
     * Get trial balance for an organization.
     *
     * Returns all accounts with non-zero posted balances, ordered by code.
     * Results cached per organization (tag: org:{orgId}:ledger).
     *
     * @param  string  $organizationId  UUID of the organization
     * @param  string|null  $asOfDate  Cut-off date (inclusive)
     * @return array<array{account_code: string, account_name: string, account_type: AccountType|string, debit: string, credit: string}>
     */
    public function trialBalance(string $organizationId, ?string $asOfDate = null): array
    {
        $cacheKey = "trial_balance:v2:{$organizationId}:{$asOfDate}";
        $orgTag = "org:{$organizationId}:ledger";

        return Cache::tags([$orgTag])->remember($cacheKey, now()->addMinutes(30), function () use ($organizationId, $asOfDate) {
            $rows = $this->buildTrialBalanceQuery($organizationId, $asOfDate)->get();

            return $this->computeTrialBalances($rows);
        });
    }

    /**
     * Check whether a reference has already been used for a posted entry in this organization.
     */
    public function isDuplicateReference(string $organizationId, string $reference): bool
    {
        return JournalEntry::where('organization_id', $organizationId)
            ->where('reference', $reference)
            ->where('is_posted', true)
            ->exists();
    }

    /**
     * Check if ANY entry (draft or posted) with this reference exists, or
     * existed and was deleted after posting.
     */
    public function isDuplicateReferenceAny(string $organizationId, string $reference): bool
    {
        return JournalEntry::where('organization_id', $organizationId)
            ->where('reference', $reference)
            ->exists()
            || $this->isReservedReference($organizationId, $reference);
    }

    /**
     * Whether the reference belonged to a posted entry that was deleted.
     *
     * Such a reference stays reserved: it already appeared in reports and
     * exports, and reusing it would make two different entries answer to
     * the same number in the books.
     */
    public function isReservedReference(string $organizationId, string $reference): bool
    {
        return JournalEntryRevision::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('kind', JournalEntryRevisionKind::Deleted)
            ->where('reference', $reference)
            ->exists();
    }

    /**
     * Resolve an account by its chart-of-accounts code within an organization.
     *
     * @throws ModelNotFoundException
     */
    public function resolveAccount(string $organizationId, string $code): Account
    {
        return Account::where('organization_id', $organizationId)
            ->where('code', $code)
            ->firstOrFail();
    }

    /**
     * Constrain a query to accounts whose code starts with one of the given
     * prefixes, or - with $negate - to those that start with none of them.
     *
     * @param  QueryBuilder  $query
     * @param  list<string>  $codePrefixes
     */
    private function applyCodePrefixes($query, array $codePrefixes, bool $negate = false): void
    {
        foreach ($codePrefixes as $prefix) {
            if ($negate) {
                $query->where('accounts.code', 'not like', $prefix.'%');
            } else {
                $query->orWhere('accounts.code', 'like', $prefix.'%');
            }
        }
    }

    /**
     * The operational lines the dashboard chart plots, placed by
     * {@see self::CHART_DATE}: a reversal and a correction's replacement count
     * in the month of the entry they correct, so correcting an old booking
     * later does not dent or shift the month the correction is dated in.
     *
     * @return QueryBuilder
     */
    private function chartLines(string $organizationId, string $fromDate, string $toDate)
    {
        return DB::table('transaction_lines')
            ->join('accounts', 'accounts.id', '=', 'transaction_lines.account_id')
            ->join('journal_entries', 'journal_entries.id', '=', 'transaction_lines.journal_entry_id')
            ->leftJoin('journal_entries AS reversed_entries', 'reversed_entries.id', '=', 'journal_entries.reversal_of_entry_id')
            ->leftJoin('journal_corrections AS chart_corrections', 'chart_corrections.replacement_journal_entry_id', '=', 'journal_entries.id')
            ->leftJoin('journal_entries AS corrected_entries', 'corrected_entries.id', '=', 'chart_corrections.original_journal_entry_id')
            ->where('journal_entries.organization_id', $organizationId)
            ->where('journal_entries.is_posted', true)
            ->whereRaw(self::CHART_DATE.' BETWEEN ? AND ?', [$fromDate, $toDate])
            ->whereIn('accounts.type', [AccountType::Revenue->value, AccountType::Expense->value])
            ->where(fn ($query) => $query
                ->whereNull('journal_entries.type')
                ->orWhereNotIn('journal_entries.type', self::STRUCTURAL_ENTRY_TYPES));
    }

    /**
     * Base query over posted revenue/expense lines of an organization,
     * excluding structural entries. Callers add their own grouping.
     *
     * @return QueryBuilder
     */
    private function operationalLines(string $organizationId, string $fromDate, string $toDate)
    {
        return DB::table('transaction_lines')
            ->join('accounts', 'accounts.id', '=', 'transaction_lines.account_id')
            ->join('journal_entries', 'journal_entries.id', '=', 'transaction_lines.journal_entry_id')
            ->where('journal_entries.organization_id', $organizationId)
            ->where('journal_entries.is_posted', true)
            ->whereBetween('journal_entries.date', [$fromDate, $toDate])
            ->whereIn('accounts.type', [AccountType::Revenue->value, AccountType::Expense->value])
            ->where(fn ($query) => $query
                ->whereNull('journal_entries.type')
                ->orWhereNotIn('journal_entries.type', self::STRUCTURAL_ENTRY_TYPES));
    }

    /**
     * Reduce aggregate rows to one natural-signed balance for an account type.
     *
     * @param  Collection<int, \stdClass>  $rows
     */
    private function naturalBalance(Collection $rows, AccountType $type): string
    {
        /** @var numeric-string $debit */
        $debit = '0.00';
        /** @var numeric-string $credit */
        $credit = '0.00';

        foreach ($rows->where('account_type', $type->value) as $row) {
            /** @var numeric-string $rowDebit */
            $rowDebit = (string) $row->total_debit;
            /** @var numeric-string $rowCredit */
            $rowCredit = (string) $row->total_credit;
            $debit = bcadd($debit, $rowDebit, 2);
            $credit = bcadd($credit, $rowCredit, 2);
        }

        return $type->isDebitNormal()
            ? bcsub($debit, $credit, 2)
            : bcsub($credit, $debit, 2);
    }

    /**
     * Turn aggregate rows into one entry per account, largest first.
     *
     * Accounts whose net movement is zero are dropped: a booking and its
     * reversal in the same month carry no information for the reader.
     *
     * @param  Collection<int, \stdClass>  $rows
     * @return list<array{uuid: string, code: string, name: string, amount: string}>
     */
    private function accountMovements(Collection $rows, AccountType $type): array
    {
        return array_values($rows->where('account_type', $type->value)
            ->map(function ($row) use ($type) {
                /** @var numeric-string $debit */
                $debit = (string) $row->total_debit;
                /** @var numeric-string $credit */
                $credit = (string) $row->total_credit;

                return [
                    // The public uuid, because that is what route binding accepts.
                    'uuid' => (string) $row->account_uuid,
                    'code' => (string) $row->code,
                    'name' => (string) $row->name,
                    'amount' => $type->isDebitNormal()
                        ? bcsub($debit, $credit, 2)
                        : bcsub($credit, $debit, 2),
                ];
            })
            ->reject(function (array $item): bool {
                /** @var numeric-string $amount */
                $amount = $item['amount'];

                return bccomp($amount, '0', 2) === 0;
            })
            ->sortByDesc(fn (array $item) => (float) $item['amount'])
            ->values()
            ->all());
    }

    /**
     * Fold a month's accounts into the tooltip shape: a label per account, and
     * one row standing in for whatever did not fit.
     *
     * @param  list<array{uuid: string, code: string, name: string, amount: string}>  $movements
     * @return list<array{label: string, amount: string, overflow?: int}>
     */
    private function cappedAccountItems(array $movements): array
    {
        $items = collect($movements)->map(fn (array $movement): array => [
            'label' => $movement['code'].' '.$movement['name'],
            'amount' => $movement['amount'],
        ]);

        if ($items->count() <= self::TOOLTIP_ITEM_LIMIT) {
            return array_values($items->all());
        }

        $shown = $items->take(self::TOOLTIP_ITEM_LIMIT);
        $rest = $items->slice(self::TOOLTIP_ITEM_LIMIT);
        $restTotal = $rest->reduce(function (string $carry, array $item): string {
            /** @var numeric-string $carry */
            /** @var numeric-string $amount */
            $amount = $item['amount'];

            return bcadd($carry, $amount, 2);
        }, '0.00');

        return array_values($shown->push([
            'label' => __('app.dashboard_other_accounts', ['count' => $rest->count()]),
            'amount' => $restTotal,
            'overflow' => $rest->count(),
        ])->all());
    }

    /**
     * @return Builder<Account>
     */
    private function buildTrialBalanceQuery(string $organizationId, ?string $asOfDate): Builder
    {
        $balanceFrom = $this->openingBalanceDate($organizationId, $asOfDate);

        return Account::where('accounts.organization_id', $organizationId)
            ->where('accounts.is_active', true)
            ->join('transaction_lines', 'transaction_lines.account_id', '=', 'accounts.id')
            ->join('journal_entries', function ($join) use ($balanceFrom, $asOfDate) {
                $join->on('journal_entries.id', '=', 'transaction_lines.journal_entry_id')
                    ->where('journal_entries.is_posted', true);
                if ($balanceFrom) {
                    $join->where('journal_entries.date', '>=', $balanceFrom);
                }
                if ($asOfDate) {
                    $join->where('journal_entries.date', '<=', $asOfDate);
                }
            })
            ->groupBy('accounts.id', 'accounts.code', 'accounts.name', 'accounts.type')
            ->orderBy('accounts.code')
            ->selectRaw('accounts.id, accounts.code, accounts.name, accounts.type, COALESCE(SUM(transaction_lines.debit), 0) as total_debit, COALESCE(SUM(transaction_lines.credit), 0) as total_credit');
    }

    /**
     * Full opening entries replace prior balances for the whole organization,
     * including accounts omitted because their balance was zero.
     * Restatement entries are deltas and must not replace the opening date.
     */
    private function openingBalanceDate(string $organizationId, ?string $asOfDate, bool $withoutCarryForward = false): ?string
    {
        $opening = JournalEntry::where('organization_id', $organizationId)
            ->where('is_posted', true)
            ->where('reference', 'like', 'OPENING-%')
            ->when($withoutCarryForward, fn ($query) => $query->where(fn ($inner) => self::withoutCarryForward($inner)))
            ->when($asOfDate, fn ($query, $date) => $query->where('date', '<=', $date))
            ->orderByDesc('date')
            ->get(['date', 'reference'])
            ->first(fn (JournalEntry $entry): bool => preg_match('/^OPENING-\d{4}(?:-v\d+)?$/D', $entry->reference) === 1);

        return $opening?->date->toDateString();
    }

    /**
     * @param  Collection<int, \stdClass>  $rows
     * @return array<int, array{account_code: string, account_name: string, account_type: string, debit: string, credit: string}>
     */
    private function computeTrialBalances(Collection $rows): array
    {
        $balances = [];

        foreach ($rows as $row) {
            $isDebitNormal = $this->isDebitNormalAccount($row->type);
            /** @var numeric-string $totalDebit */
            $totalDebit = (string) $row->total_debit;
            /** @var numeric-string $totalCredit */
            $totalCredit = (string) $row->total_credit;
            $balance = $isDebitNormal
                ? bcsub($totalDebit, $totalCredit, 2)
                : bcsub($totalCredit, $totalDebit, 2);

            if (bccomp($balance, '0', 2) !== 0) {
                $balances[] = [
                    'account_code' => $row->code,
                    'account_name' => $row->name,
                    'account_type' => $row->type,
                    'debit' => $isDebitNormal && bccomp($balance, '0', 2) > 0 ? $balance : '0',
                    'credit' => ! $isDebitNormal && bccomp($balance, '0', 2) > 0 ? $balance : '0',
                ];
            }
        }

        return $balances;
    }

    private function isDebitNormalAccount(AccountType|string $type): bool
    {
        if ($type instanceof AccountType) {
            return $type->isDebitNormal();
        }

        return AccountType::from($type)->isDebitNormal();
    }
}
