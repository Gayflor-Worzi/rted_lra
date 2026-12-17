<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enforcement_visits', function (Blueprint $table) {
            $table->unsignedBigInteger('engagement_id')->nullable()->unique();
            $table->foreign('engagement_id')->references('id')->on('task_engagements');
        });
    }

    public function down(): void
    {
        Schema::table('enforcement_visits', function (Blueprint $table) {
            $table->dropForeign(['engagement_id']);
            $table->dropUnique(['engagement_id']);
            $table->dropColumn('engagement_id');
        });
    }
};
