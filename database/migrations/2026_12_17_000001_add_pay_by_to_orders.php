<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An order's time to pay, set by the module that sells (e.g. the event's time to book):
     * after it, the order can't be paid (no payment details, no online payment) and that
     * module cancels it. Null: no time limit, as before.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'pay_by')) {
                $table->timestamp('pay_by')->nullable()->after('payment_started_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (Schema::hasColumn('orders', 'pay_by')) {
                $table->dropColumn('pay_by');
            }
        });
    }
};
