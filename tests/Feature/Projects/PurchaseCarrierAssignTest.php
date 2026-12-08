<?php

namespace Tests\Feature\Projects;

use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Services\LedgerService;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Projects\DTOs\LineAllocationData;
use App\Domains\Projects\Models\Acquisition;
use App\Domains\Projects\Models\AcquisitionSkip;
use App\Domains\Projects\Models\LineAllocation;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Services\AcquisitionService;
use App\Domains\Projects\Services\GeneralCostsService;
use App\Domains\Projects\Services\PurchaseCarrierService;
use App\Domains\Projects\Services\YearResultService;
use App\Domains\Projects\Support\Carrier;
use App\Domains\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;
use Tests\Traits\BuildsPostedJournalEntries;
use Tests\Traits\BuildsProjects;
use Tests\Traits\BuildsPurchases;
use Tests\Traits\WithAuthenticatedOrganization;

/**
 * A purchase is given to a job, a person or everyone, and moved between
 * them in one step (spec 014). The ledger is never written.
 */
class PurchaseCarrierAssignTest extends TestCase
{
    use BuildsPostedJournalEntries, BuildsProjects, BuildsPurchases, RefreshDatabase, WithAuthenticatedOrganization;

    private Employee $anna;

    private Employee $ben;

    private Project $job;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();
        $this->setUpPurchases();
        $this->anna = $this->person('Anna', 'Alpha');
        $this->ben = $this->person('Ben', 'Beta');
        $this->job = $this->makeProject('P26-01');
        $this->owner($this->anna, $this->job);
        $this->owner($this->ben, $this->job);
    }

    public function test_a_purchase_goes_to_a_job_a_person_or_everyone(): void
    {
        $entry = $this->purchase('LIC', 'Licence', $this->software, '60.00', '4.86');

        $this->assign([$entry->id => Carrier::job($this->job->id)]);
        $this->assertSame('job:'.$this->job->id, $this->carrierOf('LIC'));
        $line = collect($this->generalCosts()['lines'])->sole();
        $this->assertSame('60.00', $line['at_jobs']);

        $this->assign([$entry->id => Carrier::person($this->anna->id)]);
        $this->assertSame('person:'.$this->anna->id, $this->carrierOf('LIC'));
        $this->assertSame(0, LineAllocation::query()->count());
        $article = Acquisition::query()->sole();
        $this->assertSame(['60.00', '64.86', '8.10', 'Licence'], [$article->net_amount, $article->gross_amount, $article->vat_rate, $article->item]);
        $this->assertSame(['person:'.$this->anna->id => '60.00'], collect(app(AcquisitionService::class)->chargesByPerson($this->organization->id, '2026-01-01', '2026-12-31'))->mapWithKeys(fn ($v, $k) => ['person:'.$k => $v])->all());

        $this->assign([$entry->id => Carrier::general()]);
        $this->assertSame('general', $this->carrierOf('LIC'));
        $this->assertSame(0, Acquisition::query()->count());
        $this->assertSame(1, AcquisitionSkip::query()->count());

        $this->assign([$entry->id => Carrier::open()]);
        $this->assertSame('open', $this->carrierOf('LIC'));
        $this->assertSame(0, AcquisitionSkip::query()->count());
    }

    public function test_general_on_an_asset_receipt_is_shared_by_the_owners(): void
    {
        $cleo = $this->person('Cleo', 'Gamma');
        $this->owner($cleo, $this->job);
        $entry = $this->purchase('PRN', 'Printer', $this->inventory, '1000.00', '81.00');

        $this->assign([$entry->id => Carrier::general()]);

        $article = Acquisition::query()->with('people')->sole();
        $this->assertSame(['33.3333', '33.3333', '33.3334'], $article->people->sortBy('id')->map(fn (Employee $e) => (string) $e->pivot->share)->values()->all());
        $charges = AcquisitionService::charges($article);
        $this->assertSame('1000.00', array_reduce($charges, fn (string $s, string $c) => bcadd($s, $c, 2), '0.00'));
        $this->assertSame('general', $this->carrierOf('PRN'));
    }

    public function test_a_job_is_refused_for_an_asset_receipt(): void
    {
        $entry = $this->purchase('PRN', 'Printer', $this->inventory, '1000.00');

        $this->expectException(ValidationException::class);
        try {
            $this->assign([$entry->id => Carrier::job($this->job->id)]);
        } finally {
            $this->assertSame('open', $this->carrierOf('PRN'));
        }
    }

    public function test_a_locked_or_split_purchase_is_refused(): void
    {
        $other = $this->makeProject('P26-02');
        // One line shared by two jobs (spec 015: two lines at two jobs are
        // two lines, each moved on its own).
        $split = $this->book('SPLIT', 'Two jobs', [
            new JournalLineData(accountId: (string) $this->software->id, debit: '80.00', credit: '0', allocations: [
                new LineAllocationData(projectId: $this->job->id, employeeId: null, share: '37.5'),
                new LineAllocationData(projectId: $other->id, employeeId: null, share: '62.5'),
            ]),
            $this->line($this->bank, '0', '80.00'),
        ]);
        $returned = $this->purchase('RET', 'Cables', $this->software, '20.00');
        $this->assign([$returned->id => Carrier::person($this->anna->id)]);
        $cables = Acquisition::query()->sole();
        $cables->update(['quantity' => '2']);
        app(AcquisitionService::class)->returnPart($cables, '1', null);

        foreach ([$split->id => 'SPLIT', $returned->id => 'RET'] as $id => $reference) {
            $before = $this->carrierOf($reference);
            try {
                $this->assign([$id => Carrier::general()]);
                $this->fail("{$reference} was moved.");
            } catch (ValidationException) {
                $this->assertSame($before, $this->carrierOf($reference));
            }
        }
        $this->expectException(ValidationException::class);
        $this->assign([$this->purchase('X', 'X', $this->software, '1.00')->id => Carrier::split()]);
    }

    public function test_a_batch_is_all_or_nothing(): void
    {
        $first = $this->purchase('A', 'Licence', $this->software, '10.00');
        $second = $this->purchase('B', 'Printer', $this->inventory, '500.00');

        try {
            $this->assign([$first->id => Carrier::job($this->job->id), $second->id => Carrier::job($this->job->id)]);
            $this->fail('The batch went through.');
        } catch (ValidationException) {
            $this->assertSame(['open', 'open'], [$this->carrierOf('A'), $this->carrierOf('B')]);
            $this->assertSame(0, LineAllocation::query()->count());
        }
    }

    public function test_the_same_carrier_twice_changes_nothing(): void
    {
        $entry = $this->purchase('LIC', 'Licence', $this->software, '60.00');

        $first = $this->assign([$entry->id => Carrier::person($this->anna->id)]);
        $second = $this->assign([$entry->id => Carrier::person($this->anna->id)]);

        $this->assertSame([$entry->id => 'open'], $first);
        $this->assertSame([], $second);
        $this->assertSame(1, Acquisition::query()->count());
        $this->assertSame(1, Activity::query()->where('event', 'purchase_carrier')->count());
    }

    public function test_an_empty_description_names_the_item_after_the_reference(): void
    {
        $entry = $this->purchase('BAN-7', '', $this->software, '60.00');

        $this->assign([$entry->id => Carrier::person($this->anna->id)]);

        $this->assertSame('BAN-7', Acquisition::query()->sole()->item);
    }

    public function test_the_result_undoes_the_change(): void
    {
        $a = $this->purchase('A', 'Licence', $this->software, '10.00');
        $b = $this->purchase('B', 'Domain', $this->software, '20.00');
        $this->assign([$b->id => Carrier::general()]);

        $undo = $this->assign([$a->id => Carrier::person($this->anna->id), $b->id => Carrier::job($this->job->id)]);
        $this->assign(array_map(fn (string $v) => Carrier::parse($v), $undo));

        $this->assertSame(['open', 'general'], [$this->carrierOf('A'), $this->carrierOf('B')]);
        $this->assertSame(0, Acquisition::query()->count());
    }

    public function test_the_page_route_needs_the_rights(): void
    {
        $entry = $this->purchase('LIC', 'Licence', $this->software, '60.00');
        $member = User::factory()->create(['onboarding_completed_at' => now()]);
        $this->organization->users()->attach($member->id, ['role' => 'viewer']);
        $this->assignOrganizationRole($member, $this->organization, 'viewer');
        $items = ['items' => [['journal_entry_id' => $entry->id, 'carrier' => 'person:'.$this->anna->id]]];

        $this->actingAs($member)->withSession(['current_organization_id' => $this->organization->id])
            ->post('/projects/purchases/carriers', $items)
            ->assertForbidden();

        $this->actAsOrg()->post('/projects/purchases/carriers', $items)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('purchase_undo', [['journal_entry_id' => $entry->id, 'line_id' => $this->lineOf($entry->id), 'carrier' => 'open']]);
        $this->actAsOrg()->post('/projects/purchases/carriers', ['items' => [['journal_entry_id' => $entry->id, 'carrier' => 'job:abc']]])
            ->assertSessionHasErrors('items.0.carrier');
    }

    public function test_the_ledger_is_untouched(): void
    {
        $lic = $this->purchase('LIC', 'Licence', $this->software, '60.00', '4.86');
        $prn = $this->purchase('PRN', 'Printer', $this->inventory, '1000.00', '81.00');
        $ledger = fn () => [
            DB::table('journal_entries')->count(),
            DB::table('transaction_lines')->count(),
            (string) DB::table('transaction_lines')->sum('debit'),
            (string) DB::table('transaction_lines')->sum('credit'),
            app(YearResultService::class)->forYear($this->organization->id, 2026, [], ['total' => '0.00'], '0.00', null)['booked_result'],
        ];
        $before = $ledger();

        foreach ([Carrier::job($this->job->id), Carrier::person($this->ben->id), Carrier::general(), Carrier::open()] as $carrier) {
            $this->assign([$lic->id => $carrier]);
        }
        foreach ([Carrier::person($this->anna->id), Carrier::general(), Carrier::open()] as $carrier) {
            $this->assign([$prn->id => $carrier]);
        }

        $this->assertSame($before, $ledger());
    }

    public function test_a_reversed_purchase_with_an_article_can_only_be_released(): void
    {
        $entry = $this->purchase('TWICE', 'Booked twice', $this->software, '60.00');
        $this->assign([$entry->id => Carrier::person($this->anna->id)]);
        app(LedgerService::class)->reverseEntry($entry);

        // Still charging Anna: shown, marked, and only to be released.
        $row = collect(app(PurchaseCarrierService::class)->purchases($this->organization->id, '2026-01-01', '2026-12-31'))->sole();
        $this->assertSame(['person:'.$this->anna->id, true], [$row['carrier'], $row['reversed']]);
        try {
            $this->assign([$entry->id => Carrier::general()]);
            $this->fail('A reversed purchase was given a new carrier.');
        } catch (ValidationException) {
            $this->assertSame(1, Acquisition::query()->count());
        }

        $this->assign([$entry->id => Carrier::open()]);

        $this->assertSame(0, Acquisition::query()->count());
        $this->assertSame([], app(PurchaseCarrierService::class)->purchases($this->organization->id, '2026-01-01', '2026-12-31'));
    }

    public function test_general_equipment_stays_general_with_six_owners(): void
    {
        foreach (['Cleo', 'Dan', 'Eva', 'Finn'] as $name) {
            $this->owner($this->person($name, 'Owner'), $this->job);
        }
        $entry = $this->purchase('PRN', 'Printer', $this->inventory, '1000.00');

        $this->assign([$entry->id => Carrier::general()]);

        $this->assertSame('general', $this->carrierOf('PRN'));
    }

    public function test_general_equipment_can_be_shared_again_when_the_owners_change(): void
    {
        $entry = $this->purchase('PRN', 'Printer', $this->inventory, '1000.00');
        $this->assign([$entry->id => Carrier::general()]);
        $this->owner($this->person('Cleo', 'Gamma'), $this->job);
        $this->assertSame('split', $this->carrierOf('PRN'));

        $this->assign([$entry->id => Carrier::general()]);

        $this->assertSame('general', $this->carrierOf('PRN'));
        $this->assertCount(3, Acquisition::query()->sole()->people);
    }

    public function test_an_article_on_a_receipt_also_at_a_job_is_split(): void
    {
        // Older data: charged to the person and counted at the job.
        $entry = $this->book('BOTH', 'Headset', [
            new JournalLineData(accountId: (string) $this->software->id, debit: '60.00', credit: '0', allocations: [new LineAllocationData(projectId: $this->job->id, employeeId: null)]),
            $this->line($this->bank, '0', '60.00'),
        ]);
        app(AcquisitionService::class)->save(null, $this->organization->id, [
            'item' => 'Headset', 'purchased_on' => '2026-10-01', 'quantity' => '1', 'unit_price' => '60.00', 'journal_entry_id' => $entry->id,
        ], [['employee_id' => $this->anna->id, 'share' => '100']]);

        $this->assertSame('split', $this->carrierOf('BOTH'));

        $this->assign([$entry->id => Carrier::person($this->anna->id)]);
        $this->assertSame('person:'.$this->anna->id, $this->carrierOf('BOTH'));
        $this->assertSame(0, LineAllocation::query()->count());
    }

    /**
     * @param  array<string, Carrier|null>  $targets
     * @return array<string, string>
     */
    /**
     * The receipts here have one purchase line: a whole receipt is its line
     * (spec 015 assigns lines; no line means the receipt's lines).
     *
     * @param  array<string, Carrier|null>  $targets  journal entry id => carrier
     * @return array<string, string> journal entry id => previous carrier
     */
    private function assign(array $targets): array
    {
        $previous = app(PurchaseCarrierService::class)->assign(
            $this->organization->id,
            array_map(fn (string $id) => ['journal_entry_id' => $id, 'line_id' => null, 'carrier' => $targets[$id]], array_map('strval', array_keys($targets))),
            $this->user->id,
        );

        return collect($previous)->mapWithKeys(fn (array $p) => [$p['journal_entry_id'] => $p['carrier']])->all();
    }

    private function lineOf(string $entryId): int
    {
        return (int) collect(app(PurchaseCarrierService::class)->purchases($this->organization->id, '', '', [$entryId]))->sole()['transaction_line_id'];
    }

    private function carrierOf(string $reference): string
    {
        return collect(app(PurchaseCarrierService::class)->purchases($this->organization->id, '2026-01-01', '2026-12-31'))
            ->firstWhere('reference', $reference)['carrier'];
    }

    /** @return array<string, mixed> */
    private function generalCosts(): array
    {
        return app(GeneralCostsService::class)->forPeriod($this->organization->id, 2026, '2026-01-01', '2026-12-31');
    }
}
