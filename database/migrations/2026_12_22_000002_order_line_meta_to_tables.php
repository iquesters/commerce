<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Database\SchemaHardening;
use Iquesters\Foundation\Support\Author;

/**
 * No JSON in order lines (team rule: entity tables have normal columns only, a list its own
 * table, what other modules add in metas). order_lines.meta becomes:
 *
 * - columns for what commerce itself writes: price_phase (the early-bird step it was sold at),
 *   discount_code (the code that took money off it);
 * - order_reservations: the stock an order holds (was "_reserved" on its first line);
 * - order_line_metas: what the module selling it notes (event: the person, meal, ticket…;
 *   payment: the donor…), keys with dots for nested values (member_details.summary).
 *
 * Every line is converted; down() puts the JSON back.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('order_line_metas')) {
            Schema::create('order_line_metas', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('ref_parent');
                $table->string('meta_key', 191);
                $table->text('meta_value')->nullable();
                $table->string('status', 16)->default('active');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();

                $table->unique(['ref_parent', 'meta_key']);
                $table->index('meta_key');
                $table->foreign('ref_parent')->references('id')->on('order_lines')->cascadeOnDelete();
            });
        }
        if (! Schema::hasTable('order_reservations')) {
            Schema::create('order_reservations', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('order_id');
                $table->unsignedBigInteger('product_id');
                $table->unsignedInteger('quantity');
                $table->timestamps();

                $table->unique(['order_id', 'product_id']);
                $table->index('product_id');
                $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            });
        }
        if (! Schema::hasColumn('order_lines', 'meta')) {
            return;
        }
        SchemaHardening::addColumns('order_lines', function (Blueprint $table) {
            $table->string('price_phase', 60)->nullable()->after('line_total');
            $table->string('discount_code', 40)->nullable()->after('price_phase');
        });
        DB::table('order_lines')->whereNotNull('meta')->orderBy('id')->chunkById(500, function ($lines) {
            foreach ($lines as $line) {
                $this->convert($line);
            }
        });
        Schema::table('order_lines', fn (Blueprint $table) => $table->dropColumn('meta'));
    }

    /** One line's meta as columns, reservations and metas. */
    public function convert(object $line): void
    {
        $meta = json_decode((string) $line->meta, true);
        if (! is_array($meta)) {
            return;
        }
        $now = now();
        DB::table('order_lines')->where('id', $line->id)->update([
            'price_phase' => is_scalar($meta['price_phase'] ?? null) && $meta['price_phase'] !== '' ? mb_substr((string) $meta['price_phase'], 0, 60) : null,
            'discount_code' => is_scalar($meta['code'] ?? null) && $meta['code'] !== '' ? mb_substr((string) $meta['code'], 0, 40) : null,
        ]);
        foreach (is_array($meta['_reserved'] ?? null) ? $meta['_reserved'] : [] as $productId => $quantity) {
            if (is_numeric($productId) && (int) $quantity > 0) {
                DB::table('order_reservations')->updateOrInsert(
                    ['order_id' => $line->order_id, 'product_id' => (int) $productId],
                    ['quantity' => (int) $quantity, 'created_at' => $now, 'updated_at' => $now]
                );
            }
        }
        $rows = [];
        foreach (Arr::dot(array_diff_key($meta, array_flip(['price_phase', 'code', '_reserved']))) as $key => $value) {
            if ($value === null || $value === [] || is_object($value)) {
                continue;
            }
            $rows[] = [
                'ref_parent' => $line->id, 'meta_key' => mb_substr((string) $key, 0, 191),
                'meta_value' => is_bool($value) ? ($value ? '1' : '0') : (string) $value,
                'status' => 'active', 'created_at' => $now, 'updated_at' => $now, ...Author::system(),
            ];
        }
        // Again after a stop halfway: its metas once.
        DB::table('order_line_metas')->where('ref_parent', $line->id)->delete();
        if ($rows) {
            DB::table('order_line_metas')->insert($rows);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('order_lines', 'meta')) {
            return;
        }
        Schema::table('order_lines', fn (Blueprint $table) => $table->json('meta')->nullable()->after('valid_until'));
        $first = DB::table('order_lines')->selectRaw('min(id) as id, order_id')->groupBy('order_id')->pluck('id', 'order_id');
        DB::table('order_lines')->orderBy('id')->chunkById(500, function ($lines) use ($first) {
            foreach ($lines as $line) {
                $metas = DB::table('order_line_metas')->where('ref_parent', $line->id)->where('status', 'active')->pluck('meta_value', 'meta_key')->all();
                $meta = Arr::undot($metas)
                    + ($line->price_phase !== null ? ['price_phase' => $line->price_phase] : [])
                    + ($line->discount_code !== null ? ['code' => $line->discount_code] : []);
                if ((int) ($first[$line->order_id] ?? 0) === (int) $line->id
                    && ($reserved = DB::table('order_reservations')->where('order_id', $line->order_id)->pluck('quantity', 'product_id')->map(fn ($q) => (int) $q)->all())) {
                    $meta['_reserved'] = $reserved;
                }
                if ($meta !== []) {
                    DB::table('order_lines')->where('id', $line->id)->update(['meta' => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                }
            }
        });
        Schema::table('order_lines', fn (Blueprint $table) => $table->dropColumn(['price_phase', 'discount_code']));
        Schema::dropIfExists('order_reservations');
        Schema::dropIfExists('order_line_metas');
    }
};
