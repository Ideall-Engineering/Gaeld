<?php

namespace Tests\Feature\Projects;

use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\TransactionLine;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Projects\Models\Acquisition;
use App\Domains\Projects\Models\LineAllocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\BuildsPostedJournalEntries;
use Tests\Traits\BuildsProjects;
use Tests\Traits\BuildsPurchases;
use Tests\Traits\WithAuthenticatedOrganization;

/**
 * Only revenue and expense lines are read for jobs and people. The dialog
 * "change allocation" offers nothing else, and tells when articles in the
 * acquisitions decide who bears a receipt.
 */
class AllocationCountedLinesTest extends TestCase
{
    use BuildsPostedJournalEntries, BuildsProjects, BuildsPurchases, RefreshDatabase, WithAuthenticatedOrganization;

    private Employee $anna;

    private JournalEntry $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();
        $this->setUpPurchases();
        $this->anna = $this->person('Anna', 'Alpha');
        $this->entry = $this->purchase('CURTAIN', 'Curtain and cable', $this->software, '100.00', '8.10');
    }

    public function test_a_person_on_the_bank_line_is_refused(): void
    {
        $this->actAsOrg()->put("/accounting/journal-entries/{$this->entry->id}/allocations", ['lines' => [
            ['id' => $this->lineOn($this->bank->id), 'allocations' => [['employee_id' => $this->anna->id, 'share' => 100]]],
        ]])->assertSessionHasErrors('lines');

        $this->assertSame(0, LineAllocation::query()->count());
    }

    public function test_a_stray_allocation_on_the_bank_line_can_be_removed(): void
    {
        $bankLine = $this->lineOn($this->bank->id);
        LineAllocation::create(['organization_id' => $this->organization->id, 'transaction_line_id' => $bankLine, 'employee_id' => $this->anna->id, 'share' => '100', 'source' => 'manual']);

        $this->actAsOrg()->put("/accounting/journal-entries/{$this->entry->id}/allocations", ['lines' => [
            ['id' => $this->lineOn($this->software->id), 'allocations' => [['employee_id' => $this->anna->id, 'share' => 100]]],
            ['id' => $bankLine, 'allocations' => []],
        ]])->assertSessionHasNoErrors();

        $this->assertSame([$this->lineOn($this->software->id)], LineAllocation::query()->pluck('transaction_line_id')->all());
    }

    public function test_the_dialog_learns_which_lines_count_and_the_articles(): void
    {
        Acquisition::create([
            'organization_id' => $this->organization->id, 'item' => 'Curtain', 'purchased_on' => '2026-10-01', 'quantity' => 1,
            'unit_price' => '108.10', 'gross_amount' => '108.10', 'net_amount' => '100.00', 'journal_entry_id' => $this->entry->id,
        ]);

        $this->actAsOrg()->getJson("/accounting/journal-entries/{$this->entry->id}/allocations")
            ->assertOk()
            ->assertExactJson(['data' => [
                'counted' => [$this->lineOn($this->software->id)],
                'articles' => ['Curtain'],
                'acquisitions_url' => '/projects/acquisitions?year=2026',
            ]]);
    }

    private function lineOn(string $accountId): int
    {
        return (int) TransactionLine::query()->where('journal_entry_id', $this->entry->id)->where('account_id', $accountId)->value('id');
    }
}
