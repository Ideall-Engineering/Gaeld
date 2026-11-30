<?php

namespace Tests\Feature\Projects;

use App\Domains\Projects\Services\PurchaseCarrierService;
use App\Domains\Projects\Support\Carrier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;
use Tests\Traits\BuildsPostedJournalEntries;
use Tests\Traits\BuildsProjects;
use Tests\Traits\BuildsPurchases;
use Tests\Traits\WithAuthenticatedOrganization;

/**
 * The block "who bears it" on the acquisitions page (spec 014).
 */
class PurchaseCarrierPageTest extends TestCase
{
    use BuildsPostedJournalEntries, BuildsProjects, BuildsPurchases, RefreshDatabase, WithAuthenticatedOrganization;

    public function test_the_page_carries_the_purchases(): void
    {
        $this->setUpOrganization();
        $this->setUpPurchases();
        $anna = $this->person('Anna', 'Alpha');
        $this->purchase('OPEN', 'Domain', $this->software, '20.00');
        $done = $this->purchase('DONE', 'Headset', $this->software, '60.00');
        app(PurchaseCarrierService::class)->assign($this->organization->id, [['journal_entry_id' => $done->id, 'line_id' => null, 'carrier' => Carrier::person($anna->id)]]);

        $this->actAsOrg()->get('/projects/acquisitions?year=2026')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->missing('unassigned')
                ->has('purchases.open', 1)
                ->where('purchases.open.0.reference', 'OPEN')
                ->where('purchases.open.0.suggestion.source', 'block')
                ->where('purchases.open.0.suggestion.carrier', 'general')
                ->has('purchases.groups', 1)
                ->where('purchases.groups.0.carrier', 'person:'.$anna->id)
                ->where('purchases.control.difference', '0.00')
                ->where('can.allocate', true));
    }
}
