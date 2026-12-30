<?php

namespace Iquesters\Commerce\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Iquesters\Foundation\System\Traits\HasMetas;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Commerce\Support\CommerceActivity;
use Iquesters\Commerce\Support\PhasePrices;
use Iquesters\Commerce\Support\PricePhase;
use Iquesters\Foundation\Support\Uid;

/**
 * Something an organisation sells: a membership, an event ticket, a bundle of
 * products, merchandise, a donation… Its price, discounts, validity, sale
 * window and stock come from here.
 *
 * @property string $uid
 * @property string $name
 * @property string $type
 * @property string $price
 * @property string $currency
 */
class Product extends Model
{
    use HasMetas;

    public const TYPES = ['membership', 'ticket', 'bundle', 'merchandise', 'donation', 'other'];

    /** Each type's icon (Font Awesome) where a product is shown; another type: box. */
    public const ICONS = ['membership' => 'id-card', 'ticket' => 'ticket', 'bundle' => 'layer-group', 'merchandise' => 'shirt', 'donation' => 'hand-holding-heart'];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const KIND_VIRTUAL = 'virtual';

    public const KIND_PHYSICAL = 'physical';

    public const VISIBILITY_PUBLIC = 'public';

    /** Only admins add it (e.g. crew, invited guests). */
    public const VISIBILITY_PRIVATE = 'private';

    public const VALIDITY_NONE = 'none';

    public const VALIDITY_FIXED = 'fixed';

    public const VALIDITY_DURATION = 'duration';

    public const VALID_UNITS = ['days', 'months', 'years'];

    protected $table = 'products';

    protected $fillable = [
        'uid', 'name', 'type', 'kind', 'visibility', 'description', 'price', 'price_phases', 'currency',
        'validity', 'valid_from', 'valid_until', 'valid_for', 'valid_unit',
        'sale_from', 'sale_until', 'track_stock', 'stock_quantity', 'stock_reserved',
        'custom_amount', 'min_amount', 'max_amount', 'ref_type', 'ref_id',
        'sku', 'organisation_id', 'status', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'min_amount' => 'decimal:2',
        'max_amount' => 'decimal:2',
        'valid_from' => 'date',
        'valid_until' => 'date',
        'sale_from' => 'datetime',
        'sale_until' => 'datetime',
        'track_stock' => 'boolean',
        'custom_amount' => 'boolean',
        'stock_quantity' => 'integer',
        'stock_reserved' => 'integer',
        'valid_for' => 'integer',
    ];

    /** Its phases come with it (one query for a whole list): prices are read everywhere. */
    protected $with = ['phases'];

    /** @var list<array<string, mixed>>|null set with price_phases, saved with the product */
    private ?array $pendingPhases = null;

    protected static function booted(): void
    {
        static::creating(function (self $product) {
            $product->uid ??= Uid::make();
            $product->status ??= self::STATUS_ACTIVE;
        });
        static::saved(fn (self $product) => $product->savePhases());
        static::deleted(CommerceActivity::deleted(...));
    }

    /** Its prices before its own price, in order (product_price_phases; no JSON column). */
    public function phases(): HasMany
    {
        return $this->hasMany(ProductPricePhase::class)->orderBy('position');
    }

    /** As stored before: [{label, price, until, first}], or null without any. */
    public function getPricePhasesAttribute(): ?array
    {
        if ($this->pendingPhases !== null) {
            return $this->pendingPhases ?: null;
        }
        $rows = $this->exists ? $this->phases->map(fn (ProductPricePhase $phase) => $phase->toRow())->all() : [];

        return $rows ?: null;
    }

    /** Replaces its phases (null or []: none). */
    public function setPricePhasesAttribute(?array $phases): void
    {
        $this->pendingPhases = array_values(array_filter(array_map(fn ($row) => PricePhase::fromArray($row)?->toArray(), (array) $phases)));
    }

    private function savePhases(): void
    {
        if ($this->pendingPhases === null) {
            return;
        }
        $phases = $this->pendingPhases;
        $this->pendingPhases = null;
        $this->phases()->delete();
        foreach ($phases as $position => $phase) {
            $this->phases()->create(['position' => $position, 'label' => $phase['label'], 'price' => $phase['price'],
                'until' => $phase['until'] ? Carbon::parse($phase['until'], 'UTC') : null, 'first' => $phase['first']]);
        }
        $this->unsetRelation('phases');
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function metas(): HasMany
    {
        return $this->hasMany(ProductMeta::class, 'ref_parent');
    }

    public function discounts(): HasMany
    {
        return $this->hasMany(ProductDiscount::class);
    }

    /** A bundle's items (other products, each with its price in the bundle). */
    public function bundleItems(): HasMany
    {
        return $this->hasMany(ProductBundleItem::class, 'bundle_id')->orderBy('sort')->orderBy('id');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isBundle(): bool
    {
        return $this->type === 'bundle';
    }

    public function isPrivate(): bool
    {
        return $this->visibility === self::VISIBILITY_PRIVATE;
    }

    /** Active and inside its sale window. */
    public function isOnSale(?CarbonInterface $at = null): bool
    {
        $at ??= now();

        return $this->isActive()
            && (! $this->sale_from || $this->sale_from->lte($at))
            && (! $this->sale_until || $this->sale_until->gte($at));
    }

    /**
     * The prices it has before its own (e.g. early bird), in order. A product
     * whose buyer chooses the amount has none; a bundle's are its items'.
     *
     * @return array<int, PricePhase>
     */
    public function pricePhases(): array
    {
        return $this->custom_amount || $this->isBundle()
            ? []
            : array_values(array_filter(array_map(PricePhase::fromArray(...), (array) $this->price_phases)));
    }

    /** What one costs now: its early-bird price while that lasts (a bundle: less what its items are down by). */
    public function priceNow(): float
    {
        $prices = new PhasePrices;
        $off = $this->isBundle()
            ? $this->bundleItems->filter(fn ($item) => $item->product)->sum(fn ($item) => collect($prices->take($item->product, max(1, (int) $item->quantity)))
                ->sum(fn ($part) => $part['quantity'] * min((float) $item->price_in_bundle, $part['off'])))
            : $prices->take($this, 1)[0]['off'];

        return round((float) $this->price - $off, 2);
    }

    /** The phase it is in now (e.g. early bird), if any. */
    public function phaseNow(): ?PricePhase
    {
        return collect($this->pricePhases())->first(fn (PricePhase $phase) => $phase->left($phase->first === null ? 0 : $this->soldAt($phase)) !== 0);
    }

    /** How many were sold at a phase's price (orders not cancelled; an order being changed doesn't count). */
    public function soldAt(PricePhase $phase, ?Order $except = null, bool $lock = false): int
    {
        // A join, not a sub-query: with $lock (inside the order's transaction, the product row
        // locked) both tables are read as committed now, not as this transaction first saw them,
        // so two buyers can't both take the last price (MySQL locks no rows read in a sub-query).
        return (int) OrderLine::query()
            ->join('orders', 'orders.id', '=', 'order_lines.order_id')
            ->where('order_lines.product_id', $this->id)
            ->where('order_lines.price_phase', $phase->label)
            ->where('orders.status', '!=', Order::STATUS_CANCELLED)
            ->when($except, fn ($q) => $q->where('orders.id', '!=', $except->id))
            ->when($lock, fn ($q) => $q->sharedLock())
            ->sum('order_lines.quantity');
    }

    /** For people, while a price lasts: "Early bird until 20 Dec 2026, 11:59 PM, then ₹600"; null at its own price. */
    public function phaseText(): ?string
    {
        $phase = $this->phaseNow();

        return $phase ? "{$phase->label} {$phase->endsText()}, then ".$this->formatAmount($this->priceAfter($phase)) : null;
    }

    private function priceAfter(PricePhase $phase): float
    {
        $phases = array_map(fn (PricePhase $p) => $p->toArray(), $this->pricePhases());
        $next = array_search($phase->toArray(), $phases, true) + 1;

        return (float) ($phases[$next]['price'] ?? $this->price);
    }

    /** How many can still be sold (null: no limit). */
    public function stockLeft(): ?int
    {
        return $this->track_stock ? max(0, (int) $this->stock_quantity - (int) $this->stock_reserved) : null;
    }

    /**
     * The dates a purchase made now (or paid at $at) is valid for.
     *
     * @return array{0: ?CarbonInterface, 1: ?CarbonInterface}
     */
    public function validityFor(?CarbonInterface $at = null): array
    {
        $at ??= now();

        return match ($this->validity) {
            self::VALIDITY_FIXED => [$this->valid_from, $this->valid_until],
            self::VALIDITY_DURATION => $this->valid_for
                ? [$at->copy()->startOfDay(), match ($this->valid_unit) {
                    'days' => $at->copy()->addDays($this->valid_for),
                    'years' => $at->copy()->addYears($this->valid_for),
                    default => $at->copy()->addMonths($this->valid_for),
                }]
                : [null, null],
            default => [null, null],
        };
    }

    /**
     * How long it is valid, in words for buyers: "valid 1 Jan 2027 – 31 Dec 2027",
     * "valid until 31 Dec 2027", "valid for 1 year from payment"; null when it has no validity.
     */
    public function validityText(): ?string
    {
        if ($this->validity === self::VALIDITY_FIXED) {
            $from = \Iquesters\Foundation\Support\LocalTime::date($this->valid_from) ?: null;
            $until = \Iquesters\Foundation\Support\LocalTime::date($this->valid_until) ?: null;

            return match (true) {
                $from && $until => "valid {$from} – {$until}",
                (bool) $until => "valid until {$until}",
                (bool) $from => "valid from {$from}",
                default => null,
            };
        }
        if ($this->validity === self::VALIDITY_DURATION && $this->valid_for) {
            $unit = match ($this->valid_unit) {
                'days' => 'day',
                'years' => 'year',
                default => 'month',
            };

            return 'valid for '.$this->valid_for.' '.$unit.($this->valid_for === 1 ? '' : 's').' from payment';
        }

        return null;
    }

    /** A donation product's setting: offered (optional amount) before every paid checkout of its organisation. */
    public const META_OFFER_WITH_EVERY_ORDER = 'offer_with_every_order';

    /**
     * What a buyer may pay when they choose the amount (e.g. a donation): at
     * least its minimum (₹1 when none is set) and at most its maximum, if any.
     *
     * @return array{min: float, max: ?float}
     */
    public function amountLimits(): array
    {
        $min = $this->min_amount !== null && (float) $this->min_amount > 0 ? (float) $this->min_amount : 1.0;
        $max = $this->max_amount !== null && (float) $this->max_amount > 0 ? max($min, (float) $this->max_amount) : null;

        return ['min' => $min, 'max' => $max];
    }

    /** The limits in words, e.g. "₹1 or more", "₹100 to ₹5,000". */
    public function amountLimitsText(): string
    {
        ['min' => $min, 'max' => $max] = $this->amountLimits();
        $money = fn (float $v) => $this->formatAmount($v);

        return $max !== null ? $money($min).' to '.$money($max) : $money($min).' or more';
    }

    /** A donation's suggested amounts (e.g. "500, 1000, 2000"), its highlighted one and its appeal. */
    public const META_DONATION_AMOUNTS = 'donation_amounts';

    public const META_DONATION_HIGHLIGHT = 'donation_highlight';

    public const META_DONATION_MESSAGE = 'donation_message';

    /** At most this many suggested amounts (a row of buttons). */
    public const MAX_SUGGESTED_AMOUNTS = 6;

    /**
     * Amounts typed as "500, 1,000, 2000" or "1,00,000 2,00,000": the numbers
     * above 0 (a comma inside a number groups its digits), sorted, each once.
     *
     * @return array<int, float>
     */
    public static function parseAmounts(?string $text): array
    {
        $amounts = [];
        preg_match_all('/\d{1,3}(?:,\d{2,3})+(?!\d)(?:\.\d+)?|\d+(?:\.\d+)?/', (string) $text, $found);
        foreach ($found[0] as $number) {
            $value = (float) str_replace(',', '', $number);
            if ($value > 0) {
                $amounts[] = round($value, 2);
            }
        }
        $amounts = array_values(array_unique($amounts, SORT_REGULAR));
        sort($amounts);

        return $amounts;
    }

    /**
     * The amounts suggested to a buyer who chooses the amount (e.g. a donation's
     * ₹500 · ₹1,000 · ₹2,000): those set on the product, within its limits.
     *
     * @return array<int, float>
     */
    public function suggestedAmounts(): array
    {
        if (! $this->custom_amount) {
            return [];
        }
        ['min' => $min, 'max' => $max] = $this->amountLimits();

        return array_values(array_filter(
            self::parseAmounts($this->getMetaValue(self::META_DONATION_AMOUNTS)),
            fn (float $a) => $a >= $min && ($max === null || $a <= $max),
        ));
    }

    /** The suggested amount to highlight (marked "Suggested"): the one chosen, else the middle one. */
    public function highlightedAmount(): ?float
    {
        $suggested = $this->suggestedAmounts();
        $value = $this->getMetaValue(self::META_DONATION_HIGHLIGHT);
        if (is_numeric($value) && in_array(round((float) $value, 2), $suggested, true)) {
            return round((float) $value, 2);
        }

        // None chosen (or no longer one of the amounts): the middle one is suggested, so the
        // buttons always point people somewhere (₹500 · ₹1,000 · ₹2,000 → ₹1,000).
        return $suggested ? $suggested[intdiv(count($suggested) - 1, 2)] : null;
    }

    /** The appeal shown with a donation (e.g. "Your gift funds scholarships…"), if set. */
    public function donationMessage(): ?string
    {
        $text = trim((string) $this->getMetaValue(self::META_DONATION_MESSAGE));

        return $text !== '' ? $text : null;
    }

    /** An amount in the product's currency, e.g. "₹1,000", "USD 12.50". */
    public function formatAmount(float $value): string
    {
        $symbol = strtoupper((string) ($this->currency ?: 'INR')) === 'INR' ? '₹' : strtoupper((string) $this->currency).' ';

        return $symbol.rtrim(rtrim(number_format($value, 2), '0'), '.');
    }

    public function offeredWithEveryOrder(): bool
    {
        return $this->type === 'donation' && $this->getMetaValue(self::META_OFFER_WITH_EVERY_ORDER) === '1';
    }

    /**
     * The organisation's donation to offer at every paid checkout (its setting
     * "Offer with every paid order"), if it has one active and on sale.
     */
    public static function donationForEveryOrder(int $organisationId): ?self
    {
        return self::query()
            ->where('organisation_id', $organisationId)
            ->where('type', 'donation')
            ->where('status', self::STATUS_ACTIVE)
            ->where('visibility', self::VISIBILITY_PUBLIC)
            ->whereHas('metas', fn ($q) => $q->where('meta_key', self::META_OFFER_WITH_EVERY_ORDER)->where('meta_value', '1'))
            ->orderBy('id')
            ->get()
            ->first(fn (self $p) => $p->isOnSale());
    }
}
