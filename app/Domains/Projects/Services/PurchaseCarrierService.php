<?php

namespace App\Domains\Projects\Services;

use App\Domains\Accounting\Constants\AccountCode;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Projects\DTOs\LineAllocationData;
use App\Domains\Projects\Enums\AcquisitionStatus;
use App\Domains\Projects\Enums\AllocationSource;
use App\Domains\Projects\Models\Acquisition;
use App\Domains\Projects\Models\AcquisitionSkip;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Models\PurchaseSuggestion;
use App\Domains\Projects\Support\Carrier;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Who bears each purchase (spec 014). The ledger says what was bought; the
 * steering needs who carries it: a job (its cost lines are allocated to
 * it), a person (an acquisition charges them), everyone (the cost stays in
 * its block, or an acquisition shares an asset among the owners), or
 * nobody yet. The carrier is read from what already exists; nothing here
 * writes the ledger.
 */
class PurchaseCarrierService
{
    /** Smallest step of a share; the last share takes the rounding of all. */
    private const SHARE_STEP = '0.0001';

    /** @var array<int, int>|null active jobs of the current batch, by id */
    private ?array $activeJobs = null;

    /** @var array<string, int>|null active people of the current batch, by id */
    private ?array $activePeople = null;

    public function __construct(
        private AcquisitionReceiptCheckService $receipts,
        private LineAllocationService $allocations,
        private AcquisitionService $acquisitions,
    ) {}

    /**
     * The purchase lines of a period with their carrier (spec 015): every
     * debit on an asset (15 to 17) or a cost account (4, 6) of a receipt that
     * is posted, not reversed, and paid or owed from a money account. A
     * receipt with one purchase line is one row, as before.
     *
     * Carrier of a line, first that applies: articles without a line stand
     * for the whole receipt (with several purchase lines the lines are then
     * locked as "legacy"); articles on the line; the allocations of a cost
     * line; a "confirmed general" for the line or the whole receipt.
     *
     * @param  list<string>|null  $entryIds  only these entries, whatever their date
     * @return list<array<string, mixed>>
     */
    public function purchases(string $organizationId, string $from, string $to, ?array $entryIds = null): array
    {
        $entries = DB::table('journal_entries')
            ->where('organization_id', $organizationId)
            ->where('is_posted', true)
            ->whereNull('reversal_of_entry_id')
            // A reversed purchase is none, unless an article still charges
            // someone for it: then it stays listed until that is released.
            ->where(fn ($q) => $q
                ->whereNotExists(fn ($r) => $r->from('journal_entries as reversals')->whereColumn('reversals.reversal_of_entry_id', 'journal_entries.id'))
                ->orWhereExists(fn ($a) => $a->from('acquisitions')->whereColumn('acquisitions.journal_entry_id', 'journal_entries.id')))
            ->when($entryIds !== null, fn ($q) => $q->whereIn('id', $entryIds), fn ($q) => $q->whereBetween('date', [$from, $to]))
            ->orderBy('date')
            ->orderBy('reference')
            ->get(['id', 'date', 'reference', 'description', 'document_url']);
        $lines = $this->receipts->linesOf($entries->pluck('id'));
        $reversed = DB::table('journal_entries')->whereIn('reversal_of_entry_id', $entries->pluck('id'))->pluck('reversal_of_entry_id')->flip();

        $bought = [];
        foreach ($entries as $entry) {
            $entryLines = $lines[$entry->id] ?? collect();
            $purchaseLines = $entryLines->filter(fn (\stdClass $l) => Money::isPositive((string) $l->debit)
                && ($this->receipts->isAsset($l->code) || $this->receipts->isCost($l->code)))->sortBy('id')->values();
            $paid = $entryLines->contains(fn (\stdClass $l) => Money::isPositive((string) $l->credit) && $this->receipts->isMoney($l->code));
            if ($paid && $purchaseLines->isNotEmpty()) {
                $bought[$entry->id] = [$entry, $entryLines, $purchaseLines];
            }
        }
        if ($bought === []) {
            return [];
        }

        $ids = collect(array_keys($bought));
        $costLineIds = collect($bought)->flatMap(fn (array $b) => $b[2]->filter(fn (\stdClass $l) => $this->receipts->isCost($l->code))->pluck('id'));
        $allocations = DB::table('line_allocations')
            ->whereIn('transaction_line_id', $costLineIds)
            ->orderBy('id')
            ->get(['transaction_line_id', 'cost_center_id', 'employee_id', 'share'])
            ->groupBy('transaction_line_id');
        $acquisitions = Acquisition::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereIn('journal_entry_id', $ids)
            ->with('people')
            ->orderBy('id')
            ->get()
            ->groupBy('journal_entry_id');
        $skips = DB::table('acquisition_skips')->whereIn('journal_entry_id', $ids)->get(['journal_entry_id', 'transaction_line_id']);
        $skippedReceipts = $skips->whereNull('transaction_line_id')->pluck('journal_entry_id')->flip();
        $skippedLines = $skips->whereNotNull('transaction_line_id')->pluck('transaction_line_id')->map(fn ($id) => (int) $id)->flip();
        $general = Project::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', AllocationCoverageService::GENERAL_CODE)
            ->value('id');
        $owners = $this->owners($organizationId);

        $general = $general !== null ? (int) $general : null;
        $rows = [];
        foreach ($bought as $entryId => [$entry, $entryLines, $purchaseLines]) {
            $articles = $acquisitions->get($entryId, collect());
            $whole = $articles->whereNull('transaction_line_id')->values();
            $onLine = $articles->whereNotNull('transaction_line_id')->groupBy('transaction_line_id');
            $net = $purchaseLines->reduce(fn (string $sum, \stdClass $l) => Money::add($sum, (string) $l->debit), '0.00');
            $vat = $entryLines->filter(fn (\stdClass $l) => $l->code === AccountCode::VAT_INPUT)
                ->reduce(fn (string $sum, \stdClass $l) => Money::add($sum, Money::subtract((string) $l->debit, (string) $l->credit)), '0.00');
            $gross = $entryLines->filter(fn (\stdClass $l) => $this->receipts->isMoney($l->code))
                ->reduce(fn (string $sum, \stdClass $l) => Money::add($sum, (string) $l->credit), '0.00');
            $count = $purchaseLines->count();
            $atJob = fn (Collection $lines) => $lines->contains(fn (\stdClass $l) => $this->receipts->isCost($l->code)
                && $allocations->get($l->id, collect())->contains(fn (\stdClass $a) => $a->cost_center_id !== null && (int) $a->cost_center_id !== $general));

            // Articles without a line stand for the whole receipt, as before
            // spec 015. Older data can also have the receipt at a job: split.
            $wholeCarrier = null;
            $wholeLock = null;
            if ($whole->isNotEmpty()) {
                $returned = $whole->contains(fn (Acquisition $a) => $a->status === AcquisitionStatus::Returned);
                $wholeLock = $returned ? 'returned' : ($count > 1 ? 'legacy' : ($whole->count() > 1 ? 'articles' : null));
                $wholeCarrier = $atJob($purchaseLines) ? Carrier::split() : $this->carrierOfArticles($whole, $owners);
            }

            $grossLeft = $gross;
            foreach ($purchaseLines as $index => $line) {
                $isCost = $this->receipts->isCost($line->code);
                $ownArticles = $onLine->get($line->id, collect());
                // A reversed receipt is listed only for what still charges
                // someone; its other lines are no purchase any more.
                $skipRow = isset($reversed[$entryId]) && $whole->isEmpty() && $ownArticles->isEmpty();
                $acquisitionId = null;
                $lock = null;
                if ($wholeCarrier !== null) {
                    $carrier = $wholeCarrier;
                    $lock = $wholeLock;
                    $acquisitionId = $whole->count() === 1 ? (int) $whole->first()->id : null;
                } elseif ($ownArticles->isNotEmpty()) {
                    $lock = $ownArticles->contains(fn (Acquisition $a) => $a->status === AcquisitionStatus::Returned)
                        ? 'returned'
                        : ($ownArticles->count() > 1 ? 'articles' : null);
                    $carrier = $atJob(collect([$line])) ? Carrier::split() : $this->carrierOfArticles($ownArticles, $owners);
                    $acquisitionId = $ownArticles->count() === 1 ? (int) $ownArticles->first()->id : null;
                } elseif ($isCost) {
                    $carrier = $this->carrierOfLines(collect([$line]), $allocations, $general)
                        ?? (isset($skippedLines[(int) $line->id]) || isset($skippedReceipts[$entryId]) ? Carrier::general() : Carrier::open());
                } else {
                    $carrier = Carrier::open();
                }

                // The receipt's gross spread over its lines by their net;
                // the last line takes the rounding.
                $lineGross = $index === $count - 1
                    ? $grossLeft
                    : Money::round(bcdiv(bcmul(Money::of((string) $line->debit), Money::of($gross), 8), Money::of($net), 8));
                $grossLeft = Money::subtract($grossLeft, $lineGross);
                if ($skipRow) {
                    continue;
                }
                $text = trim((string) ($line->description ?? ''));

                $rows[] = [
                    'journal_entry_id' => $entryId,
                    'transaction_line_id' => (int) $line->id,
                    'line_text' => $text !== '' ? $text : null,
                    'date' => substr((string) $entry->date, 0, 10),
                    'reference' => $entry->reference,
                    'description' => $entry->description,
                    'document_url' => $entry->document_url,
                    'account' => (string) $line->code,
                    'account_name' => (string) $line->name,
                    'accounts' => [(string) $line->code],
                    'cost_lines' => $isCost ? [(int) $line->id] : [],
                    'has_assets' => ! $isCost,
                    'net' => Money::of((string) $line->debit),
                    'line_gross' => $lineGross,
                    'receipt_net' => $net,
                    'gross' => $gross,
                    'lines' => $count,
                    'vat_rate' => AcquisitionReceiptCheckService::rateOf($vat, $net),
                    'carrier' => $carrier->value(),
                    'lock' => $lock,
                    'acquisition_id' => $acquisitionId,
                    'reversed' => isset($reversed[$entryId]),
                ];
            }
        }

        return $rows;
    }

    /**
     * The purchases of a year: the open ones, the others grouped by carrier,
     * and a control that the groups add up to all purchases.
     *
     * @return array<string, mixed>
     */
    public function overview(string $organizationId, int $year): array
    {
        $rows = collect($this->purchases($organizationId, "{$year}-01-01", "{$year}-12-31"));
        $byCarrier = $rows->where('carrier', '!=', Carrier::OPEN)->groupBy('carrier');
        /** @var list<string> $values */
        $values = array_values(array_map('strval', $byCarrier->keys()->all()));
        $labels = $this->labels($organizationId, $values);

        $groups = $byCarrier->map(fn (Collection $group, string $value) => [
            'carrier' => $value,
            'label' => $labels[$value]['label'],
            'count' => $group->count(),
            'total' => $group->reduce(fn (string $sum, array $r) => Money::add($sum, $r['net']), '0.00'),
            'rows' => $group->values()->all(),
            'accounts' => $this->byAccount($group),
            'sort' => $labels[$value]['sort'],
        ])->sortBy('sort')->map(fn (array $g) => collect($g)->except('sort')->all())->values()->all();

        /** @var list<string> $ids */
        $ids = array_values(array_map('strval', $rows->pluck('journal_entry_id')->unique()->all()));
        $control = ['total' => $this->purchaseTotal($ids)];
        foreach ([Carrier::JOB, Carrier::PERSON, Carrier::GENERAL, Carrier::OPEN, Carrier::SPLIT] as $type) {
            $control[$type] = $rows->filter(fn (array $r) => Carrier::parse($r['carrier'])?->type === $type)
                ->reduce(fn (string $sum, array $r) => Money::add($sum, $r['net']), '0.00');
        }
        $parts = array_reduce([Carrier::JOB, Carrier::PERSON, Carrier::GENERAL, Carrier::OPEN, Carrier::SPLIT], fn (string $sum, string $t) => Money::add($sum, $control[$t]), '0.00');
        $control['difference'] = Money::subtract($control['total'], $parts);

        return [
            'open' => $rows->where('carrier', Carrier::OPEN)->values()->all(),
            'groups' => $groups,
            'control' => $control,
        ];
    }

    /**
     * The purchase lines of one carrier by account, in account order. A line
     * of a receipt with several purchase lines is marked as a part of it.
     *
     * @param  Collection<array-key, array<string, mixed>>  $rows
     * @return list<array{code: string, name: string, count: int, total: string, rows: list<array<string, mixed>>}>
     */
    private function byAccount(Collection $rows): array
    {
        $accounts = [];
        foreach ($rows as $row) {
            $code = (string) $row['account'];
            $accounts[$code] ??= ['code' => $code, 'name' => (string) $row['account_name'], 'count' => 0, 'total' => '0.00', 'rows' => []];
            $accounts[$code]['count']++;
            $accounts[$code]['total'] = Money::add($accounts[$code]['total'], (string) $row['net']);
            $accounts[$code]['rows'][] = [...$row, 'part' => $row['net'], 'partial' => $row['lines'] > 1];
        }
        ksort($accounts, SORT_STRING);

        return array_values($accounts);
    }

    /**
     * Give purchase lines their carrier (spec 015): the old one is released
     * (the line's article, its allocations, its skip) and the new one set.
     * A target without a line means every open line of the receipt, or all
     * of its lines when none is open. All or nothing; the same carrier again
     * changes nothing. The ledger is never written.
     *
     * @param  list<array{journal_entry_id: string, line_id: int|null, carrier: Carrier|null}>  $targets
     * @return list<array{journal_entry_id: string, line_id: int, carrier: string}> previous carrier of each line that changed
     *
     * @throws ValidationException
     */
    public function assign(string $organizationId, array $targets, ?int $userId = null): array
    {
        if ($targets === []) {
            return [];
        }
        $ids = array_values(array_unique(array_map(fn (array $t) => (string) $t['journal_entry_id'], $targets)));
        $this->activeJobs = null;
        $this->activePeople = null;

        return DB::transaction(function () use ($organizationId, $targets, $ids, $userId): array {
            // Lock the receipts, then read and check them: two requests at
            // once cannot both see "open" and both create an article.
            JournalEntry::withoutGlobalScopes()->where('organization_id', $organizationId)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
            $rows = collect($this->purchases($organizationId, '', '', $ids));
            $wanted = $this->lineTargets($organizationId, $targets, $rows);

            $previous = [];
            foreach ($wanted as [$row, $target]) {
                /** @var Carrier $target */
                $current = Carrier::parse($row['carrier']);
                if ($current !== null && $current->equals($target)) {
                    continue;
                }
                $entry = JournalEntry::withoutGlobalScopes()->whereKey($row['journal_entry_id'])->firstOrFail();
                $this->release($organizationId, $entry, $row, $rows, $userId);
                $this->apply($organizationId, $entry, $row, $target, $userId);

                activity()
                    ->performedOn($entry)
                    ->withProperties(['organization_id' => $organizationId, 'line_id' => $row['transaction_line_id'], 'old' => $row['carrier'], 'attributes' => $target->value()])
                    ->event('purchase_carrier')
                    ->log('Purchase carrier changed');
                $previous[] = ['journal_entry_id' => (string) $row['journal_entry_id'], 'line_id' => (int) $row['transaction_line_id'], 'carrier' => (string) $row['carrier']];
            }
            $this->forgetDecidedSuggestions($organizationId, $ids);

            return $previous;
        });
    }

    /**
     * The lines the targets name, each with its row and carrier, after
     * everything that would stop the batch is checked.
     *
     * @param  list<array{journal_entry_id: string, line_id: int|null, carrier: Carrier|null}>  $targets
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<array{0: array<string, mixed>, 1: Carrier}>
     *
     * @throws ValidationException
     */
    private function lineTargets(string $organizationId, array $targets, Collection $rows): array
    {
        $byEntry = $rows->groupBy('journal_entry_id');
        $wanted = [];
        $errors = [];
        foreach ($targets as $target) {
            $entryRows = $byEntry->get((string) $target['journal_entry_id'], collect());
            $chosen = $target['line_id'] === null
                ? ($entryRows->where('carrier', Carrier::OPEN)->isNotEmpty() ? $entryRows->where('carrier', Carrier::OPEN) : $entryRows)
                : $entryRows->where('transaction_line_id', (int) $target['line_id']);
            if ($chosen->isEmpty()) {
                $errors[] = __('app.purchase_carrier_not_a_purchase', ['entry' => $entryRows->first()['reference'] ?? (string) $target['journal_entry_id']]);

                continue;
            }
            foreach ($chosen as $row) {
                $line = (int) $row['transaction_line_id'];
                if (isset($wanted[$line])) {
                    $errors[] = __('app.purchase_carrier_invalid', ['entry' => $row['reference'] ?? '']);

                    continue;
                }
                $errors[] = $this->check($organizationId, $row, $target['carrier']);
                $wanted[$line] = [$row, $target['carrier']];
            }
        }
        $errors = array_values(array_filter($errors));
        if ($errors !== []) {
            throw ValidationException::withMessages(['carriers' => $errors]);
        }

        /** @var list<array{0: array<string, mixed>, 1: Carrier}> */
        return array_values($wanted);
    }

    /**
     * Why a line cannot take the carrier, or null.
     *
     * @param  array<string, mixed>  $row
     */
    private function check(string $organizationId, array $row, ?Carrier $target): ?string
    {
        $this->activeJobs ??= Project::withoutGlobalScopes()->where('organization_id', $organizationId)->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->flip()->all();
        $this->activePeople ??= Employee::withoutGlobalScopes()->where('organization_id', $organizationId)->where('is_active', true)->whereNull('deleted_at')->pluck('id')->flip()->all();
        $name = $row['reference'] ?? (string) $row['journal_entry_id'];
        $current = Carrier::parse($row['carrier']);

        $error = match (true) {
            $target === null || $target->is(Carrier::SPLIT) => __('app.purchase_carrier_invalid', ['entry' => $name]),
            $current !== null && $current->equals($target) => null,
            $row['lock'] !== null => __('app.purchase_carrier_locked_'.$row['lock'], ['entry' => $name]),
            $row['reversed'] && ! $target->is(Carrier::OPEN) => __('app.purchase_carrier_reversed', ['entry' => $name]),
            // Split over people or jobs is changed on the entry; one shared article may move.
            $current?->is(Carrier::SPLIT) === true && $row['acquisition_id'] === null => __('app.purchase_carrier_locked_split', ['entry' => $name]),
            $target->is(Carrier::JOB) && $row['has_assets'] => __('app.purchase_carrier_job_on_asset', ['entry' => $name]),
            $target->is(Carrier::JOB) && ! isset($this->activeJobs[$target->id]) => __('app.purchase_carrier_invalid', ['entry' => $name]),
            $target->is(Carrier::PERSON) && ! isset($this->activePeople[$target->id]) => __('app.purchase_carrier_invalid', ['entry' => $name]),
            $target->is(Carrier::GENERAL) && $row['has_assets'] && $this->owners($organizationId) === [] => __('app.purchase_carrier_invalid', ['entry' => $name]),
            default => null,
        };

        return is_string($error) ? $error : null;
    }

    /**
     * Take away what makes the line's current carrier: its article, its
     * allocations, its skip. A skip of the whole receipt is turned into skips
     * of the other lines it made general, so they stay as they were.
     *
     * @param  array<string, mixed>  $row
     * @param  Collection<int, array<string, mixed>>  $rows  all rows of the batch, as read before
     */
    private function release(string $organizationId, JournalEntry $entry, array $row, Collection $rows, ?int $userId): void
    {
        $line = (int) $row['transaction_line_id'];
        if ($row['acquisition_id'] !== null) {
            Acquisition::withoutGlobalScopes()->whereKey($row['acquisition_id'])->firstOrFail()->delete();
        }
        if (DB::table('line_allocations')->where('transaction_line_id', $line)->exists()) {
            $this->allocations->replaceForEntry($entry, [$line => []], AllocationSource::Bulk, $userId);
        }
        AcquisitionSkip::withoutGlobalScopes()->where('transaction_line_id', $line)->get()->each->delete();

        $whole = AcquisitionSkip::withoutGlobalScopes()->where('journal_entry_id', $entry->id)->whereNull('transaction_line_id')->first();
        if ($whole !== null) {
            $whole->delete();
            $rows->where('journal_entry_id', $entry->id)
                ->filter(fn (array $other) => (int) $other['transaction_line_id'] !== $line && $other['carrier'] === Carrier::GENERAL && $other['cost_lines'] !== [])
                ->each(fn (array $other) => AcquisitionSkip::withoutGlobalScopes()->firstOrCreate(['organization_id' => $organizationId, 'journal_entry_id' => $entry->id, 'transaction_line_id' => (int) $other['transaction_line_id']]));
        }
    }

    /**
     * Set the line's new carrier: an allocation for a job, an article for a
     * person, a skip or an article shared by the owners for everyone.
     *
     * @param  array<string, mixed>  $row
     */
    private function apply(string $organizationId, JournalEntry $entry, array $row, Carrier $target, ?int $userId): void
    {
        $line = (int) $row['transaction_line_id'];
        match ($target->type) {
            Carrier::JOB => $this->allocations->replaceForEntry(
                $entry,
                [$line => [new LineAllocationData(projectId: (int) $target->id, employeeId: null, source: AllocationSource::Bulk)]],
                AllocationSource::Bulk,
                $userId,
            ),
            Carrier::PERSON => $this->acquire($organizationId, $row, [(string) $target->id]),
            Carrier::GENERAL => $row['has_assets']
                ? $this->acquire($organizationId, $row, $this->owners($organizationId))
                : AcquisitionSkip::withoutGlobalScopes()->firstOrCreate(['organization_id' => $organizationId, 'journal_entry_id' => $entry->id, 'transaction_line_id' => $line]),
            default => null,
        };
    }

    /**
     * A suggestion has done its work once what it is for is decided: one for
     * a line when that line is, one for the receipt when no line is open.
     *
     * @param  list<string>  $entryIds
     */
    private function forgetDecidedSuggestions(string $organizationId, array $entryIds): void
    {
        $open = collect($this->purchases($organizationId, '', '', $entryIds))->where('carrier', Carrier::OPEN);
        $openLines = $open->pluck('transaction_line_id')->map(fn ($id) => (int) $id)->flip();
        $openEntries = $open->pluck('journal_entry_id')->flip();
        PurchaseSuggestion::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereIn('journal_entry_id', $entryIds)
            ->get()
            ->reject(fn (PurchaseSuggestion $s) => $s->transaction_line_id !== null ? isset($openLines[$s->transaction_line_id]) : isset($openEntries[$s->journal_entry_id]))
            ->each->delete();
    }

    /**
     * One article for the line, borne by the people in equal parts (four
     * decimals, the last one taking the rest).
     *
     * @param  array<string, mixed>  $row
     * @param  list<string>  $people
     */
    private function acquire(string $organizationId, array $row, array $people): Acquisition
    {
        $count = count($people);
        $share = bcdiv('100', (string) $count, 4);
        $shares = [];
        foreach ($people as $index => $id) {
            $shares[] = ['employee_id' => $id, 'share' => $index === $count - 1 ? bcsub('100', bcmul($share, (string) ($count - 1), 4), 4) : $share];
        }
        $item = collect([$row['line_text'] ?? null, $row['description'] ?? null, $row['reference'] ?? null])
            ->map(fn ($text) => trim((string) $text))
            ->first(fn (string $text) => $text !== '') ?? __('app.purchase_carrier_general');

        return $this->acquisitions->save(null, $organizationId, [
            'item' => mb_substr($item, 0, 255),
            'purchased_on' => $row['date'],
            'quantity' => '1',
            'unit_price' => $row['line_gross'],
            'vat_rate' => $row['vat_rate'],
            'net_amount' => $row['net'],
            'journal_entry_id' => $row['journal_entry_id'],
            'transaction_line_id' => $row['transaction_line_id'],
            'notes' => __('app.purchase_carrier_note'),
        ], $shares);
    }

    /**
     * The owners: everyone named in the key of a job, else all active
     * people. They bear in equal parts what everyone bears.
     *
     * @return list<string>
     */
    public function owners(string $organizationId): array
    {
        $named = DB::table('project_shares')->where('organization_id', $organizationId)->distinct()->pluck('employee_id');
        $active = fn () => Employee::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->whereNull('deleted_at');

        $ids = fn ($query): array => array_values(array_map('strval', $query->orderBy('id')->pluck('id')->all()));
        $owners = $ids($active()->whereIn('id', $named));

        return $owners !== [] ? $owners : $ids($active());
    }

    /**
     * A person when every kept article charges them alone, everyone when
     * every kept article is shared equally by the owners, else split.
     *
     * @param  Collection<int, Acquisition>  $articles
     * @param  list<string>  $owners
     */
    private function carrierOfArticles(Collection $articles, array $owners): Carrier
    {
        $kept = $articles->filter(fn (Acquisition $a) => $a->status !== AcquisitionStatus::Returned);
        if ($kept->isEmpty()) {
            return Carrier::split();
        }

        $people = $kept->map(fn (Acquisition $a) => $a->people->mapWithKeys(fn (Employee $e) => [$e->id => (string) data_get($e, 'pivot.share')])->all());
        $alone = $people->map(fn (array $shares) => count($shares) === 1 && bccomp(Money::of((string) reset($shares)), '100', 4) === 0 ? array_key_first($shares) : null)->unique();
        if ($alone->count() === 1 && $alone->first() !== null) {
            return Carrier::person((string) $alone->first());
        }

        if (count($owners) > 1) {
            $equal = bcdiv('100', (string) count($owners), 6);
            $tolerance = bcmul(self::SHARE_STEP, (string) count($owners), 6);
            $shared = $people->every(function (array $shares) use ($owners, $equal, $tolerance): bool {
                $ids = array_map('strval', array_keys($shares));
                sort($ids);
                $sum = array_reduce($shares, fn (string $s, string $share) => bcadd($s, Money::of($share), 6), '0');

                return $ids === $owners
                    && bccomp(ltrim(bcsub($sum, '100', 6), '-'), self::SHARE_STEP, 6) <= 0
                    && collect($shares)->every(fn (string $s) => bccomp(ltrim(bcsub(Money::of($s), $equal, 6), '-'), $tolerance, 6) <= 0);
            });
            if ($shared) {
                return Carrier::general();
            }
        }

        return Carrier::split();
    }

    /**
     * The carrier the allocations of the cost lines name, split when they
     * differ or only some lines are allocated, null when none is.
     *
     * @param  Collection<int, \stdClass>  $costLines
     * @param  Collection<int|string, Collection<int, \stdClass>>  $allocations
     */
    private function carrierOfLines(Collection $costLines, Collection $allocations, ?int $general): ?Carrier
    {
        $found = $costLines->map(fn (\stdClass $l) => $allocations->get($l->id, collect()));
        $allocated = $found->filter(fn (Collection $a) => $a->isNotEmpty());
        if ($allocated->isEmpty()) {
            return null;
        }
        if ($allocated->count() < $found->count()) {
            return Carrier::split();
        }

        $carriers = $found->map(function (Collection $own) use ($general): ?string {
            if ($own->count() !== 1 || bccomp(Money::of((string) $own->first()->share), '100', 4) !== 0) {
                return null;
            }
            $a = $own->first();
            $project = $a->cost_center_id !== null ? (int) $a->cost_center_id : null;
            $isGeneral = $project !== null && $project === $general;
            if ($a->employee_id !== null && ($project === null || $isGeneral)) {
                return Carrier::person((string) $a->employee_id)->value();
            }
            if ($a->employee_id === null && $isGeneral) {
                return Carrier::general()->value();
            }
            if ($a->employee_id === null && $project !== null) {
                return Carrier::job($project)->value();
            }

            return null;
        })->unique();

        return $carriers->count() === 1 && $carriers->first() !== null ? Carrier::parse($carriers->first()) : Carrier::split();
    }

    /**
     * Label and sort key of each carrier: jobs by code, people by name,
     * then everyone, then split.
     *
     * @param  list<string>  $values
     * @return array<string, array{label: string, sort: string}>
     */
    public function labels(string $organizationId, array $values): array
    {
        $carriers = collect($values)->map(fn (string $v) => Carrier::parse($v))->filter();
        $jobs = Project::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereIn('id', $carriers->filter(fn (Carrier $c) => $c->is(Carrier::JOB))->pluck('id'))
            ->get(['id', 'code', 'name'])
            ->keyBy('id');
        $people = Employee::withoutGlobalScopes()
            ->withTrashed()
            ->whereIn('id', $carriers->filter(fn (Carrier $c) => $c->is(Carrier::PERSON))->pluck('id'))
            ->get(['id', 'first_name', 'last_name'])
            ->keyBy('id');

        $labels = [];
        foreach ($carriers as $carrier) {
            $labels[$carrier->value()] = match ($carrier->type) {
                Carrier::JOB => ['label' => trim(($jobs[$carrier->id]->code ?? '').' '.($jobs[$carrier->id]->name ?? '')), 'sort' => '1 '.($jobs[$carrier->id]->code ?? '')],
                Carrier::PERSON => ($name = trim(($people[$carrier->id]->first_name ?? '').' '.($people[$carrier->id]->last_name ?? ''))) !== ''
                    ? ['label' => $name, 'sort' => '2 '.$name]
                    : ['label' => (string) $carrier->id, 'sort' => '2 '],
                Carrier::GENERAL => ['label' => __('app.purchase_carrier_general'), 'sort' => '3'],
                default => ['label' => __('app.purchase_carrier_split'), 'sort' => '4'],
            };
        }

        return $labels;
    }

    /**
     * What the purchases cost, summed straight from the ledger: their debits
     * on asset and cost accounts.
     *
     * @param  list<string>  $entryIds
     */
    private function purchaseTotal(array $entryIds): string
    {
        if ($entryIds === []) {
            return '0.00';
        }

        $total = DB::table('transaction_lines')
            ->join('accounts', 'accounts.id', '=', 'transaction_lines.account_id')
            ->whereIn('transaction_lines.journal_entry_id', $entryIds)
            ->where('transaction_lines.debit', '>', 0)
            ->where(fn ($q) => $q->where('accounts.code', '~', '^1[5-7]')->orWhere('accounts.code', '~', '^[46]'))
            ->sum('transaction_lines.debit');

        return Money::round((string) $total);
    }
}
