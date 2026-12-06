<?php

namespace App\Domains\Invoicing\Controllers;

use App\Domains\Accounting\Queries\VatRateQuery;
use App\Domains\Banking\Models\BankAccount;
use App\Domains\Banking\Models\BankTransaction;
use App\Domains\Contacts\Queries\ContactQuery;
use App\Domains\Invoicing\Actions\CreateInvoiceAction;
use App\Domains\Invoicing\Actions\DeleteInvoiceAction;
use App\Domains\Invoicing\Actions\FinalizeInvoiceAction;
use App\Domains\Invoicing\Actions\UpdateInvoiceAction;
use App\Domains\Invoicing\DTOs\CreateInvoiceData;
use App\Domains\Invoicing\DTOs\UpdateInvoiceData;
use App\Domains\Invoicing\Enums\InvoiceListState;
use App\Domains\Invoicing\Enums\InvoiceTaxTreatment;
use App\Domains\Invoicing\Exceptions\InvalidInvoiceStateException;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Queries\InvoiceQuery;
use App\Domains\Invoicing\Requests\StoreInvoiceRequest;
use App\Domains\Invoicing\Requests\UpdateInvoiceRequest;
use App\Domains\Invoicing\Services\InstallmentPlanService;
use App\Domains\Invoicing\Services\InvoiceNumberGenerator;
use App\Domains\Invoicing\Support\DocumentContactPerson;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Domains\Organizations\Services\OrganizationDocumentStorageService;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Services\InvoiceProjectService;
use App\Domains\Projects\Support\InvoiceProjectInput;
use App\Http\Controllers\Concerns\HandlesFlashErrorResponses;
use App\Http\Controllers\Controller;
use App\Support\Contracts\OrganizationQuotaResolver;
use App\Support\Money;
use App\Support\Services\FileUploadService;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Invoice CRUD: creating, listing, viewing, editing and deleting invoices.
 */
class InvoiceController extends Controller
{
    use HandlesFlashErrorResponses;

    public function __construct(
        private FileUploadService $uploadService,
        private OrganizationDocumentStorageService $documentStorage,
        private InstallmentPlanService $installmentPlans,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Invoice::class);

        // A first visit lists invoices without the cancelled ones, as the type
        // and status column show it. A link with filter[status] (dashboard)
        // keeps its exact status instead of the column's default.
        $filter = (array) $request->input('filter', ['type' => 'invoice']);
        if (! array_key_exists('state', $filter) && ! filled($filter['status'] ?? null)) {
            $filter['state'] = collect(InvoiceListState::defaults())->pluck('value')->implode(',');
        }
        $request->merge(['filter' => $filter]);
        $counts = InvoiceQuery::stateCounts($request);

        $invoices = InvoiceQuery::list($request);

        return Inertia::render('Invoices/Index', [
            'invoices' => $invoices,
            // Drafts whose job Gäld made and nothing else is on: deleting asks about it.
            'ownJobs' => (object) app(InvoiceProjectService::class)->emptyOwnJobs($invoices->items()),
            'states' => collect(InvoiceListState::cases())->map(fn (InvoiceListState $s) => [
                'value' => $s->value,
                'label' => $s->label(),
                'count' => $counts[$s->value],
            ])->all(),
            'query' => [
                'sort' => $request->input('sort', 'issue_date'),
                'direction' => $request->input('direction', 'desc'),
                'search' => $request->input('search', ''),
                'filter' => $filter,
            ],
        ]);
    }

    public function create(Request $request, InvoiceNumberGenerator $numberGenerator, CurrentOrganization $currentOrg): Response
    {
        $this->authorize('create', Invoice::class);

        // Allow the front-end to request a number scoped to a specific issue-date year
        // (e.g. when the user back-dates an invoice into a previous fiscal year).
        $forYear = null;
        if ($request->filled('for_year')) {
            $forYear = $request->integer('for_year');
        } elseif ($request->filled('issue_date')) {
            try {
                $forYear = Carbon::parse((string) $request->input('issue_date'))->year;
            } catch (Throwable) {
                $forYear = null;
            }
        }

        return Inertia::render('Invoices/Create', [
            'customers' => ContactQuery::forSelect(),
            'vatRates' => VatRateQuery::active(),
            'suggestedNumber' => $numberGenerator->next($currentOrg->id(), null, $forYear),
            'defaultNotes' => $currentOrg->get()->default_invoice_notes ?? '',
            'defaultPaymentTermsDays' => $currentOrg->get()->default_payment_terms_days,
            'defaultVatRateId' => optional(VatRateQuery::active()->firstWhere('is_default', true))->id,
            'taxTreatments' => InvoiceTaxTreatment::options(),
            'projectOptions' => InvoiceProjectInput::options($request),
            'contactPersons' => DocumentContactPerson::options(),
            'canCreateProject' => InvoiceProjectInput::options($request) !== null && $request->user()->can('create', Project::class),
            'prefill' => InvoiceProjectInput::prefill($request),
        ]);
    }

    public function store(StoreInvoiceRequest $request, CreateInvoiceAction $action, CurrentOrganization $currentOrg, FinalizeInvoiceAction $finalizeAction, InvoiceNumberGenerator $numberGenerator, OrganizationQuotaResolver $quotaResolver): RedirectResponse
    {
        $organization = $currentOrg->get();
        $connection = $organization->getConnection();
        $validated = $request->validated();
        $validated['organization_id'] = $organization->id;
        unset($validated['payment_plan'], $validated['installments']);
        if (($installments = $request->installmentsInput()) !== null) {
            $validated['installments'] = $installments;
        }
        // Spec 009: checked before anything is written.
        $projectId = InvoiceProjectInput::fromRequest($request);

        $invoice = null;
        try {
            $connection->transaction(function () use ($request, $action, $numberGenerator, $quotaResolver, $organization, $connection, $validated, $projectId, &$invoice): void {
                $monthlyKey = 'invoices_monthly:'.$organization->id.':'.now()->format('Y-m');
                $limit = $quotaResolver->maxInvoicesPerMonth($organization);
                if ($limit !== -1) {
                    Cache::add($monthlyKey, 0, now()->startOfMonth()->addMonth());
                    if (Cache::increment($monthlyKey) > $limit) {
                        Cache::decrement($monthlyKey);

                        return;
                    }
                    $connection->afterRollBack(static fn () => Cache::decrement($monthlyKey));
                }

                $path = null;
                if ($request->hasFile('justificatif')) {
                    $path = $this->storeSupportingDocument($organization, $request->file('justificatif'));
                }

                $forYear = Carbon::parse($validated['issue_date'])->year;
                for ($attempt = 1; ; $attempt++) {
                    $validated['number'] = $numberGenerator->next($organization->id, null, $forYear);
                    try {
                        $invoice = $action->execute(CreateInvoiceData::fromArray($validated), $path);
                        // Before finalizing, so the booking already carries it.
                        InvoiceProjectInput::apply($invoice, $projectId, $request->user()?->id);

                        return;
                    } catch (QueryException $exception) {
                        $sqlState = $exception->errorInfo[0] ?? (string) $exception->getCode();
                        if ($attempt === 3 || $sqlState !== '23505' || ! str_contains($exception->getMessage(), 'invoices_organization_id_number_unique')) {
                            throw $exception;
                        }
                    }
                }
            });
        } catch (Throwable $exception) {
            // A post-commit listener can fail after the customer already owns this invoice.
            if ($invoice === null || ! Invoice::withoutGlobalScopes()->useWritePdo()->where('organization_id', $organization->id)->whereKey($invoice->id)->exists()) {
                throw $exception;
            }
            report($exception);
        }

        if ($invoice === null) {
            return $this->backWithError(__('app.invoice_monthly_limit_reached'));
        }
        if ($request->boolean('finalize')) {
            $finalizeAction->execute($invoice);
        }

        return redirect()->route('invoices.show', $invoice)
            ->with('success', __('app.invoice_created'));
    }

    public function show(Request $request, Invoice $invoice): Response
    {
        $this->authorize('view', $invoice);

        $defaultBankAccount = $invoice->organization->defaultInvoicingBankAccount();

        return Inertia::render('Invoices/Show', [
            'invoice' => $invoice->load(['customer', 'lines.vatRate', 'journalEntry.lines.account', 'payments.journalEntry']),
            'canForceDelete' => $request->user()->can('forceDelete', $invoice),
            'canDelete' => $request->user()->can('delete', $invoice),
            'ownJob' => ($own = app(InvoiceProjectService::class)->emptyOwnJob($invoice)) !== null ? ['id' => $own->id, 'code' => $own->code] : null,
            'canRecordPayment' => $request->user()->can('recordPayment', $invoice),
            'canUpdatePayment' => $request->user()->can('updatePayment', $invoice),
            'canCancel' => $request->user()->can('cancel', $invoice),
            // Payments from the bank reconciliation are taken back there.
            'bankLinkedPaymentIds' => BankTransaction::query()
                ->whereIn('journal_entry_id', $invoice->payments->pluck('journal_entry_id')->filter())
                ->pluck('journal_entry_id')
                ->map(fn ($entryId) => $invoice->payments->firstWhere('journal_entry_id', $entryId)?->id)
                ->filter()
                ->values(),
            'canSend' => $request->user()->can('send', $invoice),
            'canSendReminder' => $request->user()->can('sendReminder', $invoice),
            'canRefreshCustomerSnapshot' => $request->user()->can('refreshCustomerSnapshot', $invoice),
            'justificatifUrl' => $invoice->justificatif_path
                ? route('invoices.justificatif.download', $invoice)
                : null,
            'hasQrIban' => ! empty($invoice->qr_iban ?: $defaultBankAccount?->qr_iban ?: $defaultBankAccount?->iban),
            'bankAccounts' => BankAccount::query()
                ->where('is_active', true)
                ->select('id', 'account_id', 'name', 'iban', 'currency')
                ->with('ledgerAccount:id,code')
                ->orderBy('name')
                ->get(),
            'creditNotes' => $invoice->creditNotes()
                ->select('id', 'number', 'total')
                ->get(),
            'relatedInvoice' => $invoice->relatedInvoice
                ? $invoice->relatedInvoice->only('id', 'number')
                : null,
            'projectOptions' => InvoiceProjectInput::options($request),
            'invoiceProjectId' => InvoiceProjectInput::currentFor($invoice),
            'canChangeProject' => $request->user()->can('allocate', Project::class),
            'reminderCount' => $invoice->reminder_count ?? 0,
            'lastRemindedAt' => $invoice->last_reminded_at?->toISOString(),
            // Spec 013: the rates of the payment plan, payments filling them in order.
            'installmentStates' => array_map(fn (array $state) => [
                'position' => $state['installment']->position,
                'due_date' => $state['installment']->due_date->toDateString(),
                'amount' => Money::of((string) $state['installment']->amount),
                'paid' => $state['paid'],
                'open' => $state['open'],
                'overdue' => $state['overdue'],
            ], $this->installmentPlans->states($invoice)),
        ]);
    }

    public function edit(Request $request, Invoice $invoice): Response
    {
        $this->authorize('update', $invoice);

        return Inertia::render('Invoices/Edit', [
            'invoice' => $invoice->load(['lines.vatRate', 'installments']),
            'projectOptions' => InvoiceProjectInput::options($request),
            'invoiceProjectId' => InvoiceProjectInput::currentFor($invoice),
            'customers' => ContactQuery::forSelect(),
            'vatRates' => VatRateQuery::active(),
            'justificatifUrl' => $invoice->justificatif_path
                ? route('invoices.justificatif.download', $invoice)
                : null,
            'defaultVatRateId' => optional(VatRateQuery::active()->firstWhere('is_default', true))->id,
            'taxTreatments' => InvoiceTaxTreatment::options(),
            'contactPersons' => DocumentContactPerson::options(),
            'canCreateProject' => InvoiceProjectInput::options($request) !== null && $request->user()->can('create', Project::class),
        ]);
    }

    public function update(UpdateInvoiceRequest $request, Invoice $invoice, UpdateInvoiceAction $action): RedirectResponse
    {
        $validated = $request->validated();
        $validated['organization_id'] = $invoice->organization_id;
        unset($validated['payment_plan'], $validated['installments']);
        if (($installments = $request->installmentsInput()) !== null) {
            $validated['installments'] = $installments;
        }
        $projectId = InvoiceProjectInput::fromRequest($request, $invoice);
        $dto = UpdateInvoiceData::fromArray($validated);
        try {
            if ($request->hasFile('justificatif')) {
                $this->replaceSupportingDocument($invoice, $dto, $request->file('justificatif'), $action);
            } else {
                $action->execute($invoice, $dto);
            }
            InvoiceProjectInput::apply($invoice, $projectId, $request->user()?->id);
        } catch (InvalidInvoiceStateException $exception) {
            return $this->backWithError($exception);
        } catch (QueryException $exception) {
            $sqlState = $exception->errorInfo[0] ?? (string) $exception->getCode();
            if ($sqlState !== '23505' || ! str_contains($exception->getMessage(), 'invoices_organization_id_number_unique')) {
                throw $exception;
            }

            return back()
                ->withErrors(['number' => __('validation.unique', ['attribute' => 'number'])])
                ->withInput();
        }

        return redirect()->route('invoices.show', $invoice)
            ->with('success', __('app.invoice_updated'));
    }

    /**
     * Changes only the dates of a draft, right in the invoice list.
     */
    public function dates(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->authorize('update', $invoice);

        $validated = $request->validate([
            'issue_date' => ['sometimes', 'required', 'date'],
            'due_date' => ['sometimes', 'nullable', 'date'],
        ]);
        $issue = $validated['issue_date'] ?? $invoice->issue_date->toDateString();
        $due = array_key_exists('due_date', $validated) ? $validated['due_date'] : $invoice->due_date?->toDateString();
        if ($due !== null && Carbon::parse($due)->lt(Carbon::parse($issue))) {
            return $this->backWithError(__('app.invoice_due_before_issue'));
        }

        $invoice->update(['issue_date' => $issue, 'due_date' => $due]);

        return back()->with('success', __('app.invoice_dates_updated'));
    }

    private function replaceSupportingDocument(Invoice $invoice, UpdateInvoiceData $data, UploadedFile $document, UpdateInvoiceAction $action): void
    {
        $organization = $invoice->organization;
        $connection = $invoice->getConnection();
        $previous = null;
        $path = null;
        try {
            $connection->transaction(function () use ($invoice, $data, $document, $action, $organization, &$previous, &$path): void {
                $path = $this->storeSupportingDocument($organization, $document);
                $previous = $action->replaceSupportingDocument($invoice, $data, $path);
            });
        } catch (Throwable $exception) {
            if ($path === null || ! Invoice::withoutGlobalScopes()->useWritePdo()->where('organization_id', $organization->id)->whereKey($invoice->id)->where('justificatif_path', $path)->exists()) {
                throw $exception;
            }
            report($exception);
        }

        if ($previous !== null) {
            $connection->afterCommit(fn () => $this->documentStorage->delete($organization, $previous));
        }
    }

    private function storeSupportingDocument(Organization $organization, UploadedFile $document): string
    {
        $this->documentStorage->reserve($organization, (int) $document->getSize());
        $path = $this->uploadService->store($document, "justificatifs/{$organization->id}");
        $organization->getConnection()->afterRollBack(fn () => $this->uploadService->delete($path));

        return $path;
    }

    public function destroy(Request $request, Invoice $invoice, DeleteInvoiceAction $action, InvoiceProjectService $jobs): RedirectResponse
    {
        $this->authorize('delete', $invoice);

        // The job Gäld made for the draft goes with it when asked and empty.
        $job = $request->boolean('with_job') ? $jobs->emptyOwnJob($invoice) : null;

        try {
            DB::transaction(function () use ($action, $invoice, $job, $jobs): void {
                $action->execute($invoice);
                if ($job !== null) {
                    $jobs->deleteJob($job);
                }
            });
        } catch (InvalidInvoiceStateException $e) {
            return $this->backWithError($e);
        }

        return redirect()->route('invoices.index')
            ->with('success', $job !== null ? __('app.invoice_deleted_with_job', ['code' => $job->code]) : __('app.invoice_deleted'));
    }
}
