<?php

namespace Iquesters\Commerce\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Collection;
use Iquesters\Foundation\Support\Deploying;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Organisation\Models\Organisation;

/**
 * An order: what someone buys from an organisation (lines), its total and
 * where its payment is. Paying it is the payment module's job; when it
 * becomes paid, commerce fires OrderPaid and other modules react.
 */
class Order extends Model
{
    public const STATUS_AWAITING_PAYMENT = 'awaiting_payment';

    /** Proof of payment sent; an admin checks it. */
    public const STATUS_UNDER_REVIEW = 'under_review';

    public const STATUS_PAID = 'paid';

    /** The payment wasn't accepted; the buyer may send proof again. */
    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [self::STATUS_AWAITING_PAYMENT, self::STATUS_UNDER_REVIEW, self::STATUS_PAID, self::STATUS_REJECTED, self::STATUS_CANCELLED];

    public const LABELS = [
        self::STATUS_AWAITING_PAYMENT => 'Awaiting payment',
        self::STATUS_UNDER_REVIEW => 'Payment under review',
        self::STATUS_PAID => 'Paid',
        self::STATUS_REJECTED => 'Payment rejected',
        self::STATUS_CANCELLED => 'Cancelled',
    ];

    /** Each status's badge: a variant of user-interface's badge component. */
    public const TONES = [
        self::STATUS_AWAITING_PAYMENT => 'waiting',
        self::STATUS_UNDER_REVIEW => 'waiting',
        self::STATUS_PAID => 'approved',
        self::STATUS_REJECTED => 'cancel',
        self::STATUS_CANCELLED => 'cancel',
    ];

    /** Allowed moves. */
    public const MOVES = [
        self::STATUS_AWAITING_PAYMENT => [self::STATUS_UNDER_REVIEW, self::STATUS_PAID, self::STATUS_CANCELLED],
        self::STATUS_UNDER_REVIEW => [self::STATUS_PAID, self::STATUS_REJECTED, self::STATUS_CANCELLED],
        self::STATUS_REJECTED => [self::STATUS_UNDER_REVIEW, self::STATUS_PAID, self::STATUS_CANCELLED],
        self::STATUS_PAID => [],
        self::STATUS_CANCELLED => [],
    ];

    protected $table = 'orders';

    protected $fillable = [
        'uid', 'organisation_id', 'reference', 'user_id', 'buyer_name', 'buyer_email', 'buyer_phone',
        'status', 'subtotal', 'discount_total', 'discount_code', 'total', 'currency', 'source', 'ref_type', 'ref_id',
        'notes', 'paid_at', 'payment_started_at', 'pay_by', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'subtotal' => 'decimal:2',
        'discount_total' => 'decimal:2',
        'total' => 'decimal:2',
        'paid_at' => 'datetime',
        'payment_started_at' => 'datetime',
        'pay_by' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $order) {
            $order->uid ??= Uid::make();
            $order->status ??= self::STATUS_AWAITING_PAYMENT;
        });
    }

    /**
     * The lines for showing to people: the same item at the same price once,
     * with its count ("2 × Membership 2027"). The order keeps a line per person.
     *
     * @return Collection<int, array{description: string, quantity: int, total: float, full: float}>
     */
    public function groupedLines(): Collection
    {
        return $this->lines
            ->groupBy(fn ($l) => implode('|', [$l->product_id, $l->description, (float) $l->unit_price, round((float) $l->line_total / max(1, (int) $l->quantity), 2)]))
            ->map(fn ($lines) => [
                'description' => (string) $lines->first()->description,
                'quantity' => (int) $lines->sum('quantity'),
                'total' => round((float) $lines->sum(fn ($l) => (float) $l->line_total), 2),
                // Before any discount (e.g. a membership included in a bundle: ₹600 → ₹0).
                'full' => round((float) $lines->sum(fn ($l) => (float) $l->unit_price * (int) $l->quantity), 2),
            ])
            ->values();
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class)->orderBy('sort')->orderBy('id');
    }

    /** @return array<int, int> product id => how many it holds (order_reservations; given back if it's cancelled) */
    public function reserved(): array
    {
        return OrderReservation::query()->where('order_id', $this->id)->orderBy('id')->pluck('quantity', 'product_id')->map(fn ($q) => (int) $q)->all();
    }

    /** The uses of its discount code (one per item it came off). */
    public function redemptions(): MorphMany
    {
        return $this->morphMany(ProductDiscountRedemption::class, 'subject');
    }

    /** Nothing to pay because of a code: a free pass. */
    public function isComplimentary(): bool
    {
        return $this->discount_code !== null && (float) $this->total <= 0;
    }

    public function histories(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->orderBy('id');
    }

    public function statusLabel(): string
    {
        return self::LABELS[$this->status] ?? ucfirst((string) $this->status);
    }

    public function canMoveTo(string $status): bool
    {
        return in_array($status, self::MOVES[$this->status] ?? [], true);
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_PAID;
    }

    /** The payer went on to pay ("Continue to payment"): its lines and total stay as they are. */
    public function paymentStarted(): bool
    {
        return $this->payment_started_at !== null || $this->status !== self::STATUS_AWAITING_PAYMENT;
    }

    /** Its lines can still change: waiting for payment, and the payer hasn't gone on to pay. */
    public function isChangeable(): bool
    {
        return $this->status === self::STATUS_AWAITING_PAYMENT && $this->payment_started_at === null;
    }

    /** Waiting for (more) payment: the buyer can still pay or send proof. */
    public function isPayable(): bool
    {
        return in_array($this->status, [self::STATUS_AWAITING_PAYMENT, self::STATUS_REJECTED], true) && ! $this->timeUp();
    }

    /** Its time to pay (pay_by, set by the module that sells) ran out while it waits for payment. */
    public function timeUp(): bool
    {
        return $this->pay_by !== null && $this->pay_by->lt(Deploying::clock())
            && in_array($this->status, [self::STATUS_AWAITING_PAYMENT, self::STATUS_REJECTED], true);
    }

    /** Cancelled because its time to pay ran out (cancelled at or after pay_by). */
    public function ranOutOfTime(): bool
    {
        return $this->status === self::STATUS_CANCELLED && $this->pay_by !== null
            && $this->updated_at !== null && $this->updated_at->gte($this->pay_by);
    }

    /** Why it can't be paid now (isPayable() is false), for the payer. */
    public function notPayableReason(): string
    {
        return match (true) {
            $this->isPaid() => 'This order is already paid.',
            $this->timeUp(), $this->ranOutOfTime() => "Time's up! This was held for you, but the payment didn't come through in time, so it's been released. "
                ."Try again while there's room, or if you already paid, send the organisers your reference {$this->reference}.",
            default => 'This order is '.strtolower($this->statusLabel()).'.',
        };
    }
}
