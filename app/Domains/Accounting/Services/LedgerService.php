<?php

namespace App\Domains\Accounting\Services;

use App\Domains\Accounting\Actions\UpdateJournalDraftAction;
use App\Domains\Accounting\DTOs\JournalEntryData;
use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Enums\VatEntryType;
use App\Domains\Accounting\Events\JournalDraftCreated;
use App\Domains\Accounting\Events\JournalDraftPosted;
use App\Domains\Accounting\Events\JournalEntryPosted;
use App\Domains\Accounting\Events\JournalEntryReversed;
use App\Domains\Accounting\Exceptions\AlreadyPostedException;
use App\Domains\Accounting\Exceptions\DuplicateReferenceException;
use App\Domains\Accounting\Exceptions\FiscalYearClosedException;
use App\Domains\Accounting\Exceptions\InvalidEntryDataException;
use App\Domains\Accounting\Exceptions\UnbalancedEntryException;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\FiscalYear;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\TransactionLine;
use App\Domains\Accounting\Models\VatEntry;
use App\Domains\Accounting\Models\VatRate;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Projects\Services\LineAllocationService;
use App\Support\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Core double-entry accounting service (write operations).
 *
 * Creates, posts, and reverses journal entries while enforcing balanced
 * debits/credits, unique references, and organization scoping.
 *
 * Read operations (balances, trial balance, account lookups) are in
 * LedgerQueryService.
 */
class LedgerService
{
    private const REFERENCE_PREFIX_REVERSAL = 'REV-';

    public function __construct(
        private LedgerQueryService $queryService,
        private VatEntryWriter $vatEntryWriter,
        private LineAllocationService $allocations,
    ) {}

    // ──────────────────────────────────────────────────────────────
    //  Core Posting
    // ──────────────────────────────────────────────────────────────

    /**
     * Post a journal entry with balanced debit/credit lines.
     *
     * This is the primary entry point for all ledger writes. Every debit
     * must have a matching credit — the method validates this before
     * persisting. The resulting JournalEntry is immediately marked as posted.
     *
     * @param  string  $organizationId  UUID of the owning organization
     * @param  JournalEntryData  $entry  Header + balanced lines
     * @return JournalEntry The posted journal entry with lines eager-loaded
     *
     * @throws UnbalancedEntryException When SUM(debit) ≠ SUM(credit)
     * @throws InvalidEntryDataException When amounts are zero or accounts invalid
     * @throws DuplicateReferenceException When a posted entry with the same reference already exists
     * @throws FiscalYearClosedException When the entry date falls in a closed fiscal year
     */
    public function postEntry(string $organizationId, JournalEntryData $entry, ?string $fiscalYearId = null): JournalEntry
    {
        $this->guardClosedFiscalYear($organizationId, $entry->date, $fiscalYearId);
        $this->validateBalance($entry->lines);
        $this->validateAccounts($organizationId, $entry->lines);
        $vatRateIds = $this->resolveVatRateIds($organizationId, $entry->lines);
        $this->throwIfDuplicateReference($organizationId, $entry->reference);

        $journalEntry = $this->persistEntry($organizationId, $entry, true, $vatRateIds);

        JournalEntryPosted::dispatch($journalEntry);

        return $journalEntry;
    }

    /**
     * Create a draft journal entry (not yet posted).
     *
     * Drafts still enforce balance validation but are not visible
     * in account balances or trial-balance reports until posted.
     */
    public function createDraft(string $organizationId, JournalEntryData $entry): JournalEntry
    {
        $this->validateBalance($entry->lines);
        $this->validateAccounts($organizationId, $entry->lines);
        $vatRateIds = $this->resolveVatRateIds($organizationId, $entry->lines);
        $this->throwIfDuplicateReference($organizationId, $entry->reference);

        $journalEntry = $this->persistEntry($organizationId, $entry, false, $vatRateIds);

        JournalDraftCreated::dispatch($journalEntry);

        return $journalEntry;
    }

    /**
     * Post a previously draft journal entry.
     *
     * @throws AlreadyPostedException When the entry is already posted
     * @throws UnbalancedEntryException When the entry lines are unbalanced
     */
    public function postDraft(JournalEntry $journalEntry): JournalEntry
    {
        return DB::transaction(function () use ($journalEntry): JournalEntry {
            $lockedEntry = JournalEntry::query()
                ->whereKey($journalEntry->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $lockedEntry->load('lines.account');

            if ($lockedEntry->is_posted) {
                throw new AlreadyPostedException('Journal entry is already posted.');
            }

            $this->guardClosedFiscalYear($lockedEntry->organization_id, $lockedEntry->date->toDateString());

            if (! $lockedEntry->isBalanced()) {
                throw new UnbalancedEntryException('Journal entry is not balanced.');
            }

            $vatLines = $lockedEntry->lines->map(fn (TransactionLine $line) => new JournalLineData(
                accountId: (string) $line->account_id,
                debit: (string) $line->debit,
                credit: (string) $line->credit,
                description: $line->description,
                vatRateId: $line->vat_rate_id,
                vatAmount: $line->vat_amount,
                vatType: $line->vat_type?->value,
                vatFigure: $line->vat_figure,
            ))->all();
            $vatRateIds = $this->resolveVatRateIds($lockedEntry->organization_id, $vatLines);

            $lockedEntry->update(['is_posted' => true]);
            foreach ($lockedEntry->lines as $line) {
                $this->createVatEntries($lockedEntry, $line, $vatRateIds);
            }
            $this->reverseModuleVatEntries($lockedEntry);
            $this->flushCache($lockedEntry->organization_id);
            JournalDraftPosted::dispatch($lockedEntry);

            return $lockedEntry->fresh(['lines.account']);
        });
    }

    /**
     * Delete an unposted journal entry and its lines.
     *
     * @throws AlreadyPostedException When the entry is already posted
     * @throws InvalidEntryDataException When the entry is archived
     */
    public function deleteDraft(JournalEntry $journalEntry): void
    {
        if ($journalEntry->archived_at !== null) {
            throw new InvalidEntryDataException('Archived journal entries cannot be deleted.');
        }

        if ($journalEntry->is_posted) {
            throw new AlreadyPostedException('Posted journal entries cannot be deleted.');
        }

        DB::transaction(function () use ($journalEntry): void {
            $journalEntry->lines()->delete();
            $journalEntry->delete();
        });
    }

    /**
     * Reverse a posted journal entry by creating a contra entry draft.
     *
     * Swaps debit ↔ credit on every line and creates a DRAFT entry
     * with a REV- reference prefix. User must explicitly post the draft
     * to finalize the reversal.
     *
     * @throws DuplicateReferenceException if this entry has already been reversed
     */
    public function reverseEntry(
        JournalEntry $journalEntry,
        ?string $description = null,
        ?string $type = null,
        ?string $date = null,
    ): JournalEntry {
        return DB::transaction(function () use ($journalEntry, $description, $type, $date): JournalEntry {
            $original = JournalEntry::query()
                ->whereKey($journalEntry->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $original->load('lines.account');

            if (! $original->is_posted) {
                throw new InvalidEntryDataException('Only posted journal entries can be reversed.');
            }

            $reversalReference = self::REFERENCE_PREFIX_REVERSAL.$original->reference;
            $this->throwIfDuplicateReference($original->organization_id, $reversalReference);

            // The reversal carries the original's projects and people, so a
            // reversed entry nets to zero in every project report.
            $allocations = $this->allocations->forLinesOf($original);

            $lines = $original->lines->sortBy('id')->values()->map(fn (TransactionLine $line, int $index) => new JournalLineData(
                accountId: (string) $line->account_id,
                debit: (string) $line->credit,
                credit: (string) $line->debit,
                description: 'Reversal: '.($line->description ?? ''),
                vatRateId: $line->vat_rate_id,
                vatAmount: $line->vat_amount,
                vatType: $line->vat_type?->value,
                vatFigure: $line->vat_figure,
                allocations: ($allocations[$index] ?? []) !== [] ? $allocations[$index] : null,
            ))->all();

            $reversalEntry = $this->createDraft($original->organization_id, new JournalEntryData(
                date: $date ?? now()->toDateString(),
                reference: $reversalReference,
                description: $description ?? 'Reversal of '.$original->reference,
                lines: $lines,
                type: $type ?? 'reversal',
            ));

            // Structured link alongside the REV- reference prefix, which
            // remains a readable label only (see journal_corrections).
            $reversalEntry->update(['reversal_of_entry_id' => $original->id, 'document_url' => $original->document_url]);

            JournalEntryReversed::dispatch($reversalEntry, $original);

            return $reversalEntry;
        });
    }

    // ──────────────────────────────────────────────────────────────
    //  Cache Management
    // ──────────────────────────────────────────────────────────────

    /**
     * Flush all cached ledger data for an organization.
     *
     * Must be called after any journal entry mutation to maintain consistency.
     */
    public function flushCache(string $organizationId): void
    {
        Cache::tags(["org:{$organizationId}:ledger"])->flush();
        Cache::tags(["org:{$organizationId}:reports"])->flush();
        Cache::tags(["org:{$organizationId}:dashboard"])->flush();
    }

    /**
     * Validate a set of lines the same way {@see postEntry()} and
     * {@see createDraft()} do, without persisting anything.
     *
     * Shared by {@see UpdateJournalDraftAction}
     * so draft edits (including a correction's replacement draft) enforce the
     * same balance, account, and VAT rules as journal creation.
     *
     * @param  JournalLineData[]  $lines
     * @return array<string, int> VAT rate UUID => internal id
     */
    public function validateDraftLines(string $organizationId, array $lines): array
    {
        $this->validateBalance($lines);
        $this->validateAccounts($organizationId, $lines);

        return $this->resolveVatRateIds($organizationId, $lines);
    }

    /**
     * Whether posting on this date would hit a closed fiscal year.
     *
     * The same rule {@see postEntry()} and {@see postDraft()} enforce,
     * exposed so that amending a posted entry can check both its old and
     * its new date without duplicating the fiscal-year lookup.
     */
    public function isFiscalYearClosedOn(string $organizationId, string $date): bool
    {
        try {
            $this->guardClosedFiscalYear($organizationId, $date);
        } catch (FiscalYearClosedException) {
            return true;
        }

        return false;
    }

    // ──────────────────────────────────────────────────────────────
    //  Validation
    // ──────────────────────────────────────────────────────────────

    /**
     * Validate that all account IDs in the lines exist and belong to the organization.
     *
     * @param  JournalLineData[]  $lines
     *
     * @throws InvalidEntryDataException When an account is missing or belongs to another org
     */
    private function validateAccounts(string $organizationId, array $lines): void
    {
        $accountIds = array_unique(array_map(fn ($l) => $l->accountId, $lines));

        $existingCount = Account::where('organization_id', $organizationId)
            ->whereIn('id', $accountIds)
            ->count();

        if ($existingCount !== count($accountIds)) {
            throw new InvalidEntryDataException(
                'One or more accounts do not exist or do not belong to this organization.'
            );
        }
    }

    /**
     * @param  JournalLineData[]  $lines
     * @return array<string, int>
     */
    private function resolveVatRateIds(string $organizationId, array $lines): array
    {
        $vatRateUuids = [];

        foreach ($lines as $line) {
            if ($line->vatType === null) {
                continue;
            }

            if (VatEntryType::tryFrom($line->vatType) === null) {
                throw new InvalidEntryDataException("Unknown VAT entry type '{$line->vatType}'.");
            }

            if ($line->vatRateId === null) {
                throw new InvalidEntryDataException('A VAT rate is required when a VAT type is set.');
            }

            $vatRateUuids[] = $line->vatRateId;
        }

        $vatRateUuids = array_values(array_unique($vatRateUuids));
        if ($vatRateUuids === []) {
            return [];
        }

        /** @var array<string, int> $vatRateIds */
        $vatRateIds = VatRate::query()
            ->where('organization_id', $organizationId)
            ->whereIn('uuid', $vatRateUuids)
            ->pluck('id', 'uuid')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if (count($vatRateIds) !== count($vatRateUuids)) {
            throw new InvalidEntryDataException(
                'One or more VAT rates do not exist or do not belong to this organization.'
            );
        }

        return $vatRateIds;
    }

    /**
     * Guard against duplicate references within the same organization.
     *
     * Null references are always allowed (e.g. bank imports without ref).
     *
     * @throws DuplicateReferenceException When an entry (posted or draft) with the same reference exists
     */
    private function throwIfDuplicateReference(string $organizationId, ?string $reference): void
    {
        if ($reference === null) {
            return;
        }

        if ($this->queryService->isDuplicateReferenceAny($organizationId, $reference)) {
            throw new DuplicateReferenceException(
                "A posted journal entry with reference '{$reference}' already exists in this organization."
            );
        }
    }

    // ──────────────────────────────────────────────────────────────
    //  Helpers
    // ──────────────────────────────────────────────────────────────

    /** @param array<string, int> $vatRateIds */
    private function persistEntry(
        string $organizationId,
        JournalEntryData $entry,
        bool $isPosted,
        array $vatRateIds,
    ): JournalEntry {
        try {
            return DB::transaction(function () use ($organizationId, $entry, $isPosted, $vatRateIds) {
                $journalEntry = JournalEntry::create([
                    'organization_id' => $organizationId,
                    'date' => $entry->date,
                    'reference' => $entry->reference,
                    'description' => $entry->description,
                    'is_posted' => false,
                    'type' => $entry->type,
                ]);

                foreach ($entry->lines as $line) {
                    $transactionLine = TransactionLine::create([
                        'journal_entry_id' => $journalEntry->id,
                        'account_id' => $line->accountId,
                        'debit' => $line->debit,
                        'credit' => $line->credit,
                        'description' => $line->description,
                        'vat_rate_id' => $line->vatRateId,
                        'vat_amount' => $line->vatAmount,
                        'vat_type' => $line->vatType,
                        'vat_figure' => $line->vatFigure,
                    ]);

                    $this->allocations->writeFor($transactionLine, $organizationId, $line->allocations);

                    if ($isPosted) {
                        $this->createVatEntries($journalEntry, $transactionLine, $vatRateIds);
                    }
                }

                if ($isPosted) {
                    $journalEntry->update(['is_posted' => true]);
                    $this->flushCache($organizationId);
                }

                return $journalEntry->load('lines.account');
            });
        } catch (QueryException $exception) {
            if ($this->isJournalReferenceConflict($exception)) {
                throw new DuplicateReferenceException(
                    "A journal entry with reference '{$entry->reference}' already exists in this organization.",
                    0,
                    $exception,
                );
            }

            throw $exception;
        }
    }

    /**
     * A reversal of a module entry (invoice, expense) carries no VAT on its
     * lines; the module wrote the VAT entries itself. The reversal takes
     * them over with the opposite sign, so the VAT report nets to zero.
     */
    private function reverseModuleVatEntries(JournalEntry $reversal): void
    {
        if ($reversal->reversal_of_entry_id === null
            || VatEntry::query()->where('journal_entry_id', $reversal->id)->exists()) {
            return;
        }

        foreach (VatEntry::query()->where('journal_entry_id', $reversal->reversal_of_entry_id)->orderBy('id')->get() as $original) {
            VatEntry::create([
                'journal_entry_id' => $reversal->id,
                'vat_rate_id' => $original->vat_rate_id,
                'base_amount' => Money::negate((string) $original->base_amount),
                'vat_amount' => Money::negate((string) $original->vat_amount),
                'type' => $original->type,
                'figure' => $original->figure,
            ]);
        }
    }

    /** @param array<string, int> $vatRateIds */
    private function createVatEntries(JournalEntry $journalEntry, TransactionLine $line, array $vatRateIds): void
    {
        $this->vatEntryWriter->writeFor($journalEntry, $line, $vatRateIds);
    }

    private function isJournalReferenceConflict(QueryException $exception): bool
    {
        return ($exception->errorInfo[0] ?? null) === '23505'
            && str_contains($exception->getMessage(), 'journal_entries_organization_reference_unique');
    }

    /**
     * Validate that the sum of debits equals the sum of credits.
     *
     * Uses bcmath for precision — no floating-point rounding errors.
     *
     * @throws UnbalancedEntryException When debits ≠ credits
     * @throws InvalidEntryDataException When all amounts are zero
     */
    /**
     * @param  array<string, mixed>  $lines
     */
    private function validateBalance(array $lines): void
    {
        $totalDebit = '0';
        $totalCredit = '0';

        foreach ($lines as $line) {
            $totalDebit = Money::add($totalDebit, (string) $line->debit);
            $totalCredit = Money::add($totalCredit, (string) $line->credit);
        }

        if (Money::compare($totalDebit, $totalCredit) !== 0) {
            throw new UnbalancedEntryException(
                "Entry is not balanced: debit={$totalDebit}, credit={$totalCredit}"
            );
        }

        if (Money::isZero($totalDebit)) {
            throw new InvalidEntryDataException('Journal entry must have non-zero amounts.');
        }
    }

    /**
     * Prevent posting entries into a closed fiscal year.
     *
     * Prefers the fiscal_years table (date-range based) so long fiscal
     * years (Swiss law: up to 23 months) work correctly. Falls back to
     * the legacy calendar-year `closed_fiscal_years` array on Organization
     * for organizations that have not yet been migrated.
     *
     * @throws FiscalYearClosedException
     */
    private function guardClosedFiscalYear(
        string $organizationId,
        string $date,
        ?string $fiscalYearId = null,
    ): void {
        $timestamp = strtotime($date);
        $isoDate = $timestamp !== false ? date('Y-m-d', $timestamp) : date('Y-m-d');
        $year = $timestamp !== false ? (int) date('Y', $timestamp) : (int) date('Y');

        if ($fiscalYearId !== null) {
            $fiscalYear = FiscalYear::query()
                ->withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->whereKey($fiscalYearId)
                ->first();

            if ($fiscalYear !== null) {
                if ($fiscalYear->isClosed()) {
                    throw new FiscalYearClosedException($year);
                }

                $dateIsInFiscalYear = $fiscalYear->start_date->toDateString() <= $isoDate
                    && $fiscalYear->end_date->toDateString() >= $isoDate;

                if ($dateIsInFiscalYear) {
                    return;
                }
            }
        }

        $fiscalYear = FiscalYear::query()
            ->withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->forDate($isoDate)
            ->first();

        if ($fiscalYear !== null) {
            if ($fiscalYear->isClosed()) {
                throw new FiscalYearClosedException($year);
            }

            return;
        }

        // Legacy fallback for orgs without fiscal_year records.
        $org = Organization::find($organizationId);

        if ($org && $org->isFiscalYearClosed($year)) {
            throw new FiscalYearClosedException($year);
        }
    }
}
