<?php

namespace App\Domains\Projects\Services;

use App\Domains\Payroll\Models\SalarySlip;
use App\Support\Money;

/**
 * What the salaries of a year cost the company, by person: booked so far
 * from the salary slips, and what the payroll preview still expects. The
 * salary (gross and reimbursed allowances) and the employer's contributions
 * are kept apart.
 */
class SalaryCostsService
{
    public function __construct(private ExpectedExpensesService $expected) {}

    /**
     * @param  list<array<string, mixed>>  $expectedRows  rows of {@see ExpectedExpensesService::forYear()}
     * @param  list<string>  $blockAccounts  account codes a cost block carries: what is posted there counts in the block
     * @return list<array{kind: string, booked: bool, months: list<int>, thirteenth: bool, date: string|null, parts: array<string, string>}>
     */
    public function forYear(string $organizationId, int $year, array $expectedRows, array $blockAccounts = []): array
    {
        $groups = [];
        foreach ([true, false] as $booked) {
            foreach (['salary', 'social'] as $kind) {
                $groups[$kind.($booked ? '' : '-expected')] = ['kind' => $kind, 'booked' => $booked, 'months' => [], 'thirteenth' => false, 'date' => null, 'parts' => []];
            }
        }
        $add = function (string $key, string $employeeId, int $month, array $accounts) use (&$groups, $blockAccounts): bool {
            $amount = '0.00';
            foreach ($accounts as $account => $part) {
                if (! in_array((string) $account, $blockAccounts, true)) {
                    $amount = Money::add($amount, (string) $part);
                }
            }
            if (! Money::isPositive($amount)) {
                return false;
            }
            $groups[$key]['parts'][$employeeId] = Money::add($groups[$key]['parts'][$employeeId] ?? '0.00', $amount);
            $groups[$key]['months'][$month] = $month;

            return true;
        };

        $accountsOf = $this->expected->slipAccounts($organizationId);
        $slips = SalarySlip::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('period_year', $year)
            // Only slips that count: posted here, or booked elsewhere.
            ->where(fn ($q) => $q->whereNotNull('posted_at')->orWhere('booked_externally', true))
            ->get(['id', 'employee_id', 'period_month', 'gross_salary', 'deductions', 'adjustments']);
        foreach ($slips as $slip) {
            $accounts = $accountsOf($slip);
            if ($add('salary', $slip->employee_id, $slip->period_month, $accounts['salary'])
                && Money::isPositive((string) (((array) $slip->adjustments)['thirteenth_salary'] ?? '0'))) {
                $groups['salary']['thirteenth'] = true;
            }
            $add('social', $slip->employee_id, $slip->period_month, $accounts['employer']);
        }

        foreach ($expectedRows as $row) {
            if ($row['source'] !== 'salary' || ! isset($row['employee_id'])) {
                continue;
            }
            $month = (int) substr((string) $row['date'], 5, 2);
            $employeeId = (string) $row['employee_id'];
            if ($add('salary-expected', $employeeId, $month, $row['accounts'] ?? [])) {
                $groups['salary-expected']['thirteenth'] = $groups['salary-expected']['thirteenth'] || ($row['thirteenth'] ?? false);
                $groups['salary-expected']['date'] = min($groups['salary-expected']['date'] ?? $row['date'], $row['date']);
            }
            $add('social-expected', $employeeId, $month, $row['employer_accounts'] ?? []);
        }

        $out = [];
        foreach ($groups as $group) {
            if ($group['parts'] === []) {
                continue;
            }
            sort($group['months']);
            $out[] = $group;
        }

        return $out;
    }
}
