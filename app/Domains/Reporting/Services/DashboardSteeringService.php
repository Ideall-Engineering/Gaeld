<?php

namespace App\Domains\Reporting\Services;

use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Invoicing\Enums\InvoiceType;
use App\Domains\Projects\Models\Acquisition;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Services\AcquisitionService;
use App\Domains\Projects\Services\GeneralCostsService;
use App\Domains\Projects\Services\SalaryCostsService;
use App\Domains\Projects\Services\SteeringService;
use App\Support\ChartCategory;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The steering figures the dashboard shows: what is still expected to come
 * in and go out this year, the expected result, and what each person earns
 * month by month. Shaped from {@see SteeringService::forYear()}, so the
 * dashboard and the steering page always agree.
 */
class DashboardSteeringService
{
    /** Expected expense sources that recur and are known in advance. */
    private const FIXED = ['salary', 'social', 'recurring'];

    /** How the expected expenses are grouped on the tile, by source. */
    private const EXPENSE_GROUPS = [
        'fixed' => ['salary', 'social', 'recurring'],
        'open' => ['expense', 'liability'],
        'acquisition' => ['acquisition', 'planned'],
        'block' => ['block'],
        'vat' => ['vat'],
    ];

    public function __construct(
        private readonly SteeringService $steering,
        private readonly GeneralCostsService $generalCosts,
        private readonly SalaryCostsService $salaryCosts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forYear(string $organizationId, int $year): array
    {
        return Cache::tags(["org:{$organizationId}:dashboard"])->remember(
            "dashboard_steering:v4:{$organizationId}:{$year}",
            300,
            fn () => $this->compute($organizationId, $year),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function compute(string $organizationId, int $year): array
    {
        $today = now()->startOfDay();
        $data = $this->steering->forYear($organizationId, $year);
        $openPayments = $data['open_payments'] ?? [];
        $openInvoices = $data['open_invoices'] ?? [];
        $names = array_column($data['people'], 'name', 'employee_id');
        $blocks = array_column(array_map(fn (array $b) => ['id' => $b['id'] ?? null, 'name' => $b['name'] ?? ''], $data['blocks'] ?? []), 'name', 'id');

        $months = $this->steering->monthsByPerson($organizationId, $year, $openPayments, $openInvoices, $today);
        $dates = $this->jobDates($organizationId, $data['people'], $openInvoices);
        $costs = $this->costs($organizationId, $year, $data);
        $people = $this->withCosts($this->people($data['people'], $months, $dates, $today), $costs);

        return [
            'year' => $year,
            'income' => $this->income($openPayments, $data['pending_payments'] ?? [], $openInvoices, $year, $today),
            'expenses' => $this->expenses($data['expected_expenses'] ?? null, $names, $blocks),
            'result' => $this->result($data['year_result'] ?? null),
            'people' => $people,
            // The person page: every job by who worked on it, every cost by
            // who bears it. Salaries are added here only: the people draw
            // them, so they are no part of the costs taken off above.
            'work' => $this->work($people),
            'costs' => [...$this->wages($organizationId, $year, $data), ...$costs],
            'forecast' => array_map(fn (array $m) => [
                'key' => (string) $m['key'],
                'income' => (string) $m['income'],
                'expenses' => (string) $m['expenses'],
                // Expected income is what jobs still bring.
                'income_by' => [...ChartCategory::zero(ChartCategory::REVENUE), 'jobs' => (string) $m['income']],
                'expenses_by' => $m['expenses_by'] ?? [...ChartCategory::zero(ChartCategory::EXPENSES), 'other' => (string) $m['expenses']],
            ], $data['outlook']['months'] ?? []),
            'checks' => [
                'done_without_revenue' => count($data['done_without_revenue'] ?? []),
                'unshared_jobs' => count($data['unshared_jobs'] ?? []),
                'unshared' => (string) ($data['unshared'] ?? '0.00'),
            ],
        ];
    }

    /**
     * Still to come in this year, net of VAT: open invoices (and the open
     * rates of payment plans) are sure, so is the rest of counted jobs not
     * invoiced yet; open jobs with a payment day are shown apart as unsure.
     *
     * @param  list<array<string, mixed>>  $openPayments
     * @param  list<array<string, mixed>>  $pendingPayments
     * @param  list<array<string, mixed>>  $openInvoices
     * @return array<string, mixed>
     */
    private function income(array $openPayments, array $pendingPayments, array $openInvoices, int $year, Carbon $today): array
    {
        $rows = [];
        foreach ($openInvoices as $invoice) {
            $due = $invoice['due_date'] ?? null;
            $rows[] = [
                'kind' => $invoice['installment'] !== null ? 'installment' : 'invoice',
                'sure' => true,
                'label' => trim(($invoice['number'] ?? '').($invoice['installment'] !== null ? ' ('.$invoice['installment'].')' : '')),
                'customer' => $invoice['customer'] ?? null,
                'job' => $invoice['job'] ?? null,
                'group' => $invoice['group'] ?? null,
                'status' => 'invoiced',
                'date' => $due,
                'amount' => (string) $invoice['net'],
                'gross' => (string) $invoice['gross'],
                'overdue' => $due !== null && Carbon::parse($due)->lessThan($today),
                'people' => $invoice['people'] ?? [],
                'href' => '/invoices/'.$invoice['id'],
            ];
        }
        foreach ($openPayments as $payment) {
            $rows[] = $this->jobRow($payment, true, $today);
        }
        foreach ($pendingPayments as $payment) {
            $rows[] = $this->jobRow($payment, false, $today);
        }

        // Only what falls in the year counts; anything late counts now.
        $rows = array_values(array_filter($rows, fn (array $row) => $row['date'] === null
            || (int) substr((string) $row['date'], 0, 4) <= $year));
        usort($rows, fn (array $a, array $b) => [$a['date'] ?? '9999-99-99', $a['label']] <=> [$b['date'] ?? '9999-99-99', $b['label']]);

        $groups = [];
        foreach (['invoice', 'job', 'installment', 'pending'] as $kind) {
            $matching = array_filter($rows, fn (array $row) => $row['kind'] === $kind);
            $groups[] = [
                'key' => $kind,
                'sure' => $kind !== 'pending',
                'count' => count($matching),
                'amount' => $this->sum($matching),
            ];
        }
        $sure = $this->sum(array_filter($rows, fn (array $row) => $row['sure']));

        return [
            'total' => $sure,
            'unsure' => $this->sum(array_filter($rows, fn (array $row) => ! $row['sure'])),
            'groups' => $groups,
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $payment
     * @return array<string, mixed>
     */
    private function jobRow(array $payment, bool $sure, Carbon $today): array
    {
        $date = $payment['payment_expected_on'] ?? $payment['sort'] ?? null;

        return [
            'kind' => $sure ? 'job' : 'pending',
            'sure' => $sure,
            'label' => trim(($payment['code'] ?? '').' '.($payment['name'] ?? '')),
            'customer' => null,
            'job' => trim(($payment['code'] ?? '').' '.($payment['name'] ?? '')),
            'group' => $payment['group'] ?? null,
            'status' => (string) ($payment['status'] ?? ''),
            'date' => $date,
            'amount' => (string) $payment['expected'],
            'gross' => null,
            'overdue' => $date !== null && Carbon::parse((string) $date)->lessThan($today),
            'people' => $payment['people'] ?? [],
            'href' => '/projects/'.$payment['id'].'/report',
        ];
    }

    /**
     * The expected expenses of the year, grouped for the tile. VAT and
     * liabilities are payments only: they move money, not the result.
     *
     * @param  array<string, mixed>|null  $expected
     * @param  array<string, string>  $names
     * @param  array<int|string, string>  $blocks
     * @return array<string, mixed>|null
     */
    private function expenses(?array $expected, array $names, array $blocks): ?array
    {
        if ($expected === null) {
            return null;
        }

        $groupOf = [];
        foreach (self::EXPENSE_GROUPS as $group => $sources) {
            foreach ($sources as $source) {
                $groupOf[$source] = $group;
            }
        }

        $rows = array_map(fn (array $row) => [
            'date' => $row['date'] ?? null,
            'source' => (string) $row['source'],
            'group' => $groupOf[$row['source']] ?? 'open',
            'fixed' => in_array($row['source'], self::FIXED, true),
            'label' => $row['label'] ?? null,
            'account' => $row['account'] ?? null,
            'category' => ChartCategory::expense($row['account'] ?? null, $row['source'] ?? null),
            'person' => isset($row['employee_id']) ? ($names[$row['employee_id']] ?? null) : null,
            'block' => isset($row['block']) ? ($blocks[$row['block']] ?? null) : null,
            'amount' => (string) $row['amount'],
            'gross' => (string) $row['gross'],
            'in_result' => (bool) $row['in_result'],
            'overdue' => (bool) ($row['overdue'] ?? false),
            'href' => $row['link'] ?? null,
        ], $expected['rows'] ?? []);

        $groups = [];
        foreach (array_keys(self::EXPENSE_GROUPS) as $group) {
            $matching = array_filter($rows, fn (array $row) => $row['group'] === $group);
            $groups[] = ['key' => $group, 'count' => count($matching), 'amount' => $this->sum($matching)];
        }

        return [
            'total' => $this->sum($rows),
            'in_result' => (string) ($expected['total'] ?? '0.00'),
            'groups' => $groups,
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $result
     * @return array<string, string|null>|null
     */
    private function result(?array $result): ?array
    {
        if ($result === null) {
            return null;
        }

        $keys = ['opening_bank', 'booked_revenue', 'booked_expenses', 'booked_result', 'expected_income', 'expected_expenses', 'profit_before', 'play', 'profit_after', 'bank_end'];
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = isset($result[$key]) ? (string) $result[$key] : null;
        }

        return $out;
    }

    /**
     * One job of a person: their part, how much of it is invoiced and paid,
     * the last invoice and payment day and the customer.
     *
     * @param  array<string, mixed>  $job
     * @param  array{customer?: string|null, invoiced_on?: string|null, paid_on?: string|null, due_on?: string|null}  $dates
     * @return array<string, mixed>
     */
    private function job(array $job, array $dates, Carbon $today): array
    {
        // The worth of the job before its own costs: those are shown with
        // the expenses the person bears.
        $costs = (string) ($job['cost_part'] ?? '0.00');
        $part = Money::add((string) $job['part'], $costs);
        $notInvoiced = (string) ($job['rest_part'] ?? '0.00');
        $open = (string) ($job['open_part'] ?? '0.00');
        $invoiced = Money::subtract($part, $notInvoiced);
        $paid = Money::subtract($invoiced, $open);

        $state = match (true) {
            Money::isPositive($notInvoiced) && ! Money::isPositive($invoiced) => 'working',
            Money::isPositive($open) || Money::isPositive($notInvoiced) => 'invoiced',
            default => 'paid',
        };
        $due = $dates['due_on'] ?? null;

        return [
            'id' => $job['id'],
            'code' => $job['code'],
            'name' => $job['name'],
            'group' => $job['group'] ?? null,
            'status' => $job['status'],
            'state' => $state,
            'billing' => $job['billing'] ?? null,
            'share' => (string) $job['share'],
            'part' => $part,
            'costs' => $costs,
            'invoiced' => $invoiced,
            'paid' => $paid,
            'open' => Money::add($open, $notInvoiced),
            'customer' => $dates['customer'] ?? null,
            'invoiced_on' => $dates['invoiced_on'] ?? null,
            'paid_on' => $dates['paid_on'] ?? null,
            'due_on' => $due,
            'overdue' => $due !== null && Money::isPositive($open) && Carbon::parse($due)->lessThan($today),
            'booked' => (bool) $job['booked'],
            'general' => (bool) ($job['general'] ?? false),
        ];
    }

    /**
     * The customer, the last invoice day, the last payment day and the
     * first due day of what is still open of every job a person worked on.
     *
     * @param  list<array<string, mixed>>  $people
     * @param  list<array<string, mixed>>  $openInvoices
     * @return array<int, array{customer: string|null, invoiced_on: string|null, paid_on: string|null, due_on: string|null}>
     */
    private function jobDates(string $organizationId, array $people, array $openInvoices): array
    {
        $ids = array_values(array_unique(array_map(
            fn (array $job) => (int) $job['id'],
            array_merge(...array_map(fn (array $person) => $person['jobs'] ?? [], $people)),
        )));
        if ($ids === []) {
            return [];
        }

        $invoiced = DB::table('invoices')
            ->join('invoice_projects', 'invoice_projects.invoice_id', '=', 'invoices.id')
            ->where('invoices.organization_id', $organizationId)
            ->whereNull('invoices.deleted_at')
            ->where('invoices.type', InvoiceType::Invoice->value)
            ->whereIn('invoice_projects.cost_center_id', $ids)
            ->groupBy('invoice_projects.cost_center_id')
            ->selectRaw('invoice_projects.cost_center_id AS job_id, MAX(invoices.issue_date) AS day')
            ->pluck('day', 'job_id');
        $paid = DB::table('invoice_payments')
            ->join('invoices', 'invoices.id', '=', 'invoice_payments.invoice_id')
            ->join('invoice_projects', 'invoice_projects.invoice_id', '=', 'invoices.id')
            ->where('invoice_payments.organization_id', $organizationId)
            ->whereNull('invoices.deleted_at')
            ->where('invoices.type', InvoiceType::Invoice->value)
            ->whereIn('invoice_projects.cost_center_id', $ids)
            ->groupBy('invoice_projects.cost_center_id')
            ->selectRaw('invoice_projects.cost_center_id AS job_id, MAX(invoice_payments.payment_date) AS day')
            ->pluck('day', 'job_id');
        $customers = Project::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereIn('id', $ids)
            ->with('contact')
            ->get()
            ->mapWithKeys(fn (Project $project) => [$project->id => $project->contact?->name]);

        $due = [];
        foreach ($openInvoices as $invoice) {
            $jobId = $invoice['job_id'] ?? null;
            $day = $invoice['due_date'] ?? null;
            if ($jobId !== null && $day !== null && (! isset($due[$jobId]) || $day < $due[$jobId])) {
                $due[$jobId] = (string) $day;
            }
        }

        $out = [];
        foreach ($ids as $id) {
            $out[$id] = [
                'customer' => $customers[$id] ?? null,
                'invoiced_on' => isset($invoiced[$id]) ? substr((string) $invoiced[$id], 0, 10) : null,
                'paid_on' => isset($paid[$id]) ? substr((string) $paid[$id], 0, 10) : null,
                'due_on' => $due[$id] ?? null,
            ];
        }

        return $out;
    }

    /**
     * One box per person who earns or draws anything this year, with what
     * came in and is still expected month by month.
     *
     * @param  list<array<string, mixed>>  $people
     * @param  array<string, array{booked: array<int, string>, expected: array<int, string>}>  $months
     * @param  array<int, array{customer?: string|null, invoiced_on?: string|null, paid_on?: string|null, due_on?: string|null}>  $dates
     * @return list<array<string, mixed>>
     */
    private function people(array $people, array $months, array $dates, Carbon $today): array
    {
        $out = [];
        foreach ($people as $person) {
            $id = (string) $person['employee_id'];
            $booked = $months[$id]['booked'] ?? array_fill(1, 12, '0.00');
            $expected = $months[$id]['expected'] ?? array_fill(1, 12, '0.00');
            $received = array_reduce($booked, fn (string $sum, string $v) => Money::add($sum, $v), '0.00');
            $still = array_reduce($expected, fn (string $sum, string $v) => Money::add($sum, $v), '0.00');

            $active = Money::compare((string) $person['contribution'], '0') !== 0
                || Money::compare((string) $person['drawn'], '0') !== 0
                || Money::isPositive($received) || Money::isPositive($still);
            if (! $active) {
                continue;
            }

            // Internal and lost jobs are costs borne together, not work.
            $jobs = array_map(
                fn (array $job) => $this->job($job, $dates[(int) $job['id']] ?? [], $today),
                array_values(array_filter($person['jobs'] ?? [], fn (array $job) => ! ($job['general'] ?? false))),
            );
            $total = fn (string $field) => array_reduce($jobs, fn (string $sum, array $job) => Money::add($sum, (string) $job[$field]), '0.00');
            $worked = $total('part');
            $invoiced = $total('invoiced');
            $paid = $total('paid');

            $out[] = [
                'employee_id' => $id,
                'name' => (string) $person['name'],
                'months' => array_map(fn (int $m) => ['month' => $m, 'booked' => $booked[$m], 'expected' => $expected[$m]], range(1, 12)),
                'received' => $received,
                'expected' => $still,
                'contribution' => (string) $person['contribution'],
                'general' => (string) $person['effect_expected'],
                'value' => (string) $person['value'],
                'planned_items' => (string) $person['planned_items'],
                'acquisitions' => (string) $person['acquisitions'],
                'assigned_costs' => (string) $person['assigned_costs'],
                'booked_salary' => (string) $person['booked_salary'],
                'drawn' => (string) $person['drawn'],
                'play' => (string) $person['play'],
                'payout' => $person['payout'],
                // The person page: worked on, how much is invoiced and paid.
                'worked' => $worked,
                'paid' => $paid,
                'invoiced_open' => Money::subtract($invoiced, $paid),
                'not_invoiced' => Money::subtract($worked, $invoiced),
                'other_drawn' => Money::add((string) $person['acquisitions'], (string) $person['assigned_costs']),
                'settlements' => (string) ($person['settlements'] ?? '0.00'),
                'jobs' => $jobs,
            ];
        }

        return $out;
    }

    /**
     * Every job anyone worked on, once, with each person's part: worked on
     * together when more than one person has a part in it.
     *
     * @param  list<array<string, mixed>>  $people
     * @return list<array<string, mixed>>
     */
    private function work(array $people): array
    {
        $jobs = [];
        foreach ($people as $person) {
            foreach ($person['jobs'] as $job) {
                $id = (int) $job['id'];
                $jobs[$id] ??= [
                    'id' => $id,
                    'code' => $job['code'],
                    'name' => $job['name'],
                    'customer' => $job['customer'],
                    'invoiced_on' => $job['invoiced_on'],
                    'paid_on' => $job['paid_on'],
                    'due_on' => $job['due_on'],
                    'total' => '0.00',
                    'invoiced' => '0.00',
                    'paid' => '0.00',
                    'open' => '0.00',
                    'parts' => [],
                    'shares' => [],
                ];
                $jobs[$id]['parts'][$person['employee_id']] = $job['part'];
                $jobs[$id]['shares'][$person['employee_id']] = $job['share'];
                foreach (['total' => 'part', 'invoiced' => 'invoiced', 'paid' => 'paid', 'open' => 'open'] as $to => $from) {
                    $jobs[$id][$to] = Money::add($jobs[$id][$to], (string) $job[$from]);
                }
            }
        }

        $out = [];
        foreach ($jobs as $job) {
            $notInvoiced = Money::subtract($job['total'], $job['invoiced']);
            $owing = Money::subtract($job['invoiced'], $job['paid']);
            $job['state'] = match (true) {
                Money::isPositive($notInvoiced) && ! Money::isPositive($job['invoiced']) => 'working',
                Money::isPositive($owing) || Money::isPositive($notInvoiced) => 'invoiced',
                default => 'paid',
            };
            $job['overdue'] = $job['due_on'] !== null && Money::isPositive($owing) && $job['due_on'] < now()->toDateString();
            $job['shared'] = count(array_filter($job['parts'], fn (string $part) => Money::compare($part, '0') !== 0)) > 1;
            $out[] = $job;
        }
        usort($out, fn (array $a, array $b) => [$b['invoiced_on'] ?? '', $a['code']] <=> [$a['invoiced_on'] ?? '', $b['code']]);

        return $out;
    }

    /**
     * The salaries and employer contributions of the year, each person's
     * own, booked and still expected. The page words the label from the
     * months, since the figures are cached for every language.
     *
     * @param  array<string, mixed>  $data  result of {@see SteeringService::forYear()}
     * @return list<array<string, mixed>>
     */
    private function wages(string $organizationId, int $year, array $data): array
    {
        $blockAccounts = [];
        foreach ($data['blocks'] ?? [] as $block) {
            foreach ($block['accounts'] ?? [] as $account) {
                $blockAccounts[] = (string) $account['code'];
            }
        }

        return array_map(fn (array $group) => [
            'key' => 'wages-'.$group['kind'].($group['booked'] ? '' : '-expected'),
            'kind' => 'wages',
            'wage' => $group['kind'],
            'label' => '',
            'note' => null,
            'months' => $group['months'],
            'thirteenth' => $group['thirteenth'],
            'date' => $group['date'],
            'payment' => $group['booked'] ? 'paid' : 'expected',
            'href' => '/payroll/salary-slips',
            'parts' => $group['parts'],
            'total' => array_reduce($group['parts'], fn (string $sum, string $part) => Money::add($sum, $part), '0.00'),
            'shared' => false,
        ], $this->salaryCosts->forYear($organizationId, $year, $data['expected_expenses']['rows'] ?? [], $blockAccounts));
    }

    /**
     * Every cost of the year by who bears it, salaries aside: the cost
     * blocks and internal jobs by their key, and per person the costs of
     * their jobs, their acquisitions and the costs assigned to them. Amounts
     * are net and positive for a cost.
     *
     * @param  array<string, mixed>  $data  result of {@see SteeringService::forYear()}
     * @return list<array<string, mixed>>
     */
    private function costs(string $organizationId, int $year, array $data): array
    {
        $items = [];
        $add = function (array $item) use (&$items): void {
            $parts = array_filter($item['parts'], fn (string $part) => Money::compare($part, '0') !== 0);
            if ($parts === []) {
                return;
            }
            $items[] = [
                'note' => null,
                ...$item,
                'parts' => $parts,
                'total' => array_reduce($parts, fn (string $sum, string $part) => Money::add($sum, $part), '0.00'),
                'shared' => count($parts) > 1,
            ];
        };

        // Cost blocks: booked so far, and what the year still expects.
        foreach ($data['blocks'] ?? [] as $block) {
            $booked = [];
            $rest = [];
            foreach ($block['people'] ?? [] as $id => $person) {
                $booked[$id] = Money::negate((string) $person['burden']);
                $rest[$id] = Money::subtract(Money::negate((string) $person['expected_effect']), $booked[$id]);
            }
            $base = ['kind' => 'running', 'label' => (string) $block['name'], 'date' => null, 'href' => '/projects/plan?year='.$year];
            $add([...$base, 'key' => 'block-'.$block['id'], 'payment' => 'paid', 'parts' => $booked]);
            $add([...$base, 'key' => 'block-'.$block['id'].'-rest', 'payment' => 'expected', 'parts' => $rest]);
        }

        // Internal and lost jobs, and the costs booked on customer jobs.
        $general = [];
        $jobCosts = [];
        foreach ($data['people'] as $person) {
            foreach ($person['jobs'] ?? [] as $job) {
                $id = (int) $job['id'];
                $label = trim($job['code'].' '.$job['name']);
                if ($job['general'] ?? false) {
                    $general[$id] ??= ['key' => 'general-'.$id, 'kind' => 'running', 'label' => $label, 'date' => null, 'payment' => 'paid', 'href' => '/projects/'.$id.'/report', 'parts' => []];
                    $general[$id]['parts'][$person['employee_id']] = Money::negate((string) $job['part']);
                } else {
                    $jobCosts[$id] ??= ['key' => 'job-'.$id, 'kind' => 'jobs', 'label' => $label, 'date' => null, 'payment' => 'paid', 'href' => '/projects/'.$id.'/report', 'parts' => []];
                    $jobCosts[$id]['parts'][$person['employee_id']] = (string) ($job['cost_part'] ?? '0.00');
                }
            }
        }
        array_map($add, array_values($general));
        array_map($add, array_values($jobCosts));

        // Acquisitions: open until the receipt is booked.
        Acquisition::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereBetween('purchased_on', ["{$year}-01-01", "{$year}-12-31"])
            ->with('people')
            ->orderBy('purchased_on')
            ->orderBy('id')
            ->get()
            ->each(fn (Acquisition $article) => $add([
                'key' => 'acquisition-'.$article->id,
                'kind' => 'acquisitions',
                'label' => (string) $article->item,
                'note' => $article->supplier,
                'date' => $article->purchased_on->toDateString(),
                'payment' => $article->journal_entry_id !== null ? 'paid' : 'open',
                'href' => '/projects/acquisitions?year='.$year,
                'parts' => AcquisitionService::charges($article),
            ]));

        // Costs booked and assigned to a person, per receipt.
        $assigned = [];
        foreach ($this->generalCosts->forPeriod($organizationId, $year, "{$year}-01-01", "{$year}-12-31")['people_lines'] as $line) {
            $entry = $line['journal_entry_id'];
            $assigned[$entry][$line['employee_id']] = Money::add($assigned[$entry][$line['employee_id']] ?? '0.00', $line['amount']);
        }
        if ($assigned !== []) {
            $entries = JournalEntry::withoutGlobalScopes()->whereIn('id', array_keys($assigned))->get(['id', 'date', 'reference', 'description'])->keyBy('id');
            foreach ($assigned as $entryId => $parts) {
                $entry = $entries->get($entryId);
                $add([
                    'key' => 'assigned-'.$entryId,
                    'kind' => 'assigned',
                    'label' => (string) ($entry?->description ?: $entry?->reference ?: '#'.$entryId),
                    'date' => $entry?->date?->toDateString(),
                    'payment' => 'paid',
                    'href' => '/accounting/journal-entries/'.$entryId,
                    'parts' => $parts,
                ]);
            }
        }

        return $items;
    }

    /**
     * Each person's part of the costs borne together and of their own,
     * which the person page takes off what they worked on.
     *
     * @param  list<array<string, mixed>>  $people
     * @param  list<array<string, mixed>>  $costs
     * @return list<array<string, mixed>>
     */
    private function withCosts(array $people, array $costs): array
    {
        foreach ($people as &$person) {
            $id = $person['employee_id'];
            $shared = '0.00';
            $own = '0.00';
            foreach ($costs as $item) {
                $part = $item['parts'][$id] ?? null;
                if ($part === null) {
                    continue;
                }
                if ($item['shared']) {
                    $shared = Money::add($shared, $part);
                } else {
                    $own = Money::add($own, $part);
                }
            }
            $person['shared_costs'] = $shared;
            $person['own_costs'] = $own;
        }
        unset($person);

        return $people;
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $rows
     */
    private function sum(array $rows): string
    {
        return array_reduce($rows, fn (string $sum, array $row) => Money::add($sum, (string) $row['amount']), '0.00');
    }
}
