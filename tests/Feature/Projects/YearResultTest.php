<?php

namespace Tests\Feature\Projects;

use App\Domains\Accounting\DTOs\JournalEntryData;
use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Services\LedgerService;
use App\Domains\Banking\Models\BankAccount;
use App\Domains\Payroll\Models\DeductionRate;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Projects\Enums\ProjectStatus;
use App\Domains\Projects\Models\Acquisition;
use App\Domains\Projects\Models\BudgetGroup;
use App\Domains\Projects\Models\PlannedExpense;
use App\Domains\Projects\Models\ProjectShare;
use App\Domains\Projects\Models\SteeringItem;
use App\Domains\Projects\Services\ExpectedExpensesService;
use App\Domains\Projects\Services\SteeringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;
use Tests\Traits\BuildsPostedJournalEntries;
use Tests\Traits\BuildsProjects;
use Tests\Traits\WithAuthenticatedOrganization;

/**
 * The result of the whole year on the steering page: from the opening over
 * what is booked and still expected to what is left once the performance pay
 * is paid out, and the booked liabilities the bank outlook has to pay.
 */
class YearResultTest extends TestCase
{
    use BuildsPostedJournalEntries, BuildsProjects, RefreshDatabase, WithAuthenticatedOrganization;

    private Employee $anna;

    private Account $equity;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-20 10:00:00');
        $this->setUpOrganization();
        $this->setUpPostedEntryFixtures();
        $this->enableProjects();

        // Not on the payroll: the example is about jobs, costs and the bank.
        $this->anna = Employee::factory()->for($this->organization)->create([
            'first_name' => 'Anna', 'last_name' => 'A', 'is_active' => false, 'gross_salary' => '0.00', 'expense_allowance' => '0.00',
        ]);
        $this->equity = $this->makeAccount('2800', 'Capital', AccountType::Equity);
        BankAccount::create(['uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'account_id' => $this->bank->id, 'name' => 'Main', 'currency' => 'CHF', 'is_active' => true]);
        $this->postSimpleEntry('2026-01-01', 'OPENING-2026', '5000.00', $this->bank, $this->equity);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_year_runs_from_the_opening_to_what_is_left_after_the_performance_pay(): void
    {
        $this->workedExample();

        $result = app(SteeringService::class)->forYear($this->organization->id, 2026)['year_result'];

        $this->assertSame([
            'opening_equity' => '5000.00',
            'opening_bank' => '5000.00',
            'booked_revenue' => '10000.00',
            'booked_expenses' => '4000.00',
            'booked_result' => '6000.00',
            'expected_income' => '3000.00',
            'expected_expenses' => '1000.00',
            // 6000 booked, 3000 to come, 1000 to pay.
            'profit_before' => '8000.00',
            // Anna: 13000 from her jobs less 2000 drawn.
            'play' => '11000.00',
            // The 4000 of costs nobody bears and the 1000 still planned.
            'profit_after' => '-3000.00',
            // No acquisitions.
            'inventory' => '0.00',
            'equity_end' => '2000.00',
            // Today 11000, the job brings 3000, the premium costs 1000.
            'bank_end' => '13000.00',
            'bank_end_after' => '2000.00',
        ], $result);
    }

    public function test_inventory_people_bear_but_the_books_keep_at_its_rest_is_named(): void
    {
        $equipment = $this->makeAccount('1500', 'Equipment', AccountType::Asset);
        $writeOff = $this->makeAccount('6820', 'Immediate write-off', AccountType::Expense);
        $purchase = $this->postSimpleEntry('2026-10-01', 'DEVICE', '1000.00', $equipment, $this->bank);
        $article = Acquisition::create([
            'organization_id' => $this->organization->id, 'item' => 'Device', 'purchased_on' => '2026-10-01', 'quantity' => 1,
            'unit_price' => '1000.00', 'gross_amount' => '1000.00', 'net_amount' => '1000.00', 'journal_entry_id' => $purchase->id,
        ]);
        $article->people()->sync([$this->anna->id => ['share' => '100']]);
        // Written off down to CHF 1 at the end of the year.
        $this->postSimpleEntry('2026-12-31', 'WRITE-OFF', '999.00', $writeOff, $equipment);

        $result = app(SteeringService::class)->forYear($this->organization->id, 2026)['year_result'];

        // Anna bears 1000, the result counts 999: the franc stays in the books.
        $this->assertSame('1.00', $result['inventory']);
        $this->assertSame('1.00', $result['profit_after']);
    }

    public function test_the_play_is_split_into_contributions_gross_and_net_without_the_pension(): void
    {
        $this->workedExample();
        $rate = fn (string $code, string $type, ?string $rate, ?string $amount = null, ?string $employee = null) => DeductionRate::create([
            'organization_id' => $this->organization->id, 'name' => $code, 'code' => $code, 'type' => $type,
            'rate' => $rate, 'amount' => $amount, 'employee_id' => $employee, 'is_active' => true,
        ]);
        $rate('avs_employer', 'employer', '9.0000');
        // Anna's own rate wins over the organization's of the same code.
        $rate('avs_employer', 'employer', '5.3000', null, $this->anna->id);
        $rate('fak_employer', 'employer', '3.8985');
        $rate('avs_employee', 'employee', '5.3000');
        $rate('aanp_employee', 'employee', '3.1195');
        // The pension stays out, as a fixed amount or as a percentage.
        $rate('lpp_employer', 'employer', null, '19.35', $this->anna->id);
        $rate('lpp_employee', 'employee', '7.0000');

        $anna = collect(app(SteeringService::class)->forYear($this->organization->id, 2026)['people'])->firstWhere('employee_id', $this->anna->id);

        // 11000 cost: 11000 / 1.091985 gross, 8.4195 % off for the net.
        $this->assertSame('11000.00', $anna['play']);
        $this->assertSame([
            'employer_rate' => '9.1985',
            'employer' => '926.60',
            'gross' => '10073.40',
            'employee_rate' => '8.4195',
            'employee' => '848.13',
            'net' => '9225.27',
        ], $anna['payout']);
    }

    public function test_a_play_of_nothing_has_no_payout(): void
    {
        SteeringItem::create(['organization_id' => $this->organization->id, 'year' => 2026, 'employee_id' => $this->anna->id, 'label' => 'Salary', 'amount' => '500.00']);

        $anna = collect(app(SteeringService::class)->forYear($this->organization->id, 2026)['people'])->firstWhere('employee_id', $this->anna->id);

        $this->assertSame('-500.00', $anna['play']);
        $this->assertNull($anna['payout']);
    }

    public function test_a_past_year_has_no_bank_outlook_and_the_inner_call_no_year_result(): void
    {
        $this->workedExample();

        $past = app(SteeringService::class)->forYear($this->organization->id, 2025)['year_result'];
        $this->assertSame('0.00', $past['opening_equity']);
        $this->assertSame('0.00', $past['profit_before']);
        $this->assertNull($past['bank_end']);
        $this->assertNull($past['bank_end_after']);

        $this->assertNull(app(SteeringService::class)->forYear($this->organization->id, 2026, false)['year_result']);
    }

    public function test_the_page_carries_the_year_result(): void
    {
        $this->workedExample();

        $this->actAsOrg()->get('/projects/steering?year=2026')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('steering.year_result.profit_before', '8000.00')
            ->where('steering.year_result.profit_after', '-3000.00'));
    }

    public function test_booked_liabilities_leave_the_bank_but_not_the_result(): void
    {
        $social = $this->makeAccount('2270', 'Social insurance', AccountType::Liability);
        $insurance = $this->makeAccount('2272', 'Accident insurance', AccountType::Liability);
        $vat = $this->makeAccount('2200', 'VAT', AccountType::Liability);
        $loan = $this->makeAccount('2400', 'Loan', AccountType::Liability);
        // Contributions booked as a cost, not paid yet.
        $this->postSimpleEntry('2026-09-30', 'SOCIAL', '600.00', $this->expense, $social);
        // A premium paid ahead: it comes off what is still owed.
        $this->postSimpleEntry('2026-09-30', 'PREMIUM', '100.00', $insurance, $this->bank);
        // VAT has its own rows, a loan is not due.
        $this->postSimpleEntry('2026-09-30', 'VAT', '300.00', $this->bank, $vat);
        $this->postSimpleEntry('2026-09-30', 'LOAN', '5000.00', $this->bank, $loan);

        $data = app(ExpectedExpensesService::class)->forYear($this->organization->id, 2026);
        $rows = collect($data['rows'])->where('source', 'liability')->values();

        // Undated, by name like the other rows of a source.
        $this->assertSame([['2272', 'Accident insurance', '-100.00', null], ['2270', 'Social insurance', '600.00', null]],
            $rows->map(fn (array $r) => [$r['account'], $r['label'], $r['amount'], $r['date']])->all());
        $this->assertFalse($rows[0]['in_result']);
        $this->assertSame('500.00', $data['by_source']['liability']);
        $this->assertSame('0.00', $data['total']);

        // Owed today: next year starts without it.
        $next = app(ExpectedExpensesService::class)->forYear($this->organization->id, 2027);
        $this->assertSame([], collect($next['rows'])->where('source', 'liability')->all());

        // Bank today 10200; the 500 are paid by the end of the year.
        $steering = app(SteeringService::class)->forYear($this->organization->id, 2026);
        $december = collect($steering['outlook']['months'])->firstWhere('key', '2026-12');
        $this->assertSame('10200.00', $steering['outlook']['bank_today']);
        $this->assertSame('9700.00', $december['bank']);
        $this->assertSame('9700.00', $steering['year_result']['bank_end']);
        // The cost is booked already: the result does not count it again.
        $this->assertSame('0.00', $steering['year_result']['expected_expenses']);
    }

    public function test_an_account_of_a_bank_account_is_not_a_liability_to_pay(): void
    {
        // A credit card kept as a bank account: its balance is in the bank.
        $card = $this->makeAccount('2100', 'Credit card', AccountType::Liability);
        BankAccount::create(['uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'account_id' => $card->id, 'name' => 'Card', 'currency' => 'CHF', 'is_active' => true]);
        $this->postSimpleEntry('2026-09-30', 'CARD', '250.00', $this->expense, $card);

        $data = app(ExpectedExpensesService::class)->forYear($this->organization->id, 2026);

        $this->assertSame([], collect($data['rows'])->where('source', 'liability')->all());
    }

    public function test_depreciation_booked_ahead_is_not_expected_again(): void
    {
        $equipment = $this->makeAccount('1500', 'Equipment', AccountType::Asset);
        $depreciation = $this->makeAccount('6800', 'Depreciation', AccountType::Expense);
        $this->block('Depreciation', '500.00', $depreciation);
        // A plan item names Anna, so she bears the block.
        SteeringItem::create(['organization_id' => $this->organization->id, 'year' => 2026, 'employee_id' => $this->anna->id, 'label' => 'Salary', 'amount' => '0.00']);
        $this->postSimpleEntry('2026-12-31', 'DEP', '400.00', $depreciation, $equipment);

        $steering = app(SteeringService::class)->forYear($this->organization->id, 2026);
        $result = $steering['year_result'];

        // 400 booked for the end of the year, 100 of the plan left: 500, once.
        $this->assertSame('400.00', $result['booked_expenses']);
        $this->assertSame('100.00', $result['expected_expenses']);
        $this->assertSame('-500.00', $result['profit_before']);
        // Anna bears what the result counts, no more and no less.
        $this->assertSame('-500.00', $result['play']);
        $this->assertSame('0.00', $result['profit_after']);
        // Depreciation never leaves the bank, nor does it bring VAT back.
        $this->assertSame('5000.00', $result['bank_end']);
        $this->assertSame('0.00', $steering['expected_expenses']['cash_total']);
    }

    public function test_the_rest_of_other_blocks_still_leaves_the_bank(): void
    {
        $this->block('Premises', '300.00', $this->expense);

        $result = app(SteeringService::class)->forYear($this->organization->id, 2026)['year_result'];

        $this->assertSame('300.00', $result['expected_expenses']);
        $this->assertSame('4700.00', $result['bank_end']);
    }

    public function test_the_bank_outlook_counts_further_bank_accounts_of_the_chart(): void
    {
        $wise = $this->makeAccount('1021', 'Wise', AccountType::Asset);
        $closed = $this->makeAccount('1022', 'Closed', AccountType::Asset);
        BankAccount::create(['uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'account_id' => $closed->id, 'name' => 'Closed', 'currency' => 'CHF', 'is_active' => false]);
        $this->postSimpleEntry('2026-01-01', 'OPENING-WISE', '600.00', $wise, $this->equity);
        $this->postSimpleEntry('2026-01-01', 'OPENING-CLOSED', '70.00', $closed, $this->equity);

        $steering = app(SteeringService::class)->forYear($this->organization->id, 2026);

        // Wise has no bank account set up but counts; a closed one does not.
        $this->assertSame('5600.00', $steering['outlook']['bank_today']);
        $this->assertSame('5600.00', $steering['year_result']['opening_bank']);
        $this->assertSame('5600.00', $steering['year_result']['bank_end']);
    }

    private function block(string $name, string $plan, Account $account): void
    {
        BudgetGroup::create(['organization_id' => $this->organization->id, 'year' => 2026, 'name' => $name, 'kind' => 'running', 'plan_amount' => $plan])
            ->accounts()->sync([$account->id]);
    }

    /**
     * Anna's two jobs (10000 booked, 3000 to come), 4000 of costs on no
     * job, 2000 drawn and a premium of 1000 still planned.
     */
    private function workedExample(): void
    {
        $done = $this->makeProject('DONE');
        $done->update(['status' => ProjectStatus::Done, 'expected_amount' => '10000.00']);
        $job = $this->makeProject('JOB');
        $job->update(['status' => ProjectStatus::InProgress, 'expected_amount' => '3000.00', 'billing_month' => '2026-12-01']);
        foreach ([$done, $job] as $project) {
            ProjectShare::create(['organization_id' => $this->organization->id, 'cost_center_id' => $project->id, 'employee_id' => $this->anna->id, 'share' => '100']);
        }
        app(LedgerService::class)->postEntry($this->organization->id, new JournalEntryData('2026-03-01', 'REV', 'x', [
            new JournalLineData(accountId: (string) $this->bank->id, debit: '10000.00', credit: '0'),
            new JournalLineData(accountId: (string) $this->revenue->id, debit: '0', credit: '10000.00', allocations: $this->whole($done)),
        ]));
        $this->postSimpleEntry('2026-04-01', 'COST', '4000.00', $this->expense, $this->bank);
        SteeringItem::create(['organization_id' => $this->organization->id, 'year' => 2026, 'employee_id' => $this->anna->id, 'label' => 'Salary', 'amount' => '2000.00']);
        PlannedExpense::create(['organization_id' => $this->organization->id, 'date' => '2026-11-15', 'label' => 'Premium', 'amount' => '1000.00', 'vat_amount' => '0.00']);
    }
}
