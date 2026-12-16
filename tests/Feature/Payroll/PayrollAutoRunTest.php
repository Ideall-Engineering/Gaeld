<?php

namespace Tests\Feature\Payroll;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Payroll\Models\SalarySlip;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

/**
 * The month's salary slips can be drafted automatically on the 1st and posted
 * on the payday. Each month is drafted and posted once, and a slip deleted by
 * hand stays deleted.
 */
class PayrollAutoRunTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();
        Mail::fake();

        foreach ([
            ['1020', AccountType::Asset], ['2270', AccountType::Liability],
            ['2271', AccountType::Liability], ['2272', AccountType::Liability],
            ['5000', AccountType::Expense], ['5700', AccountType::Expense],
            ['6530', AccountType::Expense],
        ] as [$code, $type]) {
            Account::create([
                'organization_id' => $this->organization->id,
                'code' => $code,
                'name' => 'Konto '.$code,
                'type' => $type->value,
            ]);
        }

        Employee::factory()->create([
            'organization_id' => $this->organization->id,
            'gross_salary' => '5000.00',
        ]);
    }

    public function test_it_does_nothing_while_switched_off(): void
    {
        $this->artisan('gaeld:payroll-auto-run', ['--date' => '2026-12-01'])->assertSuccessful();

        $this->assertSame(0, SalarySlip::query()->count());
    }

    public function test_it_drafts_the_month_once_and_leaves_posting_to_a_person(): void
    {
        $this->organization->update(['payroll_auto_run' => true]);

        $this->artisan('gaeld:payroll-auto-run', ['--date' => '2026-12-01'])->assertSuccessful();

        $slip = SalarySlip::query()->sole();
        $this->assertSame(12, (int) $slip->period_month);
        $this->assertSame(2026, (int) $slip->period_year);
        $this->assertNull($slip->posted_at);
        $this->assertNull($slip->journal_entry_id);
        $this->assertSame('2026-12', $this->organization->fresh()->payroll_auto_run_period);

        // A slip deleted by hand is not drafted again the next night.
        $slip->delete();
        $this->artisan('gaeld:payroll-auto-run', ['--date' => '2026-12-02'])->assertSuccessful();
        $this->assertSame(0, SalarySlip::query()->count());

        // The next month is drafted again.
        $this->artisan('gaeld:payroll-auto-run', ['--date' => '2027-01-01'])->assertSuccessful();
        $this->assertSame(1, SalarySlip::query()->where('period_month', 1)->where('period_year', 2027)->count());
    }

    public function test_drafts_are_posted_on_the_payday_and_not_before(): void
    {
        $this->organization->update(['payroll_auto_run' => true, 'payroll_payday' => 26]);

        $this->artisan('gaeld:payroll-auto-run', ['--date' => '2026-12-25'])->assertSuccessful();
        $slip = SalarySlip::query()->sole();
        $this->assertNull($slip->posted_at);

        $this->artisan('gaeld:payroll-auto-run', ['--date' => '2026-12-26'])->assertSuccessful();
        $slip = $slip->fresh();
        $this->assertNotNull($slip->posted_at);
        $this->assertSame('2026-12-26', $slip->journalEntry->date->toDateString());
        $this->assertSame('2026-12', $this->organization->fresh()->payroll_auto_post_period);
    }

    public function test_a_slip_unposted_after_the_payday_is_not_posted_again(): void
    {
        $this->organization->update(['payroll_auto_run' => true, 'payroll_payday' => 26]);

        $this->artisan('gaeld:payroll-auto-run', ['--date' => '2026-12-26'])->assertSuccessful();
        $slip = SalarySlip::query()->sole();
        $this->assertNotNull($slip->posted_at);

        // A draft that is still open after the month was posted stays a draft.
        $slip->forceFill(['posted_at' => null, 'journal_entry_id' => null])->saveQuietly();
        $this->artisan('gaeld:payroll-auto-run', ['--date' => '2026-12-27'])->assertSuccessful();
        $this->assertNull($slip->fresh()->posted_at);
    }

    public function test_it_leaves_other_organizations_alone(): void
    {
        $other = Organization::factory()->create();
        Employee::factory()->create(['organization_id' => $other->id, 'gross_salary' => '4000.00']);
        $this->organization->update(['payroll_auto_run' => true]);

        $this->artisan('gaeld:payroll-auto-run', ['--date' => '2026-12-01'])->assertSuccessful();

        $this->assertSame(0, SalarySlip::withoutGlobalScopes()->where('organization_id', $other->id)->count());
        $this->assertSame(1, SalarySlip::withoutGlobalScopes()->where('organization_id', $this->organization->id)->count());
    }

    public function test_the_run_page_switches_it_on_and_off(): void
    {
        $this->actingAs($this->user)
            ->postJson('/payroll/run/auto', ['enabled' => true])
            ->assertOk()
            ->assertJson(['enabled' => true]);
        $this->assertTrue($this->organization->fresh()->payroll_auto_run);

        $this->actingAs($this->user)
            ->get('/payroll/run')
            ->assertInertia(fn ($page) => $page->where('autoRun', true));

        $this->actingAs($this->user)
            ->postJson('/payroll/run/auto', ['enabled' => false])
            ->assertOk();
        $this->assertFalse($this->organization->fresh()->payroll_auto_run);
    }
}
