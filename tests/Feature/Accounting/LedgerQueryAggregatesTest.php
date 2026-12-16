<?php

namespace Tests\Feature\Accounting;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Services\LedgerQueryService;
use App\Domains\Accounting\Services\LedgerService;
use App\Support\ChartCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesAccountingFixtures;
use Tests\Traits\WithAuthenticatedOrganization;

/**
 * Covers the aggregate queries the dashboard reads its KPI figures from.
 */
class LedgerQueryAggregatesTest extends TestCase
{
    use CreatesAccountingFixtures, RefreshDatabase, WithAuthenticatedOrganization;

    private LedgerQueryService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();
        $this->service = app(LedgerQueryService::class);
    }

    public function test_period_totals_return_natural_signed_revenue_and_expenses(): void
    {
        $this->postSale('2026-02-10', '2000.00');
        $this->postSale('2026-05-04', '500.00');
        $this->postCost('2026-03-05', '750.00');

        $totals = $this->service->periodTotals($this->org->id, '2026-01-01', '2026-12-31');

        $this->assertSame('2500.00', $totals['revenue']);
        $this->assertSame('750.00', $totals['expenses']);
    }

    public function test_period_totals_respect_the_date_range(): void
    {
        $this->postSale('2025-12-31', '900.00');
        $this->postSale('2026-01-01', '100.00');

        $totals = $this->service->periodTotals($this->org->id, '2026-01-01', '2026-12-31');

        $this->assertSame('100.00', $totals['revenue']);
    }

    public function test_period_totals_ignore_unposted_entries(): void
    {
        $this->postSale('2026-02-10', '2000.00');
        JournalEntry::where('organization_id', $this->org->id)->update(['is_posted' => false]);
        app(LedgerService::class)->flushCache($this->org->id);

        $totals = $this->service->periodTotals($this->org->id, '2026-01-01', '2026-12-31');

        $this->assertSame('0.00', $totals['revenue']);
    }

    public function test_period_totals_ignore_structural_entries(): void
    {
        $this->postSale('2026-02-10', '2000.00');
        $this->markLatestEntryAs('year_end_closing');

        $totals = $this->service->periodTotals($this->org->id, '2026-01-01', '2026-12-31');

        $this->assertSame('0.00', $totals['revenue'], 'A closing entry is bookkeeping, not turnover.');
    }

    public function test_period_totals_are_scoped_to_the_organization(): void
    {
        $this->postSale('2026-02-10', '2000.00');

        $totals = $this->service->periodTotals((string) Str::uuid(), '2026-01-01', '2026-12-31');

        $this->assertSame('0.00', $totals['revenue']);
        $this->assertSame('0.00', $totals['expenses']);
    }

    public function test_monthly_totals_cover_all_twelve_months(): void
    {
        $this->postSale('2026-02-10', '2000.00');
        $this->postCost('2026-02-20', '300.00');

        $totals = $this->service->monthlyTotals($this->org->id, 2026);

        $this->assertSame(range(1, 12), array_keys($totals['revenue']));
        $this->assertSame('2000.00', $totals['revenue'][2]);
        $this->assertSame('300.00', $totals['expenses'][2]);
        $this->assertSame('0.00', $totals['revenue'][1]);
        $this->assertSame('0.00', $totals['expenses'][12]);
    }

    public function test_monthly_totals_by_account_group_and_label_each_month(): void
    {
        $this->postCost('2026-03-05', '750.00');
        $this->postCost('2026-03-19', '250.00');

        $byAccount = $this->service->monthlyTotalsByAccount($this->org->id, 2026);

        $this->assertSame(
            [['label' => '6500 Administration', 'amount' => '1000.00']],
            $byAccount['expenses'][3],
        );
        $this->assertSame([], $byAccount['expenses'][4]);
    }

    public function test_monthly_totals_by_account_drop_accounts_that_net_to_zero(): void
    {
        $this->postCost('2026-03-05', '750.00');
        $this->postJournalEntry('2026-03-06', [
            $this->journalLine($this->account('1020'), '750.00', '0.00'),
            $this->journalLine($this->account('6500'), '0.00', '750.00'),
        ], 'REV-1');

        $byAccount = $this->service->monthlyTotalsByAccount($this->org->id, 2026);

        $this->assertSame([], $byAccount['expenses'][3], 'A booking and its reversal say nothing worth showing.');
    }

    public function test_chart_months_place_a_reversal_in_the_month_of_the_entry_it_reverses(): void
    {
        $this->postCost('2026-05-12', '750.00');
        $this->postCost('2026-11-03', '400.00');
        $this->postJournalEntry('2026-11-01', [
            $this->journalLine($this->account('1020'), '750.00', '0.00'),
            $this->journalLine($this->account('6500'), '0.00', '750.00'),
        ], 'REV-COST-2026-05-12');
        $this->linkReversal('REV-COST-2026-05-12', 'COST-2026-05-12');

        $totals = $this->service->monthlyTotals($this->org->id, 2026);
        $byAccount = $this->service->monthlyAccountTotals($this->org->id, 2026);
        $may = $this->service->monthLines($this->org->id, 2026, 5);
        $november = $this->service->monthLines($this->org->id, 2026, 11);

        $this->assertSame('0.00', $totals['expenses'][5], 'The reversal cancels the May booking in May.');
        $this->assertSame('400.00', $totals['expenses'][11], 'November shows only what belongs to November.');
        $this->assertSame([], $byAccount['expenses'][5]);
        $this->assertCount(2, $may['expenses']);
        $this->assertSame('2026-11-01', $may['expenses'][1]['date'], 'The month view keeps the real booking date.');
        $this->assertCount(1, $november['expenses']);
    }

    public function test_chart_months_keep_a_correction_replacement_on_its_own_date(): void
    {
        $this->postCost('2026-08-14', '700.00');
        $this->postJournalEntry('2026-09-12', [
            $this->journalLine($this->account('1020'), '700.00', '0.00'),
            $this->journalLine($this->account('6500'), '0.00', '700.00'),
        ], 'REV-COST-2026-08-14');
        $this->linkReversal('REV-COST-2026-08-14', 'COST-2026-08-14');
        $this->postJournalEntry('2026-09-12', [
            $this->journalLine($this->account('6500'), '650.00', '0.00'),
            $this->journalLine($this->account('1020'), '0.00', '650.00'),
        ], 'NEW-COST-2026-08-14');
        $this->linkCorrection('COST-2026-08-14', 'REV-COST-2026-08-14', 'NEW-COST-2026-08-14');

        $totals = $this->service->monthlyTotals($this->org->id, 2026);

        $this->assertSame('0.00', $totals['expenses'][8], 'The reversal cancels the August booking in August.');
        $this->assertSame('650.00', $totals['expenses'][9], 'The replacement stays on the date it was given.');
    }

    public function test_period_totals_keep_a_reversal_on_its_own_date(): void
    {
        $this->postCost('2026-05-12', '750.00');
        $this->postJournalEntry('2026-11-01', [
            $this->journalLine($this->account('1020'), '750.00', '0.00'),
            $this->journalLine($this->account('6500'), '0.00', '750.00'),
        ], 'REV-COST-2026-05-12');
        $this->linkReversal('REV-COST-2026-05-12', 'COST-2026-05-12');

        $totals = $this->service->periodTotals($this->org->id, '2026-11-01', '2026-11-30');

        $this->assertSame('-750.00', $totals['expenses'], 'Reports outside the chart follow the booking date.');
    }

    public function test_latest_operational_entry_date_skips_structural_entries(): void
    {
        $this->postSale('2026-02-10', '2000.00');
        $this->postSale('2027-01-01', '1.00');
        $this->markLatestEntryAs('year_end_closing');

        $this->assertSame('2026-02-10', $this->service->latestOperationalEntryDate($this->org->id));
    }

    public function test_has_operational_activity_in_year(): void
    {
        $this->postSale('2026-02-10', '2000.00');

        $this->assertTrue($this->service->hasOperationalActivityInYear($this->org->id, 2026));
        $this->assertFalse($this->service->hasOperationalActivityInYear($this->org->id, 2025));
    }

    public function test_month_lines_carry_their_chart_category(): void
    {
        $this->postSale('2026-03-02', '1200.00');
        $this->postCost('2026-03-05', '300.00');

        $march = $this->service->monthLines($this->org->id, 2026, 3);

        $this->assertSame(ChartCategory::revenue('3000'), $march['revenue'][0]['category']);
        $this->assertSame(ChartCategory::expense('6500'), $march['expenses'][0]['category']);
    }

    // ──────────────────────────────────────────────────────────────
    //  Fixtures
    // ──────────────────────────────────────────────────────────────

    private function postSale(string $date, string $amount): void
    {
        $this->postJournalEntry($date, [
            $this->journalLine($this->account('1020'), $amount, '0.00'),
            $this->journalLine($this->account('3000'), '0.00', $amount),
        ], 'SALE-'.$date);
    }

    private function postCost(string $date, string $amount): void
    {
        $this->postJournalEntry($date, [
            $this->journalLine($this->account('6500'), $amount, '0.00'),
            $this->journalLine($this->account('1020'), '0.00', $amount),
        ], 'COST-'.$date);
    }

    private function linkReversal(string $reversal, string $original): void
    {
        $originalId = JournalEntry::where('organization_id', $this->org->id)->where('reference', $original)->value('id');
        JournalEntry::where('organization_id', $this->org->id)
            ->where('reference', $reversal)
            ->update(['reversal_of_entry_id' => $originalId]);

        app(LedgerService::class)->flushCache($this->org->id);
    }

    private function linkCorrection(string $original, string $reversal, string $replacement): void
    {
        $id = fn (string $reference) => JournalEntry::where('organization_id', $this->org->id)->where('reference', $reference)->value('id');

        DB::table('journal_corrections')->insert([
            'id' => (string) Str::uuid(),
            'organization_id' => $this->org->id,
            'original_journal_entry_id' => $id($original),
            'reversal_journal_entry_id' => $id($reversal),
            'replacement_journal_entry_id' => $id($replacement),
            'status' => 'posted',
            'reason' => 'Test',
            'source' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(LedgerService::class)->flushCache($this->org->id);
    }

    private function markLatestEntryAs(string $type): void
    {
        JournalEntry::where('organization_id', $this->org->id)
            ->orderByDesc('date')
            ->first()
            ->update(['type' => $type]);

        app(LedgerService::class)->flushCache($this->org->id);
    }

    private function account(string $code): Account
    {
        $definitions = [
            '1020' => ['Bank', AccountType::Asset],
            '3000' => ['Sales', AccountType::Revenue],
            '6500' => ['Administration', AccountType::Expense],
        ];

        [$name, $type] = $definitions[$code];

        return Account::firstOrCreate(
            ['organization_id' => $this->org->id, 'code' => $code],
            ['name' => $name, 'type' => $type->value],
        );
    }
}
