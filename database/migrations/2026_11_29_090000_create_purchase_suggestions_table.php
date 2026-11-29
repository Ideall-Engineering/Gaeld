<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who probably bears a purchase, written from outside with a reason
 * (spec 014). Only a suggestion: nothing is allocated from it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('journal_entry_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('cost_center_id')->nullable()->constrained('cost_centers')->cascadeOnDelete();
            $table->foreignUuid('employee_id')->nullable()->constrained('employees')->cascadeOnDelete();
            $table->boolean('is_general')->default(false);
            $table->string('reason', 200);
            $table->string('author', 80)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_suggestions');
    }
};
