<?php

namespace App\Domains\Projects\Services;

use App\Domains\Accounting\Models\Budget;
use App\Domains\Expenses\Services\RecurringExpensePlan;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Enums\InvoiceType;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Services\InstallmentPlanService;
use App\Domains\Payroll\Models\DeductionRate;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Payroll\Models\SalarySlip;
use App\Domains\Projects\Enums\ProjectKind;
use App\Domains\Projects\Enums\ProjectStatus;
use App\Domains\Projects\Models\BudgetGroup;
use App\Domains\Projects\Models\InternalSettlement;
use App\Domains\Projects\Models\InvoiceProject;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Models\ProjectShare;
use App\Domains\Projects\Models\SteeringItem;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Contribution and drawings per person, and what is left to play with
 * (spec 009, stage 5).
 *
 * Contribution: each customer project's value shared by its key (its own,
 * or the nearest one above it). Only jobs in progress or done count; open
 * and quoted jobs, and amounts expected after the year, are shown beside it
 * but never planned with. The value is the booked net once revenue
 * is booked, before that the expected amount less booked costs.
 * Effect of cost blocks: everyone bears their part of the actual by the
 * carry key (2026-10-21: the booked costs are shared, not the plan). Work
 * one does for everyone is paid by internal settlements (2026-10-22, the
 * credit of a block is no longer counted). A booking counts once: what
 * is allocated to a person is charged to them, an acquisition charges its
 * people, and neither stays in a block (GeneralCostsService). Drawn: the
 * planned drawings, acquisitions and costs allocated to the person; booked
 * salary is shown beside it for comparison.
 */
class SteeringService
{
    /** Job statuses whose value is planned with. */
    private const COUNTED = [ProjectStatus::InProgress, ProjectStatus::Invoiced, ProjectStatus::Done];

    public function __construct(
        private ProjectReportService $reports,
        private AcquisitionService $acquisitions,
        private RecurringExpensePlan $recurring,
        private ExpectedExpensesService $expected,
        private PlanActualService $plans,
        private GeneralCostsService $generalCosts,
        private InstallmentPlanService $installmentPlans,
        private YearResultService $yearResults,
    ) {}

    /**
     * With `$withNextYear` the result also carries the open payments of the
     * following year, shown in their own tab on the people page.
     *
     * @return array<string, mixed>
     */
    public function forYear(string $organizationId, int $year, bool $withNextYear = true): array
    {
        $from = "{$year}-01-01";
        $to = "{$year}-12-31";

        // Active people, and anyone else a key, plan item or acquisition of
        // the year still names, so no amount drops out of the sums.
        $named = collect()
            ->merge(ProjectShare::withoutGlobalScopes()->where('organization_id', $organizationId)->pluck('employee_id'))
            ->merge(SteeringItem::withoutGlobalScopes()->where('organization_id', $organizationId)->where('year', $year)->pluck('employee_id'))
            ->merge(DB::table('budget_group_shares')
                ->join('budget_groups', 'budget_groups.id', '=', 'budget_group_shares.budget_group_id')
                ->where('budget_groups.organization_id', $organizationId)->where('budget_groups.year', $year)
                ->pluck('budget_group_shares.employee_id'))
            ->merge(array_keys($this->acquisitions->chargesByPerson($organizationId, $from, $to)))
            ->unique()->values()->all();

        $people = Employee::withoutGlobalScopes()
            ->withTrashed()
            ->where('organization_id', $organizationId)
            ->where(fn ($q) => $q->where(fn ($a) => $a->where('is_active', true)->whereNull('deleted_at'))->orWhereIn('id', $named))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get(['id', 'first_name', 'last_name']);
        $ids = $people->pluck('id')->all();
        $zero = fn () => array_fill_keys($ids, '0.00');

        // The owners: everyone named in a job's key. What no key names
        // (a cost block without carry key, general costs) they bear in equal
        // parts; other staff on the payroll bear nothing.
        $keyed = ProjectShare::withoutGlobalScopes()->where('organization_id', $organizationId)->pluck('employee_id')->unique()->all();
        /** @var list<string> $owners */
        $owners = array_values(array_filter($ids, fn (string $id) => in_array($id, $keyed, true))) ?: array_values($ids);
        $ownersKey = self::equalKey($owners);

        // 1. Contribution of customer projects, by status
        $projects = Project::withoutGlobalScopes()->where('organization_id', $organizationId)->get();
        $byId = $projects->keyBy('id');
        $shares = ProjectShare::withoutGlobalScopes()->where('organization_id', $organizationId)->get()->groupBy('cost_center_id');
        $booked = $this->reports->totalsByProject($organizationId, $from, $to);
        // Revenue ever booked per job: what is invoiced in any year comes off
        // the expected amount (question 2, 2026-10-21).
        $ever = $this->reports->totalsByProject($organizationId, '1900-01-01', '2999-12-31');

        $byStatus = [];
        foreach (ProjectStatus::cases() as $status) {
            $byStatus[$status->value] = $zero();
        }
        $unshared = '0.00';
        $unsharedJobs = [];
        $jobs = array_fill_keys($ids, []);
        $prospectJobs = array_fill_keys($ids, []);
        $laterJobs = array_fill_keys($ids, []);
        $later = $zero();
        $general = $zero();
        $openPayments = [];
        $pendingPayments = [];
        $openByJob = $this->openByJob($organizationId);
        $once = $this->generalCosts->forPeriod($organizationId, $year, $from, $to);

        foreach ($projects as $project) {
            // Projects, internal jobs ("Allgemein") and lost jobs count with
            // what is booked on them, by their key or else by the owners.
            if ($project->kind !== ProjectKind::Project || $project->status === ProjectStatus::Lost) {
                $net = Money::subtract($booked[$project->id]['revenue'] ?? '0.00', $booked[$project->id]['expenses'] ?? '0.00');
                // "General" lines in a block or at a person count there.
                $elsewhere = $project->code === AllocationCoverageService::GENERAL_CODE ? $once['general_elsewhere'] : '0.00';
                $net = Money::subtract($net, $elsewhere);
                if (Money::compare($net, '0') === 0 && Money::compare($elsewhere, '0') === 0) {
                    continue;
                }
                $key = $this->keyFor($project, $byId, $shares) ?: $ownersKey;
                if ($key === []) {
                    $unshared = Money::add($unshared, $net);
                    $unsharedJobs[] = ['id' => $project->id, 'code' => $project->code, 'name' => $project->name, 'group' => $this->groupOf($project, $byId), 'amount' => $net];

                    continue;
                }
                $elsewhereParts = $this->split($elsewhere, $key);
                foreach ($this->split($net, $key) as $employeeId => $part) {
                    if (isset($general[$employeeId])) {
                        $general[$employeeId] = Money::add($general[$employeeId], $part);
                        $jobs[$employeeId][] = [
                            'id' => $project->id,
                            'code' => $project->code,
                            'name' => $project->name,
                            'group' => $this->groupOf($project, $byId),
                            'status' => $project->status->value,
                            'booked' => true,
                            'general' => true,
                            'billing' => null,
                            'share' => (string) (float) $key[$employeeId],
                            'value' => $net,
                            'part' => $part,
                            'open_part' => '0.00',
                            // Booked here, counted in a block or at a person.
                            'elsewhere_part' => $elsewhereParts[$employeeId] ?? '0.00',
                        ];
                    }
                }

                continue;
            }
            $everRevenue = $ever[$project->id]['revenue'] ?? '0.00';
            $rest = $this->restOf($project, $everRevenue);
            $restInYear = $this->expectsInYear($project, $year) ? $rest : '0.00';
            // Spec 017: an open job whose payment day is set in the year is
            // listed apart, not counted (it is not agreed yet).
            if ($project->status === ProjectStatus::Pipeline && Money::isPositive($rest)
                && $project->payment_expected_on !== null && (int) $project->payment_expected_on->year === $year) {
                $pendingKey = $this->keyFor($project, $byId, $shares);
                $pendingPayments[] = [
                    'id' => $project->id,
                    'code' => $project->code,
                    'name' => $project->name,
                    'group' => $this->groupOf($project, $byId),
                    'status' => $project->status->value,
                    'payment_expected_on' => $project->payment_expected_on->toDateString(),
                    'sort' => $project->payment_expected_on->toDateString(),
                    'expected' => $rest,
                    'people' => $pendingKey === [] ? [] : $this->split($rest, $pendingKey),
                ];
            }
            $value = $this->valueOf($project, $booked[$project->id] ?? null, $year, $everRevenue);
            $expectedLater = $this->expectedLater($project, $rest, $year);
            if (Money::compare($value, '0') === 0 && $expectedLater === null) {
                continue;
            }
            $counted = in_array($project->status, self::COUNTED, true);
            $key = $this->keyFor($project, $byId, $shares);
            $isBooked = Money::isPositive($booked[$project->id]['revenue'] ?? '0');

            // Still to come in this year: counted, part of it not invoiced yet.
            if ($counted && Money::isPositive($restInYear)) {
                $openPayments[] = [
                    'id' => $project->id,
                    'code' => $project->code,
                    'name' => $project->name,
                    'group' => $this->groupOf($project, $byId),
                    'status' => $project->status->value,
                    'billing' => $this->plannedOn($project)?->format('Y-m'),
                    'payment_expected_on' => $project->payment_expected_on?->toDateString(),
                    'billing_month' => $project->billing_month?->format('Y-m'),
                    'sort' => $this->plannedOn($project)?->toDateString(),
                    'expected' => $restInYear,
                    'expected_total' => (string) $project->expected_amount,
                    'invoiced' => $everRevenue,
                    'costs' => $booked[$project->id]['expenses'] ?? '0.00',
                    'value' => $value,
                    'people' => $key === [] ? [] : $this->split($value, $key),
                ];
            }
            if ($key === []) {
                if ($counted) {
                    $unshared = Money::add($unshared, $value);
                    $unsharedJobs[] = ['id' => $project->id, 'code' => $project->code, 'name' => $project->name, 'group' => $this->groupOf($project, $byId), 'amount' => $value];
                }

                continue;
            }
            $openParts = isset($openByJob[$project->id]) ? $this->split($openByJob[$project->id], $key) : [];
            $restParts = Money::isPositive($restInYear) ? $this->split($restInYear, $key) : [];
            // The costs booked on the job in the year, in the same parts: the
            // value is net of them, the person page shows them apart.
            $costs = (string) ($booked[$project->id]['expenses'] ?? '0.00');
            $costParts = Money::compare($costs, '0') !== 0 ? $this->split($costs, $key) : [];
            $entry = fn (string $employeeId, string $amount, string $part) => [
                'open_part' => $openParts[$employeeId] ?? '0.00',
                'rest_part' => $restParts[$employeeId] ?? '0.00',
                'cost_part' => $costParts[$employeeId] ?? '0.00',
                'id' => $project->id,
                'code' => $project->code,
                'name' => $project->name,
                'group' => $this->groupOf($project, $byId),
                'status' => $project->status->value,
                'booked' => $isBooked,
                'billing' => $this->plannedOn($project)?->format('Y-m'),
                'share' => (string) (float) $key[$employeeId],
                'value' => $amount,
                'part' => $part,
            ];
            if (Money::compare($value, '0') !== 0) {
                foreach ($this->split($value, $key) as $employeeId => $part) {
                    if (isset($byStatus[$project->status->value][$employeeId])) {
                        $byStatus[$project->status->value][$employeeId] = Money::add($byStatus[$project->status->value][$employeeId], $part);
                        if ($counted) {
                            $jobs[$employeeId][] = $entry($employeeId, $value, $part);
                        } else {
                            $prospectJobs[$employeeId][] = $entry($employeeId, $value, $part);
                        }
                    }
                }
            }
            // Expected in a later year: visible, not planned with.
            if ($expectedLater !== null) {
                foreach ($this->split($expectedLater, $key) as $employeeId => $part) {
                    if (isset($later[$employeeId])) {
                        $later[$employeeId] = Money::add($later[$employeeId], $part);
                        $laterJobs[$employeeId][] = $entry($employeeId, $expectedLater, $part);
                    }
                }
            }
        }

        // Only what is being done or done is planned with, plus what is
        // booked on projects, internal and lost jobs.
        $contribution = $general;
        $prospects = $zero();
        foreach ($byStatus as $status => $amounts) {
            $counted = in_array(ProjectStatus::from($status), self::COUNTED, true);
            foreach ($amounts as $id => $amount) {
                if ($counted) {
                    $contribution[$id] = Money::add($contribution[$id], $amount);
                } else {
                    $prospects[$id] = Money::add($prospects[$id], $amount);
                }
            }
        }

        // 2. Effect of cost blocks (the part borne) and internal settlements
        $groups = BudgetGroup::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('year', $year)
            ->with(['people', 'accounts:id,code,name'])
            ->get();
        $budgets = Budget::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('fiscal_year', $year)
            ->pluck('monthly_amount', 'account_id');
        $recurring = $this->recurring->forYear($organizationId, $year);

        // What is booked on each block in the year, less the part at customer
        // jobs; booked ahead counts, as it does in the year's result.
        $actuals = array_column($this->plans->forYear($organizationId, $year, Carbon::create($year, 12, 31))['groups'], 'actual', 'id');

        // Spec 012: the expenses still expected, beside the payments; not
        // worked out for the inner call that only fetches next year's.
        $expected = $withNextYear ? $this->expected->forYear($organizationId, $year) : null;
        $stillExpected = $this->stillExpectedByBlock($groups, $expected);

        $settled = $zero();
        $burden = $zero();
        $burdenExpected = $zero();
        $blocks = [];
        foreach ($groups as $group) {
            // How the plan comes about, shown when a block is opened: a set
            // amount, or per account twelve times the monthly budget plus
            // the recurring expenses due in the year.
            $sources = $group->accounts->sortBy('code')->map(function ($a) use ($budgets, $recurring) {
                $budgetYearly = Money::round(Money::multiply((string) ($budgets[$a->id] ?? '0'), '12'));
                $items = $recurring[$a->id] ?? [];

                return [
                    'code' => $a->code,
                    'name' => $a->name,
                    'monthly' => (string) ($budgets[$a->id] ?? '0.00'),
                    'budget_yearly' => $budgetYearly,
                    'recurring' => $items,
                    'yearly' => Money::add($budgetYearly, RecurringExpensePlan::total($items)),
                ];
            })->values()->all();
            $plan = $group->plan_amount !== null
                ? (string) $group->plan_amount
                : Money::round(array_reduce($sources, fn (string $sum, array $s) => Money::add($sum, $s['yearly']), '0.00'));

            $carry = $group->people->mapWithKeys(fn (Employee $e) => [$e->id => (string) data_get($e, 'pivot.carry_share')])->filter(fn ($s) => Money::isPositive($s))->all();
            $carryEqual = $carry === [];
            if ($carry === []) {
                // Nobody named: the owners bear equal parts.
                $carry = $ownersKey;
            }
            $actual = (string) ($actuals[$group->id] ?? '0.00');
            $row = [
                'id' => $group->id,
                'name' => $group->name,
                'plan' => $plan,
                'plan_fixed' => $group->plan_amount !== null,
                'actual' => $actual,
                'accounts' => $sources,
                'carry_equal' => $carryEqual,
                'people' => [],
            ];
            // What the block will cost in the year: booked plus what is still
            // expected on its accounts or left of its plan (2026-11-03).
            $row['expected'] = Money::add($actual, $stillExpected[$group->id] ?? '0.00');
            // Since 2026-10-22 work done for everyone is an internal
            // settlement; a credit key of a block no longer counts.
            $carryParts = $this->split($actual, $carry);
            $expectedParts = $this->split($row['expected'], $carry);
            foreach ($ids as $id) {
                $b = $carryParts[$id] ?? '0.00';
                $e = $expectedParts[$id] ?? '0.00';
                $burden[$id] = Money::add($burden[$id], $b);
                $burdenExpected[$id] = Money::add($burdenExpected[$id], $e);
                $row['people'][$id] = [
                    'carry_share' => isset($carry[$id]) ? (string) (float) $carry[$id] : '0',
                    'burden' => Money::negate($b),
                    'effect' => Money::negate($b),
                    'expected_effect' => Money::negate($e),
                ];
            }
            $blocks[] = $row;
        }

        // Internal settlements: the receiver gains, the payer gives up.
        $settlements = InternalSettlement::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('year', $year)
            ->with('project:id,code,name')
            ->orderBy('id')
            ->get();
        foreach ($settlements as $settlement) {
            if (isset($settled[$settlement->to_employee_id])) {
                $settled[$settlement->to_employee_id] = Money::add($settled[$settlement->to_employee_id], (string) $settlement->amount);
            }
            if (isset($settled[$settlement->from_employee_id])) {
                $settled[$settlement->from_employee_id] = Money::subtract($settled[$settlement->from_employee_id], (string) $settlement->amount);
            }
        }

        // 3. Drawn: plan items and acquisitions; booked salary for comparison
        $items = SteeringItem::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('year', $year)
            ->orderBy('employee_id')
            ->orderBy('position')
            ->orderBy('id')
            ->get();
        $acquired = $this->acquisitions->chargesByPerson($organizationId, $from, $to);
        $salaries = $this->bookedSalaries($organizationId, $year);
        $payrollRates = $this->payrollRates($organizationId);

        $rows = [];
        foreach ($people as $person) {
            $id = $person->id;
            // Received is paid: booked, less what open invoices still owe.
            $received = array_reduce($jobs[$id], fn (string $sum, array $job) => $job['booked'] ? Money::add($sum, Money::subtract(Money::subtract($job['part'], $job['open_part']), $job['rest_part'] ?? '0.00')) : $sum, '0.00');
            $planned = $items->where('employee_id', $id)->reduce(fn (string $sum, SteeringItem $i) => Money::add($sum, (string) $i->amount), '0.00');
            // The plan items hold the salary of the whole year (fixed salary,
            // 13th, employer contributions, allowance): nothing is added from
            // the expected salaries, or it would be drawn twice.
            $assigned = $once['people'][$id] ?? '0.00';
            $drawn = Money::add(Money::add($planned, $acquired[$id] ?? '0.00'), $assigned);
            // Earned counts with the general costs the whole year expects.
            $effectExpected = Money::subtract($settled[$id], $burdenExpected[$id]);
            $value = Money::add($contribution[$id], $effectExpected);
            $play = Money::subtract($value, $drawn);

            $rows[] = [
                'employee_id' => $id,
                'name' => trim("{$person->first_name} {$person->last_name}"),
                'by_status' => array_map(fn (array $amounts) => $amounts[$id], $byStatus),
                // Spec 010: what each job brought this person, largest first.
                'jobs' => collect($jobs[$id])->sortByDesc(fn (array $job) => (float) $job['part'])->values()->all(),
                'prospect_jobs' => collect($prospectJobs[$id])->sortByDesc(fn (array $job) => (float) $job['part'])->values()->all(),
                'later_jobs' => collect($laterJobs[$id])->sortByDesc(fn (array $job) => (float) $job['part'])->values()->all(),
                'contribution' => $contribution[$id],
                // The contribution split: received (revenue booked) and still
                // expected this year (expected amount less booked costs).
                'contribution_received' => $received,
                'contribution_expected' => Money::subtract($contribution[$id], $received),
                // What internal settlements bring (+) or cost (-) the person.
                'settlements' => $settled[$id],
                'credit' => $settled[$id],
                'burden' => Money::negate($burden[$id]),
                'effect' => Money::subtract($settled[$id], $burden[$id]),
                'burden_expected' => Money::negate($burdenExpected[$id]),
                'effect_expected' => $effectExpected,
                'value' => $value,
                'planned_items' => $planned,
                'acquisitions' => $acquired[$id] ?? '0.00',
                'assigned_costs' => $assigned,
                'general' => $general[$id],
                'drawn' => $drawn,
                'booked_salary' => $salaries[$id] ?? '0.00',
                'play' => $play,
                // What the play comes to once paid out as a bonus.
                'payout' => self::payout($play, $payrollRates($id)),
                // Shown, not counted: open and quoted jobs, and later years.
                'prospects' => $prospects[$id],
                'later' => $later[$id],
            ];
        }

        $open = $this->withInvoices(
            $organizationId,
            collect($openPayments)->sortBy(fn (array $p) => $p['sort'] ?? '9999')->values()->all(),
            array_column($rows, 'name', 'employee_id'),
        );
        $pending = $this->withInvoices(
            $organizationId,
            collect($pendingPayments)->sortBy('sort')->values()->all(),
            array_column($rows, 'name', 'employee_id'),
        );
        $next = $withNextYear ? $this->forYear($organizationId, $year + 1, false) : null;
        $openNext = $next['open_payments'] ?? [];

        // For the running year the outlook month by month, with the open
        // invoices coming in on their due day.
        $expectedNext = $withNextYear ? $this->expected->forYear($organizationId, $year + 1) : null;
        $openInvoices = $withNextYear ? $this->openInvoices($organizationId, $byId) : [];
        $outlook = $expectedNext !== null && $year === (int) now()->year
            ? $this->expected->outlook($organizationId, [$year => $open, $year + 1 => $openNext], [$year => $expected, $year + 1 => $expectedNext], $openInvoices)
            : null;
        $totals = $this->totals($rows);

        return [
            'year' => $year,
            'people' => $rows,
            'blocks' => $blocks,
            'settlements' => $settlements->map(fn (InternalSettlement $s) => [
                'id' => $s->id,
                'label' => $s->label,
                'from_employee_id' => $s->from_employee_id,
                'to_employee_id' => $s->to_employee_id,
                'cost_center_id' => $s->cost_center_id,
                'project' => $s->project?->only('id', 'code', 'name'),
                'amount' => (string) $s->amount,
            ])->values()->all(),
            'items' => $items->map(fn (SteeringItem $i) => [
                'id' => $i->id, 'employee_id' => $i->employee_id, 'label' => $i->label, 'amount' => (string) $i->amount,
            ])->values()->all(),
            'unshared' => $unshared,
            'unshared_jobs' => $unsharedJobs,
            'open_payments' => $open,
            'open_payments_next_year' => $openNext,
            // Spec 017: open jobs with a payment day in the year, not counted.
            'pending_payments' => $pending,
            'pending_payments_next_year' => $next['pending_payments'] ?? [],
            'open_invoices' => $this->namedInvoices($openInvoices, $byId, $shares, array_column($rows, 'name', 'employee_id')),
            'expected_expenses' => $expected,
            'expected_expenses_next_year' => $expectedNext,
            'outlook' => $outlook,
            // The whole year: opening, booked, expected, and what is left
            // after the performance pay. Not for the inner call.
            'year_result' => $expected === null ? null : $this->yearResults->forYear($organizationId, $year, $open, $expected, $totals['play'], $outlook, $totals['acquisitions']),
            'done_without_revenue' => $this->doneWithoutRevenue($organizationId, $projects, $byId),
            'totals' => $totals,
        ];
    }

    /**
     * What each person earns month by month (dashboard): booked is what came
     * in, by the day of the payment, on invoices tied to a job, net of VAT and
     * shared by the job's key. Expected is what open invoices still owe, by
     * their due day, and the rest of counted jobs not invoiced yet, by their
     * planned day. Anything already late counts in the running month.
     *
     * @param  list<array<string, mixed>>  $openPayments  open_payments of forYear()
     * @param  list<array<string, mixed>>  $openInvoices  open_invoices of forYear()
     * @return array<string, array{booked: array<int, string>, expected: array<int, string>}>
     */
    public function monthsByPerson(string $organizationId, int $year, array $openPayments, array $openInvoices, ?Carbon $today = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $projects = Project::withoutGlobalScopes()->where('organization_id', $organizationId)->get();
        $byId = $projects->keyBy('id');
        $shares = ProjectShare::withoutGlobalScopes()->where('organization_id', $organizationId)->get()->groupBy('cost_center_id');

        /** @var array<string, array<string, array<int, string>>> $months kind => employee id => month => amount */
        $months = ['booked' => [], 'expected' => []];
        $add = function (string $kind, int $month, ?int $jobId, string $amount) use (&$months, $byId, $shares): void {
            $job = $jobId !== null ? $byId->get($jobId) : null;
            if ($job === null || ! Money::isPositive($amount)) {
                return;
            }
            $key = $this->keyFor($job, $byId, $shares);
            if ($key === []) {
                return;
            }
            foreach ($this->split($amount, $key) as $employeeId => $part) {
                $months[$kind][$employeeId][$month] = Money::add($months[$kind][$employeeId][$month] ?? '0.00', $part);
            }
        };

        $payments = DB::table('invoice_payments')
            ->join('invoices', 'invoices.id', '=', 'invoice_payments.invoice_id')
            ->join('invoice_projects', 'invoice_projects.invoice_id', '=', 'invoices.id')
            ->where('invoice_payments.organization_id', $organizationId)
            ->whereNull('invoices.deleted_at')
            ->where('invoices.type', InvoiceType::Invoice->value)
            ->whereBetween('invoice_payments.payment_date', ["{$year}-01-01", "{$year}-12-31"])
            ->get(['invoice_payments.amount', 'invoice_payments.payment_date', 'invoices.total', 'invoices.subtotal', 'invoice_projects.cost_center_id']);
        foreach ($payments as $payment) {
            $amount = (string) $payment->amount;
            $total = (string) $payment->total;
            $net = Money::isPositive($total)
                ? Money::round(bcdiv(bcmul(Money::of($amount), Money::of((string) $payment->subtotal), 8), Money::of($total), 8))
                : $amount;
            $add('booked', (int) Carbon::parse($payment->payment_date)->month, (int) $payment->cost_center_id, $net);
        }

        $slot = function (?string $date) use ($year, $today): ?int {
            $day = $date !== null ? Carbon::parse($date) : Carbon::create($year, 12, 1);
            if ($day->lessThan($today->copy()->startOfMonth())) {
                $day = $today;
            }

            return (int) $day->year === $year ? (int) $day->month : null;
        };
        foreach ($openInvoices as $invoice) {
            $month = $slot($invoice['due_date'] ?? null);
            if ($month !== null) {
                $add('expected', $month, $invoice['job_id'] ?? null, (string) $invoice['net']);
            }
        }
        foreach ($openPayments as $payment) {
            $month = $slot($payment['sort'] ?? null);
            if ($month !== null) {
                $add('expected', $month, (int) $payment['id'], (string) $payment['expected']);
            }
        }

        $out = [];
        foreach (array_unique([...array_keys($months['booked']), ...array_keys($months['expected'])]) as $employeeId) {
            $booked = [];
            $expected = [];
            foreach (range(1, 12) as $month) {
                $booked[$month] = $months['booked'][$employeeId][$month] ?? '0.00';
                $expected[$month] = $months['expected'][$employeeId][$month] ?? '0.00';
            }
            $out[(string) $employeeId] = ['booked' => $booked, 'expected' => $expected];
        }

        return $out;
    }

    /**
     * The percentage contributions a bonus of each person carries, by
     * employer and employee: the organization's rates with the person's own
     * of the same code instead. The pension stays out, a fixed amount or a
     * percentage alike: the insured salary follows the fixed salary.
     *
     * @return \Closure(string): array{employer: string, employee: string}
     */
    private function payrollRates(string $organizationId): \Closure
    {
        $rates = DeductionRate::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->whereNotNull('rate')
            ->whereNull('amount')
            ->where('code', 'not like', 'lpp\\_%')
            ->orderByRaw('employee_id IS NOT NULL')
            ->get(['employee_id', 'code', 'type', 'rate']);

        return function (string $employeeId) use ($rates): array {
            $byCode = [];
            foreach ($rates as $rate) {
                if ($rate->employee_id === null || $rate->employee_id === $employeeId) {
                    $byCode[$rate->code] = $rate;
                }
            }
            $sums = ['employer' => '0', 'employee' => '0'];
            foreach ($byCode as $rate) {
                $type = $rate->type === 'employer' ? 'employer' : 'employee';
                /** @var numeric-string $sum */
                $sum = $sums[$type];
                /** @var numeric-string $add */
                $add = (string) $rate->rate;
                $sums[$type] = bcadd($sum, $add, 4);
            }

            return $sums;
        };
    }

    /**
     * A play split into the employer's contributions, the gross bonus, the
     * employee's deductions and what reaches the account; nothing while
     * there is no play.
     *
     * @param  array{employer: string, employee: string}  $rates  percentages
     * @return array{employer_rate: string, employer: string, gross: string, employee_rate: string, employee: string, net: string}|null
     */
    public static function payout(string $play, array $rates): ?array
    {
        if (! Money::isPositive($play)) {
            return null;
        }
        /** @var numeric-string $employerRate */
        $employerRate = $rates['employer'];
        $gross = Money::divideRounded(Money::multiply($play, '100'), bcadd('100', $employerRate, 4));
        $employee = Money::percentage($gross, $rates['employee']);

        return [
            'employer_rate' => $rates['employer'],
            'employer' => Money::subtract($play, $gross),
            'gross' => $gross,
            'employee_rate' => $rates['employee'],
            'employee' => $employee,
            'net' => Money::subtract($gross, $employee),
        ];
    }

    /**
     * Value of a customer project in a year: what is booked in the year,
     * plus the rest still expected when it is expected in that year.
     *
     * @param  array{revenue: string, expenses: string}|null  $booked
     * @param  string|null  $everRevenue  revenue booked on the job in any year; read when not given
     */
    public function valueOf(Project $project, ?array $booked, int $year, ?string $everRevenue = null): string
    {
        $net = Money::subtract($booked['revenue'] ?? '0.00', $booked['expenses'] ?? '0.00');
        if (! $this->expectsInYear($project, $year)) {
            return $net;
        }
        $everRevenue ??= $this->reports->totalsByProject($project->organization_id, '1900-01-01', '2999-12-31')[$project->id]['revenue'] ?? '0.00';

        return Money::add($net, $this->restOf($project, $everRevenue));
    }

    /**
     * What a job still brings beyond everything invoiced on it in any year:
     * the expected amount less the revenue ever booked, never below zero. A
     * job done and invoiced is final; one done without any revenue still
     * waits for its invoice.
     */
    public function restOf(Project $project, string $everRevenue): string
    {
        if ($project->expected_amount === null
            || ($project->status === ProjectStatus::Done && Money::isPositive($everRevenue))) {
            return '0.00';
        }
        $rest = Money::subtract((string) $project->expected_amount, $everRevenue);

        return Money::isPositive($rest) ? $rest : '0.00';
    }

    /**
     * When a job's money is planned to come in: the day its payment is
     * expected, else its billing month, else its target date.
     */
    private function plannedOn(Project $project): ?Carbon
    {
        return $project->payment_expected_on ?? $project->billing_month ?? $project->target_date;
    }

    /**
     * Whether a job's expected amount belongs to the year: the year it is to
     * be invoiced in (billing month, else target date); an undated job not
     * yet done counts for the running year.
     */
    private function expectsInYear(Project $project, int $year): bool
    {
        if ($project->expected_amount === null) {
            return false;
        }
        $planned = $this->plannedOn($project);

        return $planned !== null
            ? (int) $planned->year === $year
            : $project->status !== ProjectStatus::Done && $year === (int) now()->year;
    }

    /**
     * Names the people of each open payment and adds the invoices linked to
     * the job, so one sees whether it is billed already.
     *
     * @param  array<int, array<string, mixed>>  $payments
     * @param  array<string, string>  $names
     * @return array<int, array<string, mixed>>
     */
    private function withInvoices(string $organizationId, array $payments, array $names): array
    {
        $invoices = InvoiceProject::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereIn('cost_center_id', array_column($payments, 'id'))
            ->whereHas('invoice', fn ($q) => $q->where('status', '!=', InvoiceStatus::Cancelled->value))
            ->with('invoice')
            ->get()
            ->groupBy('cost_center_id');

        $named = function (array $parts) use ($names): array {
            $people = [];
            foreach ($parts as $id => $part) {
                $people[] = ['name' => $names[$id] ?? '', 'part' => (string) $part];
            }

            return $people;
        };

        return array_map(fn (array $payment) => [
            ...$payment,
            'people' => $named((array) $payment['people']),
            'invoices' => ($invoices->get($payment['id']) ?? collect())
                ->map(fn (InvoiceProject $link) => [
                    'id' => $link->invoice->id,
                    'number' => $link->invoice->number,
                    'status' => $link->invoice->status->value,
                    'total' => (string) $link->invoice->total,
                ])->values()->all(),
        ], $payments);
    }

    /**
     * Jobs marked done without any revenue ever booked on them: either the
     * payment is missing or it was booked without the job.
     *
     * @param  Collection<int, Project>  $projects
     * @param  Collection<int, Project>  $byId
     * @return array<int, array<string, mixed>>
     */
    private function doneWithoutRevenue(string $organizationId, Collection $projects, Collection $byId): array
    {
        $done = $projects->filter(fn (Project $p) => $p->kind === ProjectKind::Project && $p->status->isBilled());
        if ($done->isEmpty()) {
            return [];
        }
        $ever = $this->reports->totalsByProject($organizationId, '1900-01-01', '2999-12-31');

        return $done
            ->filter(fn (Project $p) => ! Money::isPositive($ever[$p->id]['revenue'] ?? '0'))
            ->sortBy('code')
            ->map(fn (Project $p) => [
                'id' => $p->id,
                'code' => $p->code,
                'name' => $p->name,
                'group' => $this->groupOf($p, $byId),
                'expected' => $p->expected_amount !== null ? (string) $p->expected_amount : null,
                'billing' => $this->plannedOn($p)?->format('Y-m'),
            ])->values()->all();
    }

    /**
     * The rest of a job that is expected after the given year; null when
     * there is none.
     */
    private function expectedLater(Project $project, string $rest, int $year): ?string
    {
        $planned = $this->plannedOn($project);
        if ($planned === null || (int) $planned->year <= $year || ! Money::isPositive($rest)) {
            return null;
        }

        return $rest;
    }

    /**
     * How the value of one job is shared out (spec 010, US4): its key, own or
     * inherited, and each person's part of the given value.
     *
     * @return array<int, array{employee_id: string, name: string, share: string, part: string, inherited: bool}>
     */
    public function splitOf(Project $project, string $value): array
    {
        $projects = Project::withoutGlobalScopes()->where('organization_id', $project->organization_id)->get();
        $shares = ProjectShare::withoutGlobalScopes()->where('organization_id', $project->organization_id)->get()->groupBy('cost_center_id');
        $key = $this->keyFor($project, $projects->keyBy('id'), $shares);
        if ($key === []) {
            return [];
        }

        $inherited = ($shares->get($project->id) ?? collect())->isEmpty();
        $names = Employee::withoutGlobalScopes()->withTrashed()->whereIn('id', array_keys($key))->get(['id', 'first_name', 'last_name'])->keyBy('id');

        return collect($this->split($value, $key))
            ->map(fn (string $part, string $employeeId) => [
                'employee_id' => $employeeId,
                'name' => trim(($names[$employeeId]->first_name ?? '').' '.($names[$employeeId]->last_name ?? '')),
                'share' => (string) (float) $key[$employeeId],
                'part' => $part,
                'inherited' => $inherited,
            ])
            ->sortByDesc(fn (array $row) => (float) $row['share'])
            ->values()
            ->all();
    }

    /**
     * Name of the group (top-most area) a job belongs to, if any.
     *
     * @param  Collection<int, Project>  $byId
     */
    private function groupOf(Project $project, Collection $byId): ?string
    {
        $group = null;
        $cursor = $project->parent_id !== null ? $byId->get($project->parent_id) : null;
        for ($depth = 0; $cursor !== null && $depth < 32; $depth++) {
            if ($cursor->kind === ProjectKind::Area) {
                $group = $cursor->name;
            }
            $cursor = $cursor->parent_id !== null ? $byId->get($cursor->parent_id) : null;
        }

        return $group;
    }

    /**
     * The key of a project, or of the nearest project above it with one.
     *
     * @param  Collection<int, Project>  $byId
     * @param  Collection<array-key, \Illuminate\Database\Eloquent\Collection<int, ProjectShare>>  $shares
     * @return array<string, string> employee id => percent
     */
    private function keyFor(Project $project, Collection $byId, Collection $shares): array
    {
        $cursor = $project;
        for ($depth = 0; $cursor !== null && $depth < 32; $depth++) {
            $own = $shares->get($cursor->id);
            if ($own !== null && $own->isNotEmpty()) {
                return $own->mapWithKeys(fn (ProjectShare $s) => [$s->employee_id => (string) $s->share])->all();
            }
            $cursor = $cursor->parent_id !== null ? $byId->get($cursor->parent_id) : null;
        }

        return [];
    }

    /**
     * Equal parts in percent for the given people, the last one taking the
     * remainder so the parts add up to 100.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private static function equalKey(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $equal = bcdiv('100', (string) count($ids), 4);
        $key = array_fill_keys($ids, $equal);
        $key[$ids[array_key_last($ids)]] = bcsub('100', bcmul($equal, (string) (count($ids) - 1), 4), 4);

        return $key;
    }

    /**
     * Invoices sent and not yet paid in full: what each still owes, with
     * VAT (gross) and without (net), less payments and credit notes.
     *
     * @param  Collection<int, Project>  $byId
     * @return list<array<string, mixed>>
     */
    public function openInvoices(string $organizationId, Collection $byId): array
    {
        $invoices = Invoice::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereNull('deleted_at')
            ->where('type', InvoiceType::Invoice->value)
            ->whereIn('status', [InvoiceStatus::Sent->value, InvoiceStatus::Overdue->value])
            ->withSum('payments', 'amount')
            ->with(['customer:id,name', 'installments'])
            ->orderBy('due_date')
            ->get();
        if ($invoices->isEmpty()) {
            return [];
        }

        $credited = Invoice::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereNull('deleted_at')
            ->where('type', InvoiceType::CreditNote->value)
            ->whereNotIn('status', [InvoiceStatus::Draft->value, InvoiceStatus::Cancelled->value])
            ->whereIn('related_invoice_id', $invoices->pluck('id'))
            ->get(['related_invoice_id', 'total'])
            ->groupBy('related_invoice_id')
            ->map(fn ($notes) => $notes->reduce(fn (string $sum, Invoice $note) => Money::add($sum, Money::absoluteAmount((string) $note->total)), '0.00'));
        $jobs = InvoiceProject::withoutGlobalScopes()->whereIn('invoice_id', $invoices->pluck('id'))->pluck('cost_center_id', 'invoice_id');

        $open = [];
        foreach ($invoices as $invoice) {
            $gross = Money::subtract(Money::subtract((string) $invoice->total, $invoice->amountPaid()), (string) ($credited[$invoice->id] ?? '0.00'));
            if (! Money::isPositive($gross)) {
                continue;
            }
            $total = (string) $invoice->total;
            $net = Money::isPositive($total)
                ? Money::round(bcdiv(bcmul($gross, Money::of((string) $invoice->subtotal), 8), $total, 8))
                : $gross;
            $jobId = isset($jobs[$invoice->id]) ? (int) $jobs[$invoice->id] : null;
            $job = $jobId !== null ? $byId->get($jobId) : null;
            $row = [
                'id' => $invoice->id,
                'number' => $invoice->number,
                'customer' => $invoice->customer?->name,
                'job_id' => $jobId,
                'job' => $job !== null ? "{$job->code} {$job->name}" : null,
            ];
            foreach ($this->openParts($invoice, $gross, $net) as $part) {
                $open[] = [...$row, ...$part];
            }
        }

        return $open;
    }

    /**
     * What an open invoice still owes, by due day: one part for a plain
     * invoice, one per open rate of a payment plan (spec 013). Credit notes
     * take from the last rates first; the net follows each part's share and
     * the last part takes the rounding.
     *
     * @return list<array{due_date: string|null, gross: string, net: string, installment: string|null}>
     */
    private function openParts(Invoice $invoice, string $gross, string $net): array
    {
        $states = $this->installmentPlans->states($invoice);
        if ($states === []) {
            return [['due_date' => $invoice->due_date?->toDateString(), 'gross' => $gross, 'net' => $net, 'installment' => null]];
        }

        $credit = Money::subtract(array_reduce($states, fn (string $sum, array $state) => Money::add($sum, $state['open']), '0.00'), $gross);
        $opens = [];
        foreach (array_reverse($states, true) as $index => $state) {
            $take = Money::compare($credit, $state['open']) >= 0 ? $state['open'] : (Money::isPositive($credit) ? $credit : '0.00');
            $credit = Money::subtract($credit, $take);
            $opens[$index] = Money::subtract($state['open'], $take);
        }
        ksort($opens);

        $parts = [];
        $netLeft = $net;
        $owing = array_keys(array_filter($opens, fn (string $open) => Money::isPositive($open)));
        if ($owing === []) {
            return [];
        }
        $lastIndex = max($owing);
        foreach ($opens as $index => $open) {
            if (! Money::isPositive($open)) {
                continue;
            }
            $partNet = $index === $lastIndex ? $netLeft : Money::round(bcdiv(bcmul(Money::of($open), Money::of($net), 8), Money::of($gross), 8));
            $netLeft = Money::subtract($netLeft, $partNet);
            $parts[] = [
                'due_date' => $states[$index]['installment']->due_date->toDateString(),
                'gross' => $open,
                'net' => $partNet,
                'installment' => $states[$index]['installment']->position.'/'.count($states),
            ];
        }

        return $parts;
    }

    /**
     * Open invoices with the job they belong to and each person's part of
     * what they still owe (net), as the open payments show them.
     *
     * @param  list<array<string, mixed>>  $invoices
     * @param  Collection<int, Project>  $byId
     * @param  Collection<array-key, \Illuminate\Database\Eloquent\Collection<int, ProjectShare>>  $shares
     * @param  array<string, string>  $names
     * @return list<array<string, mixed>>
     */
    private function namedInvoices(array $invoices, Collection $byId, Collection $shares, array $names): array
    {
        return array_map(function (array $invoice) use ($byId, $shares, $names): array {
            $job = $invoice['job_id'] !== null ? $byId->get($invoice['job_id']) : null;
            $key = $job !== null ? $this->keyFor($job, $byId, $shares) : [];
            $people = [];
            foreach ($key === [] ? [] : $this->split((string) $invoice['net'], $key) as $id => $part) {
                $people[] = ['name' => $names[$id] ?? '', 'part' => $part];
            }

            return [
                ...$invoice,
                'job_code' => $job?->code,
                'job_name' => $job?->name,
                'group' => $job !== null ? $this->groupOf($job, $byId) : null,
                'people' => $people,
            ];
        }, $invoices);
    }

    /**
     * What open invoices still owe per job, net.
     *
     * @return array<int, string> job id => net amount
     */
    private function openByJob(string $organizationId): array
    {
        $byJob = [];
        foreach ($this->openInvoices($organizationId, collect()) as $invoice) {
            if ($invoice['job_id'] !== null) {
                $byJob[$invoice['job_id']] = Money::add($byJob[$invoice['job_id']] ?? '0.00', $invoice['net']);
            }
        }

        return $byJob;
    }

    /**
     * @param  array<string, string>  $key  employee id => percent
     * @return array<string, string>
     */
    private function split(string $amount, array $key): array
    {
        ksort($key);
        $parts = LineAllocationService::splitAmount($amount, array_values($key));

        return array_combine(array_keys($key), $parts);
    }

    /**
     * What each person's booked salary slips of the year cost the company:
     * gross, employer contributions and reimbursed allowances.
     *
     * @return array<string, string>
     */
    private function bookedSalaries(string $organizationId, int $year): array
    {
        $totals = [];
        $slips = SalarySlip::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('period_year', $year)
            // Only slips that count: posted here, or booked elsewhere.
            ->where(fn ($q) => $q->whereNotNull('posted_at')->orWhere('booked_externally', true))
            ->get(['employee_id', 'gross_salary', 'deductions', 'adjustments']);

        foreach ($slips as $slip) {
            $cost = ExpectedExpensesService::slipCost((string) $slip->gross_salary, (array) $slip->deductions, (array) $slip->adjustments);
            $totals[$slip->employee_id] = Money::add($totals[$slip->employee_id] ?? '0.00', Money::add($cost['salary'], $cost['employer']));
        }

        return $totals;
    }

    /**
     * What each cost block still expects in the year: the expected expenses
     * on its accounts and what is left of its plan beyond them.
     *
     * @param  \Illuminate\Database\Eloquent\Collection<int, BudgetGroup>  $groups
     * @param  array<string, mixed>|null  $expected  result of ExpectedExpensesService::forYear()
     * @return array<int, string> block id => amount
     */
    private function stillExpectedByBlock(Collection $groups, ?array $expected): array
    {
        if ($expected === null) {
            return [];
        }
        $byAccount = [];
        $byBlock = [];
        foreach ($expected['rows'] as $row) {
            if (! $row['in_result']) {
                continue;
            }
            if (isset($row['block'])) {
                $byBlock[$row['block']] = Money::add($byBlock[$row['block']] ?? '0.00', (string) $row['amount']);

                continue;
            }
            foreach ($row['accounts'] ?? ($row['account'] !== null ? [$row['account'] => $row['amount']] : []) as $code => $amount) {
                $byAccount[$code] = Money::add($byAccount[$code] ?? '0.00', (string) $amount);
            }
        }

        $still = [];
        foreach ($groups as $group) {
            $still[$group->id] = $group->accounts->reduce(fn (string $sum, $a) => Money::add($sum, $byAccount[$a->code] ?? '0.00'), $byBlock[$group->id] ?? '0.00');
        }

        return $still;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, string>
     */
    private function totals(array $rows): array
    {
        $fields = ['contribution', 'general', 'credit', 'settlements', 'burden', 'effect', 'burden_expected', 'effect_expected', 'value', 'planned_items', 'acquisitions', 'assigned_costs', 'drawn', 'booked_salary', 'play', 'prospects', 'later'];
        $totals = array_fill_keys($fields, '0.00');
        foreach ($rows as $row) {
            foreach ($fields as $field) {
                $totals[$field] = Money::add($totals[$field], (string) $row[$field]);
            }
        }

        return $totals;
    }
}
