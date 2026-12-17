<?php

use App\Services\PaymentLedgerLinkService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Permanent, evidence-based link between a submitted claim and the canonical
 * payment posted when that claim was confirmed. The column stays nullable so
 * legacy ledger rows unrelated to a RETD claim remain untouched.
 */
return new class extends Migration
{
    private const UNIQUE_INDEX = 'payments_payment_verification_id_unique';

    private const FOREIGN_KEY = 'payments_payment_verification_id_foreign';

    public function up(): void
    {
        if (! Schema::hasColumn('payments', 'payment_verification_id')) {
            Schema::table('payments', function (Blueprint $table): void {
                $table->unsignedBigInteger('payment_verification_id')->nullable()->after('bill_id');
                $table->unique('payment_verification_id', self::UNIQUE_INDEX);

                // SQLite ignores ALTER TABLE foreign keys; MySQL enforces them.
                if (DB::connection()->getDriverName() === 'mysql') {
                    $table->foreign('payment_verification_id', self::FOREIGN_KEY)
                        ->references('id')
                        ->on('payment_verifications')
                        ->nullOnDelete();
                }
            });
        }

        app(PaymentLedgerLinkService::class)->backfill();
    }

    public function down(): void
    {
        if (! Schema::hasColumn('payments', 'payment_verification_id')) {
            return;
        }

        Schema::table('payments', function (Blueprint $table): void {
            if (DB::connection()->getDriverName() === 'mysql') {
                $table->dropForeign(self::FOREIGN_KEY);
            }
            $table->dropUnique(self::UNIQUE_INDEX);
            $table->dropColumn('payment_verification_id');
        });
    }
};
