<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_targets', function (Blueprint $table) {
            $table->string('target_scope', 20)->default('staff');
            $table->unsignedBigInteger('section_id')->nullable();
            $table->index(['target_scope', 'section_id', 'metric', 'status'], 'staff_targets_section_scope_idx');
            $table->foreign('section_id', 'staff_targets_section_fk')
                ->references('id')->on('sections')->restrictOnDelete();
            $table->unsignedBigInteger('user_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('staff_targets', function (Blueprint $table) {
            $table->dropForeign('staff_targets_section_fk');
            $table->dropIndex('staff_targets_section_scope_idx');
            $table->dropColumn(['target_scope', 'section_id']);
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
        });
    }
};
