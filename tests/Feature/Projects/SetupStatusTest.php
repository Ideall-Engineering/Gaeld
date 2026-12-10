<?php

namespace Tests\Feature\Projects;

use App\Domains\Accounting\DTOs\JournalEntryData;
use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Services\LedgerService;
use App\Domains\Banking\Models\BankAccount;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Projects\Enums\ProjectKind;
use App\Domains\Projects\Enums\ProjectStatus;
use App\Domains\Projects\Models\BudgetGroup;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Models\ProjectShare;
use App\Domains\Projects\Models\SteeringItem;
use App\Domains\Projects\Services\SetupStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;
use Tests\Traits\BuildsPostedJournalEntries;
use Tests\Traits\BuildsProjects;
use Tests\Traits\WithAuthenticatedOrganization;

/**
 * Projects v2: the steps towards the steering and what each still misses.
 */
class SetupStatusTest extends TestCase
{
    use BuildsPostedJournalEntries, BuildsProjects, RefreshDatabase, WithAuthenticatedOrganization;

    private Employee $anna;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-20 10:00:00');
        $this->setUpOrganization();
        $this->setUpPostedEntryFixtures();
        $this->enableProjects();
        $this->anna = Employee::factory()->for($this->organization)->create(['first_name' => 'Anna', 'last_name' => 'A', 'gross_salary' => '8000.00', 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_an_empty_year_names_its_gaps(): void
    {
        $status = $this->status();

        $this->assertSame('gaps', $this->step($status, 'bank')['state']);
        $this->assertSame(1, $this->gap($status, 'bank', 'bank_none'));
        $this->assertSame(1, $this->gap($status, 'blocks', 'blocks_none'));
        // Anna is the only person: without any key she counts as owner.
        $this->assertSame(1, $this->gap($status, 'drawings', 'drawings_missing'));
        $this->assertSame('done', $this->step($status, 'people')['state']);
        $this->assertSame('optional', $this->step($status, 'planned')['state']);
        $this->assertLessThan(100, $status['percent']);

        $result = collect($status['figures'])->firstWhere('key', 'year_result');
        $this->assertFalse($result['complete']);
        $this->assertContains('1.2', $result['missing']);
    }

    public function test_jobs_show_what_the_steering_misses(): void
    {
        $area = $this->makeProject('AREA', kind: ProjectKind::Area);
        $bare = $this->makeProject('A1', $area);
        $bare->update(['status' => ProjectStatus::Possible]);

        $full = $this->makeProject('A2', $area);
        $full->update(['status' => ProjectStatus::InProgress, 'expected_amount' => '1000.00', 'billing_month' => '2026-11-01']);
        ProjectShare::create(['organization_id' => $this->organization->id, 'cost_center_id' => $full->id, 'employee_id' => $this->anna->id, 'share' => '100']);

        $done = $this->makeProject('A3', $area);
        $done->update(['status' => ProjectStatus::Done, 'expected_amount' => '500.00', 'billing_month' => '2026-05-01']);

        // Billed in an earlier year: no longer the year's business.
        $old = $this->makeProject('A4', $area);
        $old->update(['status' => ProjectStatus::Done, 'billing_month' => '2025-05-01']);

        $this->makeProject('L', $area)->update(['status' => ProjectStatus::Lost]);

        $jobs = app(SetupStatusService::class)->jobs($this->organization->id, 2026);

        $this->assertSame(['no_amount', 'no_date', 'no_people'], $jobs[$bare->id]);
        $this->assertSame([], $jobs[$full->id]);
        $this->assertSame(['no_people', 'no_revenue'], $jobs[$done->id]);
        $this->assertArrayNotHasKey($old->id, $jobs);
        $this->assertCount(3, $jobs);

        // A key on the area covers every job below it.
        ProjectShare::create(['organization_id' => $this->organization->id, 'cost_center_id' => $area->id, 'employee_id' => $this->anna->id, 'share' => '100']);
        $jobs = app(SetupStatusService::class)->jobs($this->organization->id, 2026);
        $this->assertSame(['no_amount', 'no_date'], $jobs[$bare->id]);

        $status = $this->status();
        $this->assertSame(1, $this->gap($status, 'jobs', 'jobs_no_amount'));
        $this->assertSame(1, $this->gap($status, 'jobs', 'jobs_no_revenue'));
        $this->assertSame(0, $this->gap($status, 'jobs', 'jobs_no_people'));
    }

    public function test_a_block_without_key_is_only_a_hint(): void
    {
        $block = BudgetGroup::create(['organization_id' => $this->organization->id, 'year' => 2026, 'name' => 'Rent', 'kind' => 'running', 'plan_amount' => '1000.00']);
        $this->assertSame(1, $this->gap($this->status(), 'blocks', 'blocks_without_accounts'));

        $block->accounts()->sync([$this->expense->id]);
        $status = $this->status();

        $this->assertSame('done', $this->step($status, 'blocks')['state']);
        $this->assertSame(1, $this->gap($status, 'blocks', 'blocks_without_key'));
    }

    public function test_drawings_and_bank_complete_their_steps(): void
    {
        SteeringItem::create(['organization_id' => $this->organization->id, 'year' => 2026, 'employee_id' => $this->anna->id, 'label' => 'Salary', 'amount' => '96000.00']);
        BankAccount::create(['organization_id' => $this->organization->id, 'account_id' => $this->bank->id, 'name' => 'Main bank', 'currency' => 'CHF', 'balance' => '0.00', 'is_active' => true]);
        app(LedgerService::class)->postEntry($this->organization->id, new JournalEntryData('2026-01-01', 'OPEN', 'Opening', [
            new JournalLineData(accountId: (string) $this->bank->id, debit: '5000.00', credit: '0'),
            new JournalLineData(accountId: (string) $this->makeAccount('2800', 'Equity', AccountType::Equity)->id, debit: '0', credit: '5000.00'),
        ]));

        $status = $this->status();
        $this->assertSame('done', $this->step($status, 'drawings')['state']);
        $this->assertSame('done', $this->step($status, 'bank')['state']);

        $accounts = app(SetupStatusService::class)->bankAccounts($this->organization->id, 2026);
        $this->assertSame('5000.00', $accounts[0]['balance_opening']);
    }

    public function test_every_v2_page_renders(): void
    {
        $pages = [
            '/projects/v2' => 'Projects/V2/Overview',
            '/projects/v2/basics' => 'Projects/V2/Basics',
            '/projects/v2/plan' => 'Projects/V2/Plan',
            '/projects/v2/jobs' => 'Projects/V2/Jobs',
            '/projects/v2/reconcile' => 'Projects/V2/Reconcile',
            '/projects/v2/steering' => 'Projects/V2/Steering',
        ];

        foreach ($pages as $url => $component) {
            $this->actAsOrg()->get($url.'?year=2026')
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->component($component)
                    ->where('year', 2026)
                    ->has('status.steps', 11));
        }
    }

    public function test_the_old_pages_stay(): void
    {
        $this->actAsOrg()->get('/projects/steering?year=2026')->assertOk();
        $this->actAsOrg()->get('/projects?year=2026')->assertOk();
    }

    /** @return array<string, mixed> */
    private function status(): array
    {
        return app(SetupStatusService::class)->forYear($this->organization->id, 2026);
    }

    /**
     * @param  array<string, mixed>  $status
     * @return array<string, mixed>
     */
    private function step(array $status, string $key): array
    {
        return collect($status['steps'])->firstWhere('key', $key);
    }

    /** @param  array<string, mixed>  $status */
    private function gap(array $status, string $step, string $key): int
    {
        return collect($this->step($status, $step)['gaps'])->firstWhere('key', $key)['count'] ?? 0;
    }
}
