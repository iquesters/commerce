<?php

namespace Iquesters\Commerce\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Iquesters\Commerce\Support\PricePhase;

/** One price a product has for a while before its own (e.g. early bird), in its order. */
class ProductPricePhase extends Model
{
    protected $table = 'product_price_phases';

    protected $fillable = ['product_id', 'position', 'label', 'price', 'until', 'first'];

    protected $casts = ['position' => 'integer', 'price' => 'float', 'until' => 'datetime', 'first' => 'integer'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** As stored before (and as forms and PricePhase take it): label, price, until (UTC, Z), first. */
    public function toRow(): array
    {
        return ['label' => (string) $this->label, 'price' => (float) $this->price, 'until' => $this->until?->copy()->utc()->format('Y-m-d\TH:i:s\Z'), 'first' => $this->first];
    }

    public function toPhase(): ?PricePhase
    {
        return PricePhase::fromArray($this->toRow());
    }
}
