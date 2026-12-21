<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Prices a product has for a while before its own price (e.g. early bird):
     * [{"label": "Early bird", "price": 500, "until": "2026-12-20T18:29:59Z", "first": 50}].
     *
     * "first": that many sold at this price (order lines keep meta.price_phase).
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'price_phases')) {
                $table->json('price_phases')->nullable()->after('price');
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('price_phases');
        });
    }
};
