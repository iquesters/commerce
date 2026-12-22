<?php

namespace Iquesters\Commerce\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Commerce\Support\CommerceActivity;
use Iquesters\Foundation\Support\Uid;

/**
 * A discount: on one product, on every product of a type, on everything one
 * record sells (ref_type / ref_id, e.g. an event's tickets), or on all of an
 * organisation's products. Applied automatically, or with a coupon code.
 *
 * @property string $kind percent | fixed
 * @property string $value
 * @property ?string $code
 */
class ProductDiscount extends Model
{
    public const KIND_PERCENT = 'percent';

    public const KIND_FIXED = 'fixed';

    protected $table = 'product_discounts';

    protected $fillable = [
        'uid',
        'organisation_id',
        'product_id',
        'product_type',
        'ref_type',
        'ref_id',
        'name',
        'kind',
        'value',
        'code',
        'valid_from',
        'valid_until',
        'max_uses',
        'max_uses_per_user',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'value' => 'decimal:2',
        'valid_from' => 'datetime',
        'valid_until' => 'datetime',
        'max_uses' => 'integer',
        'max_uses_per_user' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $discount) {
            $discount->uid ??= Uid::make();
        });
        static::saving(function (self $discount) {
            // Codes are matched without regard to case or spaces.
            $discount->code = self::normaliseCode($discount->code);
        });
        static::deleted(CommerceActivity::deleted(...));
    }

    public static function normaliseCode(?string $code): ?string
    {
        $code = strtoupper(preg_replace('/\s+/', '', (string) $code));

        return $code === '' ? null : $code;
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(ProductDiscountRedemption::class);
    }

    public function isCode(): bool
    {
        return $this->code !== null;
    }

    /** Active, and now is between its dates. */
    public function isRunning(): bool
    {
        return $this->status === 'active' && (! $this->valid_from || $this->valid_from->lte(now())) && ! $this->hasEnded();
    }

    public function hasEnded(): bool
    {
        return $this->valid_until !== null && $this->valid_until->lt(now());
    }

    /** Everything off: a free pass. */
    public function isFree(): bool
    {
        return $this->kind === self::KIND_PERCENT && (float) $this->value >= 100;
    }

    /** Is it for this product? Never for an amount the buyer chooses, nor a donation. */
    public function fits(Product $product): bool
    {
        return ! $product->custom_amount
            && $product->type !== 'donation'
            && ($this->organisation_id === null || (int) $this->organisation_id === (int) $product->organisation_id)
            && ($this->product_id === null || (int) $this->product_id === (int) $product->id)
            && ($this->product_id !== null || $this->product_type === null || $this->product_type === $product->type)
            && ($this->ref_type === null || ($this->ref_type === $product->ref_type && (int) $this->ref_id === (int) $product->ref_id));
    }

    /** The amount taken off a price (never more than the price). */
    public function amountOff(string|float $price): float
    {
        $price = (float) $price;
        $off = $this->kind === self::KIND_PERCENT
            ? round($price * (float) $this->value / 100, 2)
            : (float) $this->value;

        return min($price, max(0, $off));
    }

    /** "20% off" / "₹500 off" style wording for people. */
    public function describe(string $currency = 'INR'): string
    {
        return $this->kind === self::KIND_PERCENT
            ? rtrim(rtrim(number_format((float) $this->value, 2), '0'), '.').'% off'
            : $currency.' '.number_format((float) $this->value, 2).' off';
    }
}
