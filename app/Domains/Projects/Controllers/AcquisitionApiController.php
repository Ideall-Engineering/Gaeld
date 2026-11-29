<?php

namespace App\Domains\Projects\Controllers;

use App\Domains\Organizations\Services\CurrentOrganization;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Models\PurchaseSuggestion;
use App\Domains\Projects\Queries\ProjectQuery;
use App\Domains\Projects\Requests\AcquisitionRequest;
use App\Domains\Projects\Services\AcquisitionReceiptCheckService;
use App\Domains\Projects\Services\AcquisitionService;
use App\Domains\Projects\Services\PurchaseCarrierService;
use App\Domains\Projects\Services\PurchaseSuggestionService;
use App\Domains\Projects\Support\Carrier;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * JSON API access to articles bought for people (spec 009, stage 4).
 */
class AcquisitionApiController extends Controller
{
    /**
     * List acquisitions
     *
     * The articles of a year with each person's charge and the totals.
     */
    public function index(Request $request, AcquisitionService $acquisitions, CurrentOrganization $currentOrg): JsonResponse
    {
        $this->authorize('viewAny', Project::class);

        $year = (int) $request->validate(['year' => ['required', 'integer', 'between:2000,2100']])['year'];

        return response()->json(['data' => $acquisitions->overview($currentOrg->id(), $year)]);
    }

    /**
     * Create acquisition
     *
     * People are named by employee id with a share in percent adding up to
     * 100; the net amount follows from gross and VAT rate unless given.
     */
    public function store(AcquisitionRequest $request, AcquisitionService $acquisitions, CurrentOrganization $currentOrg): JsonResponse
    {
        $this->authorize('create', Project::class);

        $validated = $request->validated();
        $acquisition = $acquisitions->save(null, $currentOrg->id(), $validated, $validated['people']);

        return response()->json(['data' => [
            'id' => $acquisition->id,
            'item' => $acquisition->item,
            'net_amount' => $acquisition->net_amount,
            'charges' => AcquisitionService::charges($acquisition),
        ]], 201);
    }

    /**
     * List purchases without a decision
     *
     * Booked purchases of a year on asset (15 to 17) or cost accounts (4, 6)
     * not put on a job or person, with no acquisition recorded and not set
     * aside. Record one with journal_entry_id, or set it aside with
     * POST /acquisitions/skips.
     */
    public function unassigned(Request $request, AcquisitionReceiptCheckService $check, CurrentOrganization $currentOrg): JsonResponse
    {
        $this->authorize('viewAny', Project::class);

        $year = (int) $request->validate(['year' => ['required', 'integer', 'between:2000,2100']])['year'];

        $rows = $check->unassigned($currentOrg->id(), $year);
        $suggestions = app(PurchaseSuggestionService::class)->forOpen($currentOrg->id(), $year, $rows);

        return response()->json(['data' => array_map(fn (array $row) => [...$row, 'suggestion' => $suggestions[$row['journal_entry_id']] ?? null], $rows)]);
    }

    /**
     * Suggest who bears a purchase
     *
     * Stores, or replaces, the suggestion for one open purchase: `carrier` is
     * `general`, `job:<id>` or `person:<uuid>`, with a `reason` of up to 200
     * characters. Nothing is allocated; a person confirms it on the page.
     */
    public function suggest(Request $request, string $journalEntry, PurchaseCarrierService $carriers, PurchaseSuggestionService $suggestions, CurrentOrganization $currentOrg): JsonResponse
    {
        $this->authorize('allocate', Project::class);
        $validated = $request->validate([
            'carrier' => ['required', 'string', 'max:60'],
            'reason' => ['required', 'string', 'min:1', 'max:200'],
        ]);
        $carrier = Carrier::parse($validated['carrier']);
        $row = collect($carriers->purchases($currentOrg->id(), '', '', [$journalEntry]))->first();

        if ($row === null || $row['carrier'] !== Carrier::OPEN) {
            throw ValidationException::withMessages(['journal_entry' => __('app.purchase_suggestion_not_open')]);
        }
        if ($carrier === null || ! $suggestions->allows($currentOrg->id(), $row, $carrier)) {
            throw ValidationException::withMessages(['carrier' => __('app.purchase_carrier_invalid', ['entry' => $row['reference'] ?? ''])]);
        }

        $token = $request->user()?->currentAccessToken();
        PurchaseSuggestion::withoutGlobalScopes()->updateOrCreate(
            ['journal_entry_id' => $row['journal_entry_id']],
            [
                'organization_id' => $currentOrg->id(),
                ...PurchaseSuggestion::columnsFor($carrier),
                'reason' => $validated['reason'],
                'author' => mb_substr(is_object($token) && isset($token->name) ? (string) $token->name : (string) $request->user()?->name, 0, 80),
            ],
        );

        return response()->json(['data' => ['journal_entry_id' => $row['journal_entry_id'], 'carrier' => $carrier->value()]]);
    }

    /**
     * Remove a suggestion
     *
     * Removes the stored suggestion of a purchase, if there is one.
     */
    public function forget(string $journalEntry, CurrentOrganization $currentOrg): JsonResponse
    {
        $this->authorize('allocate', Project::class);
        PurchaseSuggestion::withoutGlobalScopes()
            ->where('organization_id', $currentOrg->id())
            ->where('journal_entry_id', $journalEntry)
            ->get()
            ->each->delete();

        return response()->json(['data' => ['journal_entry_id' => $journalEntry]]);
    }

    /**
     * List people
     *
     * Active employees an article can be assigned to.
     */
    public function people(): JsonResponse
    {
        $this->authorize('viewAny', Project::class);

        return response()->json(['data' => ProjectQuery::employeeOptions()->values()]);
    }
}
