<?php

namespace App\Domains\Reporting\Services;

use App\Domains\Projects\Services\AllocationCoverageService;
use App\Domains\Projects\Services\SetupStatusService;

/**
 * What is left to do, grouped by what it is about, each group with the
 * figures it affects (dashboard "Zu erledigen"). Only items with something
 * to do are listed; a group without items is left out.
 */
class DashboardTodoService
{
    public function __construct(
        private readonly AllocationCoverageService $coverage,
        private readonly SetupStatusService $setup,
    ) {}

    /**
     * @param  array<string, mixed>  $metrics  result of DashboardService::metrics()
     * @param  array<string, mixed>|null  $steering  result of DashboardSteeringService::forYear(), null without steering
     * @param  array{id: string, name: string, end_date: string}|null  $expiredFiscalYear
     * @return list<array{key: string, affects: string, items: list<array{key: string, count: int|null, amount: string|null, href: string, params: array<string, string|int>}>}>
     */
    public function forDashboard(string $organizationId, int $year, array $metrics, ?array $steering, ?array $expiredFiscalYear, bool $onboardingDone): array
    {
        $aging = $metrics['receivablesAging'] ?? null;
        $unpaid = $metrics['unpaidInvoices'] ?? ['count' => 0, 'total' => '0.00'];
        $pending = $metrics['pendingExpenses'] ?? ['count' => 0, 'total' => '0.00'];
        $vat = $metrics['vatSummary'] ?? null;

        $collect = [
            $this->item('overdue_invoices', (int) ($aging['overdueCount'] ?? 0), $aging['totalOverdue'] ?? null, '/invoices?filter[status]=overdue'),
            $this->item('open_invoices', (int) $unpaid['count'], (string) $unpaid['total'], '/invoices?filter[status]=sent'),
        ];
        $receipts = [
            $this->item('ocr_scans', (int) ($metrics['pendingOcrScans'] ?? 0), null, '/expenses/receipt-scans'),
            $this->item('pending_expenses', (int) $pending['count'], (string) $pending['total'], '/expenses?filter[status]=pending'),
        ];
        $steeringItems = [];

        if ($steering !== null) {
            $collect[] = $this->item('done_without_revenue', (int) $steering['checks']['done_without_revenue'], null, '/projects/v2/jobs?year='.$year);
            $receipts[] = $this->item('unallocated', (int) $this->coverage->forYear($organizationId, $year)['open'], null, '/projects/unallocated?year='.$year);
            $steeringItems[] = $this->item('unshared_jobs', (int) $steering['checks']['unshared_jobs'], (string) $steering['checks']['unshared'], '/projects/v2/jobs?year='.$year);
            $percent = (int) $this->setup->forYear($organizationId, $year)['percent'];
            if ($percent < 100) {
                $steeringItems[] = ['key' => 'setup', 'count' => null, 'amount' => null, 'href' => '/projects/v2?year='.$year, 'params' => ['percent' => $percent]];
            }
        }

        $closing = [];
        if ($vat !== null) {
            $closing[] = ['key' => 'vat', 'count' => null, 'amount' => (string) $vat['vatPayable'], 'href' => '/reports/vat', 'params' => ['quarter' => (string) $vat['quarterLabel']]];
        }
        if ($expiredFiscalYear !== null) {
            $closing[] = ['key' => 'fiscal_year', 'count' => null, 'amount' => null, 'href' => '/accounting/closing?fiscal_year_id='.$expiredFiscalYear['id'], 'params' => ['year' => $expiredFiscalYear['name']]];
        }
        if (! $onboardingDone) {
            $closing[] = ['key' => 'onboarding', 'count' => null, 'amount' => null, 'href' => '/welcome', 'params' => []];
        }

        $groups = [
            ['key' => 'collect', 'affects' => 'collect', 'items' => $collect],
            ['key' => 'receipts', 'affects' => 'receipts', 'items' => $receipts],
            ['key' => 'steering', 'affects' => 'steering', 'items' => $steeringItems],
            ['key' => 'closing', 'affects' => 'closing', 'items' => $closing],
        ];

        $out = [];
        foreach ($groups as $group) {
            $items = array_values(array_filter($group['items'], fn (?array $item) => $item !== null));
            if ($items !== []) {
                $out[] = [...$group, 'items' => $items];
            }
        }

        return $out;
    }

    /**
     * @return array{key: string, count: int|null, amount: string|null, href: string, params: array<string, string|int>}|null
     */
    private function item(string $key, int $count, ?string $amount, string $href): ?array
    {
        if ($count <= 0) {
            return null;
        }

        return ['key' => $key, 'count' => $count, 'amount' => $amount, 'href' => $href, 'params' => ['count' => $count]];
    }
}
