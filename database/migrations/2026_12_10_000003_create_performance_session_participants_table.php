<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff invited to / attending a recorded performance session.
 *
 * Attendance is recorded as observed. No performance score or rating is stored
 * against a participant.
 *
 * Additive and reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_session_participants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('performance_session_id')->index();
            $table->unsignedBigInteger('user_id')->index();

            $table->string('role_in_session')->nullable();

            // Invited | Attended | Absent
            $table->string('attendance_status', 20)->default('Invited');

            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['performance_session_id', 'user_id'], 'perf_session_participant_unique');
            $table->foreign('performance_session_id', 'perf_session_participant_session_fk')
                ->references('id')->on('performance_sessions')->cascadeOnDelete();
            $table->foreign('user_id', 'perf_session_participant_user_fk')
                ->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_session_participants');
    }
};
