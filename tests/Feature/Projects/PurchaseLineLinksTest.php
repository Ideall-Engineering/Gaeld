<?php

namespace Tests\Feature\Projects;

use App\Domains\Accounting\Actions\AmendPostedJournalEntryAction;
use App\Domains\Accounting\DTOs\JournalEntryChangeContext;
use App\Domains\Accounting\DTOs\JournalEntryData;
use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Enums\JournalCorrectionSource;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\TransactionLine;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Projects\Models\Acquisition;
use App\Domains\Projects\Models\AcquisitionSkip;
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
 * Spec 015: when an entry is amended and its lines are rebuilt, an article,
 * a skip or a suggestion follows its line like the allocations do; an
 * article without a clear successor stops the amendment.
 */
class PurchaseLineLinksTest extends TestCase
{
    use BuildsPostedJournalEntries, BuildsProjects, BuildsPurchases, RefreshDatabase, WithAuthenticatedOrganization;

    private Account $material;

    private Employee $anna;

    private Employee $ben;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();
        $this->setUpPurchases();
        $this->material = $this->makeAccount('4010', 'Material', AccountType::Expense);
        $this->anna = $this->person('Anna', 'Alpha');
        $this->ben = $this->person('Ben', 'Beta');
    }

    public function test_an_article_and_a_skip_follow_their_lines(): void
    {
        $entry = $this->book('COLL', 'Collective order', $this->collectiveLines());
        [$device, , $paper] = $this->purchaseLines($entry);
        $this->assign($device, Carrier::person($this->anna->id));
        $this->assign($paper, Carrier::general());

        $amended = $this->amend($entry, 'Collective order, corrected', $this->collectiveLines());

        [$newDevice, , $newPaper] = $this->purchaseLines($amended);
        $this->assertNotSame($device->id, $newDevice->id);
        $this->assertSame($newDevice->id, Acquisition::query()->sole()->transaction_line_id);
        $this->assertSame([$newPaper->id], AcquisitionSkip::query()->pluck('transaction_line_id')->all());
        $this->assertSame(['person:'.$this->anna->id, 'open', 'general'], array_column(app(PurchaseCarrierService::class)->purchases($this->organization->id, '', '', [$entry->id]), 'carrier'));
    }

    public function test_an_unclear_successor_refuses_the_amendment(): void
    {
        $lines = fn () => [
            new JournalLineData(accountId: (string) $this->material->id, debit: '40.00', credit: '0', description: 'Part'),
            new JournalLineData(accountId: (string) $this->material->id, debit: '40.00', credit: '0', description: 'Part'),
            $this->line($this->bank, '0', '80.00'),
        ];
        $entry = $this->book('TWIN', 'Two parts', $lines());
        [$first, $second] = $this->purchaseLines($entry);
        $this->assign($first, Carrier::person($this->anna->id));
        $this->assign($second, Carrier::person($this->ben->id));

        try {
            $this->amend($entry, 'Two parts, corrected', $lines());
            $this->fail('The amendment went through.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines', $e->errors());
        }

        $this->assertSame(1, $entry->fresh()->revision);
        $this->assertSame([$first->id, $second->id], Acquisition::query()->orderBy('id')->pluck('transaction_line_id')->all());
    }

    public function test_amending_a_receipt_without_links_is_unchanged(): void
    {
        $entry = $this->book('COLL', 'Collective order', $this->collectiveLines());

        $amended = $this->amend($entry, 'Collective order, corrected', $this->collectiveLines());

        $this->assertSame(2, $amended->revision);
        $this->assertSame(0, Acquisition::query()->count());
    }

    /** @return list<JournalLineData> */
    private function collectiveLines(): array
    {
        return [
            new JournalLineData(accountId: (string) $this->inventory->id, debit: '1200.00', credit: '0', description: 'Device'),
            new JournalLineData(accountId: (string) $this->material->id, debit: '80.00', credit: '0', description: 'Cables'),
            new JournalLineData(accountId: (string) $this->otherExpense->id, debit: '20.00', credit: '0', description: 'Paper'),
            $this->line($this->bank, '0', '1300.00'),
        ];
    }

    /** @return list<TransactionLine> */
    private function purchaseLines(JournalEntry $entry): array
    {
        return TransactionLine::query()->where('journal_entry_id', $entry->id)
            ->where('account_id', '!=', $this->bank->id)->orderBy('id')->get()->all();
    }

    private function assign(TransactionLine $line, Carrier $carrier): void
    {
        app(PurchaseCarrierService::class)->assign($this->organization->id, [['journal_entry_id' => $line->journal_entry_id, 'line_id' => $line->id, 'carrier' => $carrier]]);
    }

    /** @param  list<JournalLineData>  $lines */
    private function amend(JournalEntry $entry, string $description, array $lines): JournalEntry
    {
        $fresh = $entry->fresh();

        return app(AmendPostedJournalEntryAction::class)->execute($fresh, new JournalEntryData(
            date: $fresh->date->toDateString(),
            reference: $fresh->reference,
            description: $description,
            lines: $lines,
        ), new JournalEntryChangeContext(
            expectedRevision: $fresh->revision,
            source: JournalCorrectionSource::Web,
            userId: $this->user->id,
            acknowledgeBankAmountChange: true,
        ));
    }
}
