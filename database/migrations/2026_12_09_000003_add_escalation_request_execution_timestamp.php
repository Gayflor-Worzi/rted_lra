<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enforcement_escalation_requests', function (Blueprint $table) {
            $table->timestamp('execution_authorized_at')->nullable();
            $table->timestamp('executed_at')->nullable();
        });

        app(\App\Services\EnforcementEscalationExecutionBackfill::class)->backfill();
    }

    public function down(): void
    {
        Schema::table('enforcement_escalation_requests', function (Blueprint $table) {
            $table->dropColumn(['execution_authorized_at', 'executed_at']);
        });
    }
};
