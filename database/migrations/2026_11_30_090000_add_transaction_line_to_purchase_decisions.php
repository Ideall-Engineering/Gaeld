<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 015: an article, a «confirmed general» and a suggestion can hang on
 * one purchase line of a receipt. Without a line they mean the whole receipt,
 * as before. An article keeps its receipt when its line is deleted (the
 * amendment relinks it); a skip or a suggestion goes with its line.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const DECISIONS = ['acquisition_skips', 'purchase_suggestions'];

    public function up(): void
    {
        Schema::table('acquisitions', function (Blueprint $table): void {
            $table->foreignId('transaction_line_id')->nullable()->after('journal_entry_id')->constrained('transaction_lines')->nullOnDelete();
        });

        foreach (self::DECISIONS as $name) {
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->foreignId('transaction_line_id')->nullable()->after('journal_entry_id')->constrained('transaction_lines')->cascadeOnDelete();
                $table->dropUnique("{$name}_journal_entry_id_unique");
                $table->index('journal_entry_id');
            });
            DB::statement("CREATE UNIQUE INDEX {$name}_whole_receipt_unique ON {$name} (journal_entry_id) WHERE transaction_line_id IS NULL");
            DB::statement("CREATE UNIQUE INDEX {$name}_line_unique ON {$name} (transaction_line_id) WHERE transaction_line_id IS NOT NULL");
        }
    }

    public function down(): void
    {
        foreach (self::DECISIONS as $name) {
            DB::table($name)->whereNotNull('transaction_line_id')->delete();
            DB::statement("DROP INDEX IF EXISTS {$name}_whole_receipt_unique");
            DB::statement("DROP INDEX IF EXISTS {$name}_line_unique");
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->dropIndex("{$name}_journal_entry_id_index");
                $table->dropConstrainedForeignId('transaction_line_id');
                $table->unique('journal_entry_id');
            });
        }

        Schema::table('acquisitions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('transaction_line_id');
        });
    }
};
