<?php

namespace Tests\Feature\Projects;

use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\TransactionLine;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Projects\DTOs\LineAllocationData;
use App\Domains\Projects\Models\AcquisitionSkip;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Services\AcquisitionService;
use App\Domains\Projects\Services\PurchaseCarrierService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\BuildsPostedJournalEntries;
use Tests\Traits\BuildsProjects;
use Tests\Traits\BuildsPurchases;
use Tests\Traits\WithAuthenticatedOrganization;

/**
 * Spec 015: each purchase line of a receipt is a row with its own carrier.
 */
class PurchaseLinesTest extends TestCase
{
    use BuildsPostedJournalEntries, BuildsProjects, BuildsPurchases, RefreshDatabase, WithAuthenticatedOrganization;

    private Account $material;

    private Employee $anna;

    private Employee $ben;

    private Project $job;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();
        $this->setUpPurchases();
        $this->material = $this->makeAccount('4010', 'Material', AccountType::Expense);
        $this->anna = $this->person('Anna', 'Alpha');
        $this->ben = $this->person('Ben', 'Beta');
        $this->job = $this->makeProject('P26-01');
        $this->owner($this->anna, $this->job);
        $this->owner($this->ben, $this->job);
    }

    public function test_each_purchase_line_is_a_row(): void
    {
        $this->collective();

        $rows = $this->rows();

        $this->assertSame(['1500', '4010', '6500'], array_column($rows, 'account'));
        $this->assertSame(['1200.00', '80.00', '20.00'], array_column($rows, 'net'));
        $this->assertSame('1404.53', array_reduce(array_column($rows, 'line_gross'), fn (string $s, string $g) => bcadd($s, $g, 2), '0.00'));
        $this->assertSame([3, 3, 3], array_column($rows, 'lines'));
        $this->assertSame(['open', 'open', 'open'], array_column($rows, 'carrier'));
        $this->assertSame(['Device', 'Cables', 'Paper'], array_column($rows, 'line_text'));
        $this->assertSame(['1300.00', '1404.53'], [$rows[0]['receipt_net'], $rows[0]['gross']]);
    }

    public function test_each_line_has_its_own_carrier(): void
    {
        [$device, , $paper] = $this->collective(materialToJob: true);
        $this->article($device, [$this->anna], '1200.00');
        AcquisitionSkip::create(['organization_id' => $this->organization->id, 'journal_entry_id' => $paper->journal_entry_id, 'transaction_line_id' => $paper->id]);

        $this->assertSame(['person:'.$this->anna->id, 'job:'.$this->job->id, 'general'], array_column($this->rows(), 'carrier'));
        $overview = app(PurchaseCarrierService::class)->overview($this->organization->id, 2026);
        $this->assertCount(3, $overview['groups']);
        $this->assertSame([], $overview['open']);
        $this->assertSame(['1300.00', '80.00', '1200.00', '20.00', '0.00'], [
            $overview['control']['total'], $overview['control']['job'], $overview['control']['person'], $overview['control']['general'], $overview['control']['difference'],
        ]);
        $this->assertTrue(collect($overview['groups'])->flatMap(fn (array $g) => collect($g['accounts'])->flatMap(fn (array $a) => $a['rows']))->every(fn (array $r) => $r['partial'] === true));
    }

    public function test_an_old_article_on_a_receipt_with_several_lines_locks_them(): void
    {
        [$device] = $this->collective();
        $this->article(null, [$this->anna], '1200.00', $device->journal_entry_id);

        $rows = $this->rows();

        $this->assertSame(['legacy', 'legacy', 'legacy'], array_column($rows, 'lock'));
        $this->assertSame(array_fill(0, 3, 'person:'.$this->anna->id), array_column($rows, 'carrier'));
    }

    public function test_a_receipt_confirmed_as_a_whole_is_general_on_every_cost_line(): void
    {
        [$device] = $this->collective();
        AcquisitionSkip::create(['organization_id' => $this->organization->id, 'journal_entry_id' => $device->journal_entry_id]);

        $this->assertSame(['open', 'general', 'general'], array_column($this->rows(), 'carrier'));
    }

    public function test_a_receipt_with_one_line_is_as_before(): void
    {
        $entry = $this->purchase('ONE', 'Licence', $this->software, '50.00', '4.05');

        $rows = $this->rows();

        $this->assertCount(1, $rows);
        $this->assertSame([$entry->id, '50.00', '54.05', '54.05', 1, null], [$rows[0]['journal_entry_id'], $rows[0]['net'], $rows[0]['line_gross'], $rows[0]['gross'], $rows[0]['lines'], $rows[0]['line_text']]);
    }

    /**
     * Device 1200 on assets, cables 80 on material, paper 20 on office, with
     * 8.1 % VAT, paid 1404.53.
     *
     * @return list<TransactionLine> the three purchase lines
     */
    private function collective(bool $materialToJob = false): array
    {
        $entry = $this->book('COLL', 'Collective order', [
            new JournalLineData(accountId: (string) $this->inventory->id, debit: '1200.00', credit: '0', description: 'Device'),
            new JournalLineData(accountId: (string) $this->material->id, debit: '80.00', credit: '0', description: 'Cables', allocations: $materialToJob ? [new LineAllocationData(projectId: $this->job->id, employeeId: null)] : null),
            new JournalLineData(accountId: (string) $this->otherExpense->id, debit: '20.00', credit: '0', description: 'Paper'),
            $this->line($this->inputVat, '104.53', '0'),
            $this->line($this->bank, '0', '1404.53'),
        ]);

        return TransactionLine::query()->where('journal_entry_id', $entry->id)->whereIn('account_id', [$this->inventory->id, $this->material->id, $this->otherExpense->id])->orderBy('id')->get()->all();
    }

    /** @param  list<Employee>  $people */
    private function article(?TransactionLine $line, array $people, string $net, ?string $entryId = null): void
    {
        $share = bcdiv('100', (string) count($people), 4);
        app(AcquisitionService::class)->save(null, $this->organization->id, [
            'item' => 'Article', 'purchased_on' => '2026-10-01', 'quantity' => '1', 'unit_price' => $net, 'net_amount' => $net,
            'journal_entry_id' => $line?->journal_entry_id ?? $entryId, 'transaction_line_id' => $line?->id,
        ], array_map(fn (Employee $e) => ['employee_id' => $e->id, 'share' => $share], $people));
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return app(PurchaseCarrierService::class)->purchases($this->organization->id, '2026-01-01', '2026-12-31');
    }
}
