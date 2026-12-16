<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets an organization choose the revenue account invoices are posted to.
 *
 * Invoices always credited 3000. In the Swiss KMU chart that is goods
 * revenue (Warenverkauf), while a service business books its revenue on
 * 3100 (Dienstleistungserlöse). The column is optional and falls back to
 * 3000, so nothing changes for organizations that do not set it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->string('invoice_revenue_account_code', 20)->nullable()->after('payroll_reimbursement_account_code');
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->dropColumn('invoice_revenue_account_code');
        });
    }
};
