<?php

namespace App\Http\Middleware\Api;

use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Api\Exceptions\ApiIdempotencyConflictException;
use App\Domains\Api\Models\PersonalAccessToken;
use App\Domains\Api\Services\ApiIdempotencyService;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Models\InvoicePayment;
use App\Domains\Organizations\Services\CurrentOrganization;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class HandleApiIdempotency
{
    public function __construct(
        private ApiIdempotencyService $idempotency,
        private CurrentOrganization $currentOrganization,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)
            || $this->isHandledByDomainController($request)) {
            return $next($request);
        }

        if (! $this->currentOrganization->isBound()) {
            return $next($request);
        }

        $startedAt = microtime(true);
        try {
            $reservation = $this->idempotency->reserve(
                $request,
                $this->currentOrganization->id(),
                $this->fallbackReference($request),
            );
        } catch (ApiIdempotencyConflictException $exception) {
            $this->logOutcome($request, 409, false, $startedAt);

            return response()->json([
                'message' => $exception->getMessage(),
                'code' => 'idempotency_conflict',
            ], 409);
        }

        if ($reservation === null) {
            return $next($request);
        }

        if ($reservation->replay) {
            $this->authorizeDocumentReplay($request);
            $this->logOutcome($request, $reservation->record->response_status ?? 200, true, $startedAt);

            return $this->idempotency->replay($reservation);
        }

        try {
            $response = $next($request);

            if ($response instanceof JsonResponse && $response->getStatusCode() < 400) {
                $this->idempotency->complete($reservation, $response);
            } else {
                $this->idempotency->release($reservation);
            }
            $this->logOutcome($request, $response->getStatusCode(), false, $startedAt);

            return $response;
        } catch (Throwable $exception) {
            $this->idempotency->release($reservation);
            $this->logOutcome($request, 500, false, $startedAt);

            throw $exception;
        }
    }

    private function authorizeDocumentReplay(Request $request): void
    {
        if ($request->routeIs('api.contacts.store', 'api.customers.store', 'api.invoices.store')) {
            Gate::authorize('create', $request->routeIs('api.invoices.store') ? Invoice::class : Contact::class);
        } elseif ($request->routeIs('api.contacts.update', 'api.customers.update', 'api.invoices.update')) {
            $record = $request->route('contact') ?? $request->route('invoice');
            abort_unless($record instanceof Contact || $record instanceof Invoice, 404);
            Gate::authorize('update', $record);
        }
    }

    /**
     * Routes whose controller reserves and completes idempotency itself,
     * tied to the actual domain result rather than to the HTTP response.
     *
     * The accountant-api prefix is deliberately narrow: only the module's
     * journal-correction routes manage their own reservation (they require
     * the header outright, unlike plain journal-entry actions). A blanket
     * `api.accountant-api.` prefix would silently opt every future module
     * endpoint out of idempotency handling without anything replacing it.
     */
    private function isHandledByDomainController(Request $request): bool
    {
        $routeName = (string) ($request->route()?->getName() ?? '');

        return $request->routeIs('api.contacts.upsert', 'api.customers.upsert', 'api.invoices.upsert')
            || str_starts_with($routeName, 'api.journal-entries.')
            || str_starts_with($routeName, 'api.accountant-api.journal-')
            || $routeName === 'api.journal-entries.store'
            || $routeName === 'api.bank-accounts.import-camt053'
            || in_array($routeName, [
                'api.tokens.store',
                'api.org-tokens.store',
                'api.webhooks.store',
                'api.webhooks.regenerate-secret',
            ], true);
    }

    /**
     * An invoice reverted to draft and finalized again goes through the same
     * calls a second time; those are new requests, not retries. Finalizing
     * opens a new posting after each reversal, every other call acts on the
     * current posting, so a retry within one round still replays.
     */
    private function invoiceRound(Request $request, Invoice $invoice): string
    {
        $reversals = $invoice->ledgerEntries()->where('reference', 'like', 'REV-%')->count();

        if ($request->route()?->getName() === 'api.invoices.finalize') {
            return 'round'.$reversals;
        }

        // Written off, taken back and written off again with the same reason
        // is a second write-off; its entries (WO-, REV-WO-) tell them apart.
        // A plain retry then meets a settled invoice and is refused.
        if ($request->route()?->getName() === 'api.invoices.write-off') {
            $writeOffs = JournalEntry::query()
                ->where('organization_id', $invoice->organization_id)
                ->where(fn ($q) => $q->where('reference', 'like', 'WO-'.addcslashes((string) $invoice->number, '%_\\').'-%')
                    ->orWhere('reference', 'like', 'REV-WO-'.addcslashes((string) $invoice->number, '%_\\').'-%'))
                ->count();

            return 'round'.($invoice->ledgerEntries()->count() - $reversals).':wo'.$writeOffs;
        }

        return 'round'.($invoice->ledgerEntries()->count() - $reversals);
    }

    private function fallbackReference(Request $request): string
    {
        foreach (['reference', 'number', 'external_reference'] as $field) {
            $value = $request->input($field);
            if (is_scalar($value) && (string) $value !== '') {
                return (string) $value;
            }
        }

        // The object alone would make a second, different change to it (a new
        // payment date, another receipt) look like a retry; the content
        // tells them apart, an exact retry still replays.
        $content = 'payload:'.hash('sha256', $request->getContent());
        foreach ($request->allFiles() as $file) {
            if (is_array($file)) {
                continue;
            }

            $contents = file_get_contents($file->getRealPath());
            if ($contents !== false) {
                $content = 'file:'.hash('sha256', $contents);

                break;
            }
        }

        // A payment of the invoice belongs to the key too: removing or
        // redating two payments the same way are two changes, not a retry.
        $payment = collect($request->route()?->parameters() ?? [])->first(fn ($p) => $p instanceof InvoicePayment);
        if ($payment instanceof InvoicePayment) {
            $content = $payment->id.':'.$content;
        }

        foreach ($request->route()?->parameters() ?? [] as $parameter) {
            if ($parameter instanceof Invoice) {
                return $parameter->id.':'.$this->invoiceRound($request, $parameter).':'.$content;
            }

            if (is_object($parameter) && isset($parameter->id)) {
                return $parameter->id.':'.$content;
            }
        }

        return $content;
    }

    private function logOutcome(Request $request, int $status, bool $replayed, float $startedAt): void
    {
        $token = $request->user()?->currentAccessToken();

        $tokenType = $token instanceof PersonalAccessToken ? $token->type->value : null;

        Log::channel('security')->info('API mutation completed', [
            'organization_id' => $this->currentOrganization->id(),
            'route' => $request->route()?->getName(),
            'method' => $request->method(),
            'token_type' => $tokenType,
            'status' => $status,
            'replayed' => $replayed,
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);
    }
}
