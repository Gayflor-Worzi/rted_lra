<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enforcement_counties', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('region_id')->index();
            $table->string('name', 120);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->timestamps();

            $table->unique(['region_id', 'name']);
            $table->foreign('region_id')->references('id')->on('enforcement_tax_regions')->restrictOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::table('enforcement_districts', function (Blueprint $table) {
            $table->unsignedBigInteger('county_id')->nullable()->index();
            $table->string('county_mapping_status', 24)->default('mapping_pending')->index();
            $table->foreign('county_id')->references('id')->on('enforcement_counties')->restrictOnDelete();
        });

        Schema::create('enforcement_district_county_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('district_id')->index();
            $table->unsignedBigInteger('region_id')->index();
            $table->unsignedBigInteger('previous_county_id')->nullable()->index();
            $table->unsignedBigInteger('county_id')->nullable()->index();
            $table->unsignedBigInteger('recommendation_id')->nullable()->index();
            $table->unsignedBigInteger('submitted_by')->nullable()->index();
            $table->unsignedBigInteger('decided_by')->nullable()->index();
            $table->string('status', 20)->default('approved')->index();
            $table->text('reason')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->foreign('district_id')->references('id')->on('enforcement_districts')->restrictOnDelete();
            $table->foreign('region_id')->references('id')->on('enforcement_tax_regions')->restrictOnDelete();
            $table->foreign('previous_county_id')->references('id')->on('enforcement_counties')->nullOnDelete();
            $table->foreign('county_id')->references('id')->on('enforcement_counties')->nullOnDelete();
            $table->foreign('recommendation_id')->references('id')->on('enforcement_org_recommendations')->nullOnDelete();
            $table->foreign('submitted_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('decided_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::table('enforcement_teams', function (Blueprint $table) {
            $table->string('county_review_status', 40)->default('mapping_pending')->index();
            $table->unsignedBigInteger('county_verified_county_id')->nullable()->index();
            $table->timestamp('county_verified_at')->nullable();
            $table->unsignedBigInteger('county_verified_by')->nullable()->index();
            $table->foreign('county_verified_county_id')->references('id')->on('enforcement_counties')->nullOnDelete();
            $table->foreign('county_verified_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::table('enforcement_team_memberships', function (Blueprint $table) {
            $table->timestamp('effective_at')->nullable();
            $table->text('assignment_reason')->nullable();
            $table->unsignedBigInteger('initiated_by')->nullable()->index();
            $table->unsignedBigInteger('approved_by')->nullable()->index();
            $table->foreign('initiated_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('approved_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('enforcement_region_supervisors', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('region_id')->index();
            $table->unsignedBigInteger('supervisor_id')->index();
            $table->unsignedBigInteger('assigned_by')->nullable()->index();
            $table->unsignedBigInteger('ended_by')->nullable()->index();
            $table->string('source', 24)->default('workflow');
            $table->text('reason')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable()->index();
            $table->timestamps();

            $table->unique(['region_id', 'supervisor_id', 'started_at'], 'enforcement_region_supervisor_assignment_unique');
            $table->foreign('region_id')->references('id')->on('enforcement_tax_regions')->restrictOnDelete();
            $table->foreign('supervisor_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('assigned_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('ended_by')->references('id')->on('users')->nullOnDelete();
        });

        DB::table('enforcement_tax_regions')
            ->whereNotNull('supervisor_id')
            ->orderBy('id')
            ->chunk(500, function ($regions): void {
                foreach ($regions as $region) {
                    $history = DB::table('enforcement_tax_region_supervisor_history')
                        ->where('region_id', $region->id)
                        ->where('supervisor_id', $region->supervisor_id)
                        ->whereNull('ended_at')
                        ->orderByDesc('started_at')
                        ->first();

                    DB::table('enforcement_region_supervisors')->insertOrIgnore([
                        'region_id' => $region->id,
                        'supervisor_id' => $region->supervisor_id,
                        'assigned_by' => $history->assigned_by ?? $region->created_by,
                        'ended_by' => null,
                        'source' => 'legacy_backfill',
                        'reason' => 'Backfilled from the preserved Region supervisor assignment.',
                        'started_at' => $history->started_at ?? $region->updated_at ?? $region->created_at ?? now(),
                        'ended_at' => null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasTable('enforcement_counties') && DB::table('enforcement_counties')->exists()) {
            throw new RuntimeException('County records exist; preserve them and use a separately approved rollback procedure.');
        }

        if (Schema::hasTable('enforcement_region_supervisors')
            && DB::table('enforcement_region_supervisors')->where('source', '!=', 'legacy_backfill')->exists()) {
            throw new RuntimeException('Region–Supervisor workflow history exists; preserve it and use a separately approved rollback procedure.');
        }

        if (Schema::hasTable('enforcement_team_memberships')
            && DB::table('enforcement_team_memberships')
                ->whereNotNull('effective_at')
                ->orWhereNotNull('assignment_reason')
                ->orWhereNotNull('initiated_by')
                ->orWhereNotNull('approved_by')
                ->exists()) {
            throw new RuntimeException('Membership assignment history exists; preserve it and use a separately approved rollback procedure.');
        }

        Schema::dropIfExists('enforcement_region_supervisors');

        Schema::table('enforcement_teams', function (Blueprint $table) {
            $table->dropForeign(['county_verified_county_id']);
            $table->dropForeign(['county_verified_by']);
            $table->dropColumn(['county_review_status', 'county_verified_county_id', 'county_verified_at', 'county_verified_by']);
        });

        Schema::table('enforcement_team_memberships', function (Blueprint $table) {
            $table->dropForeign(['initiated_by']);
            $table->dropForeign(['approved_by']);
            $table->dropColumn(['effective_at', 'assignment_reason', 'initiated_by', 'approved_by']);
        });

        Schema::dropIfExists('enforcement_district_county_history');

        Schema::table('enforcement_districts', function (Blueprint $table) {
            $table->dropForeign(['county_id']);
            $table->dropColumn(['county_id', 'county_mapping_status']);
        });

        Schema::dropIfExists('enforcement_counties');
    }
};
