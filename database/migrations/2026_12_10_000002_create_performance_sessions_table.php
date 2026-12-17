<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A recorded performance session (a real meeting / review conversation).
 *
 * This is a foundation only: the lifecycle and the participants/outcomes it
 * carries are defined, but no score, rating scale, appraisal question set,
 * approval hierarchy or disciplinary rule is invented here.
 *
 * Additive and reversible: no existing table or column is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('reference')->unique();
            $table->string('title');
            $table->date('session_date');
            $table->unsignedBigInteger('section_id')->index();
            $table->string('scope_type', 20)->default('section');
            $table->unsignedBigInteger('scope_id')->nullable()->index();
            $table->text('purpose')->nullable();
            $table->text('notes')->nullable();
            $table->text('matters_discussed')->nullable();
            $table->text('observations')->nullable();
            $table->text('challenges')->nullable();
            $table->text('decisions')->nullable();

            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();

            // Draft | Scheduled | In Progress | Completed | Cancelled
            $table->string('status', 20)->default('Draft')->index();

            $table->unsignedBigInteger('facilitator_id')->nullable()->index();
            $table->unsignedBigInteger('created_by')->nullable();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();

            $table->timestamps();

            $table->index(['period_start', 'period_end']);
            $table->index(['section_id', 'session_date']);
            $table->foreign('section_id')->references('id')->on('sections')->restrictOnDelete();
            $table->foreign('facilitator_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_sessions');
    }
};
