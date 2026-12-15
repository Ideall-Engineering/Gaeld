<?php

namespace App\Domains\Projects\Controllers;

use App\Domains\Contacts\Models\Contact;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Domains\Projects\Enums\ProjectKind;
use App\Domains\Projects\Enums\ProjectStatus;
use App\Domains\Projects\Models\BudgetGroup;
use App\Domains\Projects\Models\InternalSettlement;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Queries\ProjectQuery;
use App\Domains\Projects\Services\AllocationCoverageService;
use App\Domains\Projects\Services\SetupStatusService;
use App\Domains\Projects\Services\SteeringService;
use App\Http\Controllers\Controller;
use App\Support\Money;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Projects v2: the same data as the projects module, laid out as steps from
 * top to bottom, each showing what the steering still misses. Runs beside
 * the existing pages, which stay as they are, so both can be compared.
 */
class SetupController extends Controller
{
    public function overview(Request $request, SetupStatusService $status, CurrentOrganization $currentOrg): Response
    {
        $this->authorize('viewSteering', Project::class);
        $year = $this->year($request);

        return Inertia::render('Projects/V2/Overview', [
            'year' => $year,
            'status' => $status->forYear($currentOrg->id(), $year),
        ]);
    }

    public function basics(Request $request, SetupStatusService $status, CurrentOrganization $currentOrg): Response
    {
        $this->authorize('viewSteering', Project::class);
        $year = $this->year($request);
        $org = $currentOrg->id();

        return Inertia::render('Projects/V2/Basics', [
            'year' => $year,
            'status' => $status->forYear($org, $year),
            'people' => $status->people($org),
            'bankAccounts' => $status->bankAccounts($org, $year),
            'recurring' => $status->recurring($org),
        ]);
    }

    public function plan(Request $request, SetupStatusService $status, CurrentOrganization $currentOrg): Response
    {
        $this->authorize('viewSteering', Project::class);
        $year = $this->year($request);
        $org = $currentOrg->id();
        $user = $request->user();

        return Inertia::render('Projects/V2/Plan', [
            'year' => $year,
            'status' => $status->forYear($org, $year),
            'blocks' => $status->blocks($org, $year),
            'drawings' => $status->drawings($org, $year),
            'planned' => $status->plannedExpenses($org, $year),
            'employees' => ProjectQuery::employeeOptions(),
            'blockOptions' => ProjectQuery::blockOptions(),
            'canCopyPrevious' => ! BudgetGroup::query()->where('year', $year)->exists()
                && BudgetGroup::query()->where('year', $year - 1)->exists(),
            'can' => [
                'steer' => $user?->can('steer', Project::class) ?? false,
                'manage' => $user?->can('create', Project::class) ?? false,
            ],
        ]);
    }

    public function jobs(Request $request, SetupStatusService $status, CurrentOrganization $currentOrg): Response
    {
        $this->authorize('viewSteering', Project::class);
        $year = $this->year($request);
        $org = $currentOrg->id();
        $user = $request->user();
        $steer = $user?->can('steer', Project::class) ?? false;

        return Inertia::render('Projects/V2/Jobs', [
            'year' => $year,
            'status' => $status->forYear($org, $year),
            'projects' => ProjectQuery::tree(withShares: $steer),
            'gaps' => $status->jobs($org, $year),
            'acquisitions' => $status->acquisitions($org, $year),
            'settlements' => InternalSettlement::query()->where('year', $year)->count(),
            'contacts' => Contact::query()->orderBy('name')->get(['id', 'name']),
            'employees' => ProjectQuery::employeeOptions(),
            'kinds' => array_map(fn (ProjectKind $k) => ['value' => $k->value, 'label' => $k->label()], ProjectKind::cases()),
            'statuses' => array_map(fn (ProjectStatus $s) => ['value' => $s->value, 'label' => $s->label()], ProjectStatus::cases()),
            'can' => [
                'manage' => $user?->can('create', Project::class) ?? false,
                'allocate' => $user?->can('allocate', Project::class) ?? false,
                'steer' => $steer,
            ],
        ]);
    }

    public function reconcile(Request $request, SetupStatusService $status, AllocationCoverageService $coverage, CurrentOrganization $currentOrg): Response
    {
        $this->authorize('viewSteering', Project::class);
        $year = $this->year($request);
        $org = $currentOrg->id();

        $open = $coverage->lines($org, $year)
            ->where('category', AllocationCoverageService::OPEN)
            ->take(20)
            ->map(fn (\stdClass $line) => [
                'id' => (int) $line->id,
                'date' => (string) $line->date,
                'text' => (string) ($line->line_description ?: $line->description),
                'account' => trim("{$line->code} {$line->name}"),
                'amount' => (string) $line->amount,
            ])->values()->all();

        return Inertia::render('Projects/V2/Reconcile', [
            'year' => $year,
            'status' => $status->forYear($org, $year),
            'coverage' => $coverage->forYear($org, $year),
            'openLines' => $open,
        ]);
    }

    public function steering(Request $request, SetupStatusService $status, SteeringService $steering, CurrentOrganization $currentOrg): Response
    {
        $this->authorize('viewSteering', Project::class);
        $year = $this->year($request);
        $org = $currentOrg->id();
        $data = $steering->forYear($org, $year, withNextYear: false);

        return Inertia::render('Projects/V2/Steering', [
            'year' => $year,
            'status' => $status->forYear($org, $year),
            'result' => $data['year_result'] ?? null,
            'expectedIncome' => array_reduce($data['open_payments'] ?? [], fn (string $sum, array $p) => Money::add($sum, (string) $p['expected']), '0.00'),
            'expectedExpenses' => (string) ($data['expected_expenses']['total'] ?? '0.00'),
            'months' => array_values(array_filter($data['outlook']['months'] ?? [], fn (array $m) => str_starts_with((string) $m['key'], "{$year}-"))),
            'bankToday' => $data['outlook']['bank_today'] ?? null,
            'people' => array_map(fn (array $p) => [
                'employee_id' => $p['employee_id'],
                'name' => $p['name'],
                'contribution' => $p['contribution'],
                'effect' => $p['effect_expected'],
                'drawn' => $p['drawn'],
                'play' => $p['play'],
            ], $data['people']),
            'unshared' => (string) ($data['unshared'] ?? '0.00'),
        ]);
    }

    private function year(Request $request): int
    {
        $year = $request->integer('year', (int) now()->year);

        return $year >= 2000 && $year <= 2100 ? $year : (int) now()->year;
    }
}
