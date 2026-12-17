<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        $mariaDb = false;
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $version = (string) DB::selectOne('SELECT VERSION() AS version')->version;
            $mariaDb = stripos($version, 'mariadb') !== false;
            $minimum = $mariaDb ? '10.2.1' : '8.0.16';
            $versionPattern = $mariaDb
                ? '/(\d+\.\d+\.\d+)-MariaDB/i'
                : '/^(\d+\.\d+\.\d+)/';
            $numericVersion = preg_match($versionPattern, $version, $matches)
                ? $matches[1]
                : null;

            if ($numericVersion === null || version_compare($numericVersion, $minimum, '<')) {
                throw new RuntimeException(
                    "The database version must enforce CHECK constraints (minimum {$minimum}); detected {$version}."
                );
            }
        } elseif (! in_array($driver, ['sqlite', 'pgsql'], true)) {
            throw new RuntimeException("Unsupported database driver for escalation request constraints: {$driver}");
        }

        $invalidStatus = DB::table('enforcement_escalation_requests')
            ->whereNull('status')
            ->orWhereNotIn('status', ['pending', 'approved', 'rejected'])
            ->exists();
        $duplicatePending = DB::table('enforcement_escalation_requests')
            ->select('task_id')
            ->where('status', 'pending')
            ->groupBy('task_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();
        $orphanReference = DB::table('enforcement_escalation_requests as request')
            ->leftJoin('tasks', 'tasks.id', '=', 'request.task_id')
            ->leftJoin('users as requester', 'requester.id', '=', 'request.requested_by')
            ->leftJoin('users as decider', 'decider.id', '=', 'request.decided_by')
            ->where(function ($query) {
                $query->whereNull('tasks.id')
                    ->orWhereNull('requester.id')
                    ->orWhere(function ($query) {
                        $query->whereNotNull('request.decided_by')
                            ->whereNull('decider.id');
                    });
            })
            ->exists();

        if ($invalidStatus || $duplicatePending || $orphanReference) {
            throw new RuntimeException(
                'Existing enforcement escalation requests violate status, pending uniqueness, or relationship constraints; inspect the rows before retrying this migration.'
            );
        }

        Schema::table('enforcement_escalation_requests', function (Blueprint $table) {
            $table->foreign('task_id', 'enf_escalation_task_fk')
                ->references('id')->on('tasks')->restrictOnDelete();
            $table->foreign('requested_by', 'enf_escalation_requester_fk')
                ->references('id')->on('users')->restrictOnDelete();
            $table->foreign('decided_by', 'enf_escalation_decider_fk')
                ->references('id')->on('users')->restrictOnDelete();
        });

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            Schema::table('enforcement_escalation_requests', function (Blueprint $table) {
                // One pending decision at a time for the task's sole eligible next action.
                $table->unsignedBigInteger('pending_unique_task_id')->nullable()
                    ->storedAs("CASE WHEN status = 'pending' THEN task_id ELSE NULL END");
                $table->unique('pending_unique_task_id', 'enf_escalation_pending_unique');
            });

            DB::statement(
                "ALTER TABLE enforcement_escalation_requests ADD CONSTRAINT enf_escalation_status_check CHECK (status IS NOT NULL AND status IN ('pending', 'approved', 'rejected'))"
            );
        } elseif ($driver === 'sqlite') {
            DB::statement(
                "CREATE UNIQUE INDEX enf_escalation_pending_unique ON enforcement_escalation_requests (task_id) WHERE status = 'pending'"
            );
            DB::unprepared("CREATE TRIGGER enf_escalation_status_insert_check BEFORE INSERT ON enforcement_escalation_requests WHEN NEW.status IS NULL OR NEW.status NOT IN ('pending', 'approved', 'rejected') BEGIN SELECT RAISE(ABORT, 'Invalid enforcement escalation request status'); END");
            DB::unprepared("CREATE TRIGGER enf_escalation_status_update_check BEFORE UPDATE OF status ON enforcement_escalation_requests WHEN NEW.status IS NULL OR NEW.status NOT IN ('pending', 'approved', 'rejected') BEGIN SELECT RAISE(ABORT, 'Invalid enforcement escalation request status'); END");
        } elseif ($driver === 'pgsql') {
            DB::statement(
                "CREATE UNIQUE INDEX enf_escalation_pending_unique ON enforcement_escalation_requests (task_id) WHERE status = 'pending'"
            );
            DB::statement(
                "ALTER TABLE enforcement_escalation_requests ADD CONSTRAINT enf_escalation_status_check CHECK (status IS NOT NULL AND status IN ('pending', 'approved', 'rejected'))"
            );
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();
        if ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS enf_escalation_status_insert_check');
            DB::unprepared('DROP TRIGGER IF EXISTS enf_escalation_status_update_check');
            DB::statement('DROP INDEX IF EXISTS enf_escalation_pending_unique');
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            $version = (string) DB::selectOne('SELECT VERSION() AS version')->version;
            DB::statement(
                stripos($version, 'mariadb') !== false
                    ? 'ALTER TABLE enforcement_escalation_requests DROP CONSTRAINT enf_escalation_status_check'
                    : 'ALTER TABLE enforcement_escalation_requests DROP CHECK enf_escalation_status_check'
            );
            Schema::table('enforcement_escalation_requests', function (Blueprint $table) {
                $table->dropUnique('enf_escalation_pending_unique');
                $table->dropColumn('pending_unique_task_id');
            });
        } elseif ($driver === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS enf_escalation_pending_unique');
            DB::statement('ALTER TABLE enforcement_escalation_requests DROP CONSTRAINT IF EXISTS enf_escalation_status_check');
        }

        Schema::table('enforcement_escalation_requests', function (Blueprint $table) {
            $table->dropForeign('enf_escalation_task_fk');
            $table->dropForeign('enf_escalation_requester_fk');
            $table->dropForeign('enf_escalation_decider_fk');
        });
    }
};
