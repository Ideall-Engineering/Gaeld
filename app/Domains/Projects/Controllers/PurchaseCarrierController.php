<?php

namespace App\Domains\Projects\Controllers;

use App\Domains\Organizations\Services\CurrentOrganization;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Services\PurchaseCarrierService;
use App\Domains\Projects\Support\Carrier;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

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
            'items.*.journal_entry_id' => ['required', 'uuid'],
            'items.*.line_id' => ['nullable', 'integer', 'min:1'],
            'items.*.carrier' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail): void {
                $carrier = is_string($value) ? Carrier::parse($value) : null;
                if ($carrier === null || $carrier->is(Carrier::SPLIT)) {
                    $fail(__('app.purchase_carrier_invalid', ['entry' => '']));
                }
            }],
        ]);

        $targets = [];
        $seen = [];
        foreach ($validated['items'] as $item) {
            $key = $item['journal_entry_id'].'#'.($item['line_id'] ?? '*');
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(['items' => __('app.purchase_carrier_invalid', ['entry' => ''])]);
            }
            $seen[$key] = true;
            $targets[] = [
                'journal_entry_id' => (string) $item['journal_entry_id'],
                'line_id' => isset($item['line_id']) ? (int) $item['line_id'] : null,
                'carrier' => Carrier::parse((string) $item['carrier']),
            ];
        }

        // A person, an asset or an article taken back: that is managing
        // acquisitions, not only allocating.
        $rows = collect($carriers->purchases($currentOrg->id(), '', '', array_values(array_unique(array_column($targets, 'journal_entry_id')))));
        $touchesArticles = collect($targets)->contains(function (array $target) use ($rows): bool {
            $concerned = $rows->where('journal_entry_id', $target['journal_entry_id'])
                ->when($target['line_id'] !== null, fn ($r) => $r->where('transaction_line_id', $target['line_id']));

            return $target['carrier']?->is(Carrier::PERSON) === true
                || $concerned->contains(fn (array $row) => $row['has_assets'] || $row['acquisition_id'] !== null);
        });
        if ($touchesArticles) {
            $this->authorize('create', Project::class);
        }

        $previous = $carriers->assign($currentOrg->id(), $targets, $request->user()?->id);

        return back()
            ->with('success', __('app.purchase_carriers_done', ['count' => count($previous)]))
            ->with('purchase_undo', $previous);
    }
}
