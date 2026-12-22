<?php

namespace Iquesters\Commerce\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\Uid;

/**
 * One line of an order. Prices are copied when the order is made (per unit:
 * the product's own price, the discount, the price paid), so later price
 * changes don't change it. A bundle becomes one line per item (bundle_id).
 *
 * What the module selling it notes (meta) is read and written as an array, as before (every value
 * is text now: true is "1"), but kept without JSON (team rule): the early-bird step and the code are columns (price_phase,
 * discount_code), the stock the order holds order_reservations ("_reserved", given on its first
 * line), the rest order_line_metas.
 */
class OrderLine extends Model
{
    /** Its notes come with it (one query for a whole list). */
    protected $with = ['metas'];

    /** @var array{metas: array<string, string>, reserved: ?array<int, int>}|null set with meta, saved with the line */
    private ?array $pendingMeta = null;

    protected $table = 'order_lines';

    protected $fillable = [
        'uid', 'order_id', 'product_id', 'bundle_id', 'product_type', 'description', 'quantity',
        'unit_price', 'discount', 'price', 'line_total', 'price_phase', 'discount_code', 'valid_from', 'valid_until', 'meta', 'sort',
    ];

    protected $casts = [
        'unit_price' => 'decimal:2',
        'discount' => 'decimal:2',
        'price' => 'decimal:2',
        'line_total' => 'decimal:2',
        'valid_from' => 'date',
        'valid_until' => 'date',
        'quantity' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (self $line) => $line->uid ??= Uid::make());
        static::saved(fn (self $line) => $line->saveMeta());
    }

    public function metas(): HasMany
    {
        return $this->hasMany(OrderLineMeta::class, 'ref_parent');
    }

    /** Its notes as an array (null without any): the metas, price_phase, code. */
    public function getMetaAttribute(): ?array
    {
        $meta = $this->exists ? Arr::undot($this->metas->where('status', 'active')->pluck('meta_value', 'meta_key')->all()) : [];
        if (($phase = $this->getAttributeFromArray('price_phase')) !== null) {
            $meta['price_phase'] = $phase;
        }
        if (($code = $this->getAttributeFromArray('discount_code')) !== null) {
            $meta['code'] = $code;
        }

        return $meta === [] ? null : $meta;
    }

    /** Replaces its notes (null: none). "_reserved" (product id => how many) is the order's stock. */
    public function setMetaAttribute(?array $meta): void
    {
        $meta ??= [];
        $this->attributes['price_phase'] = is_scalar($meta['price_phase'] ?? null) && $meta['price_phase'] !== '' ? (string) $meta['price_phase'] : null;
        $this->attributes['discount_code'] = is_scalar($meta['code'] ?? null) && $meta['code'] !== '' ? (string) $meta['code'] : null;
        $rows = [];
        foreach (Arr::dot(array_diff_key($meta, array_flip(['price_phase', 'code', '_reserved']))) as $key => $value) {
            if ($value !== null && $value !== [] && ! is_object($value)) {
                $rows[(string) $key] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            }
        }
        $this->pendingMeta = ['metas' => $rows, 'reserved' => array_key_exists('_reserved', $meta) ? (array) $meta['_reserved'] : null];
    }

    private function saveMeta(): void
    {
        if ($this->pendingMeta === null) {
            return;
        }
        ['metas' => $rows, 'reserved' => $reserved] = $this->pendingMeta;
        $this->pendingMeta = null;
        $this->metas()->delete();
        $now = now();
        if ($rows) {
            OrderLineMeta::query()->insert(array_map(fn ($key, $value) => [
                'ref_parent' => $this->id, 'meta_key' => $key, 'meta_value' => $value, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now, 'created_by' => Author::current(), 'updated_by' => Author::current(),
            ], array_keys($rows), $rows));
        }
        if ($reserved !== null) {
            OrderReservation::query()->where('order_id', $this->order_id)->delete();
            foreach ($reserved as $productId => $quantity) {
                if ((int) $quantity > 0) {
                    OrderReservation::query()->create(['order_id' => $this->order_id, 'product_id' => (int) $productId, 'quantity' => (int) $quantity]);
                }
            }
        }
        $this->unsetRelation('metas');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function bundle(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'bundle_id');
    }
}
