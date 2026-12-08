<?php

namespace Tests\Feature\Api;

use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Enums\PostedEntryEditMode;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\TransactionLine;
use App\Domains\Api\Enums\TokenType;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Projects\Models\Acquisition;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Services\PurchaseCarrierService;
use App\Domains\Projects\Support\Carrier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\BuildsPostedJournalEntries;
use Tests\Traits\BuildsProjects;
use Tests\Traits\BuildsPurchases;
use Tests\Traits\WithAuthenticatedOrganization;

/**
 * Spec 015: a split receipt is booked through the API with its carriers in
 * one step, and an article can be hung on a line afterwards.
 */
class JournalEntryLinesApiTest extends TestCase
{
    use BuildsPostedJournalEntries, BuildsProjects, BuildsPurchases, RefreshDatabase, WithAuthenticatedOrganization;

    private Account $material;

    private Employee $anna;

    private Project $job;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();
        $this->setUpPurchases();
        $this->material = $this->makeAccount('4010', 'Material', AccountType::Expense);
        $this->anna = $this->person('Anna', 'Alpha');
        $this->job = $this->makeProject('P26-01');
        config(['features.api_access' => true]);
        $issued = $this->user->createToken('test', ['*']);
        $issued->accessToken->update(['organization_id' => $this->organization->id, 'type' => TokenType::Personal]);
        $this->token = $issued->plainTextToken;
    }

    public function test_a_split_receipt_is_booked_with_its_carriers(): void
    {
        $response = $this->postEntry($this->collective([
            'acquisitions' => [$this->device(['line' => 0])],
            'no_acquisition' => true,
        ]));

        $response->assertCreated()->assertJsonPath('meta.acquisition_check', 'recorded');
        $entryId = $response->json('data.id');
        $this->assertSame(
            ['person:'.$this->anna->id, 'job:'.$this->job->id, 'general'],
            array_column(app(PurchaseCarrierService::class)->purchases($this->organization->id, '', '', [$entryId]), 'carrier'),
        );
        $this->assertSame($this->linesOf($entryId)[0]->id, Acquisition::query()->sole()->transaction_line_id);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function lineErrors(): array
    {
        return [
            'the bank line' => [['acquisitions' => [['line' => 4]]]],
            'a net that does not match' => [['acquisitions' => [['line' => 0, 'net_amount' => '1199.00']]]],
            'a line that is not there' => [['acquisitions' => [['line' => 9]]]],
            'a line allocated to a person' => [['acquisitions' => [['line' => 2, 'net_amount' => '20.00', 'unit_price' => '21.62']], 'person_line' => true]],
        ];
    }

    /** @param  array<string, mixed>  $case */
    #[DataProvider('lineErrors')]
    public function test_line_errors_book_nothing(array $case): void
    {
        $article = array_merge($this->device(), $case['acquisitions'][0]);

        $this->postEntry($this->collective(['acquisitions' => [$article]], personLine: $case['person_line'] ?? false))
            ->assertStatus(422);

        $this->assertSame(0, JournalEntry::query()->where('reference', 'COLL')->count());
        $this->assertSame(0, Acquisition::query()->count());
    }

    public function test_two_articles_on_one_line_or_mixed_with_whole_ones_are_refused(): void
    {
        $this->postEntry($this->collective(['acquisitions' => [$this->device(['line' => 0]), $this->device(['line' => 0])]]))
            ->assertStatus(422)->assertJsonValidationErrors('acquisitions.1.line');
        $this->postEntry($this->collective(['acquisitions' => [$this->device(['line' => 0]), $this->device(['item' => 'Whole', 'unit_price' => '80.00', 'net_amount' => '80.00', 'vat_rate' => null])]]))
            ->assertStatus(422)->assertJsonValidationErrors('acquisitions.1.line');

        $this->assertSame(0, JournalEntry::query()->where('reference', 'COLL')->count());
    }

    public function test_a_refused_amendment_releases_its_idempotency_key(): void
    {
        $this->organization->update(['posted_entry_edit_mode' => PostedEntryEditMode::Flexible]);
        $lines = fn () => [
            new JournalLineData(accountId: (string) $this->material->id, debit: '40.00', credit: '0', description: 'Part'),
            new JournalLineData(accountId: (string) $this->material->id, debit: '40.00', credit: '0', description: 'Part'),
            $this->line($this->bank, '0', '80.00'),
        ];
        $entry = $this->book('TWIN', 'Two parts', $lines());
        foreach ($this->linesOf($entry->id) as $index => $line) {
            if ($index < 2) {
                app(PurchaseCarrierService::class)->assign($this->organization->id, [['journal_entry_id' => $entry->id, 'line_id' => $line->id, 'carrier' => Carrier::person($this->anna->id)]]);
            }
        }
        $amend = fn () => $this->withToken($this->token)->withHeaders(['If-Match' => '"1"', 'Idempotency-Key' => 'twin-1'])->patchJson("/api/v1/journal-entries/{$entry->id}", [
            'date' => '2026-10-01', 'reference' => 'TWIN', 'description' => 'Two parts, corrected', 'reason' => 'Text',
            'lines' => [
                ['account_code' => '4010', 'debit' => '40.00', 'credit' => '0.00', 'description' => 'Part'],
                ['account_code' => '4010', 'debit' => '40.00', 'credit' => '0.00', 'description' => 'Part'],
                ['account_code' => '1020', 'debit' => '0.00', 'credit' => '80.00'],
            ],
        ]);

        $amend()->assertStatus(422)->assertJsonValidationErrors('lines');
        $amend()->assertStatus(422)->assertJsonValidationErrors('lines');
    }

    public function test_line_is_refused_in_the_short_form(): void
    {
        $this->withToken($this->token)->withHeaders(['Idempotency-Key' => 'short'])->postJson('/api/v1/journal-entries', [
            'date' => '2026-10-16', 'reference' => 'SHORT', 'status' => 'posted',
            'lines' => [['account_code' => '1500', 'contra_account_code' => '1020', 'gross' => '1000.00', 'vat_code' => '0']],
            'acquisitions' => [$this->device(['line' => 0, 'unit_price' => '1000.00', 'net_amount' => '1000.00'])],
        ])->assertStatus(422)->assertJsonValidationErrors('acquisitions.0.line');
        $this->assertSame(0, JournalEntry::query()->where('reference', 'SHORT')->count());
    }

    public function test_an_article_is_hung_on_a_line(): void
    {
        $entry = $this->book('OLD', 'Old order', [
            new JournalLineData(accountId: (string) $this->inventory->id, debit: '1200.00', credit: '0', description: 'Device'),
            new JournalLineData(accountId: (string) $this->material->id, debit: '80.00', credit: '0', description: 'Cables'),
            $this->line($this->bank, '0', '1280.00'),
        ]);
        $other = $this->purchase('OTHER', 'Other', $this->software, '10.00');
        $article = Acquisition::create([
            'organization_id' => $this->organization->id, 'item' => 'Device', 'purchased_on' => '2026-10-01', 'quantity' => 1,
            'unit_price' => '1200.00', 'gross_amount' => '1200.00', 'net_amount' => '1200.00', 'journal_entry_id' => $entry->id, 'return_until' => '2026-11-15',
        ]);
        $article->people()->sync([$this->anna->id => ['share' => '100']]);
        $payload = fn (int $line) => [
            'item' => 'Device', 'purchased_on' => '2026-10-01', 'quantity' => 1, 'unit_price' => '1200.00', 'net_amount' => '1200.00', 'status' => 'delivered',
            'return_until' => '2026-11-15', 'journal_entry_id' => $entry->id, 'transaction_line_id' => $line,
            'people' => [['employee_id' => $this->anna->id, 'share' => 100]],
        ];

        $this->withToken($this->token)->putJson("/api/v1/acquisitions/{$article->id}", $payload($this->linesOf($other->id)[0]->id))->assertStatus(422);
        $this->withToken($this->token)->putJson("/api/v1/acquisitions/{$article->id}", $payload($this->linesOf($entry->id)[0]->id))->assertOk();

        $this->assertSame([$this->linesOf($entry->id)[0]->id, '2026-11-15'], [$article->fresh()->transaction_line_id, $article->fresh()->return_until->toDateString()]);
        $this->assertSame(['person:'.$this->anna->id, 'open'], array_column(app(PurchaseCarrierService::class)->purchases($this->organization->id, '', '', [$entry->id]), 'carrier'));
    }

    /**
     * Device 1200 on assets, cables 80 on material for the job, paper 20 on
     * office, 8.1 % VAT, paid 1404.53.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function collective(array $extra, bool $personLine = false): array
    {
        return [
            'date' => '2026-10-16', 'reference' => 'COLL', 'description' => 'Collective order', 'status' => 'posted',
            'lines' => [
                ['account_code' => '1500', 'debit' => '1200.00', 'credit' => '0.00', 'description' => 'Device'],
                ['account_code' => '4010', 'debit' => '80.00', 'credit' => '0.00', 'description' => 'Cables', 'allocations' => [['project_code' => 'P26-01']]],
                ['account_code' => '6500', 'debit' => '20.00', 'credit' => '0.00', 'description' => 'Paper', ...($personLine ? ['allocations' => [['employee_id' => $this->anna->id]]] : [])],
                ['account_code' => '1170', 'debit' => '104.53', 'credit' => '0.00'],
                ['account_code' => '1020', 'debit' => '0.00', 'credit' => '1404.53'],
            ],
            ...$extra,
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function device(array $extra = []): array
    {
        return ['item' => 'Device', 'quantity' => 1, 'unit_price' => '1297.20', 'net_amount' => '1200.00', 'vat_rate' => '8.10', 'people' => [['employee_id' => $this->anna->id, 'share' => 100]], ...$extra];
    }

    /** @param  array<string, mixed>  $payload */
    private function postEntry(array $payload): TestResponse
    {
        return $this->withToken($this->token)->withHeaders(['Idempotency-Key' => 'k-'.md5(json_encode($payload))])->postJson('/api/v1/journal-entries', $payload);
    }

    /** @return list<TransactionLine> */
    private function linesOf(string $entryId): array
    {
        return TransactionLine::query()->where('journal_entry_id', $entryId)->orderBy('id')->get()->all();
    }
}
