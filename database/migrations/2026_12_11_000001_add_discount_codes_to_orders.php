<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Codes on orders: the code an order used, and discounts for everything
     * one record sells (e.g. all the tickets of an event).
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'discount_code')) {
                $table->string('discount_code', 40)->nullable()->after('discount_total')->index();
            }
        });
        Schema::table('product_discounts', function (Blueprint $table) {
            if (! Schema::hasColumn('product_discounts', 'ref_type')) {
                // Only products made by this record (products.ref_type / ref_id), e.g. an event's tickets.
                $table->string('ref_type', 40)->nullable()->after('product_type');
                $table->unsignedBigInteger('ref_id')->nullable()->after('ref_type');
                $table->index(['ref_type', 'ref_id']);
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['discount_code']);
            $table->dropColumn('discount_code');
        });
        Schema::table('product_discounts', function (Blueprint $table) {
            $table->dropIndex(['ref_type', 'ref_id']);
            $table->dropColumn(['ref_type', 'ref_id']);
        });
    }
};
