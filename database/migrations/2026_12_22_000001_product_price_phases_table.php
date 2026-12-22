<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * No JSON in products (team rule: entity tables have normal columns only, a list its own table):
 * products.price_phases (early bird and later prices) → product_price_phases, one row a phase.
 * Every product is converted; down() puts the JSON back.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_price_phases')) {
            Schema::create('product_price_phases', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('product_id');
                $table->unsignedTinyInteger('position')->default(0);
                $table->string('label', 60)->default('Early bird');
                $table->decimal('price', 12, 2);
                // Ends at this moment (UTC), after the first so many sold, or at whichever comes first.
                $table->dateTime('until')->nullable();
                $table->unsignedInteger('first')->nullable();
                $table->timestamps();

                $table->unique(['product_id', 'position']);
                $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
            });
        }
        if (! Schema::hasColumn('products', 'price_phases')) {
            return;
        }
        foreach (DB::table('products')->whereNotNull('price_phases')->orderBy('id')->get(['id', 'price_phases']) as $product) {
            $this->convert($product);
        }
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('price_phases'));
    }

    /** One product's phases as rows (as stored: label, price, until in UTC, first). */
    public function convert(object $product): void
    {
        $phases = json_decode((string) $product->price_phases, true);
        $now = now();
        // Again after a stop halfway: its phases once.
        DB::table('product_price_phases')->where('product_id', $product->id)->delete();
        foreach (array_values(array_filter(is_array($phases) ? $phases : [], fn ($p) => is_array($p) && is_numeric($p['price'] ?? null))) as $position => $phase) {
            DB::table('product_price_phases')->insert([
                'product_id' => $product->id,
                'position' => $position,
                'label' => mb_substr(trim((string) ($phase['label'] ?? '')) ?: 'Early bird', 0, 60),
                'price' => round((float) $phase['price'], 2),
                'until' => empty($phase['until']) ? null : Carbon::parse((string) $phase['until'], 'UTC')->utc()->format('Y-m-d H:i:s'),
                'first' => (int) ($phase['first'] ?? 0) > 0 ? (int) $phase['first'] : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'price_phases')) {
            return;
        }
        Schema::table('products', fn (Blueprint $table) => $table->json('price_phases')->nullable()->after('price'));
        foreach (DB::table('product_price_phases')->orderBy('product_id')->orderBy('position')->get()->groupBy('product_id') as $productId => $rows) {
            DB::table('products')->where('id', $productId)->update(['price_phases' => json_encode($rows->map(fn ($r) => [
                'label' => $r->label,
                'price' => (float) $r->price,
                'until' => $r->until ? Carbon::parse($r->until, 'UTC')->format('Y-m-d\TH:i:s\Z') : null,
                'first' => $r->first === null ? null : (int) $r->first,
            ])->values()->all(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        }
        Schema::dropIfExists('product_price_phases');
    }
};
