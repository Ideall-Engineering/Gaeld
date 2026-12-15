<?php

namespace App\Domains\Projects\Services;

use App\Domains\Accounting\Services\LedgerQueryService;
use App\Domains\Banking\Models\BankAccount;
use App\Domains\Expenses\Models\RecurringExpense;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Projects\Enums\ProjectKind;
use App\Domains\Projects\Enums\ProjectStatus;
use App\Domains\Projects\Models\Acquisition;
use App\Domains\Projects\Models\AllocationReview;
use App\Domains\Projects\Models\BudgetGroup;
use App\Domains\Projects\Models\InternalSettlement;
use App\Domains\Projects\Models\PlannedExpense;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Models\ProjectShare;
use App\Domains\Projects\Models\SteeringItem;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Projects v2: what the steering needs, step by step, and what is still
 * missing in each step for a year.
 *
 * The steps run from top to bottom: basics (people, bank, recurring
 * expenses), the plan of the year (cost blocks, drawings, single expected
 * expenses), the jobs (jobs, acquisitions, internal settlements) and the
 * reconciliation (allocating receipts, the review list). A required step
 * with a gap makes the steering figures that read from it incomplete; a
 * hint is shown but does not count as a gap. Nothing is stored: every
 * check reads the data the steering itself reads.
 */
class SetupStatusService
{
    /** Phases in their order, each with its steps. */
    public const PHASES = [
        'basics' => ['people', 'bank', 'recurring'],
        'plan' => ['blocks', 'drawings', 'planned'],
        'jobs' => ['jobs', 'acquisitions', 'settlements'],
        'reconcile' => ['allocate', 'reviews'],
    ];

    /** Steps that may stay empty: they only add to the figures. */
    public const OPTIONAL = ['recurring', 'planned', 'settlements'];

    /** Steering figures and the steps they read from. */
    public const FIGURES = [
        'year_result' => ['bank', 'blocks', 'jobs', 'acquisitions', 'allocate', 'reviews'],
        'bank_outlook' => ['bank', 'recurring', 'planned', 'jobs'],
        'expected_income' => ['jobs'],
        'expected_expenses' => ['people', 'recurring', 'blocks', 'planned', 'acquisitions'],
        'play' => ['people', 'blocks', 'drawings', 'jobs', 'acquisitions', 'settlements', 'allocate'],
    ];

    /** Job statuses where the work or the money is still to come. */
    private const OPEN_STATUSES = [ProjectStatus::Pipeline, ProjectStatus::Possible, ProjectStatus::InProgress];

    public function __construct(
        private AllocationCoverageService $coverage,
        private ProjectReportService $reports,
        private LedgerQueryService $ledger,
    ) {}

    /**
     * The status of every step and figure for a year.
     *
     * @return array{
     *     year: int,
     *     steps: array<int, array{key: string, phase: string, number: string, required: bool, state: string, gaps: array<int, array{key: string, count: int, severity: string}>, count: int}>,
     *     phases: array<int, array{key: string, number: int, state: string, gaps: int}>,
     *     required: int,
     *     ready: int,
     *     percent: int,
     *     figures: array<int, array{key: string, steps: array<int, string>, missing: array<int, string>, complete: bool}>,
     * }
     */
    public function forYear(string $organizationId, int $year, ?Carbon $today = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();

        $checks = [
            'people' => $this->peopleGaps($this->people($organizationId)),
            'bank' => $this->bankGaps($this->bankAccounts($organizationId, $year, $today)),
            'recurring' => $this->recurringGaps($this->recurring($organizationId), $today),
            'blocks' => $this->blockGaps($this->blocks($organizationId, $year)),
            'drawings' => $this->drawingGaps($this->drawings($organizationId, $year)),
            'planned' => ['count' => count($this->plannedExpenses($organizationId, $year)), 'gaps' => []],
            'jobs' => $this->jobGaps($this->jobs($organizationId, $year)),
            'acquisitions' => $this->acquisitionGaps($this->acquisitions($organizationId, $year)),
            'settlements' => ['count' => InternalSettlement::withoutGlobalScopes()->where('organization_id', $organizationId)->where('year', $year)->count(), 'gaps' => []],
            'allocate' => $this->allocateGaps($organizationId, $year),
            'reviews' => $this->reviewGaps($organizationId),
        ];

        $steps = [];
        $phases = [];
        $phaseNumber = 0;
        foreach (self::PHASES as $phase => $keys) {
            $phaseNumber++;
            $phaseGaps = 0;
            foreach ($keys as $index => $key) {
                $required = ! in_array($key, self::OPTIONAL, true);
                $gaps = array_values(array_filter($checks[$key]['gaps'], fn (array $gap) => $gap['count'] > 0));
                $blocking = array_sum(array_map(fn (array $gap) => $gap['severity'] === 'gap' ? $gap['count'] : 0, $gaps));
                $phaseGaps += $blocking;
                $steps[] = [
                    'key' => $key,
                    'phase' => $phase,
                    'number' => $phaseNumber.'.'.($index + 1),
                    'required' => $required,
                    'state' => $blocking > 0 ? 'gaps' : ($required || $checks[$key]['count'] > 0 ? 'done' : 'optional'),
                    'gaps' => $gaps,
                    'count' => $checks[$key]['count'],
                ];
            }
            $phases[] = ['key' => $phase, 'number' => $phaseNumber, 'state' => $phaseGaps > 0 ? 'gaps' : 'done', 'gaps' => $phaseGaps];
        }

        $byKey = array_column($steps, null, 'key');
        $required = array_filter($steps, fn (array $step) => $step['required']);
        $ready = count(array_filter($required, fn (array $step) => $step['state'] === 'done'));

        $figures = [];
        foreach (self::FIGURES as $figure => $keys) {
            $missing = [];
            foreach ($keys as $key) {
                if ($byKey[$key]['state'] === 'gaps') {
                    $missing[] = $key;
                }
            }
            $figures[] = [
                'key' => $figure,
                'steps' => array_map(fn (string $key) => $byKey[$key]['number'], $keys),
                'missing' => array_map(fn (string $key) => $byKey[$key]['number'], $missing),
                'complete' => $missing === [],
            ];
        }

        return [
            'year' => $year,
            'steps' => $steps,
            'phases' => $phases,
            'required' => count($required),
            'ready' => $ready,
            'percent' => count($required) === 0 ? 100 : (int) floor($ready * 100 / count($required)),
            'figures' => $figures,
        ];
    }

    /**
     * Active people with their salary; owners are those named in a job's
     * key, as the steering counts them.
     *
     * @return array<int, array{id: string, name: string, owner: bool, gross_salary: string}>
     */
    public function people(string $organizationId): array
    {
        $keyed = $this->owners($organizationId);

        return Employee::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get(['id', 'first_name', 'last_name', 'gross_salary'])
            ->map(fn (Employee $e) => [
                'id' => (string) $e->id,
                'name' => trim("{$e->first_name} {$e->last_name}"),
                'owner' => in_array((string) $e->id, $keyed, true),
                'gross_salary' => Money::normalize((string) $e->gross_salary),
            ])->values()->all();
    }

    /**
     * Active bank accounts with their ledger account, today's balance and
     * the balance the year opened with.
     *
     * @return array<int, array{id: int, name: string, linked: bool, balance_today: string|null, balance_opening: string|null}>
     */
    public function bankAccounts(string $organizationId, int $year, ?Carbon $today = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $opening = Carbon::create($year, 1, 1)->startOfDay();

        return BankAccount::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(function (BankAccount $account) use ($today, $opening) {
                $linked = $account->account_id !== null;

                return [
                    'id' => (int) $account->id,
                    'name' => (string) $account->name,
                    'linked' => $linked,
                    'balance_today' => $linked ? $this->ledger->accountBalance((int) $account->account_id, null, $today->toDateString()) : null,
                    'balance_opening' => $linked ? $this->ledger->accountBalance((int) $account->account_id, null, $opening->toDateString()) : null,
                ];
            })->values()->all();
    }

    /**
     * Active recurring expenses.
     *
     * @return array<int, array{id: int, uuid: string, label: string, account: string|null, amount: string, frequency: string, next_due_date: string}>
     */
    public function recurring(string $organizationId): array
    {
        return RecurringExpense::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->with('supplier:id,name')
            ->orderBy('next_due_date')
            ->get()
            ->map(fn (RecurringExpense $r) => [
                'id' => (int) $r->id,
                'uuid' => (string) $r->uuid,
                'label' => (string) ($r->description ?: ($r->supplier->name ?? $r->vendor ?? $r->category)),
                'account' => $r->expense_account_code,
                'amount' => Money::normalize((string) $r->amount),
                'frequency' => $r->frequency->value,
                'next_due_date' => $r->next_due_date->toDateString(),
            ])->values()->all();
    }

    /**
     * The cost blocks of a year with their accounts and carry key.
     *
     * @return array<int, array{id: int, name: string, plan_amount: string|null, accounts: array<int, string>, people: array<int, array{employee_id: string, name: string, carry_share: string}>}>
     */
    public function blocks(string $organizationId, int $year): array
    {
        return BudgetGroup::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('year', $year)
            ->with(['accounts:id,code', 'people:id,first_name,last_name'])
            ->orderBy('position')
            ->orderBy('name')
            ->get()
            ->map(fn (BudgetGroup $group) => [
                'id' => (int) $group->id,
                'name' => (string) $group->name,
                'plan_amount' => $group->plan_amount !== null ? (string) $group->plan_amount : null,
                'accounts' => $group->accounts->pluck('code')->map(fn ($code) => (string) $code)->values()->all(),
                'people' => $group->people
                    ->filter(fn (Employee $e) => Money::isPositive((string) $e->getAttribute('pivot')->carry_share))
                    ->map(fn (Employee $e) => [
                        'employee_id' => (string) $e->id,
                        'name' => trim("{$e->first_name} {$e->last_name}"),
                        'carry_share' => (string) (float) $e->getAttribute('pivot')->carry_share,
                    ])->values()->all(),
            ])->values()->all();
    }

    /**
     * The planned drawings of a year per owner, and the owners without any.
     *
     * @return array{items: array<int, array{id: int, employee_id: string, name: string, label: string, amount: string}>, owners_without: array<int, array{id: string, name: string}>}
     */
    public function drawings(string $organizationId, int $year): array
    {
        $names = $this->names($organizationId);
        $items = SteeringItem::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('year', $year)
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $with = $items->pluck('employee_id')->map(fn ($id) => (string) $id)->unique()->all();
        $without = array_values(array_filter($this->ownersOrActive($organizationId), fn (string $id) => ! in_array($id, $with, true)));

        return [
            'items' => $items->map(fn (SteeringItem $i) => [
                'id' => (int) $i->id,
                'employee_id' => (string) $i->employee_id,
                'name' => $names[(string) $i->employee_id] ?? '',
                'label' => (string) $i->label,
                'amount' => (string) $i->amount,
            ])->values()->all(),
            'owners_without' => array_map(fn (string $id) => ['id' => $id, 'name' => $names[$id] ?? ''], $without),
        ];
    }

    /**
     * Single expected expenses of a year not yet done.
     *
     * @return array<int, array{id: int, date: string, label: string, account_code: string|null, amount: string}>
     */
    public function plannedExpenses(string $organizationId, int $year): array
    {
        return PlannedExpense::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereNull('done_at')
            ->whereYear('date', $year)
            ->orderBy('date')
            ->get()
            ->map(fn (PlannedExpense $p) => [
                'id' => (int) $p->id,
                'date' => $p->date->toDateString(),
                'label' => (string) $p->label,
                'account_code' => $p->account_code,
                'amount' => (string) $p->amount,
            ])->values()->all();
    }

    /**
     * The gaps of each job that matters for the year: open jobs, and jobs
     * billed whose money is planned in the year or later or not dated.
     * Keyed by job id.
     *
     * @return array<int, array<int, string>>
     */
    public function jobs(string $organizationId, int $year): array
    {
        $projects = Project::withoutGlobalScopes()->where('organization_id', $organizationId)->get();
        $byId = $projects->keyBy('id');
        $shares = ProjectShare::withoutGlobalScopes()->where('organization_id', $organizationId)->get()->groupBy('cost_center_id');
        $ever = $this->reports->totalsByProject($organizationId, '1900-01-01', '2999-12-31');

        $out = [];
        foreach ($projects as $project) {
            if ($project->kind !== ProjectKind::Project || $project->status === ProjectStatus::Lost || ! $project->is_active) {
                continue;
            }
            $planned = $project->payment_expected_on ?? $project->billing_month ?? $project->target_date;
            $open = in_array($project->status, self::OPEN_STATUSES, true);
            if (! $open && $planned !== null && (int) $planned->year < $year) {
                continue;
            }

            $gaps = [];
            if ($open && $project->expected_amount === null) {
                $gaps[] = 'no_amount';
            }
            if ($open && $planned === null) {
                $gaps[] = 'no_date';
            }
            if (! $this->hasKey($project, $byId, $shares)) {
                $gaps[] = 'no_people';
            }
            if ($project->status->isBilled() && ! Money::isPositive($ever[$project->id]['revenue'] ?? '0')) {
                $gaps[] = 'no_revenue';
            }
            $out[(int) $project->id] = $gaps;
        }

        return $out;
    }

    /**
     * Acquisitions bought in the year, with who bears them.
     *
     * @return array<int, array{id: int, item: string, purchased_on: string, gross_amount: string, people: int}>
     */
    public function acquisitions(string $organizationId, int $year): array
    {
        return Acquisition::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereYear('purchased_on', $year)
            ->withCount('people')
            ->orderBy('purchased_on')
            ->get()
            ->map(fn (Acquisition $a) => [
                'id' => (int) $a->id,
                'item' => (string) $a->item,
                'purchased_on' => $a->purchased_on->toDateString(),
                'gross_amount' => (string) $a->gross_amount,
                'people' => (int) $a->getAttribute('people_count'),
            ])->values()->all();
    }

    /**
     * @param  array<int, array{id: string, name: string, owner: bool, gross_salary: string}>  $people
     * @return array{count: int, gaps: array<int, array{key: string, count: int, severity: string}>}
     */
    private function peopleGaps(array $people): array
    {
        return ['count' => count($people), 'gaps' => [
            self::gap('people_none', $people === [] ? 1 : 0),
            self::gap('people_without_salary', count(array_filter($people, fn (array $p) => ! Money::isPositive($p['gross_salary']))), 'hint'),
        ]];
    }

    /**
     * @param  array<int, array{id: int, name: string, linked: bool, balance_today: string|null, balance_opening: string|null}>  $accounts
     * @return array{count: int, gaps: array<int, array{key: string, count: int, severity: string}>}
     */
    private function bankGaps(array $accounts): array
    {
        return ['count' => count($accounts), 'gaps' => [
            self::gap('bank_none', $accounts === [] ? 1 : 0),
            self::gap('bank_unlinked', count(array_filter($accounts, fn (array $a) => ! $a['linked']))),
        ]];
    }

    /**
     * @param  array<int, array{id: int, uuid: string, label: string, account: string|null, amount: string, frequency: string, next_due_date: string}>  $recurring
     * @return array{count: int, gaps: array<int, array{key: string, count: int, severity: string}>}
     */
    private function recurringGaps(array $recurring, Carbon $today): array
    {
        return ['count' => count($recurring), 'gaps' => [
            self::gap('recurring_overdue', count(array_filter($recurring, fn (array $r) => $r['next_due_date'] < $today->toDateString())), 'hint'),
        ]];
    }

    /**
     * @param  array<int, array{id: int, name: string, plan_amount: string|null, accounts: array<int, string>, people: array<int, array<string, string>>}>  $blocks
     * @return array{count: int, gaps: array<int, array{key: string, count: int, severity: string}>}
     */
    private function blockGaps(array $blocks): array
    {
        return ['count' => count($blocks), 'gaps' => [
            self::gap('blocks_none', $blocks === [] ? 1 : 0),
            self::gap('blocks_without_accounts', count(array_filter($blocks, fn (array $b) => $b['accounts'] === []))),
            self::gap('blocks_without_key', count(array_filter($blocks, fn (array $b) => $b['people'] === [])), 'hint'),
        ]];
    }

    /**
     * @param  array{items: array<int, array<string, mixed>>, owners_without: array<int, array{id: string, name: string}>}  $drawings
     * @return array{count: int, gaps: array<int, array{key: string, count: int, severity: string}>}
     */
    private function drawingGaps(array $drawings): array
    {
        return ['count' => count($drawings['items']), 'gaps' => [
            self::gap('drawings_missing', count($drawings['owners_without'])),
        ]];
    }

    /**
     * @param  array<int, array<int, string>>  $jobs
     * @return array{count: int, gaps: array<int, array{key: string, count: int, severity: string}>}
     */
    private function jobGaps(array $jobs): array
    {
        $count = fn (string $gap) => count(array_filter($jobs, fn (array $gaps) => in_array($gap, $gaps, true)));

        return ['count' => count($jobs), 'gaps' => [
            self::gap('jobs_no_people', $count('no_people')),
            self::gap('jobs_no_amount', $count('no_amount')),
            self::gap('jobs_no_date', $count('no_date')),
            self::gap('jobs_no_revenue', $count('no_revenue')),
        ]];
    }

    /**
     * @param  array<int, array{id: int, item: string, purchased_on: string, gross_amount: string, people: int}>  $acquisitions
     * @return array{count: int, gaps: array<int, array{key: string, count: int, severity: string}>}
     */
    private function acquisitionGaps(array $acquisitions): array
    {
        return ['count' => count($acquisitions), 'gaps' => [
            self::gap('acquisitions_no_carrier', count(array_filter($acquisitions, fn (array $a) => $a['people'] === 0))),
        ]];
    }

    /**
     * @return array{count: int, gaps: array<int, array{key: string, count: int, severity: string}>}
     */
    private function allocateGaps(string $organizationId, int $year): array
    {
        $coverage = $this->coverage->forYear($organizationId, $year);

        return ['count' => $coverage['total'], 'gaps' => [self::gap('allocate_open', $coverage['open'])]];
    }

    /**
     * @return array{count: int, gaps: array<int, array{key: string, count: int, severity: string}>}
     */
    private function reviewGaps(string $organizationId): array
    {
        $open = AllocationReview::withoutGlobalScopes()->where('organization_id', $organizationId)->whereNull('resolved_at')->count();

        return ['count' => $open, 'gaps' => [self::gap('reviews_open', $open)]];
    }

    /**
     * @return array{key: string, count: int, severity: string}
     */
    private static function gap(string $key, int $count, string $severity = 'gap'): array
    {
        return ['key' => $key, 'count' => $count, 'severity' => $severity];
    }

    /**
     * Whether a job or a project above it carries a key.
     *
     * @param  Collection<int, Project>  $byId
     * @param  Collection<array-key, \Illuminate\Database\Eloquent\Collection<int, ProjectShare>>  $shares
     */
    private function hasKey(Project $project, Collection $byId, Collection $shares): bool
    {
        $cursor = $project;
        for ($depth = 0; $cursor !== null && $depth < 32; $depth++) {
            $own = $shares->get($cursor->id);
            if ($own !== null && $own->isNotEmpty()) {
                return true;
            }
            $cursor = $cursor->parent_id !== null ? $byId->get($cursor->parent_id) : null;
        }

        return false;
    }

    /**
     * Everyone named in a job's key.
     *
     * @return array<int, string>
     */
    private function owners(string $organizationId): array
    {
        return ProjectShare::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->pluck('employee_id')
            ->map(fn ($id) => (string) $id)
            ->unique()->values()->all();
    }

    /**
     * The active owners, or every active person while no key names anyone,
     * as the steering shares general costs.
     *
     * @return array<int, string>
     */
    private function ownersOrActive(string $organizationId): array
    {
        $active = array_column($this->people($organizationId), 'id');
        $owners = array_values(array_intersect($active, $this->owners($organizationId)));

        return $owners !== [] ? $owners : $active;
    }

    /**
     * @return array<string, string>
     */
    private function names(string $organizationId): array
    {
        return Employee::withoutGlobalScopes()
            ->withTrashed()
            ->where('organization_id', $organizationId)
            ->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn (Employee $e) => [(string) $e->id => trim("{$e->first_name} {$e->last_name}")])
            ->all();
    }
}
