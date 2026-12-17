<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Approved organizational revenue targets.
 *
 * These are deliberately separate from `staff_targets`: an organizational target
 * is approved for a division (the whole department) or a section, never derived
 * by summing individual staff targets. Revenue Performance compares verified
 * collections against these approved targets only.
 *
 * Additive and reversible: no existing table or column is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('revenue_targets', function (Blueprint $table) {
            $table->id();

            // 'division' owns the whole department; 'section' owns one section.
            $table->string('level', 20)->index();
            $table->unsignedBigInteger('section_id')->nullable()->index();

            // Stable identity for duplicate/conflict detection. Nullable section_id
            // never compares equal in SQL, so the scope is keyed explicitly.
            $table->string('scope_key', 40)->index();

            $table->string('name');
            $table->text('description')->nullable();

            $table->decimal('amount', 16, 2);
            $table->string('currency', 3)->default('USD');

            $table->date('period_start');
            $table->date('period_end');
            $table->string('period_label', 60)->nullable();

            $table->string('reference')->nullable();

            $table->string('status', 20)->default('Draft')->index();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();

            $table->timestamps();

            $table->index(['period_start', 'period_end']);
            $table->index(['level', 'status']);

            $table->foreign('section_id')->references('id')->on('sections')->restrictOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('approved_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('revenue_targets');
    }
};
