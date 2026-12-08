<?php

namespace App\Domains\Api\Controllers;

use App\Domains\Accounting\Actions\AmendJournalEntryTextAction;
use App\Domains\Accounting\Actions\AmendPostedJournalEntryAction;
use App\Domains\Accounting\Actions\DeletePostedJournalEntryAction;
use App\Domains\Accounting\DTOs\JournalEntryChangeContext;
use App\Domains\Accounting\Enums\JournalCorrectionSource;
use App\Domains\Accounting\Enums\JournalEntryEditState;
use App\Domains\Accounting\Exceptions\AlreadyPostedException;
use App\Domains\Accounting\Exceptions\BankAmountChangeUnacknowledgedException;
use App\Domains\Accounting\Exceptions\DuplicateReferenceException;
use App\Domains\Accounting\Exceptions\FiscalYearClosedException;
use App\Domains\Accounting\Exceptions\InvalidEntryDataException;
use App\Domains\Accounting\Exceptions\JournalEntryNotEditableException;
use App\Domains\Accounting\Exceptions\StaleJournalEntryRevisionException;
use App\Domains\Accounting\Exceptions\UnbalancedEntryException;
use App\Domains\Accounting\Exceptions\UnknownVatCodeException;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Services\LedgerService;
use App\Domains\Api\Exceptions\ApiIdempotencyConflictException;
use App\Domains\Api\Requests\JournalEntryActionApiRequest;
use App\Domains\Api\Requests\JournalEntryIndexApiRequest;
use App\Domains\Api\Requests\StoreJournalEntryApiRequest;
use App\Domains\Api\Requests\UpdateJournalEntryApiRequest;
use App\Domains\Api\Resources\JournalEntryResource;
use App\Domains\Api\Services\ApiIdempotencyService;
use App\Domains\Api\Services\JournalEntryApiMapper;
use App\Domains\Api\Support\ApiIdempotencyReservation;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Domains\Projects\Enums\AcquisitionStatus;
use App\Domains\Projects\Models\AcquisitionSkip;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Services\AcquisitionReceiptCheckService;
use App\Domains\Projects\Services\AcquisitionService;
use App\Domains\Projects\Support\ProjectsModule;
use App\Http\Controllers\Controller;
use App\Support\Money;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * JSON API access to the general journal.
 */
class JournalEntryApiController extends Controller
{
    /**
     * List journal entries
     *
     * Returns a paginated list of journal entries for the current organisation.
     */
    public function index(JournalEntryIndexApiRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', JournalEntry::class);

        $perPage = min(max((int) $request->input('per_page', 20), 1), 100);
        $entries = JournalEntry::query()
            ->with($this->lineRelations())
            ->when($request->input('status'), function ($query, string $status): void {
                $query->where('is_posted', $status === 'posted');
            })
            ->when($request->input('from'), fn ($query, string $date) => $query->whereDate('date', '>=', $date))
            ->when($request->input('to'), fn ($query, string $date) => $query->whereDate('date', '<=', $date))
            ->when($request->input('reference'), fn ($query, string $reference) => $query->where('reference', $reference))
            ->orderByDesc('date')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->withQueryString();

        return JournalEntryResource::collection($entries);
    }

    /**
     * Show journal entry
     *
     * Returns a single journal entry by UUID.
     *
     * @urlParam journalEntry string required The journal entry UUID. Example: 9c8f1b2a-3d4e-5f67-8901-abcdef123456
     */
    public function show(
        JournalEntry $journalEntry,
        CurrentOrganization $currentOrganization,
    ): JournalEntryResource {
        $this->ensureOrganization($journalEntry, $currentOrganization->id());
        $this->authorize('view', $journalEntry);

        return new JournalEntryResource($journalEntry->load($this->lineRelations()));
    }

    /**
     * Link the receipt
     *
     * Sets or clears the link to where the entry's original receipt is kept,
     * for example a Google Drive file. The link is a pointer, not part of the
     * booking, so posted entries take it without a revision. Send `null` to
     * clear it.
     *
     * @urlParam journalEntry string required The journal entry UUID. Example: 9c8f1b2a-3d4e-5f67-8901-abcdef123456
     */
    public function document(
        Request $request,
        JournalEntry $journalEntry,
        CurrentOrganization $currentOrganization,
    ): JournalEntryResource {
        $this->ensureOrganization($journalEntry, $currentOrganization->id());
        $this->authorize('linkDocument', $journalEntry);

        $validated = $request->validate([
            'document_url' => ['present', 'nullable', 'string', 'url:http,https', 'max:2048'],
        ]);

        $journalEntry->update(['document_url' => $validated['document_url'] ?: null]);

        return new JournalEntryResource($journalEntry->load($this->lineRelations()));
    }

    /**
     * Change the texts of a posted journal entry
     *
     * Sets the description of the entry and, under `lines`, of single lines
     * by id. Works where a full amendment is locked by a settled VAT
     * quarter, a correction or a source workflow, since no amount, account
     * or date changes; not in a closed fiscal year or the archive. Requires
     * `If-Match` with the entry's current `revision` and an `Idempotency-Key`.
     *
     * @urlParam journalEntry string required The journal entry UUID. Example: 9c8f1b2a-3d4e-5f67-8901-abcdef123456
     */
    public function text(
        Request $request,
        JournalEntry $journalEntry,
        CurrentOrganization $currentOrganization,
        AmendJournalEntryTextAction $amendText,
        ApiIdempotencyService $idempotency,
    ): JsonResponse {
        $this->ensureOrganization($journalEntry, $currentOrganization->id());
        $this->authorize('attemptAmend', $journalEntry);

        $expectedRevision = $this->expectedRevision($request);
        if ($expectedRevision === null) {
            return $this->revisionRequired();
        }

        $validated = $request->validate([
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'lines' => ['sometimes', 'array'],
            'lines.*.id' => ['required', 'integer'],
            'lines.*.description' => ['present', 'nullable', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->executeMutation(
            $request,
            $currentOrganization->id(),
            null,
            $idempotency,
            function () use ($request, $journalEntry, $amendText, $expectedRevision, $validated): JsonResponse {
                $entry = $amendText->execute(
                    $journalEntry,
                    array_key_exists('description', $validated),
                    $validated['description'] ?? null,
                    AmendJournalEntryTextAction::linesById($validated['lines'] ?? null),
                    new JournalEntryChangeContext(
                        expectedRevision: $expectedRevision,
                        source: JournalCorrectionSource::Api,
                        userId: $request->user()?->id,
                        reason: $validated['reason'] ?? null,
                        tokenId: $this->tokenId($request),
                        idempotencyKey: $this->idempotencyKey($request),
                    ),
                );

                return (new JournalEntryResource($entry->load($this->lineRelations())))
                    ->response()
                    ->setStatusCode(200);
            },
        );
    }

    /**
     * Create journal entry
     *
     * Creates a draft or posted journal entry in the current organisation.
     */
    public function store(
        StoreJournalEntryApiRequest $request,
        CurrentOrganization $currentOrganization,
        JournalEntryApiMapper $mapper,
        LedgerService $ledger,
        ApiIdempotencyService $idempotency,
        AcquisitionService $acquisitions,
        AcquisitionReceiptCheckService $check,
    ): JournalEntryResource|JsonResponse {
        $this->authorize('create', JournalEntry::class);

        if ($refusal = $this->refuseUnauthorizedAllocations($request)) {
            return $refusal;
        }

        $reservation = null;

        try {
            $validated = $request->validated();
            $reservation = $idempotency->reserve(
                $request,
                $currentOrganization->id(),
                $validated['reference'] ?? null,
            );

            if ($reservation === null) {
                return response()->json([
                    'message' => 'An Idempotency-Key or reference is required for mutations.',
                    'code' => 'idempotency_key_required',
                ], 422);
            }

            if ($reservation->replay) {
                return $idempotency->replay($reservation);
            }

            $entryData = $mapper->toData($validated, $currentOrganization->id(), $this->mayAllocate($request));
            $entry = DB::transaction(function () use ($request, $validated, $entryData, $ledger, $currentOrganization, $acquisitions, $check): JournalEntry {
                $entry = $request->string('status')->value() === 'posted'
                    ? $ledger->postEntry($currentOrganization->id(), $entryData)
                    : $ledger->createDraft($currentOrganization->id(), $entryData);
                if (($validated['document_url'] ?? null) !== null) {
                    $entry->update(['document_url' => $validated['document_url']]);
                }
                // A purchase says whether it is an acquisition (2026-11-03),
                // an article may stand for one line of it (spec 015).
                $booked = DB::table('transaction_lines')
                    ->join('accounts', 'accounts.id', '=', 'transaction_lines.account_id')
                    ->where('transaction_lines.journal_entry_id', $entry->id)
                    ->orderBy('transaction_lines.id')
                    ->get(['transaction_lines.id', 'transaction_lines.debit', 'accounts.code'])
                    ->values();
                $withArticle = [];
                foreach ($validated['acquisitions'] ?? [] as $index => $article) {
                    $line = isset($article['line']) ? $this->purchaseLine($booked, (int) $article['line'], count($validated['lines']), $check, $index) : null;
                    $saved = $acquisitions->save(null, $currentOrganization->id(), [
                        ...array_diff_key($article, ['line' => true]),
                        'purchased_on' => $entry->date->toDateString(),
                        'status' => AcquisitionStatus::Delivered->value,
                        'journal_entry_id' => $entry->id,
                        'transaction_line_id' => $line?->id,
                    ], $article['people']);
                    if ($line !== null && Money::compare((string) $saved->net_amount, Money::of((string) $line->debit)) !== 0) {
                        throw ValidationException::withMessages(["acquisitions.{$index}.line" => __('app.acquisition_line_invalid')]);
                    }
                    if ($line !== null) {
                        $withArticle[(int) $line->id] = true;
                    }
                }
                if (($validated['no_acquisition'] ?? false) && ($validated['acquisitions'] ?? []) === []) {
                    $check->skip($currentOrganization->id(), [$entry->id]);
                } elseif ($validated['no_acquisition'] ?? false) {
                    $allocated = DB::table('line_allocations')->whereIn('transaction_line_id', $booked->pluck('id'))->pluck('transaction_line_id')->map(fn ($id) => (int) $id)->flip();
                    $booked->filter(fn (\stdClass $l) => Money::isPositive((string) $l->debit) && $check->isCost((string) $l->code)
                        && ! isset($allocated[(int) $l->id]) && ! isset($withArticle[(int) $l->id]))
                        ->each(fn (\stdClass $l) => AcquisitionSkip::withoutGlobalScopes()->firstOrCreate([
                            'organization_id' => $currentOrganization->id(), 'journal_entry_id' => $entry->id, 'transaction_line_id' => (int) $l->id,
                        ]));
                }

                return $entry;
            });

            $response = (new JournalEntryResource($entry->load($this->lineRelations())))
                ->additional(['meta' => ['acquisition_check' => $this->acquisitionCheck($entry, $validated, $check, $currentOrganization)]])
                ->response()
                ->setStatusCode(201);

            $idempotency->complete($reservation, $response);

            return $response;
        } catch (\DomainException $exception) {
            $this->releaseReservation($reservation, $idempotency);

            return $this->domainError($exception);
        } catch (ValidationException $exception) {
            $this->releaseReservation($reservation, $idempotency);

            throw $exception;
        }
    }

    /**
     * The booked line an article names by its index in the request: a
     * purchase line (debit on an asset or cost account) not allocated to a
     * person, else the booking is refused.
     *
     * @param  Collection<int, \stdClass>  $booked
     *
     * @throws ValidationException
     */
    private function purchaseLine(Collection $booked, int $index, int $requested, AcquisitionReceiptCheckService $check, int $article): \stdClass
    {
        $line = $booked->count() === $requested ? $booked->get($index) : null;
        $usable = $line !== null
            && Money::isPositive((string) $line->debit)
            && ($check->isAsset((string) $line->code) || $check->isCost((string) $line->code))
            && ! DB::table('line_allocations')->where('transaction_line_id', $line->id)->whereNotNull('employee_id')->exists();
        if (! $usable) {
            throw ValidationException::withMessages(["acquisitions.{$article}.line" => __('app.acquisition_line_invalid')]);
        }

        return $line;
    }

    /**
     * Whether a booked purchase is settled as acquisition: recorded with it,
     * none (general costs), open (a purchase nobody decided on yet) or null
     * when the entry is no purchase or the projects module is off.
     *
     * @param  array<string, mixed>  $validated
     */
    private function acquisitionCheck(JournalEntry $entry, array $validated, AcquisitionReceiptCheckService $check, CurrentOrganization $currentOrganization): ?string
    {
        if (! ProjectsModule::enabledFor($currentOrganization->get())) {
            return null;
        }
        if (($validated['acquisitions'] ?? []) !== []) {
            return 'recorded';
        }
        if ($validated['no_acquisition'] ?? false) {
            return 'none';
        }

        return $entry->is_posted && $check->isOpen($currentOrganization->id(), $entry->id, (int) $entry->date->year) ? 'open' : null;
    }

    /**
     * Amend posted journal entry
     *
     * Changes a posted journal entry in place while its period is open and
     * the organization allows it. The previous state is kept as a revision.
     * Requires `If-Match` with the entry's current `revision` and an
     * `Idempotency-Key`. Drafts are not changed through this endpoint.
     *
     * @urlParam journalEntry string required The journal entry UUID. Example: 9c8f1b2a-3d4e-5f67-8901-abcdef123456
     */
    public function update(
        UpdateJournalEntryApiRequest $request,
        JournalEntry $journalEntry,
        CurrentOrganization $currentOrganization,
        JournalEntryApiMapper $mapper,
        AmendPostedJournalEntryAction $amend,
        ApiIdempotencyService $idempotency,
    ): JsonResponse {
        $this->ensureOrganization($journalEntry, $currentOrganization->id());

        $expectedRevision = $this->expectedRevision($request);
        if ($expectedRevision === null) {
            return $this->revisionRequired();
        }

        if ($refusal = $this->refuseUnauthorizedAllocations($request)) {
            return $refusal;
        }

        return $this->executeMutation(
            $request,
            $currentOrganization->id(),
            null,
            $idempotency,
            function () use ($request, $journalEntry, $currentOrganization, $mapper, $amend, $expectedRevision): JsonResponse {
                if (! $journalEntry->is_posted) {
                    throw new JournalEntryNotEditableException(JournalEntryEditState::Draft);
                }

                $validated = $request->validated();
                $data = $mapper->toData($validated, $currentOrganization->id(), $this->mayAllocate($request));

                $entry = $amend->execute($journalEntry, $data, new JournalEntryChangeContext(
                    expectedRevision: $expectedRevision,
                    source: JournalCorrectionSource::Api,
                    userId: $request->user()?->id,
                    reason: $validated['reason'] ?? null,
                    tokenId: $this->tokenId($request),
                    idempotencyKey: $this->idempotencyKey($request),
                    acknowledgeBankAmountChange: (bool) ($validated['acknowledge_bank_amount_change'] ?? false),
                ));

                return (new JournalEntryResource($entry->load($this->lineRelations())))
                    ->response()
                    ->setStatusCode(200);
            },
        );
    }

    /**
     * Post journal entry
     *
     * Posts a draft journal entry to the accounting ledger.
     *
     * @urlParam journalEntry string required The journal entry UUID. Example: 9c8f1b2a-3d4e-5f67-8901-abcdef123456
     */
    public function post(
        Request $request,
        JournalEntry $journalEntry,
        CurrentOrganization $currentOrganization,
        LedgerService $ledger,
        ApiIdempotencyService $idempotency,
    ): JsonResponse {
        $this->ensureOrganization($journalEntry, $currentOrganization->id());

        if ($journalEntry->is_posted) {
            $this->authorize('view', $journalEntry);
        } else {
            $this->authorize('post', $journalEntry);
        }

        return $this->executeMutation(
            $request,
            $currentOrganization->id(),
            (string) $journalEntry->reference,
            $idempotency,
            function () use ($journalEntry, $ledger): JsonResponse {
                if ($journalEntry->is_posted) {
                    throw new AlreadyPostedException('Journal entry is already posted.');
                }

                $entry = $ledger->postDraft($journalEntry);

                return (new JournalEntryResource($entry->load($this->lineRelations())))
                    ->response()
                    ->setStatusCode(200);
            },
        );
    }

    /**
     * Reverse journal entry
     *
     * Creates a reversing journal entry for a posted journal entry.
     *
     * @urlParam journalEntry string required The journal entry UUID. Example: 9c8f1b2a-3d4e-5f67-8901-abcdef123456
     */
    public function reverse(
        JournalEntryActionApiRequest $request,
        JournalEntry $journalEntry,
        CurrentOrganization $currentOrganization,
        LedgerService $ledger,
        ApiIdempotencyService $idempotency,
    ): JsonResponse {
        $this->ensureOrganization($journalEntry, $currentOrganization->id());
        $this->authorize('reverse', $journalEntry);

        return $this->executeMutation(
            $request,
            $currentOrganization->id(),
            'REV-'.(string) $journalEntry->reference,
            $idempotency,
            function () use ($request, $journalEntry, $ledger): JsonResponse {
                $entry = $ledger->reverseEntry(
                    $journalEntry->load($this->lineRelations()),
                    $request->validated()['description'] ?? null,
                    'api',
                );

                return (new JournalEntryResource($entry->load($this->lineRelations())))
                    ->response()
                    ->setStatusCode(200);
            },
        );
    }

    /**
     * Delete journal entry
     *
     * Permanently deletes a draft journal entry. A posted entry can be
     * deleted too while its period is open and the organization allows it;
     * that needs `If-Match` with its `revision`, and its last state is kept
     * as a revision.
     *
     * @urlParam journalEntry string required The journal entry UUID. Example: 9c8f1b2a-3d4e-5f67-8901-abcdef123456
     */
    public function destroy(
        Request $request,
        JournalEntry $journalEntry,
        CurrentOrganization $currentOrganization,
        LedgerService $ledger,
        ApiIdempotencyService $idempotency,
        DeletePostedJournalEntryAction $deletePosted,
    ): JsonResponse {
        $this->ensureOrganization($journalEntry, $currentOrganization->id());

        if (! $journalEntry->is_posted) {
            $this->authorize('delete', $journalEntry);

            return $this->executeMutation(
                $request,
                $currentOrganization->id(),
                'DELETE-'.(string) $journalEntry->id,
                $idempotency,
                function () use ($journalEntry, $ledger): JsonResponse {
                    $ledger->deleteDraft($journalEntry);

                    return response()->json(null, 204);
                },
            );
        }

        $this->authorize('attemptAmend', $journalEntry);

        $expectedRevision = $this->expectedRevision($request);
        if ($expectedRevision === null) {
            return $this->revisionRequired();
        }

        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:1000']])['reason'] ?? null;

        return $this->executeMutation(
            $request,
            $currentOrganization->id(),
            null,
            $idempotency,
            function () use ($request, $journalEntry, $deletePosted, $expectedRevision, $reason): JsonResponse {
                $deletePosted->execute($journalEntry, new JournalEntryChangeContext(
                    expectedRevision: $expectedRevision,
                    source: JournalCorrectionSource::Api,
                    userId: $request->user()?->id,
                    reason: $reason,
                    tokenId: $this->tokenId($request),
                    idempotencyKey: $this->idempotencyKey($request),
                ));

                return response()->json(null, 204);
            },
        );
    }

    /**
     * @param  Closure(): JsonResponse  $operation
     */
    private function executeMutation(
        Request $request,
        string $organizationId,
        ?string $fallbackReference,
        ApiIdempotencyService $idempotency,
        Closure $operation,
    ): JsonResponse {
        $reservation = null;

        try {
            $reservation = $idempotency->reserve($request, $organizationId, $fallbackReference);

            if ($reservation === null) {
                return response()->json([
                    'message' => 'An Idempotency-Key or reference is required for mutations.',
                    'code' => 'idempotency_key_required',
                ], 422);
            }

            if ($reservation->replay) {
                return $idempotency->replay($reservation);
            }

            $response = $operation();
            $idempotency->complete($reservation, $response);

            return $response;
        } catch (\DomainException $exception) {
            $this->releaseReservation($reservation, $idempotency);

            return $this->domainError($exception);
        } catch (ValidationException $exception) {
            // Spec 015: an article that would lose its line refuses the change.
            $this->releaseReservation($reservation, $idempotency);

            throw $exception;
        }
    }

    /**
     * The revision the client based its change on, from `If-Match`.
     * Accepts `3`, `"3"` and `W/"3"`.
     */
    private function expectedRevision(Request $request): ?int
    {
        $header = trim((string) $request->header('If-Match'));
        $value = trim(preg_replace('/^W\//', '', $header) ?? '', '"');

        return ctype_digit($value) ? (int) $value : null;
    }

    private function revisionRequired(): JsonResponse
    {
        return response()->json([
            'message' => 'Send the entry\'s current revision in the If-Match header.',
            'code' => 'revision_required',
        ], 428);
    }

    private function tokenId(Request $request): ?int
    {
        $token = $request->user()?->currentAccessToken();

        return is_object($token) && isset($token->id) ? (int) $token->id : null;
    }

    private function idempotencyKey(Request $request): ?string
    {
        $key = trim((string) $request->header('Idempotency-Key'));

        return $key === '' ? null : $key;
    }

    /**
     * Line relations to answer with; allocations only where projects are
     * switched on (spec 009), so other organizations see no change.
     *
     * @return array<int, string>
     */
    private function lineRelations(): array
    {
        $org = app(CurrentOrganization::class);

        return $org->isBound()
            && ProjectsModule::enabledFor($org->get())
            && (request()->user()?->can('viewAny', Project::class) ?? false)
            ? ['lines.account', 'lines.allocations.project:id,code']
            : ['lines.account'];
    }

    private function mayAllocate(Request $request): bool
    {
        $org = app(CurrentOrganization::class);

        return $org->isBound()
            && ProjectsModule::enabledFor($org->get())
            && ($request->user()?->can('allocate', Project::class) ?? false);
    }

    /**
     * Allocations sent by a token that may not set them are refused rather
     * than dropped, so a client never believes they were stored (spec 009).
     */
    private function refuseUnauthorizedAllocations(Request $request): ?JsonResponse
    {
        $org = app(CurrentOrganization::class);
        if (! $org->isBound() || ! ProjectsModule::enabledFor($org->get()) || $this->mayAllocate($request)) {
            return null;
        }

        foreach ((array) $request->input('lines', []) as $line) {
            if (is_array($line) && isset($line['allocations'])) {
                return response()->json([
                    'message' => 'This token may not set project allocations (projects.allocate).',
                    'code' => 'allocations_forbidden',
                ], 403);
            }
        }

        return null;
    }

    private function ensureOrganization(JournalEntry $journalEntry, string $organizationId): void
    {
        abort_unless($journalEntry->organization_id === $organizationId, 404);
    }

    private function releaseReservation(
        ?ApiIdempotencyReservation $reservation,
        ApiIdempotencyService $idempotency,
    ): void {
        if ($reservation !== null && ! $reservation->replay) {
            $idempotency->release($reservation);
        }
    }

    private function domainError(\DomainException $exception): JsonResponse
    {
        $code = match (true) {
            $exception instanceof ApiIdempotencyConflictException => 'idempotency_conflict',
            $exception instanceof StaleJournalEntryRevisionException => 'stale_revision',
            $exception instanceof JournalEntryNotEditableException => 'entry_not_editable',
            $exception instanceof BankAmountChangeUnacknowledgedException => 'bank_amount_change_unacknowledged',
            $exception instanceof AlreadyPostedException => 'concurrent_transition',
            $exception instanceof DuplicateReferenceException => 'duplicate_reference',
            $exception instanceof FiscalYearClosedException => 'fiscal_year_closed',
            $exception instanceof InvalidEntryDataException => 'invalid_entry_data',
            $exception instanceof UnbalancedEntryException => 'journal_entry_unbalanced',
            $exception instanceof UnknownVatCodeException => 'unknown_vat_code',
            default => 'domain_error',
        };

        $message = match ($code) {
            'idempotency_conflict' => $exception->getMessage(),
            'duplicate_reference' => 'The accounting reference is already in use.',
            'journal_entry_unbalanced' => 'The journal entry is not balanced.',
            default => $exception->getMessage(),
        };

        $body = ['message' => $message, 'code' => $code];

        if ($exception instanceof JournalEntryNotEditableException) {
            $body['edit_state'] = $exception->state->value;
            if ($exception->targetDate !== null) {
                $body['target_date'] = $exception->targetDate;
            }
        }

        if ($exception instanceof StaleJournalEntryRevisionException) {
            $body['current_revision'] = $exception->currentRevision;
        }

        return response()->json(
            $body,
            in_array($code, ['duplicate_reference', 'idempotency_conflict', 'concurrent_transition', 'stale_revision'], true) ? 409 : 422,
        );
    }
}
