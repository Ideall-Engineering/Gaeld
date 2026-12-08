<?php

namespace Tests\Feature\Projects;

use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\TransactionLine;
use App\Domains\Api\Enums\TokenType;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Projects\Models\Acquisition;
use App\Domains\Projects\Models\AcquisitionSkip;
use App\Domains\Projects\Models\BudgetGroup;
use App\Domains\Projects\Models\LineAllocation;
use App\Domains\Projects\Models\PurchaseSuggestion;
use App\Domains\Projects\Services\PurchaseCarrierService;
use App\Domains\Projects\Services\PurchaseSuggestionService;
use App\Domains\Projects\Support\Carrier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;
use Tests\Traits\BuildsPostedJournalEntries;
use Tests\Traits\BuildsProjects;
use Tests\Traits\BuildsPurchases;
use Tests\Traits\WithAuthenticatedOrganization;

/**
 * What a purchase probably belongs to (spec 014): a stored suggestion,
 * the last decision for the same receipt text, a person named in the text,
 * or the cost block. Only offered, never applied.
 */
class PurchaseSuggestionTest extends TestCase
{
    use BuildsPostedJournalEntries, BuildsProjects, BuildsPurchases, RefreshDatabase, WithAuthenticatedOrganization;

    private Employee $anna;

    private Employee $ben;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 10:00:00');
        $this->setUpOrganization();
        $this->setUpPurchases();
        $this->anna = $this->person('Anna', 'Alpha');
        $this->ben = $this->person('Ben', 'Beta');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_order_of_suggestions(): void
    {
        $job = $this->makeProject('P26-01');
        $earlier = $this->purchase('OLD', 'Licence 10/2026', $this->software, '10.00', date: '2026-10-05');
        $this->carriers()->assign($this->organization->id, [['journal_entry_id' => $earlier->id, 'line_id' => null, 'carrier' => Carrier::person($this->ben->id)]]);
        $this->purchase('HIST', 'Licence 11/2026', $this->software, '10.00', date: '2026-11-05');
        $stored = $this->purchase('STORED', 'Licence 12/2026', $this->software, '10.00', date: '2026-11-06');
        PurchaseSuggestion::create(['organization_id' => $this->organization->id, 'journal_entry_id' => $stored->id, 'cost_center_id' => $job->id, 'reason' => 'Course material', 'author' => 'Claude']);
        $this->purchase('NAME', 'Laptop for Anna', $this->inventory, '900.00');
        $this->purchase('BLOCK', 'Domain', $this->software, '20.00');
        $this->purchase('NONE', 'Shelf', $this->inventory, '150.00');

        $found = $this->suggestions();

        $this->assertSame(['stored', 'job:'.$job->id, 'Course material', 'Claude'], [$found['STORED']['source'], $found['STORED']['carrier'], $found['STORED']['reason'], $found['STORED']['author']]);
        $this->assertSame(['history', 'person:'.$this->ben->id], [$found['HIST']['source'], $found['HIST']['carrier']]);
        $this->assertSame(['name', 'person:'.$this->anna->id], [$found['NAME']['source'], $found['NAME']['carrier']]);
        $this->assertSame(['block', 'general'], [$found['BLOCK']['source'], $found['BLOCK']['carrier']]);
        $this->assertSame('Ben Beta', $found['HIST']['label']);
        $this->assertArrayNotHasKey('NONE', $found);
    }

    public function test_material_and_services_are_not_suggested_as_general(): void
    {
        // Direct costs (4) often belong to a job: never "everyone" from the
        // block alone, so they are not confirmed away with the general ones.
        $material = $this->makeAccount('4010', 'Material', AccountType::Expense);
        BudgetGroup::query()->sole()->accounts()->attach($material->id);
        $this->purchase('MAT', 'Cables', $material, '40.00');

        $this->assertArrayNotHasKey('MAT', $this->suggestions());
    }

    public function test_a_name_needs_exactly_one_person(): void
    {
        $this->person('Lea', 'Kim');
        $this->purchase('BOTH', 'Dock for Anna and Ben', $this->inventory, '200.00');
        $this->purchase('INSIDE', 'Kimchi for the team', $this->inventory, '20.00');
        $this->purchase('LAST', 'Chair Alpha', $this->inventory, '300.00');

        $found = $this->suggestions();

        $this->assertArrayNotHasKey('BOTH', $found);
        $this->assertArrayNotHasKey('INSIDE', $found);
        $this->assertSame('person:'.$this->anna->id, $found['LAST']['carrier']);
    }

    public function test_invalid_suggestions_are_not_shown(): void
    {
        $closed = $this->makeProject('P26-09');
        $closed->update(['is_active' => false]);
        $gone = $this->person('Cleo', 'Gamma');
        $gone->update(['exit_date' => '2026-06-30']);
        $a = $this->purchase('A', 'Domain', $this->software, '20.00');
        $b = $this->purchase('B', 'Laptop for Cleo', $this->inventory, '900.00');
        PurchaseSuggestion::create(['organization_id' => $this->organization->id, 'journal_entry_id' => $a->id, 'cost_center_id' => $closed->id, 'reason' => 'x']);
        PurchaseSuggestion::create(['organization_id' => $this->organization->id, 'journal_entry_id' => $b->id, 'employee_id' => $gone->id, 'reason' => 'x']);

        $found = $this->suggestions();

        $this->assertSame(['block', 'general'], [$found['A']['source'], $found['A']['carrier']]);
        $this->assertArrayNotHasKey('B', $found);
    }

    public function test_the_api_writes_and_removes_a_suggestion(): void
    {
        $job = $this->makeProject('P26-01');
        $entry = $this->purchase('MAT', 'Material', $this->software, '80.00');
        $decided = $this->purchase('DONE', 'Domain', $this->software, '20.00');
        $this->carriers()->assign($this->organization->id, [['journal_entry_id' => $decided->id, 'line_id' => null, 'carrier' => Carrier::general()]]);
        $token = $this->token();
        $url = "/api/v1/acquisitions/unassigned/{$entry->id}/suggestion";

        $this->withToken($token)->putJson($url, ['carrier' => 'job:'.$job->id, 'reason' => 'Material for the course'])->assertOk();

        $row = collect($this->withToken($token)->getJson('/api/v1/acquisitions/unassigned?year=2026')->assertOk()->json('data'))->firstWhere('reference', 'MAT');
        $this->assertSame(['job:'.$job->id, 'stored', 'Material for the course', 'claude'], [$row['suggestion']['carrier'], $row['suggestion']['source'], $row['suggestion']['reason'], $row['suggestion']['author']]);
        $this->assertSame([0, 0, 1], [LineAllocation::query()->count(), Acquisition::query()->count(), AcquisitionSkip::query()->count()]);

        $this->withToken($token)->putJson("/api/v1/acquisitions/unassigned/{$decided->id}/suggestion", ['carrier' => 'general', 'reason' => 'x'])->assertStatus(422);
        $this->withToken($token)->putJson($url, ['carrier' => 'open', 'reason' => 'x'])->assertStatus(422);
        $this->withToken($token)->putJson($url, ['carrier' => 'general'])->assertStatus(422);

        $this->withToken($token)->deleteJson($url)->assertOk();
        $this->assertSame(0, PurchaseSuggestion::query()->count());
        $this->withToken($token)->deleteJson($url)->assertOk();
    }

    public function test_a_suggestion_for_one_line(): void
    {
        $job = $this->makeProject('P26-01');
        $entry = $this->book('TWO', 'Order', [
            new JournalLineData(accountId: (string) $this->software->id, debit: '30.00', credit: '0', description: 'Course licence'),
            new JournalLineData(accountId: (string) $this->software->id, debit: '20.00', credit: '0', description: 'Domain'),
            $this->line($this->bank, '0', '50.00'),
        ]);
        $lines = TransactionLine::query()->where('journal_entry_id', $entry->id)->where('account_id', $this->software->id)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $token = $this->token();

        $this->withToken($token)->putJson("/api/v1/acquisitions/unassigned/{$entry->id}/suggestion", ['carrier' => 'job:'.$job->id, 'reason' => 'For the course', 'line_id' => $lines[0]])->assertOk();

        $rows = collect($this->withToken($token)->getJson('/api/v1/acquisitions/unassigned?year=2026')->assertOk()->json('data'))->keyBy('transaction_line_id');
        $this->assertSame(['job:'.$job->id, 'stored'], [$rows[$lines[0]]['suggestion']['carrier'], $rows[$lines[0]]['suggestion']['source']]);
        $this->assertSame(['general', 'block'], [$rows[$lines[1]]['suggestion']['carrier'], $rows[$lines[1]]['suggestion']['source']]);

        $this->carriers()->assign($this->organization->id, [['journal_entry_id' => $entry->id, 'line_id' => $lines[0], 'carrier' => Carrier::job($job->id)]]);
        $this->assertSame(0, PurchaseSuggestion::query()->count());
    }

    public function test_a_decision_removes_the_stored_suggestion(): void
    {
        $entry = $this->purchase('MAT', 'Material', $this->software, '80.00');
        PurchaseSuggestion::create(['organization_id' => $this->organization->id, 'journal_entry_id' => $entry->id, 'is_general' => true, 'reason' => 'x']);

        $this->carriers()->assign($this->organization->id, [['journal_entry_id' => $entry->id, 'line_id' => null, 'carrier' => Carrier::person($this->anna->id)]]);

        $this->assertSame(0, PurchaseSuggestion::query()->count());
    }

    /** @return array<string, array<string, mixed>> reference => suggestion */
    private function suggestions(): array
    {
        $open = app(PurchaseCarrierService::class)->overview($this->organization->id, 2026)['open'];
        $found = app(PurchaseSuggestionService::class)->forOpen($this->organization->id, 2026, $open);
        $references = array_column($open, 'reference', 'transaction_line_id');

        return collect($found)->mapWithKeys(fn (array $s, int $line) => [$references[$line] => $s])->all();
    }

    private function carriers(): PurchaseCarrierService
    {
        return app(PurchaseCarrierService::class);
    }

    private function token(): string
    {
        config(['features.api_access' => true]);
        $issued = $this->user->createToken('claude', ['*']);
        $issued->accessToken->update(['organization_id' => $this->organization->id, 'type' => TokenType::Personal]);

        return $issued->plainTextToken;
    }
}
