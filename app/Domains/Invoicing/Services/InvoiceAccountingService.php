<?php

namespace App\Domains\Invoicing\Services;

use App\Domains\Accounting\Constants\AccountCode;
use App\Domains\Accounting\DTOs\JournalEntryData;
use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Enums\VatEntryType;
use App\Domains\Accounting\Models\VatEntry;
use App\Domains\Accounting\Services\CurrencyConversionService;
use App\Domains\Accounting\Services\LedgerQueryService;
use App\Domains\Accounting\Services\LedgerService;
use App\Domains\Accounting\Services\VatPeriodLockService;
use App\Domains\Api\Enums\WebhookEvent;
use App\Domains\Api\Services\WebhookService;
use App\Domains\Banking\Models\BankTransaction;
use App\Domains\Invoicing\DTOs\RecordPaymentData;
use App\Domains\Invoicing\Enums\InvoiceLineType;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Enums\InvoiceType;
use App\Domains\Invoicing\Enums\PaymentMethod;
use App\Domains\Invoicing\Exceptions\InvalidInvoiceStateException;
use App\Domains\Invoicing\Exceptions\InvalidPaymentException;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Models\InvoiceLine;
use App\Domains\Invoicing\Models\InvoicePayment;
use App\Domains\Projects\Services\InvoiceProjectService;
use App\Domains\Projects\Services\LineAllocationService;
use App\Support\Money;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Handles write operations for invoice accounting: posting ledger entries
 * and recording payments. Coordinates with LedgerService and applies
 * Swiss rounding to totals.
 */
class InvoiceAccountingService
{
    public function __construct(
        private WebhookService $webhooks,
        private LedgerService $ledgerService,
        private LedgerQueryService $ledgerQuery,
        private VatPeriodLockService $vatPeriodLocks,
        private LineAllocationService $allocations,
        private InvoiceProjectService $invoiceProjects,
        private CurrencyConversionService $currencies,
    ) {}

    /**
     * Post the ledger entry for an invoice.
     *
     * Accounting effect (multi-VAT aware):
     *   Debit  1100 Accounts Receivable  (invoice total incl. VAT)
     *   Credit 3000 Revenue (or the organization's revenue account, net per VAT group)
     *   Credit 2200 VAT Output Tax        (VAT amount per VAT group)
     *
     * For credit notes, debit/credit are reversed:
     *   Credit 1100 Accounts Receivable
     *   Debit  3000 Revenue from Services
     *   Debit  2200 VAT Output Tax
     *
     * Marks the invoice as Sent.
     */
    public function postToLedger(Invoice $invoice): Invoice
    {
        return DB::transaction(function () use ($invoice) {
            $invoice->refreshForUpdate();
            if ($invoice->trashed() || $invoice->status !== InvoiceStatus::Draft) {
                throw new InvalidInvoiceStateException("Only draft invoices can be finalized (current: {$invoice->status->value}).");
            }

            $orgId = $invoice->organization_id;
            $invoice->load('lines.vatRate', 'organization');

            $isCreditNote = $invoice->type === InvoiceType::CreditNote;
            $ledgerCurrency = strtoupper((string) ($invoice->organization->currency ?: 'CHF'));
            $documentCurrency = strtoupper((string) ($invoice->currency ?: $ledgerCurrency));
            $rate = $this->currencies->rate(
                $orgId,
                $documentCurrency,
                $ledgerCurrency,
                $invoice->issue_date->toDateString(),
            );
            $toLedger = fn (string $amount): string => Money::round(Money::multiply($amount, $rate));

            $ar = $this->ledgerQuery->resolveAccount($orgId, AccountCode::ACCOUNTS_RECEIVABLE);
            $revenue = $this->ledgerQuery->resolveAccount($orgId, $this->revenueAccountCode($invoice));

            $lines = [];

            // Group invoice lines by VAT rate to create separate revenue + VAT entries.
            // The receivable is the sum of those converted lines so rounding cannot
            // leave the entry unbalanced.
            $groupedByVat = $invoice->lines->groupBy(fn ($line) => $line->vat_rate_id ?? 'none');

            foreach ($groupedByVat as $vatRateId => $invoiceLines) {
                ['netAmount' => $netAmount, 'vatAmount' => $vatAmount] = $this->calculateGroupTotals($invoiceLines);
                $netAmount = $toLedger($netAmount);
                $vatAmount = $toLedger($vatAmount);

                // Revenue line: Credit for invoice, Debit for credit note
                if (! Money::isZero($netAmount)) {
                    $vatLabel = $vatRateId !== 'none' && $invoiceLines->first()->vatRate
                        ? " ({$invoiceLines->first()->vatRate->name})"
                        : '';
                    $lines[] = new JournalLineData(
                        accountId: (string) $revenue->id,
                        debit: $isCreditNote !== Money::isNegative($netAmount) ? Money::absoluteAmount($netAmount) : '0',
                        credit: $isCreditNote !== Money::isNegative($netAmount) ? '0' : Money::absoluteAmount($netAmount),
                        description: "Revenue{$vatLabel}",
                    );
                }

                // VAT line: Credit for invoice, Debit for credit note
                if (! Money::isZero($vatAmount)) {
                    $vatOutputAccount = $this->ledgerQuery->resolveAccount($orgId, AccountCode::VAT_OUTPUT);
                    $rateName = $invoiceLines->first()->vatRate->name ?? 'VAT';
                    $lines[] = new JournalLineData(
                        accountId: (string) $vatOutputAccount->id,
                        debit: $isCreditNote !== Money::isNegative($vatAmount) ? Money::absoluteAmount($vatAmount) : '0',
                        credit: $isCreditNote !== Money::isNegative($vatAmount) ? '0' : Money::absoluteAmount($vatAmount),
                        description: "VAT Output — {$rateName}",
                    );
                }
            }

            $invoiceTotal = '0';
            foreach ($lines as $line) {
                $invoiceTotal = Money::add($invoiceTotal, Money::subtract($line->credit, $line->debit));
            }
            array_unshift($lines, new JournalLineData(
                accountId: (string) $ar->id,
                debit: Money::isPositive($invoiceTotal) ? $invoiceTotal : '0',
                credit: Money::isNegative($invoiceTotal) ? Money::absoluteAmount($invoiceTotal) : '0',
                description: 'Accounts Receivable',
            ));

            $docType = $isCreditNote ? 'Credit Note' : 'Invoice';
            $fxNote = $documentCurrency === $ledgerCurrency
                ? ''
                : sprintf(' [%s %s @ %s %s]', $invoice->total, $documentCurrency, $rate, $ledgerCurrency);
            $reference = $this->resolveReference($invoice);
            $issueDate = $invoice->issue_date->toDateString();
            $journalEntry = $this->ledgerService->postEntry($orgId, new JournalEntryData(
                // Finalized again after a correction: see correctionDate().
                date: $reference === $invoice->number ? $issueDate : $this->correctionDate($orgId, $issueDate),
                reference: $reference,
                description: "{$docType} {$invoice->number} — ".($invoice->customer->name ?? 'N/A').$fxNote,
                lines: $lines,
            ));

            // Create VatEntry records for the VAT report
            foreach ($groupedByVat as $vatRateId => $invoiceLines) {
                if ($vatRateId === 'none') {
                    continue;
                }

                ['netAmount' => $netAmount, 'vatAmount' => $vatAmount] = $this->calculateGroupTotals($invoiceLines);
                $netAmount = $toLedger($netAmount);
                $vatAmount = $toLedger($vatAmount);

                if (! Money::isZero($vatAmount)) {
                    VatEntry::create([
                        'journal_entry_id' => $journalEntry->id,
                        'vat_rate_id' => $vatRateId,
                        // A credit note takes its VAT off the output tax.
                        'base_amount' => $isCreditNote ? Money::negate($netAmount) : $netAmount,
                        'vat_amount' => $isCreditNote ? Money::negate($vatAmount) : $vatAmount,
                        'type' => VatEntryType::Output,
                    ]);
                }
            }

            $invoice->update([
                'status' => InvoiceStatus::Sent,
                'journal_entry_id' => $journalEntry->id,
            ]);

            // Spec 009: the revenue lines belong to the invoice's project.
            $this->invoiceProjects->allocateEntry($invoice, $journalEntry);

            $this->webhooks->dispatchInvoice($invoice, WebhookEvent::InvoiceFinalized);

            return $invoice->fresh(['lines', 'customer', 'journalEntry.lines']);
        });
    }

    /**
     * The revenue account invoices are credited to: the organization's
     * choice, else 3000.
     */
    public function revenueAccountCode(Invoice $invoice): string
    {
        return $invoice->organization?->invoice_revenue_account_code ?: AccountCode::REVENUE;
    }

    /**
     * The date a correction of an issued invoice is posted on. While the
     * VAT period and fiscal year of $date are open, the correction stays
     * there and the period shows the corrected invoice only. Once the
     * period is settled (VAT settlement posted) it is left as filed and the
     * correction goes to today.
     */
    public function correctionDate(string $orgId, string $date): string
    {
        if ($this->vatPeriodLocks->isLocked($orgId, $date) || $this->ledgerService->isFiscalYearClosedOn($orgId, $date)) {
            return now()->toDateString();
        }

        return $date;
    }

    /**
     * The invoice number, or a versioned one ({number}-v2, -v3, ...) once an
     * earlier posting of the same invoice was reverted to draft: the
     * reversed entry keeps its reference, and references are unique.
     */
    private function resolveReference(Invoice $invoice): string
    {
        $base = (string) $invoice->number;

        if (! $this->ledgerQuery->isDuplicateReferenceAny($invoice->organization_id, $base)) {
            return $base;
        }

        $version = 2;
        while ($this->ledgerQuery->isDuplicateReferenceAny($invoice->organization_id, "{$base}-v{$version}")) {
            $version++;
        }

        return "{$base}-v{$version}";
    }

    /**
     * @param  iterable<int, InvoiceLine>  $invoiceLines
     * @return array{netAmount: numeric-string, vatAmount: numeric-string}
     */
    private function calculateGroupTotals(iterable $invoiceLines): array
    {
        $netAmount = '0';
        $vatAmount = '0';

        foreach ($invoiceLines as $line) {
            if ($line->type === InvoiceLineType::Text) {
                continue;
            }

            $lineAmount = Money::absoluteAmount((string) $line->amount);
            $lineVatAmount = Money::absoluteAmount((string) ($line->vat_amount ?? '0'));

            if ($line->type === InvoiceLineType::Discount) {
                $netAmount = Money::subtract($netAmount, $lineAmount);
                $vatAmount = Money::subtract($vatAmount, $lineVatAmount);
            } else {
                $netAmount = Money::add($netAmount, $lineAmount);
                $vatAmount = Money::add($vatAmount, $lineVatAmount);
            }
        }

        return [
            'netAmount' => $netAmount,
            'vatAmount' => $vatAmount,
        ];
    }

    /**
     * Record a payment for an invoice with full payment tracking.
     *
     * Creates an InvoicePayment record and posts to ledger:
     *   Debit: Bank Account (1020)
     *   Credit: Accounts Receivable (1100)
     *
     * Supports partial payments. Invoice status is updated to PAID
     * when the full amount has been received.
     *
     * @throws ModelNotFoundException When account code not found
     */
    public function recordPayment(Invoice $invoice, RecordPaymentData $data): InvoicePayment
    {
        $bankAccountCode = $data->bankAccountCode ?? AccountCode::BANK_CASH;

        return DB::transaction(function () use ($invoice, $data, $bankAccountCode) {
            $invoice->refreshForUpdate();
            if ($invoice->trashed() || ! $invoice->status->canTransitionTo(InvoiceStatus::Paid)) {
                throw new InvalidPaymentException('Payments can only be recorded for sent or overdue invoices.');
            }

            $amountDue = $invoice->amountDue();
            if (! Money::isPositive($data->amount) || Money::compare($data->amount, $amountDue) > 0) {
                throw new InvalidPaymentException('Payment must be positive and cannot exceed the invoice balance.');
            }

            $orgId = $invoice->organization_id;

            $bankAccount = $this->ledgerQuery->resolveAccount($orgId, $bankAccountCode);
            $accountsReceivable = $this->ledgerQuery->resolveAccount($orgId, AccountCode::ACCOUNTS_RECEIVABLE);

            $invoice->loadMissing('organization');
            $ledgerCurrency = strtoupper((string) ($invoice->organization->currency ?: 'CHF'));
            $documentCurrency = strtoupper((string) ($invoice->currency ?: $ledgerCurrency));
            $receivableAmount = $data->amount;
            $ledgerAmount = $data->amount;
            $fxNote = '';

            if ($documentCurrency !== $ledgerCurrency) {
                $invoice->load('journalEntry.lines', 'payments.journalEntry.lines');
                if ($invoice->journalEntry === null) {
                    throw new InvalidPaymentException('Cannot settle a foreign invoice without its original ledger entry.');
                }

                $remainingReceivable = '0.00';
                $hasReceivable = false;
                foreach ($invoice->journalEntry->lines as $line) {
                    if ((string) $line->account_id === (string) $accountsReceivable->id) {
                        $hasReceivable = true;
                        $remainingReceivable = Money::add($remainingReceivable, Money::subtract($line->debit, $line->credit));
                    }
                }
                if (! $hasReceivable) {
                    throw new InvalidPaymentException('Cannot settle a foreign invoice without its original receivable posting.');
                }
                foreach ($invoice->payments as $payment) {
                    if ($payment->journalEntry === null) {
                        throw new InvalidPaymentException('Cannot settle a foreign invoice with a payment missing its ledger entry.');
                    }
                    foreach ($payment->journalEntry->lines as $line) {
                        if ((string) $line->account_id === (string) $accountsReceivable->id) {
                            $remainingReceivable = Money::subtract($remainingReceivable, Money::subtract($line->credit, $line->debit));
                        }
                    }
                }
                $receivableAmount = Money::compare($data->amount, $amountDue) === 0
                    ? $remainingReceivable
                    : Money::divideRounded(Money::multiply($remainingReceivable, $data->amount), $amountDue);

                try {
                    $converted = $this->currencies->convert($orgId, $documentCurrency, $ledgerCurrency, $data->amount, $data->paymentDate);
                } catch (\DomainException $exception) {
                    throw new InvalidPaymentException($exception->getMessage(), previous: $exception);
                }
                $ledgerAmount = $converted['amount'];
                $fxNote = sprintf(' [%s %s @ %s]', $data->amount, $documentCurrency, $converted['rate']);
            }

            $lines = [
                new JournalLineData(accountId: (string) $bankAccount->id, debit: $ledgerAmount, credit: '0', description: 'Bank deposit'),
                new JournalLineData(accountId: (string) $accountsReceivable->id, debit: '0', credit: $receivableAmount, description: 'Clear receivable'),
            ];
            $difference = Money::subtract($ledgerAmount, $receivableAmount);
            if (! Money::isZero($difference)) {
                try {
                    $financialExpenses = $this->ledgerQuery->resolveAccount($orgId, '6900');
                } catch (ModelNotFoundException $exception) {
                    throw new InvalidPaymentException('Add financial expenses account 6900 before recording a payment with an exchange difference.', previous: $exception);
                }
                $lines[] = new JournalLineData(
                    accountId: (string) $financialExpenses->id,
                    debit: Money::isNegative($difference) ? Money::absoluteAmount($difference) : '0',
                    credit: Money::isPositive($difference) ? $difference : '0',
                    description: 'Realized exchange difference',
                );
            }

            $paymentRef = $data->reference ?? $this->freeReference($invoice, 'PAY-');
            $journalEntry = $this->ledgerService->postEntry($orgId, new JournalEntryData(
                date: $data->paymentDate,
                reference: $paymentRef,
                description: "Payment received for {$invoice->number}{$fxNote}",
                lines: $lines,
            ));

            $payment = InvoicePayment::create([
                'organization_id' => $orgId,
                'invoice_id' => $invoice->id,
                'journal_entry_id' => $journalEntry->id,
                'amount' => $data->amount,
                'payment_date' => $data->paymentDate,
                'payment_method' => $data->paymentMethod->value,
                'reference' => $paymentRef,
            ]);

            // Check if invoice is fully paid
            if ($invoice->fresh()->isFullyPaid()) {
                $invoice->update(['status' => InvoiceStatus::Paid]);
            }

            $this->webhooks->dispatchInvoice($invoice, WebhookEvent::InvoicePaymentRecorded, $payment);

            return $payment->load('journalEntry');
        });
    }

    /**
     * Settle the open rest of an invoice nobody will pay: cash discount,
     * rounding, bad debt. The rest is split over the invoice's VAT rates in
     * proportion to their gross amounts and booked as a revenue correction:
     *   Debit 3900 Revenue corrections (net share per rate)
     *   Debit 2200 VAT output (VAT share per rate)
     *   Credit 1100 Accounts receivable (the rest)
     * The VAT share leaves the output tax of the period it is booked in, as
     * a reduction of the consideration does. Recorded as a payment of the
     * kind "write-off", so the invoice counts as settled everywhere.
     */
    public function writeOffRemainder(Invoice $invoice, string $date, string $reason): InvoicePayment
    {
        return DB::transaction(function () use ($invoice, $date, $reason): InvoicePayment {
            $orgId = $invoice->organization_id;
            $invoice->load('lines.vatRate');
            $rest = $invoice->amountDue();

            $receivable = $this->ledgerQuery->resolveAccount($orgId, AccountCode::ACCOUNTS_RECEIVABLE);
            $corrections = $this->ledgerQuery->resolveAccount($orgId, AccountCode::ROUNDING_DIFFERENCE);

            $shares = $this->writeOffShares($invoice, $rest);
            $lines = [];
            $vatEntries = [];
            foreach ($shares as $share) {
                if (Money::isPositive($share['net'])) {
                    $lines[] = new JournalLineData(
                        accountId: (string) $corrections->id,
                        debit: $share['net'],
                        credit: '0',
                        description: 'Write-off'.($share['name'] !== null ? " ({$share['name']})" : ''),
                    );
                }

                if (Money::isPositive($share['vat'])) {
                    $this->vatPeriodLocks->assertPeriodUnlocked($orgId, $date, $date);
                    $vatOutput = $this->ledgerQuery->resolveAccount($orgId, AccountCode::VAT_OUTPUT);
                    $lines[] = new JournalLineData(
                        accountId: (string) $vatOutput->id,
                        debit: $share['vat'],
                        credit: '0',
                        description: "VAT Output — {$share['name']}",
                    );
                    $vatEntries[] = $share;
                }
            }

            $lines[] = new JournalLineData(accountId: (string) $receivable->id, debit: '0', credit: $rest, description: 'Clear receivable');

            $reference = $this->freeReference($invoice, 'WO-');
            $entry = $this->ledgerService->postEntry($orgId, new JournalEntryData(
                date: $date,
                reference: $reference,
                description: "Write-off of the rest of {$invoice->number}: {$reason}",
                lines: $lines,
            ));

            // Module VAT rows like the invoice's own; a reversal mirrors them.
            foreach ($vatEntries as $share) {
                VatEntry::create([
                    'journal_entry_id' => $entry->id,
                    'vat_rate_id' => $share['vat_rate_id'],
                    'base_amount' => Money::negate($share['net']),
                    'vat_amount' => Money::negate($share['vat']),
                    'type' => VatEntryType::Output,
                ]);
            }

            // The correction lowers the revenue of the invoice's project.
            $this->invoiceProjects->allocateEntry($invoice, $entry);

            $payment = InvoicePayment::create([
                'organization_id' => $orgId,
                'invoice_id' => $invoice->id,
                'journal_entry_id' => $entry->id,
                'amount' => $rest,
                'payment_date' => $date,
                'payment_method' => PaymentMethod::WriteOff->value,
                'reference' => Str::limit($reason, 100, ''),
            ]);

            $invoice->update(['status' => InvoiceStatus::Paid]);

            return $payment->load('journalEntry');
        });
    }

    /**
     * {prefix}{number}-{n} for the next settlement of an invoice. A removed
     * payment keeps its reversed entry, so its number stays taken.
     */
    private function freeReference(Invoice $invoice, string $prefix): string
    {
        $n = $invoice->payments()->count() + 1;
        while ($this->ledgerQuery->isDuplicateReferenceAny($invoice->organization_id, "{$prefix}{$invoice->number}-{$n}")) {
            $n++;
        }

        return "{$prefix}{$invoice->number}-{$n}";
    }

    /**
     * The rest of an invoice split over its VAT rates by their gross amount;
     * the last rate takes what rounding leaves, so the shares add up.
     *
     * @return list<array{vat_rate_id: string|null, name: string|null, net: numeric-string, vat: numeric-string}>
     */
    private function writeOffShares(Invoice $invoice, string $rest): array
    {
        $groups = [];
        foreach ($invoice->lines->groupBy(fn ($line) => $line->vat_rate_id ?? 'none') as $vatRateId => $invoiceLines) {
            ['netAmount' => $net, 'vatAmount' => $vat] = $this->calculateGroupTotals($invoiceLines);
            $gross = Money::add($net, $vat);
            if (Money::isPositive($gross)) {
                $groups[] = [
                    'vat_rate_id' => $vatRateId === 'none' ? null : (string) $vatRateId,
                    'name' => $vatRateId === 'none' ? null : ($invoiceLines->first()->vatRate->name ?? 'VAT'),
                    'gross' => $gross,
                    'vat' => Money::isPositive($vat) ? $vat : '0.00',
                ];
            }
        }

        if ($groups === []) {
            return [['vat_rate_id' => null, 'name' => null, 'net' => Money::of($rest), 'vat' => Money::of('0')]];
        }

        $grossTotal = array_reduce($groups, fn (string $sum, array $group) => Money::add($sum, $group['gross']), '0.00');
        $left = $rest;
        $shares = [];
        foreach ($groups as $index => $group) {
            $share = $index === array_key_last($groups)
                ? $left
                : Money::divideRounded(Money::multiply($rest, $group['gross']), $grossTotal);
            $left = Money::subtract($left, $share);
            $vat = Money::divideRounded(Money::multiply($share, $group['vat']), $group['gross']);
            $shares[] = [
                'vat_rate_id' => $group['vat_rate_id'],
                'name' => $group['name'],
                'net' => Money::subtract($share, $vat),
                'vat' => $vat,
            ];
        }

        return $shares;
    }

    /**
     * Take back a payment or write-off entered by mistake: its entry is
     * reversed (on its own date while that period is open, else today) and
     * the invoice is open again. A payment that came from the bank
     * reconciliation is taken back there, so the bank line stays in step.
     */
    public function removePayment(Invoice $invoice, InvoicePayment $payment): void
    {
        if ($payment->invoice_id !== $invoice->id || $payment->organization_id !== $invoice->organization_id) {
            throw new \DomainException('The payment does not belong to this invoice.');
        }

        if ($this->isFromBankReconciliation($payment)) {
            throw new \DomainException(__('app.payment_remove_bank_linked'));
        }

        DB::transaction(function () use ($invoice, $payment): void {
            $payment->loadMissing('journalEntry.lines');

            if ($payment->journalEntry !== null) {
                $date = $this->correctionDate($payment->organization_id, $payment->payment_date->toDateString());
                $reversal = $this->ledgerService->reverseEntry(
                    $payment->journalEntry,
                    "Removal of a payment for {$invoice->number}",
                    'payment_removal',
                    $date,
                );
                $this->ledgerService->postDraft($reversal);
            }

            $payment->delete();
            // A payment plan has moved the due date along (spec 013).
            $invoice->refresh();

            if ($invoice->status === InvoiceStatus::Paid && ! $invoice->isFullyPaid()) {
                $isOverdue = $invoice->due_date?->isBefore(now()->startOfDay()) ?? false;
                $invoice->update(['status' => $isOverdue ? InvoiceStatus::Overdue : InvoiceStatus::Sent]);
            }
        });
    }

    public function isFromBankReconciliation(InvoicePayment $payment): bool
    {
        return $payment->journal_entry_id !== null
            && BankTransaction::query()->where('journal_entry_id', $payment->journal_entry_id)->exists();
    }

    /**
     * Correct a payment date by reversing and reposting its ledger entry.
     */
    public function updatePaymentDate(Invoice $invoice, InvoicePayment $payment, string $paymentDate): InvoicePayment
    {
        if ($payment->invoice_id !== $invoice->id || $payment->organization_id !== $invoice->organization_id) {
            throw new \DomainException('The payment does not belong to this invoice.');
        }

        $payment->loadMissing('journalEntry.lines');

        if ($payment->journalEntry === null) {
            throw new \DomainException('Cannot correct a payment without a journal entry.');
        }

        // Reposting would drop the VAT rows of a write-off; it is removed
        // and written off again instead.
        if ($payment->payment_method === PaymentMethod::WriteOff) {
            throw new \DomainException('A write-off cannot be redated; remove it and write the rest off again.');
        }

        $oldDate = $payment->payment_date->toDateString();
        if ($oldDate === $paymentDate) {
            return $payment->fresh(['journalEntry']);
        }

        $this->vatPeriodLocks->assertPeriodUnlocked($payment->organization_id, $oldDate, $oldDate);
        $this->vatPeriodLocks->assertPeriodUnlocked($payment->organization_id, $paymentDate, $paymentDate);

        return DB::transaction(function () use ($invoice, $payment, $paymentDate, $oldDate): InvoicePayment {
            $original = $payment->journalEntry;

            if ($original->archived_at !== null) {
                throw new \DomainException('Archived payment entries cannot be corrected.');
            }

            $reversal = $this->ledgerService->reverseEntry(
                $original,
                "Correction of payment date for {$invoice->number}",
                'payment_date_correction',
                $oldDate,
            );
            $this->ledgerService->postDraft($reversal);

            // The repost keeps the projects and people of the lines it copies.
            $allocations = $this->allocations->forLinesOf($original);

            $replacement = $this->ledgerService->postEntry(
                $payment->organization_id,
                new JournalEntryData(
                    date: $paymentDate,
                    reference: 'PAYDATE-'.$payment->id.'-'.Str::lower(Str::replace('-', '', Str::uuid()->toString())),
                    description: "Payment received for {$invoice->number} (date corrected)",
                    lines: $original->lines->sortBy('id')->values()->map(fn ($line, int $index) => new JournalLineData(
                        accountId: (string) $line->account_id,
                        debit: (string) $line->debit,
                        credit: (string) $line->credit,
                        description: $line->description,
                        allocations: ($allocations[$index] ?? []) !== [] ? $allocations[$index] : null,
                    ))->all(),
                ),
            );

            // A bank line reconciled with this payment follows it, so taking
            // the reconciliation back later reverses the live entry.
            BankTransaction::query()
                ->where('journal_entry_id', $original->id)
                ->update(['journal_entry_id' => $replacement->id]);

            $payment->update([
                'journal_entry_id' => $replacement->id,
                'payment_date' => $paymentDate,
            ]);

            return $payment->fresh(['journalEntry']);
        });
    }
}
