<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets an organization have its monthly payroll run automatically: drafted on
 * the 1st, posted on the payday.
 *
 * payroll_auto_run switches it on. payroll_auto_run_period and
 * payroll_auto_post_period remember the last month (YYYY-MM) that was drafted
 * and posted, so each happens once a month: a slip deleted by hand to leave a
 * person out of a month is not drafted again the next night.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->boolean('payroll_auto_run')->default(false)->after('payroll_payday');
            $table->string('payroll_auto_run_period', 7)->nullable()->after('payroll_auto_run');
            $table->string('payroll_auto_post_period', 7)->nullable()->after('payroll_auto_run_period');
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->dropColumn(['payroll_auto_run', 'payroll_auto_run_period', 'payroll_auto_post_period']);
        });
    }
};
