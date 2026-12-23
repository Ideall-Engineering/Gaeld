<?php

namespace Tests\Feature\Dashboard;

use App\Domains\Accounting\Constants\AccountCode;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Models\InvoicePayment;
use App\Domains\Payroll\Models\DeductionRate;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Payroll\Models\SalarySlip;
use App\Domains\Projects\Enums\ProjectStatus;
use App\Domains\Projects\Models\Acquisition;
use App\Domains\Projects\Models\InvoiceProject;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Models\ProjectShare;
use App\Domains\Projects\Services\ExpectedExpensesService;
use App\Domains\Projects\Services\SalaryCostsService;
use App\Support\ChartCategory;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;
use Tests\Traits\BuildsProjects;
use Tests\Traits\WithAuthenticatedOrganization;

/**
 * The renewed dashboard: what is left to do, the steering tiles, who earns
 * how much by month, the chart over three years and the month view.
 */
class DashboardOverviewTest extends TestCase
{
    use BuildsProjects, RefreshDatabase, WithAuthenticatedOrganization;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-20 10:00:00');
        $this->setUpOrganization();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_without_the_projects_module_there_are_no_steering_figures(): void
    {
        $this->actAsOrg()->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Dashboard')
                ->where('steering', null)
                ->has('todos')
                ->has('chartMonths', 36)
                ->where('currentYear', 2026)
                ->missing('recentTransactions')
                ->missing('monthlyAccounts')
                ->missing('budgetSummary')
                ->missing('liquidityForecast'));
    }

    public function test_the_year_can_be_chosen(): void
    {
        $this->actAsOrg()->get('/dashboard?year=2025')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('displayYear', 2025)
                ->where('chartMonths.0.key', '2024-01')
                ->where('chartMonths.35.key', '2026-12'));
    }

    public function test_the_month_view_wants_a_month(): void
    {
        $this->actAsOrg()->getJson('/dashboard/month?month=september')->assertUnprocessable();
    }

    public function test_the_month_view_names_the_chart_categories(): void
    {
        $this->actAsOrg()->getJson('/dashboard/month?month=2026-11')
            ->assertOk()
            ->assertJsonPath('categories.revenue', ChartCategory::REVENUE)
            ->assertJsonPath('categories.expenses', ChartCategory::EXPENSES);
    }

    public function test_people_earn_by_the_day_of_payment_and_by_due_day(): void
    {
        $this->enableProjects();
        $anna = Employee::factory()->for($this->organization)->create(['first_name' => 'Anna', 'last_name' => 'A', 'is_active' => true]);
        $job = $this->makeProject('J1');
        $job->update(['status' => ProjectStatus::InProgress]);
        ProjectShare::create(['organization_id' => $this->organization->id, 'cost_center_id' => $job->id, 'employee_id' => $anna->id, 'share' => '100']);

        // Paid in October: 1081 with VAT is 1000 net.
        $paid = $this->invoiceFor($job, ['status' => 'paid', 'subtotal' => '1000.00', 'total' => '1081.00', 'due_date' => '2026-10-10']);
        InvoicePayment::create([
            'organization_id' => $this->organization->id,
            'invoice_id' => $paid->id,
            'amount' => '1081.00',
            'payment_date' => '2026-10-05',
        ]);
        // Still open, due in November: 500 net.
        $this->invoiceFor($job, ['status' => 'sent', 'subtotal' => '500.00', 'total' => '540.50', 'due_date' => '2026-11-15']);

        $this->actAsOrg()->get('/dashboard?year=2026')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('steering.people', 1)
                ->where('steering.people.0.name', 'Anna A')
                ->where('steering.people.0.months.9.booked', '1000.00')
                ->where('steering.people.0.months.10.expected', '500.00')
                ->where('steering.people.0.received', '1000.00')
                ->where('steering.income.groups.0.key', 'invoice')
                ->where('steering.income.groups.0.amount', '500.00')
                ->has('steering.expenses.groups', 5)
                ->has('steering.result.profit_before')
                ->has('steering.forecast')
                ->missing('steering.people.0.jobs'));
    }

    public function test_the_chart_months_are_split_by_category(): void
    {
        $this->actAsOrg()->get('/dashboard?year=2026')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('chartMonths.0.revenue_by', 2)
                ->has('chartMonths.0.expenses_by', 5)
                ->where('chartMonths.0.revenue_by.other', '0.00')
                ->where('chartMonths.0.expenses_by.wages', '0.00'));
    }

    public function test_a_person_has_a_page_of_their_own(): void
    {
        $this->enableProjects();
        $anna = Employee::factory()->for($this->organization)->create(['first_name' => 'Anna', 'last_name' => 'A', 'is_active' => true]);
        $job = $this->makeProject('J1');
        $job->update(['status' => ProjectStatus::InProgress]);
        ProjectShare::create(['organization_id' => $this->organization->id, 'cost_center_id' => $job->id, 'employee_id' => $anna->id, 'share' => '100']);
        $paid = $this->invoiceFor($job, ['status' => 'paid', 'subtotal' => '1000.00', 'total' => '1081.00', 'due_date' => '2026-10-10']);
        InvoicePayment::create([
            'organization_id' => $this->organization->id,
            'invoice_id' => $paid->id,
            'amount' => '1081.00',
            'payment_date' => '2026-10-05',
        ]);

        $this->actAsOrg()->get("/dashboard/people/{$anna->id}?year=2026")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Dashboard/Person')
                ->where('year', 2026)
                ->where('person.name', 'Anna A')
                ->has('person.worked')
                ->has('person.paid')
                ->has('person.invoiced_open')
                ->has('person.not_invoiced')
                ->has('person.shared_costs')
                ->has('person.own_costs')
                ->has('work')
                ->has('costs')
                ->missing('person.jobs')
                ->missing('person.months')
                ->missing('month')
                ->has('people', 1));
    }

    public function test_the_person_page_shows_work_and_costs_of_everyone_and_the_play_adds_up(): void
    {
        $this->enableProjects();
        $anna = Employee::factory()->for($this->organization)->create(['first_name' => 'Anna', 'last_name' => 'A', 'is_active' => true]);
        $ben = Employee::factory()->for($this->organization)->create(['first_name' => 'Ben', 'last_name' => 'B', 'is_active' => true]);
        $together = $this->makeProject('J1');
        $together->update(['status' => ProjectStatus::InProgress, 'expected_amount' => '2000.00']);
        ProjectShare::create(['organization_id' => $this->organization->id, 'cost_center_id' => $together->id, 'employee_id' => $anna->id, 'share' => '50']);
        ProjectShare::create(['organization_id' => $this->organization->id, 'cost_center_id' => $together->id, 'employee_id' => $ben->id, 'share' => '50']);
        $alone = $this->makeProject('J2');
        $alone->update(['status' => ProjectStatus::InProgress, 'expected_amount' => '600.00']);
        ProjectShare::create(['organization_id' => $this->organization->id, 'cost_center_id' => $alone->id, 'employee_id' => $ben->id, 'share' => '100']);
        $laptop = Acquisition::create(['organization_id' => $this->organization->id, 'item' => 'Laptop', 'purchased_on' => '2026-05-04', 'quantity' => '1', 'unit_price' => '300.00', 'gross_amount' => '300.00', 'net_amount' => '300.00', 'status' => 'delivered']);
        $laptop->people()->attach($anna->id, ['share' => '100']);

        $this->actAsOrg()->get("/dashboard/people/{$anna->id}?year=2026")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('work', 2)
                ->where('work.0.code', 'J1')
                ->where('work.0.shared', true)
                ->where('work.0.state', 'working')
                ->where("work.0.parts.{$anna->id}", '1000.00')
                ->where("work.0.parts.{$ben->id}", '1000.00')
                ->where('work.1.code', 'J2')
                ->where('work.1.shared', false)
                ->has('work.1.parts', 1)
                ->where("work.1.parts.{$ben->id}", '600.00')
                ->has('costs', 3)
                // What payroll still expects, October to December, each their own.
                ->where('costs.0.kind', 'wages')
                ->where('costs.0.wage', 'salary')
                ->where('costs.0.payment', 'expected')
                ->where('costs.0.months', [10, 11, 12])
                ->where("costs.0.parts.{$anna->id}", '18000.00')
                ->where("costs.0.parts.{$ben->id}", '18000.00')
                ->where('costs.0.total', '36000.00')
                // With the statutory employer contributions on them.
                ->where('costs.1.kind', 'wages')
                ->where('costs.1.wage', 'social')
                ->where('costs.2.label', 'Laptop')
                ->where('costs.2.kind', 'acquisitions')
                ->where('costs.2.payment', 'open')
                ->where('costs.2.shared', false)
                ->where("costs.2.parts.{$anna->id}", '300.00')
                // Worked less shared costs less drawn is the steering's play;
                // the salaries listed with the costs leave it as it is.
                ->where('person.worked', '1000.00')
                ->where('person.shared_costs', '0.00')
                ->where('person.own_costs', '300.00')
                ->where('person.planned_items', '0.00')
                ->where('person.play', '700.00'));
    }

    public function test_salaries_are_listed_booked_and_expected_without_what_a_cost_block_carries(): void
    {
        $anna = Employee::factory()->for($this->organization)->create(['has_thirteenth_salary' => true, 'expense_allowance' => '200.00']);
        DeductionRate::create(['organization_id' => $this->organization->id, 'name' => 'AHV', 'code' => 'avs_employer', 'rate' => '5.0000', 'type' => 'employer', 'is_active' => true]);
        foreach ([8, 9, 10, 11] as $month) {
            SalarySlip::create([
                'organization_id' => $this->organization->id,
                'employee_id' => $anna->id,
                'period_month' => $month,
                'period_year' => 2026,
                'gross_salary' => '6000.00',
                'net_salary' => '5700.00',
                // November is a draft: still expected.
                'booked_externally' => $month !== 11,
                'deductions' => ['avs_employer' => '300.00', 'total_employer' => '300.00'],
                'adjustments' => ['reimbursement_amount' => '200.00'],
            ]);
        }
        $rows = app(ExpectedExpensesService::class)->forYear($this->organization->id, 2026)['rows'];
        $wages = fn (array $blockAccounts) => collect(app(SalaryCostsService::class)->forYear($this->organization->id, 2026, $rows, $blockAccounts))
            ->keyBy(fn (array $group) => $group['kind'].($group['booked'] ? '' : '-expected'));

        $all = $wages([]);
        $this->assertSame([8, 9, 10], $all['salary']['months']);
        $this->assertSame([$anna->id => '18600.00'], $all['salary']['parts']);
        $this->assertSame([$anna->id => '900.00'], $all['social']['parts']);
        $this->assertFalse($all['salary']['thirteenth']);
        $this->assertSame([11, 12], $all['salary-expected']['months']);
        $this->assertTrue($all['salary-expected']['thirteenth']);
        $this->assertSame('2026-11-25', $all['salary-expected']['date']);

        // Everything expected adds up to what the outlook expects.
        $expected = collect($rows)->whereIn('source', ['salary', 'social'])->reduce(fn (string $sum, array $row) => Money::add($sum, $row['amount']), '0.00');
        $this->assertSame($expected, Money::add($all['salary-expected']['parts'][$anna->id], $all['social-expected']['parts'][$anna->id]));

        // The allowance is posted on an account of a cost block: it counts there.
        $this->assertSame([$anna->id => '18000.00'], $wages([AccountCode::GENERAL_EXPENSE])['salary']['parts']);
    }

    public function test_an_unknown_person_is_not_found(): void
    {
        $this->enableProjects();

        $this->actAsOrg()->get('/dashboard/people/999999?year=2026')->assertNotFound();
    }

    public function test_the_person_page_needs_the_projects_module(): void
    {
        $this->actAsOrg()->get('/dashboard/people/1?year=2026')->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function invoiceFor(Project $job, array $attributes): Invoice
    {
        $customer = Contact::factory()->create(['organization_id' => $this->organization->id]);
        $invoice = Invoice::factory()->create([
            'organization_id' => $this->organization->id,
            'customer_id' => $customer->id,
            'issue_date' => '2026-09-01',
            ...$attributes,
        ]);
        InvoiceProject::create(['organization_id' => $this->organization->id, 'invoice_id' => $invoice->id, 'cost_center_id' => $job->id]);

        return $invoice;
    }
}
