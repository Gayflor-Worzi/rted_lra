<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enforcement_legal_referrals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('task_id')->nullable()->index();
            $table->unsignedBigInteger('bill_id')->nullable()->index();
            $table->unsignedBigInteger('escalation_request_id')->nullable()->unique();
            $table->unsignedBigInteger('referred_by')->nullable()->index();
            $table->date('referral_date')->nullable();
            $table->string('destination')->default('Legal Department');
            $table->string('case_reference')->nullable();
            $table->json('supporting_documents')->nullable();
            $table->string('handover_status')->nullable(); // prepared|forwarded|acknowledged (not mandatory)
            $table->date('handover_date')->nullable();
            $table->string('recipient_department')->nullable();
            $table->string('recipient_name')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->string('acknowledgement_reference')->nullable();
            $table->string('outcome_status')->nullable(); // exact outcome communicated by Legal (record only)
            $table->date('outcome_received_date')->nullable();
            $table->string('outcome_source')->nullable();
            $table->unsignedBigInteger('outcome_recorded_by')->nullable()->index();
            $table->text('outcome_notes')->nullable();
            $table->json('outcome_documents')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->foreign('task_id')->references('id')->on('tasks')->nullOnDelete();
            $table->foreign('bill_id')->references('id')->on('property_bills')->nullOnDelete();
            $table->foreign('escalation_request_id')->references('id')->on('enforcement_escalation_requests')->nullOnDelete();
            $table->foreign('referred_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('outcome_recorded_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enforcement_legal_referrals');
    }
};
