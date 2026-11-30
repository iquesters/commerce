<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When the payer went on to pay ("Continue to payment"): from then on the
 * order's lines and total can't change (one order, one amount, one payment).
 * Orders waiting for payment when this arrives count as started: some may
 * already have been paid by UPI without the details sent yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('orders') || Schema::hasColumn('orders', 'payment_started_at')) {
            return;
        }
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('payment_started_at')->nullable()->after('status');
        });
        DB::table('orders')
            ->whereIn('status', ['awaiting_payment', 'under_review', 'rejected'])
            ->update(['payment_started_at' => now()]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'payment_started_at')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn('payment_started_at');
            });
        }
    }
};
