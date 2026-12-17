<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_engagements', function (Blueprint $table) {
            $table->unsignedBigInteger('formal_action_request_id')->nullable();
            $table->index('formal_action_request_id', 'task_engagements_formal_action_request_id_index');
            $table->foreign('formal_action_request_id', 'task_engagements_formal_action_request_id_foreign')
                ->references('id')
                ->on('enforcement_escalation_requests')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('task_engagements', function (Blueprint $table) {
            $table->dropForeign('task_engagements_formal_action_request_id_foreign');
            $table->dropIndex('task_engagements_formal_action_request_id_index');
            $table->dropColumn('formal_action_request_id');
        });
    }
};
