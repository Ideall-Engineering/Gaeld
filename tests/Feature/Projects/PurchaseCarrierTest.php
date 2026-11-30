<?php

namespace Tests\Feature\Projects;

use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Services\LedgerService;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Projects\DTOs\LineAllocationData;
use App\Domains\Projects\Models\Acquisition;
use App\Domains\Projects\Models\AcquisitionSkip;
use App\Domains\Projects\Services\AcquisitionReceiptCheckService;
use App\Domains\Projects\Services\AcquisitionService;
use App\Domains\Projects\Services\PurchaseCarrierService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\BuildsPostedJournalEntries;
use Tests\Traits\BuildsProjects;
use Tests\Traits\BuildsPurchases;
use Tests\Traits\WithAuthenticatedOrganization;

/**
 * Every purchase of a year has one carrier (spec 014): open, a job, a
 * person, everyone, or split; listed by carrier with a control sum.
 */
class PurchaseCarrierTest extends TestCase
{
    use BuildsPostedJournalEntries, BuildsProjects, BuildsPurchases, RefreshDatabase, WithAuthenticatedOrganization;

    private Employee $anna;

    private Employee $ben;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();
        $this->setUpPurchases();
        $this->anna = $this->person('Anna', 'Alpha');
        $this->ben = $this->person('Ben', 'Beta');
    }

    public function test_each_purchase_has_one_carrier(): void
    {
        $refs = $this->sixPurchases();

        // Same day: by reference.
        $carriers = collect($this->purchases())->pluck('carrier', 'reference')->all();

        $this->assertSame([
            'ASSET' => 'general',
            'GENERAL' => 'general',
            'JOB' => 'job:'.$refs['job'],
            'OPEN' => 'open',
            'PERSON' => 'person:'.$this->anna->id,
            'SPLIT' => 'split',
        ], $carriers);
    }

    public function test_a_reversed_purchase_is_no_purchase(): void
    {
        $entry = $this->purchase('GONE', 'Booked twice', $this->software, '40.00');
        app(LedgerService::class)->reverseEntry($entry);

        $this->assertSame([], $this->purchases());
        $this->assertSame([], app(AcquisitionReceiptCheckService::class)->unassigned($this->organization->id, 2026));
    }

    public function test_a_skipped_receipt_on_an_asset_account_is_open(): void
    {
        $entry = $this->purchase('DESK', 'Desk', $this->inventory, '800.00', '64.80');
        AcquisitionSkip::create(['organization_id' => $this->organization->id, 'journal_entry_id' => $entry->id]);

        $row = $this->purchases()[0];

        $this->assertSame('open', $row['carrier']);
        $this->assertTrue($row['has_assets']);
    }

    public function test_locks(): void
    {
        $returned = $this->purchase('RET', 'Two cables', $this->software, '20.00');
        $cables = $this->acquire($returned->id, [$this->anna], '20.00', quantity: '2');
        app(AcquisitionService::class)->returnPart($cables, '1', null);
        $two = $this->purchase('TWO', 'Mouse and pad', $this->software, '30.00');
        $this->acquire($two->id, [$this->anna], '20.00');
        $this->acquire($two->id, [$this->anna], '10.00');

        $rows = collect($this->purchases())->keyBy('reference');

        $this->assertSame('returned', $rows['RET']['lock']);
        $this->assertSame('person:'.$this->anna->id, $rows['RET']['carrier']);
        $this->assertSame('articles', $rows['TWO']['lock']);
        $this->assertNull(collect($this->purchases())->firstWhere('reference', 'TWO')['acquisition_id']);
    }

    public function test_the_control_adds_up(): void
    {
        $refs = $this->sixPurchases();

        $overview = app(PurchaseCarrierService::class)->overview($this->organization->id, 2026);

        $this->assertSame(['OPEN'], array_column($overview['open'], 'reference'));
        $this->assertSame([
            'total' => '1470.00', 'job' => '50.00', 'person' => '60.00', 'general' => '1270.00', 'open' => '10.00', 'split' => '80.00', 'difference' => '0.00',
        ], $overview['control']);
        $groups = collect($overview['groups'])->keyBy('carrier');
        $this->assertSame(['job:'.$refs['job'], 'person:'.$this->anna->id, 'general', 'split'], $groups->keys()->all());
        $this->assertSame([2, '1270.00'], [$groups['general']['count'], $groups['general']['total']]);
        $this->assertSame('P26-01 Project P26-01', $groups['job:'.$refs['job']]['label']);
        $this->assertSame('Anna Alpha', $groups['person:'.$this->anna->id]['label']);
    }

    public function test_each_carrier_lists_its_purchases_by_account(): void
    {
        $this->sixPurchases();
        $this->book('MIXED', 'Paper and a licence', [
            $this->line($this->otherExpense, '20.00', '0'),
            $this->line($this->software, '15.00', '0'),
            $this->line($this->bank, '0', '35.00'),
        ]);
        AcquisitionSkip::create(['organization_id' => $this->organization->id, 'journal_entry_id' => JournalEntry::query()->where('reference', 'MIXED')->value('id')]);

        $general = collect(app(PurchaseCarrierService::class)->overview($this->organization->id, 2026)['groups'])->firstWhere('carrier', 'general');

        // By account number; a receipt on two accounts shows its part on each.
        $this->assertSame([
            ['1500', 'Equipment', 1, '1200.00'],
            ['6034', 'Software', 2, '85.00'],
            ['6500', 'Office', 1, '20.00'],
        ], array_map(fn (array $a) => [$a['code'], $a['name'], $a['count'], $a['total']], $general['accounts']));
        $software = collect($general['accounts'])->firstWhere('code', '6034');
        $this->assertSame([['GENERAL', '70.00', false], ['MIXED', '15.00', true]], array_map(fn (array $r) => [$r['reference'], $r['part'], $r['partial']], $software['rows']));
        $this->assertSame($general['total'], array_reduce($general['accounts'], fn (string $sum, array $a) => bcadd($sum, $a['total'], 2), '0.00'));
    }

    /**
     * Open 10, job 50, person 60, general 70, general asset 1200, split 80.
     *
     * @return array{job: int}
     */
    private function sixPurchases(): array
    {
        $job = $this->makeProject('P26-01');
        $other = $this->makeProject('P26-02');
        $this->owner($this->anna, $job);
        $this->owner($this->ben, $job);

        $this->purchase('OPEN', 'Licence', $this->software, '10.00');
        $this->book('JOB', 'Material for the job', [
            new JournalLineData(accountId: (string) $this->software->id, debit: '50.00', credit: '0', allocations: [new LineAllocationData(projectId: $job->id, employeeId: null)]),
            $this->line($this->bank, '0', '50.00'),
        ]);
        $person = $this->purchase('PERSON', 'Headset', $this->software, '60.00');
        $this->acquire($person->id, [$this->anna], '60.00');
        $general = $this->purchase('GENERAL', 'Domain', $this->software, '70.00');
        AcquisitionSkip::create(['organization_id' => $this->organization->id, 'journal_entry_id' => $general->id]);
        $asset = $this->purchase('ASSET', 'Printer', $this->inventory, '1200.00', '97.20');
        $this->acquire($asset->id, [$this->anna, $this->ben], '1200.00');
        // One line shared by two jobs: split, changed on the entry (spec 015:
        // two lines at two jobs are two rows, each at its job).
        $this->book('SPLIT', 'Material for two jobs', [
            new JournalLineData(accountId: (string) $this->software->id, debit: '80.00', credit: '0', allocations: [
                new LineAllocationData(projectId: $job->id, employeeId: null, share: '37.5'),
                new LineAllocationData(projectId: $other->id, employeeId: null, share: '62.5'),
            ]),
            $this->line($this->bank, '0', '80.00'),
        ]);

        return ['job' => $job->id];
    }

    /** @param  list<Employee>  $people */
    private function acquire(string $entryId, array $people, string $net, string $quantity = '1'): Acquisition
    {
        $share = bcdiv('100', (string) count($people), 4);

        return app(AcquisitionService::class)->save(null, $this->organization->id, [
            'item' => 'Article', 'purchased_on' => '2026-10-01', 'quantity' => $quantity,
            'unit_price' => bcdiv($net, $quantity, 2), 'net_amount' => $net, 'journal_entry_id' => $entryId,
        ], array_map(fn (Employee $e) => ['employee_id' => $e->id, 'share' => $share], $people));
    }

    /** @return list<array<string, mixed>> */
    private function purchases(): array
    {
        return app(PurchaseCarrierService::class)->purchases($this->organization->id, '2026-01-01', '2026-12-31');
    }
}
