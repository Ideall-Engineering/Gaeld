<?php

namespace App\Console\Commands;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Payroll\Actions\GeneratePayrollRunAction;
use App\Domains\Payroll\Actions\PostPayrollAction;
use App\Domains\Payroll\Models\SalarySlip;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Runs the monthly payroll for every organization that switched the automatic
 * payroll run on: drafts the month's salary slips on the 1st and posts them on
 * the payday.
 *
 * Between the two a person can override: delete a draft and run it again with
 * adjustments or another date, or post it early by hand. Posting books the
 * bank and mails the slip, as a manual post does. Posting dates come from the
 * slip or the organization's payday (PostPayrollAction).
 *
 * Runs daily, but drafts and posts each month only once per organization: the
 * month is remembered on the organization, so a missed night is caught up the
 * next day and a slip deleted by hand is not drafted again. Hourly employees
 * are left out, their hours are not known ahead.
 */
class PayrollAutoRunCommand extends Command
{
    protected $signature = 'gaeld:payroll-auto-run
                            {--organization= : Limit to one organization}
                            {--date= : Treat this date as today (Y-m-d)}';

    protected $description = 'Draft the monthly salary slips on the 1st and post them on the payday';

    public function handle(GeneratePayrollRunAction $generate, PostPayrollAction $post): int
    {
        $today = ($this->option('date') ? Carbon::parse((string) $this->option('date')) : now())->startOfDay();
        $period = $today->format('Y-m');

        $organizations = Organization::query()
            ->where('payroll_auto_run', true)
            ->when($this->option('organization'), fn ($q, $id) => $q->whereKey($id))
            ->get();

        $failed = false;

        foreach ($organizations as $organization) {
            if (! self::done($organization->payroll_auto_run_period, $period)) {
                try {
                    $slips = $generate->execute((string) $organization->id, (int) $today->month, (int) $today->year);
                    $organization->forceFill(['payroll_auto_run_period' => $period])->saveQuietly();
                    $this->info("{$organization->name}: {$slips->count()} salary slip(s) drafted for {$period}.");
                } catch (Throwable $e) {
                    $failed = true;
                    report($e);
                    $this->error("{$organization->name}: {$e->getMessage()}");

                    continue;
                }
            }

            if (self::done($organization->payroll_auto_post_period, $period) || $today->lessThan(self::payday($organization, $today))) {
                continue;
            }

            $drafts = SalarySlip::withoutGlobalScopes()
                ->where('organization_id', $organization->id)
                ->where('period_year', $today->year)
                ->where('period_month', $today->month)
                ->whereNull('posted_at')
                ->where('booked_externally', false)
                ->with('employee')
                ->get();

            $posted = 0;
            foreach ($drafts as $slip) {
                try {
                    DB::transaction(fn () => $post->execute($slip));
                    $posted++;
                } catch (Throwable $e) {
                    $failed = true;
                    report($e);
                    $this->error("{$organization->name}: slip {$slip->id}: {$e->getMessage()}");
                }
            }

            // A slip that failed stays a draft for a person to look at; the
            // month is not tried again every night.
            $organization->forceFill(['payroll_auto_post_period' => $period])->saveQuietly();
            $this->info("{$organization->name}: {$posted} salary slip(s) posted for {$period}.");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private static function done(?string $last, string $period): bool
    {
        return $last !== null && $last >= $period;
    }

    /**
     * The organization's payday in this month; the last day without one.
     */
    private static function payday(Organization $organization, Carbon $today): Carbon
    {
        $payday = $organization->payroll_payday;

        if ($payday === null || $payday < 1) {
            return $today->copy()->endOfMonth()->startOfDay();
        }

        return $today->copy()->setDay(min($payday, $today->daysInMonth));
    }
}
