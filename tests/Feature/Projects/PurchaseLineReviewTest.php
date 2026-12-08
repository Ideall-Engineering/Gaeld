<?php

namespace Tests\Feature\Projects;

use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\TransactionLine;
use App\Domains\Accounting\Services\LedgerService;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Projects\Models\Acquisition;
use App\Domains\Projects\Services\AcquisitionReceiptCheckService;
use App\Domains\Projects\Services\AcquisitionService;
use App\Domains\Projects\Services\AllocationCoverageService;
use App\Domains\Projects\Services\PurchaseCarrierService;
use App\Domains\Projects\Support\Carrier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\BuildsPostedJournalEntries;
use Tests\Traits\BuildsProjects;
use Tests\Traits\BuildsPurchases;
use Tests\Traits\WithAuthenticatedOrganization;

/**
 * Spec 015, final review: paths where per-line decisions met code that still
 * thought in whole receipts.
 */
class PurchaseLineReviewTest extends TestCase
{
    use BuildsPostedJournalEntries, BuildsProjects, BuildsPurchases, RefreshDatabase, WithAuthenticatedOrganization;

    private Account $material;

    private Employee $anna;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();
        $this->setUpPurchases();
        $this->material = $this->makeAccount('4010', 'Material', AccountType::Expense);
        $this->anna = $this->person('Anna', 'Alpha');
    }

    public function test_skipping_a_receipt_with_one_line_skip_skips_the_rest(): void
    {
        $entry = $this->twoCostLines();
        [$first] = $this->purchaseLines($entry);
        $this->assign($first, Carrier::general());

        app(AcquisitionReceiptCheckService::class)->skip($this->organization->id, [$entry->id]);

        $this->assertSame(['general', 'general'], $this->carriers($entry));
    }

    public function test_a_reversed_receipt_lists_only_its_lines_with_an_article(): void
    {
        $entry = $this->book('COLL', 'Collective order', [
            new JournalLineData(accountId: (string) $this->inventory->id, debit: '1200.00', credit: '0', description: 'Device'),
            new JournalLineData(accountId: (string) $this->material->id, debit: '80.00', credit: '0', description: 'Cables'),
            $this->line($this->bank, '0', '1280.00'),
        ]);
        [$device] = $this->purchaseLines($entry);
        $this->assign($device, Carrier::person($this->anna->id));
        app(LedgerService::class)->reverseEntry($entry->fresh());

        $rows = app(PurchaseCarrierService::class)->purchases($this->organization->id, '', '', [$entry->id]);

        $this->assertSame([$device->id], array_column($rows, 'transaction_line_id'));
    }

    public function test_an_article_moved_to_another_receipt_leaves_its_old_line(): void
    {
        $entry = $this->twoCostLines();
        [$first] = $this->purchaseLines($entry);
        $this->assign($first, Carrier::person($this->anna->id));
        $other = $this->purchase('OTHER', 'Other', $this->software, '30.00');
        $article = Acquisition::query()->sole();

        app(AcquisitionService::class)->save($article, $this->organization->id, [
            'item' => $article->item, 'purchased_on' => '2026-10-01', 'quantity' => '1', 'unit_price' => '30.00', 'net_amount' => '30.00', 'journal_entry_id' => $other->id,
        ], [['employee_id' => $this->anna->id, 'share' => '100']]);

        $this->assertNull($article->fresh()->transaction_line_id);
        $this->assertSame(['open', 'open'], $this->carriers($entry));
    }

    public function test_coverage_counts_a_line_article_on_its_line_only(): void
    {
        $entry = $this->twoCostLines();
        [$first, $second] = $this->purchaseLines($entry);
        $this->assign($first, Carrier::person($this->anna->id));

        $categories = app(AllocationCoverageService::class)->lines($this->organization->id, 2026)->pluck('category', 'id');

        $this->assertSame(AllocationCoverageService::ACQUISITION, $categories[$first->id]);
        $this->assertNotSame(AllocationCoverageService::ACQUISITION, $categories[$second->id]);
    }

    private function twoCostLines(): JournalEntry
    {
        return $this->book('TWO', 'Two things', [
            new JournalLineData(accountId: (string) $this->software->id, debit: '30.00', credit: '0', description: 'Licence'),
            new JournalLineData(accountId: (string) $this->material->id, debit: '20.00', credit: '0', description: 'Cables'),
            $this->line($this->bank, '0', '50.00'),
        ]);
    }

    /** @return list<TransactionLine> */
    private function purchaseLines(JournalEntry $entry): array
    {
        return TransactionLine::query()->where('journal_entry_id', $entry->id)->where('account_id', '!=', $this->bank->id)->orderBy('id')->get()->all();
    }

    private function assign(TransactionLine $line, Carrier $carrier): void
    {
        app(PurchaseCarrierService::class)->assign($this->organization->id, [['journal_entry_id' => $line->journal_entry_id, 'line_id' => $line->id, 'carrier' => $carrier]]);
    }

    /** @return list<string> */
    private function carriers(JournalEntry $entry): array
    {
        return array_column(app(PurchaseCarrierService::class)->purchases($this->organization->id, '', '', [$entry->id]), 'carrier');
    }
}
