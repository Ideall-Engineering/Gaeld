<?php

namespace Tests\Feature\Projects;

use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\TransactionLine;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Projects\DTOs\LineAllocationData;
use App\Domains\Projects\Models\BudgetGroup;
use App\Domains\Projects\Services\AcquisitionService;
use App\Domains\Projects\Services\GeneralCostsService;
use App\Domains\Reporting\Services\DashboardSteeringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\BuildsPostedJournalEntries;
use Tests\Traits\BuildsProjects;
use Tests\Traits\BuildsPurchases;
use Tests\Traits\WithAuthenticatedOrganization;

/**
 * Spec 015: an article that hangs on one purchase line relieves only that
 * line; articles without a line count on the receipt as before.
 */
class GeneralCostsLineTest extends TestCase
{
    use BuildsPostedJournalEntries, BuildsProjects, BuildsPurchases, RefreshDatabase, WithAuthenticatedOrganization;

    private Employee $anna;

    private Employee $ben;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();
        $this->setUpPurchases();
        $office = BudgetGroup::create(['organization_id' => $this->organization->id, 'year' => 2026, 'name' => 'Office', 'kind' => 'running']);
        $office->accounts()->sync([$this->otherExpense->id]);
        $this->anna = $this->person('Anna', 'Alpha');
        $this->ben = $this->person('Ben', 'Beta');
    }

    public function test_a_line_bound_article_relieves_only_its_line(): void
    {
        [$software, $office] = $this->lines($this->book('TWO', 'Two things', [
            $this->line($this->software, '80.00', '0'),
            $this->line($this->otherExpense, '20.00', '0'),
            $this->line($this->bank, '0', '100.00'),
        ]));
        $this->article($office, [$this->anna], '20.00');

        $lines = $this->costs()['lines'];

        $this->assertSame(['0.00', '80.00'], [$lines[$software->id]['at_acquisitions'], $lines[$software->id]['in_block']]);
        $this->assertSame(['20.00', '0.00'], [$lines[$office->id]['at_acquisitions'], $lines[$office->id]['in_block']]);
    }

    public function test_an_asset_article_and_a_person_line_both_count(): void
    {
        [$asset] = $this->lines($this->book('MIX', 'Device and licence', [
            $this->line($this->inventory, '1200.00', '0'),
            new JournalLineData(accountId: (string) $this->software->id, debit: '50.00', credit: '0', allocations: [new LineAllocationData(projectId: null, employeeId: $this->ben->id)]),
            $this->line($this->bank, '0', '1250.00'),
        ]));
        $this->article($asset, [$this->anna], '1200.00');

        $this->assertSame('50.00', $this->costs()['people'][$this->ben->id] ?? null);
        $this->assertSame('1200.00', app(AcquisitionService::class)->chargesByPerson($this->organization->id, '2026-01-01', '2026-12-31')[$this->anna->id] ?? null);
    }

    public function test_a_line_with_an_article_does_not_also_charge_the_person(): void
    {
        [$withArticle] = $this->lines($this->book('BOTH', 'Headset and licence', [
            new JournalLineData(accountId: (string) $this->software->id, debit: '30.00', credit: '0', allocations: [new LineAllocationData(projectId: null, employeeId: $this->anna->id)]),
            new JournalLineData(accountId: (string) $this->otherExpense->id, debit: '15.00', credit: '0', allocations: [new LineAllocationData(projectId: null, employeeId: $this->ben->id)]),
            $this->line($this->bank, '0', '45.00'),
        ]));
        $this->article($withArticle, [$this->anna], '30.00');

        $people = $this->costs()['people'];

        $this->assertArrayNotHasKey($this->anna->id, $people);
        $this->assertSame('15.00', $people[$this->ben->id] ?? null);
    }

    public function test_person_lines_name_the_receipt_by_its_uuid(): void
    {
        $entry = $this->book('LIC', 'Licence', [
            new JournalLineData(accountId: (string) $this->software->id, debit: '25.00', credit: '0', allocations: [new LineAllocationData(projectId: null, employeeId: $this->ben->id)]),
            $this->line($this->bank, '0', '25.00'),
        ]);

        $this->assertSame([
            ['employee_id' => (string) $this->ben->id, 'journal_entry_id' => (string) $entry->id, 'amount' => '25.00'],
        ], $this->costs()['people_lines']);

        // The person page lists the receipt by name, not a broken lookup.
        $costs = app(DashboardSteeringService::class)->forYear($this->organization->id, 2026)['costs'];
        $assigned = array_values(array_filter($costs, fn (array $c) => $c['key'] === 'assigned-'.$entry->id));
        $this->assertCount(1, $assigned);
        $this->assertSame('Licence', $assigned[0]['label']);
        $this->assertSame('25.00', $assigned[0]['parts'][$this->ben->id] ?? null);
    }

    public function test_articles_without_line_count_as_before(): void
    {
        [$software, $office] = $this->lines($this->book('OLD', 'Old receipt', [
            $this->line($this->software, '60.00', '0'),
            new JournalLineData(accountId: (string) $this->otherExpense->id, debit: '40.00', credit: '0', allocations: [new LineAllocationData(projectId: null, employeeId: $this->ben->id)]),
            $this->line($this->bank, '0', '100.00'),
        ]));
        $this->article(null, [$this->anna], '60.00', $software->journal_entry_id);

        $costs = $this->costs();

        // Values of the code before spec 015: the article comes off the first
        // block line, and a receipt with an article charges no person line.
        $this->assertSame([], $costs['people']);
        $this->assertSame(['60.00', '0.00'], [$costs['lines'][$software->id]['at_acquisitions'], $costs['lines'][$software->id]['in_block']]);
        $this->assertSame(['0.00', '40.00', []], [$costs['lines'][$office->id]['at_acquisitions'], $costs['lines'][$office->id]['in_block'], $costs['lines'][$office->id]['at_people']]);
    }

    /** @return list<TransactionLine> the purchase lines, in order */
    private function lines(JournalEntry $entry): array
    {
        return TransactionLine::query()->where('journal_entry_id', $entry->id)->where('debit', '>', 0)
            ->whereHas('account', fn ($q) => $q->where('code', '!=', '1170'))->orderBy('id')->get()->all();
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

    /** @return array<string, mixed> */
    private function costs(): array
    {
        return app(GeneralCostsService::class)->forPeriod($this->organization->id, 2026, '2026-01-01', '2026-12-31');
    }
}
