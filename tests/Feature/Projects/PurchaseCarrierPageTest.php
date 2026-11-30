<?php

namespace Tests\Feature\Projects;

use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Models\TransactionLine;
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

    public function test_two_lines_of_a_receipt_are_assigned_and_undone_together(): void
    {
        $this->setUpOrganization();
        $this->setUpPurchases();
        $anna = $this->person('Anna', 'Alpha');
        $job = $this->makeProject('P26-01');
        $entry = $this->book('TWO', 'Order', [
            new JournalLineData(accountId: (string) $this->software->id, debit: '30.00', credit: '0', description: 'Headset'),
            new JournalLineData(accountId: (string) $this->otherExpense->id, debit: '20.00', credit: '0', description: 'Cables'),
            $this->line($this->bank, '0', '50.00'),
        ]);
        [$headset, $cables] = TransactionLine::query()->where('journal_entry_id', $entry->id)->where('debit', '>', 0)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

        $response = $this->actAsOrg()->post('/projects/purchases/carriers', ['items' => [
            ['journal_entry_id' => $entry->id, 'line_id' => $headset, 'carrier' => 'person:'.$anna->id],
            ['journal_entry_id' => $entry->id, 'line_id' => $cables, 'carrier' => 'job:'.$job->id],
        ]])->assertSessionHasNoErrors();

        $undo = $response->getSession()->get('purchase_undo');
        $this->assertSame([
            ['journal_entry_id' => $entry->id, 'line_id' => $headset, 'carrier' => 'open'],
            ['journal_entry_id' => $entry->id, 'line_id' => $cables, 'carrier' => 'open'],
        ], $undo);
        $this->assertSame(['person:'.$anna->id, 'job:'.$job->id], $this->carriers($entry->id));

        $this->actAsOrg()->post('/projects/purchases/carriers', ['items' => $undo])->assertSessionHasNoErrors();

        $this->assertSame(['open', 'open'], $this->carriers($entry->id));
    }

    public function test_the_same_line_twice_in_one_batch_is_refused(): void
    {
        $this->setUpOrganization();
        $this->setUpPurchases();
        $entry = $this->purchase('ONE', 'Domain', $this->software, '20.00');
        $line = (int) TransactionLine::query()->where('journal_entry_id', $entry->id)->where('account_id', $this->software->id)->value('id');

        $this->actAsOrg()->post('/projects/purchases/carriers', ['items' => [
            ['journal_entry_id' => $entry->id, 'line_id' => $line, 'carrier' => 'general'],
            ['journal_entry_id' => $entry->id, 'line_id' => $line, 'carrier' => 'general'],
        ]])->assertSessionHasErrors('items');

        $this->assertSame(['open'], $this->carriers($entry->id));
    }

    /** @return list<string> */
    private function carriers(string $entryId): array
    {
        return array_column(app(PurchaseCarrierService::class)->purchases($this->organization->id, '', '', [$entryId]), 'carrier');
    }
}
