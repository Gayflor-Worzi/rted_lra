<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Documented outcomes / agreed actions from a recorded performance session.
 *
 * Outcomes are free-text agreements plus an optional reference to a measure the
 * organisation already records. They do not introduce a scoring model.
 *
 * Additive and reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_session_outcomes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('performance_session_id')->index();

            $table->string('category', 60)->nullable();
            $table->text('summary');

            // Optional reference to a measure already tracked elsewhere. Values are
            // recorded as agreed; they are never combined into an invented score.
            $table->string('metric', 60)->nullable();
            $table->decimal('target_value', 14, 2)->nullable();
            $table->decimal('achieved_value', 14, 2)->nullable();
            $table->string('measurement_unit', 50)->nullable();

            // Open | Agreed | Closed
            $table->string('status', 20)->default('Open')->index();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->date('due_date')->nullable();
            $table->timestamp('completed_at')->nullable();

            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->foreign('performance_session_id', 'perf_session_outcome_session_fk')
                ->references('id')->on('performance_sessions')->cascadeOnDelete();
            $table->foreign('owner_id', 'perf_session_outcome_owner_fk')
                ->references('id')->on('users')->nullOnDelete();
            $table->foreign('created_by', 'perf_session_outcome_creator_fk')
                ->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_session_outcomes');
    }
};
