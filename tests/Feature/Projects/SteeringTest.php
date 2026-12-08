<?php

namespace Tests\Feature\Projects;

use App\Domains\Accounting\DTOs\JournalEntryData;
use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\Budget;
use App\Domains\Accounting\Services\LedgerService;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Payroll\Models\SalarySlip;
use App\Domains\Projects\DTOs\LineAllocationData;
use App\Domains\Projects\Enums\ProjectKind;
use App\Domains\Projects\Enums\ProjectStatus;
use App\Domains\Projects\Models\BudgetGroup;
use App\Domains\Projects\Models\InternalSettlement;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Models\ProjectShare;
use App\Domains\Projects\Models\SteeringItem;
use App\Domains\Projects\Services\AcquisitionService;
use App\Domains\Projects\Services\AllocationCoverageService;
use App\Domains\Projects\Services\SteeringService;
use App\Domains\Users\Models\User;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;
use Tests\Traits\BuildsPostedJournalEntries;
use Tests\Traits\BuildsProjects;
use Tests\Traits\WithAuthenticatedOrganization;

/**
 * Contribution, drawings and what is left per person (spec 009, stage 5),
 * on a worked example.
 */
class SteeringTest extends TestCase
{
    use BuildsPostedJournalEntries, BuildsProjects, RefreshDatabase, WithAuthenticatedOrganization;

    private Employee $anna;

    private Employee $ben;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();
        $this->setUpPostedEntryFixtures();
        $this->enableProjects();
        // No salary: the worked example is about jobs and blocks.
        $this->anna = Employee::factory()->for($this->organization)->create(['first_name' => 'Anna', 'last_name' => 'A', 'gross_salary' => '0.00', 'expense_allowance' => '0.00']);
        $this->ben = Employee::factory()->for($this->organization)->create(['first_name' => 'Ben', 'last_name' => 'B', 'gross_salary' => '0.00', 'expense_allowance' => '0.00']);

        $area = $this->makeProject('AREA', kind: ProjectKind::Area);
        $this->share($area->id, ['anna' => '50', 'ben' => '50']);

        // A: done, booked revenue 1000 and costs 200 -> value 800, area key
        $a = $this->makeProject('A', $area);
        $a->update(['status' => ProjectStatus::Done, 'expected_amount' => '5000.00']);
        app(LedgerService::class)->postEntry($this->organization->id, new JournalEntryData('2026-03-01', 'A-REV', 'x', [
            new JournalLineData(accountId: (string) $this->bank->id, debit: '1000.00', credit: '0'),
            new JournalLineData(accountId: (string) $this->revenue->id, debit: '0', credit: '1000.00', allocations: $this->whole($a)),
        ]));
        app(LedgerService::class)->postEntry($this->organization->id, new JournalEntryData('2026-03-02', 'A-COST', 'x', [
            new JournalLineData(accountId: (string) $this->expense->id, debit: '200.00', credit: '0', allocations: $this->whole($a)),
            new JournalLineData(accountId: (string) $this->bank->id, debit: '0', credit: '200.00'),
        ]));

        // B: possible, expected 500, area key
        $this->makeProject('B', $area)->update(['status' => ProjectStatus::Possible, 'expected_amount' => '500.00', 'billing_month' => '2026-11-01']);

        // C: in progress, expected 300, all Anna's
        $c = $this->makeProject('C', $area);
        $c->update(['status' => ProjectStatus::InProgress, 'expected_amount' => '300.00', 'target_date' => '2026-12-15']);
        $this->share($c->id, ['anna' => '100']);

        // Lost projects count for nobody
        $this->makeProject('L', $area)->update(['status' => ProjectStatus::Lost, 'expected_amount' => '9999.00']);

        // Cost block of 1000, all booked: Anna bears 30 %, Ben 70 %; for her
        // work for everyone Ben pays Anna 1000 as an internal settlement.
        $block = BudgetGroup::create(['organization_id' => $this->organization->id, 'year' => 2026, 'name' => 'Rent', 'kind' => 'running', 'plan_amount' => '1000.00']);
        $rent = $this->makeAccount('6009', 'Rent', AccountType::Expense);
        $block->accounts()->sync([$rent->id]);
        $this->cost($rent, '1000.00', '2026-02-01');
        $block->people()->sync([
            $this->anna->id => ['carry_share' => '30', 'credit_share' => '100'],
            $this->ben->id => ['carry_share' => '70', 'credit_share' => '0'],
        ]);
        InternalSettlement::create(['organization_id' => $this->organization->id, 'year' => 2026, 'label' => 'Bookkeeping', 'from_employee_id' => $this->ben->id, 'to_employee_id' => $this->anna->id, 'amount' => '1000.00']);

        SteeringItem::create(['organization_id' => $this->organization->id, 'year' => 2026, 'employee_id' => $this->anna->id, 'label' => 'Salary', 'amount' => '2000.00']);
        app(AcquisitionService::class)->save(null, $this->organization->id, [
            'item' => 'Keyboard', 'purchased_on' => '2026-05-05', 'quantity' => '1', 'unit_price' => '100', 'status' => 'delivered',
        ], [['employee_id' => $this->ben->id, 'share' => '100']]);
    }

    public function test_the_worked_example(): void
    {
        $data = app(SteeringService::class)->forYear($this->organization->id, 2026);
        $people = collect($data['people'])->keyBy('name');
        $anna = $people['Anna A'];
        $ben = $people['Ben B'];

        $this->assertSame('400.00', $anna['by_status']['done']);
        $this->assertSame('250.00', $ben['by_status']['possible']);
        $this->assertSame('300.00', $anna['by_status']['in_progress']);
        $this->assertSame('0.00', $ben['by_status']['in_progress']);

        // B is only quoted: shown beside, not counted.
        $this->assertSame('700.00', $anna['contribution']);
        $this->assertSame('400.00', $ben['contribution']);
        $this->assertSame('250.00', $anna['prospects']);
        $this->assertSame('250.00', $ben['prospects']);
        $this->assertSame('B', $ben['prospect_jobs'][0]['code']);
        $this->assertSame('700.00', $anna['effect']);
        $this->assertSame('-1700.00', $ben['effect']);
        $this->assertSame('1400.00', $anna['value']);
        $this->assertSame('-1300.00', $ben['value']);
        $this->assertSame('2000.00', $anna['drawn']);
        $this->assertSame('100.00', $ben['drawn']);
        $this->assertSame('-600.00', $anna['play']);
        $this->assertSame('-1400.00', $ben['play']);
        // The settlement moves money between them; the rent is a real cost.
        $this->assertSame('-2000.00', $data['totals']['play']);
        $this->assertSame('1000.00', $anna['settlements']);
        $this->assertSame('-1000.00', $ben['settlements']);
    }

    public function test_an_invoiced_job_counts_and_still_expects_what_is_not_invoiced(): void
    {
        Project::query()->where('code', 'A')->update(['status' => ProjectStatus::Invoiced->value]);

        $data = app(SteeringService::class)->forYear($this->organization->id, 2026);
        $anna = collect($data['people'])->keyBy('name')['Anna A'];

        // Booked 800 plus the 4000 of 5000 not invoiced yet, half each.
        $this->assertSame('2400.00', $anna['by_status']['invoiced']);
        $this->assertSame('2700.00', $anna['contribution']);
        $this->assertContains('A', array_column($data['open_payments'], 'code'), 'Invoiced in part, the rest is still expected.');
    }

    public function test_a_block_without_a_key_is_borne_equally_and_credits_nobody(): void
    {
        $software = BudgetGroup::create(['organization_id' => $this->organization->id, 'year' => 2026, 'name' => 'Software', 'kind' => 'running', 'plan_amount' => '200.00']);
        $account = $this->makeAccount('6039', 'Software', AccountType::Expense);
        $software->accounts()->sync([$account->id]);
        $this->cost($account, '200.00', '2026-04-01');

        $people = collect(app(SteeringService::class)->forYear($this->organization->id, 2026)['people'])->keyBy('name');

        $this->assertSame('600.00', $people['Anna A']['effect']);
        $this->assertSame('-1800.00', $people['Ben B']['effect']);
    }

    public function test_open_jobs_are_shown_but_not_counted(): void
    {
        $open = $this->makeProject('O', Project::query()->where('code', 'AREA')->first());
        $open->update(['status' => ProjectStatus::Pipeline, 'expected_amount' => '200.00', 'billing_month' => '2026-10-01']);

        $people = collect(app(SteeringService::class)->forYear($this->organization->id, 2026)['people'])->keyBy('name');

        $this->assertSame('100.00', $people['Anna A']['by_status']['pipeline']);
        $this->assertSame('350.00', $people['Anna A']['prospects']);
        $this->assertSame('-600.00', $people['Anna A']['play']);
    }

    public function test_open_jobs_with_a_payment_date_are_listed_apart_and_not_counted(): void
    {
        $area = Project::query()->where('code', 'AREA')->first();
        $this->makeProject('P1', $area)->update(['status' => ProjectStatus::Pipeline, 'expected_amount' => '400.00', 'payment_expected_on' => '2026-12-20']);
        $this->makeProject('P2', $area)->update(['status' => ProjectStatus::Pipeline, 'expected_amount' => '700.00', 'payment_expected_on' => '2027-02-10']);
        // Only a billing month, no payment date: not listed.
        $this->makeProject('P3', $area)->update(['status' => ProjectStatus::Pipeline, 'expected_amount' => '900.00', 'billing_month' => '2026-12-01']);
        // A quote sent, even with a payment date: not listed.
        $this->makeProject('Q', $area)->update(['status' => ProjectStatus::Possible, 'expected_amount' => '800.00', 'payment_expected_on' => '2026-12-05']);

        $data = app(SteeringService::class)->forYear($this->organization->id, 2026);

        $this->assertSame(['P1'], array_column($data['pending_payments'], 'code'));
        $p1 = $data['pending_payments'][0];
        $this->assertSame('400.00', $p1['expected']);
        $this->assertSame('2026-12-20', $p1['payment_expected_on']);
        $this->assertSame('pipeline', $p1['status']);
        $this->assertSame([['name' => 'Anna A', 'part' => '200.00'], ['name' => 'Ben B', 'part' => '200.00']], $p1['people']);
        $this->assertSame(['P2'], array_column($data['pending_payments_next_year'], 'code'));
        $this->assertSame('700.00', $data['pending_payments_next_year'][0]['expected']);

        $this->assertSame(['C'], array_column($data['open_payments'], 'code'), 'The sure payments stay as they are.');
        $this->assertSame('300.00', collect($data['people'])->keyBy('name')['Anna A']['contribution_expected']);
    }

    public function test_amounts_expected_after_the_year_are_shown_but_not_counted(): void
    {
        $next = $this->makeProject('N', Project::query()->where('code', 'AREA')->first());
        $next->update(['status' => ProjectStatus::InProgress, 'expected_amount' => '1000.00', 'billing_month' => '2027-02-01']);

        $people = collect(app(SteeringService::class)->forYear($this->organization->id, 2026)['people'])->keyBy('name');

        $this->assertSame('500.00', $people['Anna A']['later']);
        $this->assertSame('N', $people['Anna A']['later_jobs'][0]['code']);
        $this->assertSame('2027-02', $people['Anna A']['later_jobs'][0]['billing']);
        $this->assertSame('-600.00', $people['Anna A']['play']);

        $people2027 = collect(app(SteeringService::class)->forYear($this->organization->id, 2027)['people'])->keyBy('name');
        $this->assertSame('500.00', $people2027['Anna A']['by_status']['in_progress'], 'In its own year it counts.');
        $this->assertSame('0.00', $people2027['Anna A']['later']);
    }

    public function test_the_play_splits_into_received_and_still_expected(): void
    {
        $data = app(SteeringService::class)->forYear($this->organization->id, 2026);
        $anna = collect($data['people'])->keyBy('name')['Anna A'];

        $this->assertSame('400.00', $anna['contribution_received']);
        $this->assertSame('300.00', $anna['contribution_expected']);

        $this->assertCount(1, $data['open_payments'], 'Only C: A is received, B only quoted.');
        $c = $data['open_payments'][0];
        $this->assertSame('C', $c['code']);
        $this->assertSame('300.00', $c['expected']);
        $this->assertSame('2026-12', $c['billing']);
        $this->assertSame([['name' => 'Anna A', 'part' => '300.00']], $c['people']);
        $this->assertSame([], $c['invoices']);
    }

    public function test_the_payment_date_is_set_from_the_list_and_places_the_amount(): void
    {
        $c = Project::query()->where('code', 'C')->first();

        $this->actAsOrg()->put("/projects/{$c->id}/payment-date", ['payment_expected_on' => '2027-01-15'])->assertSessionHasNoErrors();
        $this->assertSame('2027-01-15', $c->refresh()->payment_expected_on?->toDateString());

        $data = app(SteeringService::class)->forYear($this->organization->id, 2026);
        $anna = collect($data['people'])->keyBy('name')['Anna A'];
        $this->assertSame('0.00', $anna['contribution_expected'], 'The payment date wins over the target date.');
        $this->assertSame('300.00', $anna['later']);
        $this->assertSame([], $data['open_payments']);
        $this->assertSame(['C'], array_column($data['open_payments_next_year'], 'code'), 'It moves to the tab of the next year.');
        $this->assertSame('2027-01-15', $data['open_payments_next_year'][0]['payment_expected_on']);

        $this->actAsOrg()->put("/projects/{$c->id}/payment-date", ['payment_expected_on' => '2026-11-30']);
        $open = app(SteeringService::class)->forYear($this->organization->id, 2026)['open_payments'];
        $this->assertSame('2026-11-30', $open[0]['payment_expected_on']);
        $this->assertSame('2026-11', $open[0]['billing']);

        $this->actAsOrg()->put("/projects/{$c->id}/payment-date", ['payment_expected_on' => null]);
        $this->assertNull($c->refresh()->payment_expected_on);
    }

    public function test_a_done_job_without_any_revenue_is_flagged(): void
    {
        $area = Project::query()->where('code', 'AREA')->first();
        $this->makeProject('D', $area)->update(['status' => ProjectStatus::Done, 'expected_amount' => '450.00', 'billing_month' => '2026-04-01']);

        $data = app(SteeringService::class)->forYear($this->organization->id, 2026);

        $this->assertSame(['D'], array_column($data['done_without_revenue'], 'code'), 'A has its revenue booked.');
        $this->assertContains('D', array_column($data['open_payments'], 'code'));
    }

    public function test_each_block_shows_how_its_numbers_come_about(): void
    {
        $budgeted = BudgetGroup::create(['organization_id' => $this->organization->id, 'year' => 2026, 'name' => 'Office', 'kind' => 'running']);
        $budgeted->accounts()->sync([$this->expense->id]);
        Budget::create(['organization_id' => $this->organization->id, 'account_id' => $this->expense->id, 'fiscal_year' => 2026, 'monthly_amount' => '25.00']);

        $blocks = collect(app(SteeringService::class)->forYear($this->organization->id, 2026)['blocks'])->keyBy('name');

        $rent = $blocks['Rent'];
        $this->assertTrue($rent['plan_fixed']);
        $this->assertFalse($rent['carry_equal']);
        $this->assertSame('30', $rent['people'][$this->anna->id]['carry_share']);
        $this->assertSame('-300.00', $rent['people'][$this->anna->id]['burden']);
        $this->assertArrayNotHasKey('credit', $rent['people'][$this->anna->id], 'A block credits nobody since 2026-10-22.');

        $office = $blocks['Office'];
        $this->assertFalse($office['plan_fixed']);
        $this->assertTrue($office['carry_equal']);
        $this->assertSame('300.00', $office['plan']);
        $this->assertSame('300.00', $office['accounts'][0]['yearly']);
        $this->assertSame('50', $office['people'][$this->ben->id]['carry_share']);
    }

    public function test_a_project_without_any_key_is_reported_as_unshared(): void
    {
        $this->makeProject('LOOSE')->update(['status' => ProjectStatus::InProgress, 'expected_amount' => '123.00', 'billing_month' => '2026-09-01']);

        $data = app(SteeringService::class)->forYear($this->organization->id, 2026);
        $this->assertSame('123.00', $data['unshared']);
        // Named, so the page can lead straight to the job.
        $this->assertSame([['LOOSE', '123.00']], array_map(fn (array $job) => [$job['code'], $job['amount']], $data['unshared_jobs']));
    }

    public function test_the_page_and_exports_are_seen_by_admins_but_changed_by_owners(): void
    {
        $this->actAsOrg()->get('/projects/steering?year=2026')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Projects/Steering')->has('steering.people', 2)->has('groups')->has('blockOptions.kinds')->has('steering.blocks.0.id'));
        // The general costs have a page of their own.
        $this->actAsOrg()->get('/projects/general-costs?year=2026')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Projects/GeneralCosts')->where('canSteer', true)->has('steering.people', 2)->has('steering.blocks.0.people')->has('groups')->has('allocationOptions.projects')->has('allocationOptions.employees'));
        $this->assertStringContainsString('Anna A', $this->actAsOrg()->get('/projects/steering/export/csv?year=2026')->streamedContent());
        $this->actAsOrg()->get('/projects/steering/export/pdf?year=2026')->assertOk();

        $admin = User::factory()->create(['onboarding_completed_at' => now()]);
        $this->organization->users()->attach($admin->id, ['role' => 'admin']);
        $this->assignOrganizationRole($admin, $this->organization, 'admin');
        // Spec 012: seen from accountants up, keys stay with owners.
        $this->actingAs($admin)->withSession(['current_organization_id' => $this->organization->id])
            ->get('/projects/steering?year=2026')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canSteer', false)->where('groups.0.people', []));
        $this->actingAs($admin)->withSession(['current_organization_id' => $this->organization->id])
            ->get('/projects/general-costs?year=2026')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canSteer', false)->where('groups.0.people', []));
        $this->actingAs($admin)->withSession(['current_organization_id' => $this->organization->id])
            ->post('/projects/steering/items', ['year' => 2026, 'employee_id' => $this->ben->id, 'label' => 'x', 'amount' => '1.00'])
            ->assertForbidden();
    }

    public function test_plan_items_are_added_and_removed(): void
    {
        $this->actAsOrg()->post('/projects/steering/items', [
            'year' => 2026, 'employee_id' => $this->ben->id, 'label' => '13th salary', 'amount' => '3076.93',
        ])->assertSessionHasNoErrors();

        $item = SteeringItem::query()->where('label', '13th salary')->sole();
        $this->actAsOrg()->delete("/projects/steering/items/{$item->id}")->assertSessionHasNoErrors();
        $this->assertNull($item->fresh());
    }

    public function test_keys_are_set_on_projects_and_blocks_by_owners(): void
    {
        $project = $this->makeProject('NEWKEY');

        $this->actAsOrg()->put("/projects/{$project->id}", [
            'code' => 'NEWKEY', 'name' => 'New', 'kind' => 'project', 'status' => 'possible',
            'shares' => [['employee_id' => $this->anna->id, 'share' => '25'], ['employee_id' => $this->ben->id, 'share' => '75']],
        ])->assertSessionHasNoErrors();
        $this->assertSame(['25.0000', '75.0000'], ProjectShare::query()->where('cost_center_id', $project->id)->orderBy('share')->pluck('share')->map(fn ($s) => (string) $s)->all());

        $block = BudgetGroup::query()->where('name', 'Rent')->sole();
        $this->actAsOrg()->put("/projects/plan/{$block->id}", [
            'name' => 'Rent', 'kind' => 'running', 'plan_amount' => '1000',
            'people' => [['employee_id' => $this->anna->id, 'carry_share' => '50', 'credit_share' => '0'], ['employee_id' => $this->ben->id, 'carry_share' => '50', 'credit_share' => '100']],
        ])->assertSessionHasNoErrors();
        $this->assertSame('100.0000', (string) $block->people()->where('employees.id', $this->ben->id)->first()->pivot->credit_share);
    }

    public function test_expected_amounts_count_only_in_their_year(): void
    {
        // Invoiced last year, nothing booked this year: worth nothing now.
        $old = $this->makeProject('OLD', Project::query()->where('code', 'AREA')->sole());
        $old->update(['status' => ProjectStatus::Done, 'expected_amount' => '50000.00', 'billing_month' => '2025-06-01']);

        $people = collect(app(SteeringService::class)->forYear($this->organization->id, 2026)['people'])->keyBy('name');
        $this->assertSame('400.00', $people['Anna A']['by_status']['done']);

        $people2027 = collect(app(SteeringService::class)->forYear($this->organization->id, 2027)['people'])->keyBy('name');
        $this->assertSame('0.00', $people2027['Anna A']['by_status']['possible'], 'B is billed in 2026, not 2027.');
    }

    public function test_booked_salary_counts_each_employer_contribution_once_and_skips_drafts(): void
    {
        $slip = fn (bool $counted) => SalarySlip::create([
            'organization_id' => $this->organization->id,
            'employee_id' => $this->anna->id,
            'period_month' => $counted ? 3 : 4,
            'period_year' => 2026,
            'gross_salary' => '1000.00',
            'net_salary' => '900.00',
            'booked_externally' => $counted,
            'deductions' => ['avs_employer' => '50.00', 'ac_employer' => '10.00', 'total_employer' => '60.00', 'avs_employee' => '50.00'],
            'adjustments' => ['reimbursement_amount' => '50.00'],
        ]);
        $slip(true);
        $slip(false);

        $people = collect(app(SteeringService::class)->forYear($this->organization->id, 2026)['people'])->keyBy('name');

        $this->assertSame('1110.00', $people['Anna A']['booked_salary']);
    }

    public function test_a_person_who_left_keeps_their_part(): void
    {
        $this->ben->update(['is_active' => false]);

        $data = app(SteeringService::class)->forYear($this->organization->id, 2026);

        $this->assertSame('-2000.00', $data['totals']['play'], 'Ben\'s part is still counted.');
        $this->assertCount(2, $data['people']);
    }

    public function test_block_keys_must_add_up(): void
    {
        $block = BudgetGroup::query()->where('name', 'Rent')->sole();

        $this->actAsOrg()->put("/projects/plan/{$block->id}", [
            'name' => 'Rent', 'kind' => 'running', 'plan_amount' => '1000',
            'people' => [['employee_id' => $this->anna->id, 'carry_share' => '50', 'credit_share' => '0'], ['employee_id' => $this->ben->id, 'carry_share' => '30', 'credit_share' => '0']],
        ])->assertSessionHasErrors('people');

        $this->actAsOrg()->put("/projects/plan/{$block->id}", [
            'name' => 'Rent', 'kind' => 'running', 'plan_amount' => '1000',
            'people' => [['employee_id' => $this->anna->id, 'carry_share' => '50', 'credit_share' => '60'], ['employee_id' => $this->ben->id, 'carry_share' => '50', 'credit_share' => '0']],
        ])->assertSessionHasErrors('people');
    }

    public function test_keys_are_hidden_from_everyone_but_owners(): void
    {
        $viewer = User::factory()->create(['onboarding_completed_at' => now()]);
        $this->organization->users()->attach($viewer->id, ['role' => 'viewer']);
        $this->assignOrganizationRole($viewer, $this->organization, 'viewer');

        $this->actingAs($viewer)->withSession(['current_organization_id' => $this->organization->id])
            ->get('/projects/general-costs?year=2026')
            ->assertForbidden();
    }

    /** @param  array<string, string>  $shares */
    private function share(int $projectId, array $shares): void
    {
        foreach ($shares as $who => $share) {
            ProjectShare::create([
                'organization_id' => $this->organization->id,
                'cost_center_id' => $projectId,
                'employee_id' => $who === 'anna' ? $this->anna->id : $this->ben->id,
                'share' => $share,
            ]);
        }
    }

    public function test_only_the_actual_is_borne(): void
    {
        // Half the rent is still to come: only what is booked is borne.
        $block = BudgetGroup::query()->where('name', 'Rent')->sole();
        $block->update(['plan_amount' => '2000.00']);

        $rent = collect(app(SteeringService::class)->forYear($this->organization->id, 2026)['blocks'])->keyBy('name')['Rent'];

        $this->assertSame('1000.00', $rent['actual']);
        $this->assertSame('-300.00', $rent['people'][$this->anna->id]['burden']);
        $this->assertSame('-700.00', $rent['people'][$this->ben->id]['burden']);
    }

    public function test_a_booking_counts_once_in_the_block_at_a_person_or_as_an_acquisition(): void
    {
        $office = BudgetGroup::create(['organization_id' => $this->organization->id, 'year' => 2026, 'name' => 'Office', 'kind' => 'running', 'plan_amount' => '500.00']);
        $material = $this->makeAccount('6049', 'Material', AccountType::Expense);
        $assets = $this->makeAccount('1509', 'Equipment', AccountType::Asset);
        $office->accounts()->sync([$material->id]);
        $general = app(AllocationCoverageService::class)->generalProject($this->organization->id);
        $ledger = app(LedgerService::class);
        $post = fn (string $ref, array $lines) => $ledger->postEntry($this->organization->id, new JournalEntryData('2026-04-01', $ref, 'x', $lines));
        $credit = fn (string $amount) => new JournalLineData(accountId: (string) $this->bank->id, debit: '0', credit: $amount);

        // Unallocated and "General": both stay in the block.
        $this->cost($material, '100.00', '2026-04-01');
        $post('ALLG', [new JournalLineData(accountId: (string) $material->id, debit: '80.00', credit: '0', allocations: $this->whole($general)), $credit('80.00')]);
        // To a person, alone or with "General": charged to the person.
        $post('ANNA', [new JournalLineData(accountId: (string) $material->id, debit: '50.00', credit: '0', allocations: [new LineAllocationData(projectId: null, employeeId: $this->anna->id)]), $credit('50.00')]);
        $post('BEN', [new JournalLineData(accountId: (string) $material->id, debit: '40.00', credit: '0', allocations: [new LineAllocationData(projectId: $general->id, employeeId: $this->ben->id)]), $credit('40.00')]);
        // A receipt with an asset and a small part, both acquisitions of Ben.
        $receipt = $post('SHOP', [
            new JournalLineData(accountId: (string) $assets->id, debit: '200.00', credit: '0'),
            new JournalLineData(accountId: (string) $material->id, debit: '30.00', credit: '0', allocations: $this->whole($general)),
            $credit('230.00'),
        ]);
        foreach (['Monitor' => '200', 'Cable' => '30'] as $item => $price) {
            app(AcquisitionService::class)->save(null, $this->organization->id, [
                'item' => $item, 'purchased_on' => '2026-04-01', 'quantity' => '1', 'unit_price' => $price, 'status' => 'delivered', 'journal_entry_id' => $receipt->id,
            ], [['employee_id' => $this->ben->id, 'share' => '100']]);
        }

        // Material bought earlier and moved to assets in an entry that also
        // writes assets off: the credit is no general cost.
        $writeOff = $this->makeAccount('6829', 'Write-offs', AccountType::Expense);
        $post('RECLASS', [
            new JournalLineData(accountId: (string) $assets->id, debit: '20.00', credit: '0'),
            new JournalLineData(accountId: (string) $material->id, debit: '0', credit: '20.00'),
            new JournalLineData(accountId: (string) $writeOff->id, debit: '219.00', credit: '0'),
            new JournalLineData(accountId: (string) $assets->id, debit: '0', credit: '219.00'),
        ]);

        $data = app(SteeringService::class)->forYear($this->organization->id, 2026);
        $block = collect($data['blocks'])->keyBy('name')['Office'];
        $people = collect($data['people'])->keyBy('name');

        $this->assertSame('180.00', $block['actual']);
        $this->assertSame('-90.00', $block['people'][$this->anna->id]['burden']);
        $this->assertSame('50.00', $people['Anna A']['assigned_costs']);
        $this->assertSame('40.00', $people['Ben B']['assigned_costs']);
        $this->assertSame('330.00', $people['Ben B']['acquisitions'], 'Keyboard, monitor and cable.');
        $this->assertSame('0.00', $people['Anna A']['general'], '"General" in a block counts there only.');
        $this->assertSame('2050.00', $people['Anna A']['drawn']);

        $rows = collect($this->actAsOrg()->getJson("/projects/plan/{$office->id}/lines")->json('rows'))->keyBy('reference');
        $this->assertSame('0.00', $rows['SHOP']['in_block']);
        $this->assertSame('30.00', $rows['SHOP']['at_acquisitions']);
        $this->assertSame('0.00', $rows['ANNA']['in_block']);
        $this->assertSame('80.00', $rows['ALLG']['in_block']);
    }

    public function test_general_costs_counted_in_a_block_are_shown_at_the_general_job(): void
    {
        $office = BudgetGroup::create(['organization_id' => $this->organization->id, 'year' => 2026, 'name' => 'Office', 'kind' => 'running', 'plan_amount' => '500.00']);
        $material = $this->makeAccount('6049', 'Material', AccountType::Expense);
        $office->accounts()->sync([$material->id]);
        $general = app(AllocationCoverageService::class)->generalProject($this->organization->id);
        app(LedgerService::class)->postEntry($this->organization->id, new JournalEntryData('2026-04-01', 'ALLG', 'x', [
            new JournalLineData(accountId: (string) $material->id, debit: '80.00', credit: '0', allocations: $this->whole($general)),
            new JournalLineData(accountId: (string) $this->bank->id, debit: '0', credit: '80.00'),
        ]));

        $data = app(SteeringService::class)->forYear($this->organization->id, 2026);
        $anna = collect($data['people'])->keyBy('name')['Anna A'];
        $row = collect($anna['jobs'])->firstWhere('code', AllocationCoverageService::GENERAL_CODE);

        // Booked on "General" like the job list shows it, counted in the block.
        $this->assertNotNull($row, 'The general job is listed even when nothing of it is left.');
        $this->assertSame('0.00', $row['part']);
        $this->assertSame('-40.00', $row['elsewhere_part']);
        $this->assertSame('700.00', $anna['contribution']);
    }

    public function test_general_costs_count_with_what_the_year_still_expects(): void
    {
        Carbon::setTestNow('2026-06-30 10:00:00');
        $office = BudgetGroup::create(['organization_id' => $this->organization->id, 'year' => 2026, 'name' => 'Office', 'kind' => 'running', 'plan_amount' => '1200.00']);
        $supplies = $this->makeAccount('6049', 'Supplies', AccountType::Expense);
        $office->accounts()->sync([$supplies->id]);
        $this->cost($supplies, '300.00', '2026-03-01');

        $data = app(SteeringService::class)->forYear($this->organization->id, 2026);
        Carbon::setTestNow();
        $block = collect($data['blocks'])->keyBy('name')['Office'];
        $anna = collect($data['people'])->keyBy('name')['Anna A'];

        // Booked 300 of a plan of 1200: the year expects 1200, half each.
        $this->assertSame('300.00', $block['actual']);
        $this->assertSame('1200.00', $block['expected']);
        $this->assertSame('-600.00', $block['people'][$this->anna->id]['expected_effect']);
        // Booked: rent 300 and office 150 against the settlement of 1000.
        $this->assertSame('550.00', $anna['effect']);
        $this->assertSame('100.00', $anna['effect_expected']);
        $this->assertSame(Money::add($anna['contribution'], '100.00'), $anna['value'], 'Earned counts with the expected costs.');
        $this->assertSame(Money::subtract($anna['value'], $anna['drawn']), $anna['play']);
    }

    public function test_owners_keep_internal_settlements_on_the_general_costs_page(): void
    {
        $job = Project::query()->where('code', 'C')->sole();
        $this->actAsOrg()->post('/projects/settlements', [
            'year' => 2026, 'label' => 'Tax return', 'from_employee_id' => $this->anna->id, 'to_employee_id' => $this->ben->id, 'cost_center_id' => $job->id, 'amount' => '400',
        ])->assertSessionHasNoErrors();
        $this->actAsOrg()->post('/projects/settlements', [
            'year' => 2026, 'label' => 'Self', 'from_employee_id' => $this->anna->id, 'to_employee_id' => $this->anna->id, 'amount' => '1',
        ])->assertSessionHasErrors('to_employee_id');

        $settlement = InternalSettlement::query()->where('label', 'Tax return')->sole();
        $this->actAsOrg()->get('/projects/general-costs?year=2026')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('steering.settlements', 2)->where('steering.settlements.1.project.id', $job->id)->has('jobOptions'));
        $people = collect(app(SteeringService::class)->forYear($this->organization->id, 2026)['people'])->keyBy('name');
        $this->assertSame('600.00', $people['Anna A']['settlements']);
        $this->assertSame('-600.00', $people['Ben B']['settlements']);

        $this->actAsOrg()->put("/projects/settlements/{$settlement->id}", [
            'year' => 2026, 'label' => 'Tax return 2025', 'from_employee_id' => $this->anna->id, 'to_employee_id' => $this->ben->id, 'amount' => '450',
        ])->assertSessionHasNoErrors();
        $this->assertSame('450.00', (string) $settlement->fresh()->amount);
        $this->assertNull($settlement->fresh()->cost_center_id);

        $admin = User::factory()->create(['onboarding_completed_at' => now()]);
        $this->organization->users()->attach($admin->id, ['role' => 'admin']);
        $this->assignOrganizationRole($admin, $this->organization, 'admin');
        $this->actingAs($admin)->withSession(['current_organization_id' => $this->organization->id])
            ->delete("/projects/settlements/{$settlement->id}")->assertForbidden();

        $this->actAsOrg()->delete("/projects/settlements/{$settlement->id}")->assertSessionHasNoErrors();
        $this->assertNull($settlement->fresh());
    }

    private function cost(Account $account, string $amount, string $date): void
    {
        app(LedgerService::class)->postEntry($this->organization->id, new JournalEntryData($date, null, 'Cost', [
            new JournalLineData(accountId: (string) $account->id, debit: $amount, credit: '0'),
            new JournalLineData(accountId: (string) $this->bank->id, debit: '0', credit: $amount),
        ]));
    }
}
