<?php

namespace App\Domains\Projects\Controllers;

use App\Domains\Organizations\Services\CurrentOrganization;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Services\PurchaseCarrierService;
use App\Domains\Projects\Support\Carrier;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Who bears a purchase (spec 014): set or move the carrier of purchases,
 * with what they had before for undo.
 */
class PurchaseCarrierController extends Controller
{
    public function store(Request $request, PurchaseCarrierService $carriers, CurrentOrganization $currentOrg): RedirectResponse
    {
        $this->authorize('allocate', Project::class);
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.journal_entry_id' => ['required', 'uuid', 'distinct'],
            'items.*.carrier' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail): void {
                $carrier = is_string($value) ? Carrier::parse($value) : null;
                if ($carrier === null || $carrier->is(Carrier::SPLIT)) {
                    $fail(__('app.purchase_carrier_invalid', ['entry' => '']));
                }
            }],
        ]);

        $targets = [];
        foreach ($validated['items'] as $item) {
            $targets[(string) $item['journal_entry_id']] = Carrier::parse((string) $item['carrier']);
        }

        // A person, an asset or an article taken back: that is managing
        // acquisitions, not only allocating.
        $rows = collect($carriers->purchases($currentOrg->id(), '', '', array_keys($targets)))->keyBy('journal_entry_id');
        $touchesArticles = collect($targets)->contains(fn (?Carrier $target, string $id) => $target?->is(Carrier::PERSON)
            || ($rows[$id]['has_assets'] ?? false)
            || ($rows[$id]['acquisition_id'] ?? null) !== null);
        if ($touchesArticles) {
            $this->authorize('create', Project::class);
        }

        $previous = $carriers->assign($currentOrg->id(), $targets, $request->user()?->id);

        return back()
            ->with('success', __('app.purchase_carriers_done', ['count' => count($previous)]))
            ->with('purchase_undo', $previous);
    }
}
