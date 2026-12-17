<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_report_configurations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('report_type', 20);
            $table->string('report_key', 40);
            $table->json('configuration');
            $table->timestamps();

            $table->unique(['user_id', 'report_type', 'report_key', 'name'], 'saved_report_config_user_report_name_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_report_configurations');
    }
};
