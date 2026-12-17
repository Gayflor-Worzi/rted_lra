<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enforcement_escalation_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('task_id')->index();
            $table->unsignedBigInteger('requested_by')->index();
            $table->unsignedBigInteger('decided_by')->nullable()->index();
            $table->string('status')->default('pending')->index();
            $table->string('requested_action');
            $table->string('target_status');
            $table->text('reason');
            $table->text('supporting_information')->nullable();
            $table->text('decision_remarks')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['task_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enforcement_escalation_requests');
    }
};
