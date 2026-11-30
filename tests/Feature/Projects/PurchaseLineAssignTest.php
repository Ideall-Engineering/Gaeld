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
use App\Domains\Projects\Models\BudgetGroup;
use App\Domains\Projects\Models\AcquisitionSkip;
use App\Domains\Projects\Models\LineAllocation;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Services\AcquisitionService;
use App\Domains\Projects\Services\GeneralCostsService;
use App\Domains\Projects\Services\PurchaseCarrierService;
use App\Domains\Projects\Support\Carrier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Tests\Traits\BuildsPostedJournalEntries;
use Tests\Traits\BuildsProjects;
use Tests\Traits\BuildsPurchases;
use Tests\Traits\WithAuthenticatedOrganization;

/**
 * Spec 015: each purchase line of a receipt is assigned and moved on its own.
 */
class PurchaseLineAssignTest extends TestCase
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
        BudgetGroup::query()->sole()->accounts()->attach([$this->material->id, $this->otherExpense->id]);
        $this->anna = $this->person('Anna', 'Alpha');
        $this->ben = $this->person('Ben', 'Beta');
        $this->job = $this->makeProject('P26-01');
        $this->owner($this->anna, $this->job);
        $this->owner($this->ben, $this->job);
    }

    public function test_three_lines_three_carriers(): void
    {
        [$device, $cables, $paper] = $this->collective();

        $previous = $this->assign([
            [$device, Carrier::person($this->anna->id)],
            [$cables, Carrier::job($this->job->id)],
            [$paper, Carrier::general()],
        ]);

        $this->assertCount(3, $previous);
        $article = Acquisition::query()->with('people')->sole();
        $this->assertSame([$device->id, '1200.00', 'Device', [$this->anna->id]], [$article->transaction_line_id, (string) $article->net_amount, $article->item, $article->people->pluck('id')->all()]);
        $this->assertSame([[$cables->id, $this->job->id, '100.0000']], LineAllocation::query()->get()->map(fn ($a) => [(int) $a->transaction_line_id, (int) $a->cost_center_id, (string) $a->share])->all());
        $this->assertSame([$paper->id], AcquisitionSkip::query()->pluck('transaction_line_id')->all());
        $this->assertSame(['person:'.$this->anna->id, 'job:'.$this->job->id, 'general'], array_column($this->rows(), 'carrier'));
        $this->assertSame('0.00', $this->overview()['control']['difference']);
        $costs = app(GeneralCostsService::class)->forPeriod($this->organization->id, 2026, '2026-01-01', '2026-12-31')['lines'];
        $this->assertSame(['80.00', '0.00'], [$costs[$cables->id]['at_jobs'], $costs[$cables->id]['in_block']]);
        $this->assertSame('20.00', $costs[$paper->id]['in_block']);
    }

    public function test_moving_one_line_leaves_the_others(): void
    {
        [$device, $cables, $paper] = $this->collective();
        $this->assign([[$device, Carrier::person($this->anna->id)], [$cables, Carrier::job($this->job->id)], [$paper, Carrier::general()]]);

        $previous = $this->assign([[$device, Carrier::general()]]);

        $this->assertSame([['journal_entry_id' => $device->journal_entry_id, 'line_id' => $device->id, 'carrier' => 'person:'.$this->anna->id]], $previous);
        $article = Acquisition::query()->with('people')->sole();
        $this->assertSame([$device->id, 2], [$article->transaction_line_id, $article->people->count()]);
        $this->assertSame(['general', 'job:'.$this->job->id, 'general'], array_column($this->rows(), 'carrier'));
    }

    public function test_null_line_assigns_every_open_line(): void
    {
        $entry = $this->book('TWO', 'Two things', [
            $this->line($this->material, '30.00', '0'),
            $this->line($this->otherExpense, '20.00', '0'),
            $this->line($this->bank, '0', '50.00'),
        ]);

        $previous = app(PurchaseCarrierService::class)->assign($this->organization->id, [
            ['journal_entry_id' => $entry->id, 'line_id' => null, 'carrier' => Carrier::job($this->job->id)],
        ]);

        $this->assertCount(2, $previous);
        $this->assertSame(['open', 'open'], array_column($previous, 'carrier'));
        $this->assertSame(2, LineAllocation::query()->where('cost_center_id', $this->job->id)->count());
    }

    public function test_one_line_of_a_receipt_confirmed_as_a_whole(): void
    {
        $entry = $this->book('TWO', 'Two things', [
            $this->line($this->material, '30.00', '0'),
            $this->line($this->otherExpense, '20.00', '0'),
            $this->line($this->bank, '0', '50.00'),
        ]);
        AcquisitionSkip::create(['organization_id' => $this->organization->id, 'journal_entry_id' => $entry->id]);
        [$material, $office] = $this->purchaseLines($entry);

        $this->assign([[$material, Carrier::job($this->job->id)]]);

        $this->assertSame(['job:'.$this->job->id, 'general'], array_column($this->rows(), 'carrier'));
        $this->assertSame([$office->id], AcquisitionSkip::query()->pluck('transaction_line_id')->all());
    }

    public function test_a_legacy_line_is_not_moved(): void
    {
        [$device] = $this->collective();
        app(AcquisitionService::class)->save(null, $this->organization->id, [
            'item' => 'Old', 'purchased_on' => '2026-10-01', 'quantity' => '1', 'unit_price' => '1300.00', 'net_amount' => '1300.00', 'journal_entry_id' => $device->journal_entry_id,
        ], [['employee_id' => $this->anna->id, 'share' => '100']]);

        try {
            $this->assign([[$device, Carrier::person($this->ben->id)]]);
            $this->fail('A legacy line moved.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('COLL', implode(' ', $e->errors()['carriers']));
        }
        $this->assertSame([null], Acquisition::query()->pluck('transaction_line_id')->all());
    }

    public function test_a_reversed_receipt_with_a_line_article(): void
    {
        [$device] = $this->collective();
        $this->assign([[$device, Carrier::person($this->anna->id)]]);
        app(LedgerService::class)->reverseEntry(JournalEntry::query()->findOrFail($device->journal_entry_id));

        $rows = collect($this->rows())->where('transaction_line_id', $device->id);
        $this->assertTrue($rows->sole()['reversed']);
        $this->expectException(ValidationException::class);
        try {
            $this->assign([[$device, Carrier::general()]]);
        } finally {
            $this->assign([[$device, Carrier::open()]]);
            $this->assertSame(0, Acquisition::query()->count());
        }
    }

    /**
     * Device 1200 on assets, cables 80 on material, paper 20 on office.
     *
     * @return list<TransactionLine>
     */
    private function collective(): array
    {
        $entry = $this->book('COLL', 'Collective order', [
            new JournalLineData(accountId: (string) $this->inventory->id, debit: '1200.00', credit: '0', description: 'Device'),
            new JournalLineData(accountId: (string) $this->material->id, debit: '80.00', credit: '0', description: 'Cables'),
            new JournalLineData(accountId: (string) $this->otherExpense->id, debit: '20.00', credit: '0', description: 'Paper'),
            $this->line($this->inputVat, '104.53', '0'),
            $this->line($this->bank, '0', '1404.53'),
        ]);

        return $this->purchaseLines($entry);
    }

    /** @return list<TransactionLine> */
    private function purchaseLines(JournalEntry $entry): array
    {
        return TransactionLine::query()->where('journal_entry_id', $entry->id)
            ->whereIn('account_id', [$this->inventory->id, $this->material->id, $this->otherExpense->id, $this->software->id])->orderBy('id')->get()->all();
    }

    /**
     * @param  list<array{0: TransactionLine, 1: Carrier}>  $pairs
     * @return list<array{journal_entry_id: string, line_id: int, carrier: string}>
     */
    private function assign(array $pairs): array
    {
        return app(PurchaseCarrierService::class)->assign($this->organization->id, array_map(fn (array $p) => [
            'journal_entry_id' => $p[0]->journal_entry_id, 'line_id' => $p[0]->id, 'carrier' => $p[1],
        ], $pairs));
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return app(PurchaseCarrierService::class)->purchases($this->organization->id, '2026-01-01', '2026-12-31');
    }

    /** @return array<string, mixed> */
    private function overview(): array
    {
        return app(PurchaseCarrierService::class)->overview($this->organization->id, 2026);
    }
}
