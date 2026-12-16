<?php

namespace Tests\Feature\Dashboard;

use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Models\InvoicePayment;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Projects\Enums\ProjectStatus;
use App\Domains\Projects\Models\InvoiceProject;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Models\ProjectShare;
use App\Support\ChartCategory;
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
                ->has('chartMonths.0.revenue_by', 3)
                ->has('chartMonths.0.expenses_by', 3)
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

        $this->actAsOrg()->get("/dashboard/people/{$anna->id}?year=2026&month=2026-10")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Dashboard/Person')
                ->where('year', 2026)
                ->where('month', '2026-10')
                ->where('person.name', 'Anna A')
                ->has('person.worked')
                ->has('person.paid')
                ->has('person.invoiced_open')
                ->has('person.not_invoiced')
                ->has('person.other_drawn')
                ->has('person.jobs')
                ->missing('person.months')
                ->has('people', 1));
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
