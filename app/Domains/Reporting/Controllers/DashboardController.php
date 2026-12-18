<?php

namespace App\Domains\Reporting\Controllers;

use App\Domains\Accounting\Enums\FiscalYearStatus;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\FiscalYear;
use App\Domains\Organizations\Enums\OrganizationModule;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Support\ProjectsModule;
use App\Domains\Reporting\Services\DashboardService;
use App\Domains\Reporting\Services\DashboardSteeringService;
use App\Domains\Reporting\Services\DashboardTodoService;
use App\Http\Controllers\Controller;
use App\Support\ChartCategory;
use App\Support\FeatureFlag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Main dashboard: what is left to do, the bank balance, what is still
 * expected this year, what each person earns, and the monthly chart.
 */
class DashboardController extends Controller
{
    /** Props the service still computes that the dashboard no longer shows. */
    private const DROPPED = ['recentTransactions', 'monthlyAccounts', 'displayMonth', 'budgetSummary'];

    public function index(
        Request $request,
        DashboardService $dashboardService,
        DashboardSteeringService $steeringService,
        DashboardTodoService $todoService,
        CurrentOrganization $currentOrg,
    ): Response|RedirectResponse {
        if ($request->user()->hasPermissionTo(Permission::PayrollSalarySlipsViewOwn)
            && ! $request->user()->hasPermissionTo(Permission::AccountingView)) {
            return redirect()->route('payroll.salarySlips.index');
        }

        $this->authorize('viewAny', Account::class);

        $orgId = $currentOrg->id();
        $org = $currentOrg->get();
        $metrics = $dashboardService->metrics($orgId, $this->requestedYear($request));
        $year = (int) $metrics['displayYear'];

        $isEmptyState = ! $metrics['hasActivity'];

        $expiredFiscalYear = FiscalYear::query()
            ->where('status', FiscalYearStatus::Expired->value)
            ->orderBy('end_date', 'desc')
            ->first();
        $expired = $expiredFiscalYear ? [
            'id' => $expiredFiscalYear->id,
            'name' => $expiredFiscalYear->name,
            'end_date' => $expiredFiscalYear->end_date->toDateString(),
        ] : null;

        // The steering figures only for those who may see the steering, and
        // only where the projects module is switched on.
        $canSteer = ProjectsModule::enabledFor($org) && $request->user()->can('viewSteering', Project::class);
        $steering = $canSteer ? $steeringService->forYear($orgId, $year) : null;
        if ($steering !== null) {
            // The jobs per person belong to the person page.
            $steering['people'] = array_map(fn (array $person) => Arr::except($person, ['jobs']), $steering['people']);
            $steering = Arr::except($steering, ['work', 'costs']);
        }

        return Inertia::render('Dashboard', array_merge(Arr::except($metrics, self::DROPPED), [
            'isEmptyState' => $isEmptyState,
            'hasExportModule' => FeatureFlag::enabledForOrg(OrganizationModule::FiduciaryExport->value, $org),
            'expiredFiscalYear' => $expired,
            'currentYear' => (int) now()->year,
            'chartMonths' => $dashboardService->chartMonths($orgId, $year),
            'steering' => $steering,
            'todos' => $todoService->forDashboard(
                $orgId,
                $year,
                $metrics,
                $steering,
                $expired,
                $request->user()->onboarding_completed_at !== null,
            ),
        ]));
    }

    /**
     * Revenue and expense lines of one month (YYYY-MM), for the month view
     * under the chart.
     */
    public function month(Request $request, DashboardService $dashboardService, CurrentOrganization $currentOrg): JsonResponse
    {
        $this->authorize('viewAny', Account::class);

        $validated = $request->validate(['month' => ['required', 'date_format:Y-m']]);
        [$year, $month] = array_map('intval', explode('-', (string) $validated['month']));

        return response()->json([
            'month' => $validated['month'],
            'categories' => ['revenue' => ChartCategory::REVENUE, 'expenses' => ChartCategory::EXPENSES],
            ...$dashboardService->monthLines($currentOrg->id(), $year, $month),
        ]);
    }

    /**
     * One person on a page of their own: what everyone worked on and what
     * costs each bears, and an overview of the person with their play.
     */
    public function person(
        Request $request,
        string $employee,
        DashboardSteeringService $steeringService,
        CurrentOrganization $currentOrg,
    ): Response {
        $this->authorize('viewAny', Account::class);
        abort_unless(ProjectsModule::enabledFor($currentOrg->get()) && $request->user()->can('viewSteering', Project::class), 403);

        $year = $this->requestedYear($request) ?? (int) now()->year;
        $steering = $steeringService->forYear($currentOrg->id(), $year);
        /** @var list<array<string, mixed>> $people */
        $people = $steering['people'];
        $matches = array_values(array_filter($people, fn (array $p) => (string) $p['employee_id'] === $employee));
        abort_if($matches === [], 404);
        $person = $matches[0];

        return Inertia::render('Dashboard/Person', [
            'year' => $year,
            'currentYear' => (int) now()->year,
            'person' => Arr::except($person, ['months', 'jobs']),
            'people' => array_map(fn (array $p) => ['employee_id' => $p['employee_id'], 'name' => $p['name']], $people),
            // Every job by who worked on it, every cost by who bears it.
            'work' => $steering['work'] ?? [],
            'costs' => $steering['costs'] ?? [],
        ]);
    }

    private function requestedYear(Request $request): ?int
    {
        if (! $request->filled('year')) {
            return null;
        }
        $year = $request->integer('year');

        return $year >= 2000 && $year <= 2100 ? $year : null;
    }
}
