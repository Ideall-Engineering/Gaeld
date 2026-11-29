<?php

namespace Tests\Traits;

use App\Domains\Accounting\DTOs\JournalEntryData;
use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Services\LedgerService;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Projects\Models\BudgetGroup;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Models\ProjectShare;

/**
 * Purchases booked for the question who bears them (spec 014): an asset
 * account, input VAT, a cost account in a cost block, and people.
 *
 * Expects BuildsPostedJournalEntries and BuildsProjects.
 */
trait BuildsPurchases
{
    protected Account $inventory;

    protected Account $inputVat;

    protected Account $software;

    protected function setUpPurchases(): void
    {
        $this->setUpPostedEntryFixtures();
        $this->enableProjects();
        $this->inventory = $this->makeAccount('1500', 'Equipment', AccountType::Asset);
        $this->inputVat = $this->makeAccount('1170', 'Input VAT', AccountType::Asset);
        $this->software = $this->makeAccount('6034', 'Software', AccountType::Expense);
        $block = BudgetGroup::create(['organization_id' => $this->organization->id, 'year' => 2026, 'name' => 'Software', 'kind' => 'running']);
        $block->accounts()->sync([$this->software->id]);
    }

    protected function purchase(string $reference, string $text, Account $account, string $net, string $vat = '0.00', string $date = '2026-10-01'): JournalEntry
    {
        return $this->book($reference, $text, array_values(array_filter([
            $this->line($account, $net, '0'),
            $vat !== '0.00' ? $this->line($this->inputVat, $vat, '0') : null,
            $this->line($this->bank, '0', bcadd($net, $vat, 2)),
        ])), $date);
    }

    /** @param  list<JournalLineData>  $lines */
    protected function book(string $reference, string $text, array $lines, string $date = '2026-10-01'): JournalEntry
    {
        return app(LedgerService::class)->postEntry($this->organization->id, new JournalEntryData($date, $reference, $text, $lines));
    }

    protected function line(Account $account, string $debit, string $credit): JournalLineData
    {
        return new JournalLineData(accountId: (string) $account->id, debit: $debit, credit: $credit);
    }

    protected function person(string $first, string $last = 'X'): Employee
    {
        return Employee::factory()->for($this->organization)->create(['first_name' => $first, 'last_name' => $last, 'is_active' => true]);
    }

    /** An owner: named in the key of a job. */
    protected function owner(Employee $person, Project $job): void
    {
        ProjectShare::create(['organization_id' => $this->organization->id, 'cost_center_id' => $job->id, 'employee_id' => $person->id, 'share' => '50']);
    }
}
