<?php

namespace Iquesters\Commerce\Services;

use Illuminate\Support\Facades\DB;
use Iquesters\Commerce\Enums\Module;
use Iquesters\Commerce\Events\OrderPaid;
use Iquesters\Commerce\Events\OrderStatusChanged;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\OrderLine;
use Iquesters\Commerce\Models\OrderStatusHistory;
use Iquesters\Commerce\Models\Product;
use Iquesters\Commerce\Models\ProductDiscount;
use Iquesters\Commerce\Support\CodeDiscount;
use Iquesters\Commerce\Support\OrderException;
use Iquesters\Commerce\Support\PhasePrices;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Organisation\Models\Organisation;

/**
 * Makes orders and moves them between statuses. It checks what can be bought
 * (active, on sale, public unless an admin adds it, stock, buyer-chosen amount
 * limits), turns a bundle into one line per item (own price, discount, price in
 * the bundle), takes a discount code off, copies the prices onto the lines, gives the order its reference
 * (e.g. TTV-MEET-0042) and holds the stock. Paying is the payment module's job;
 * it calls markUnderReview / markPaid / reject here.
 */
class OrderService
{
    use Loggable;

    /** How often making, changing or cancelling an order is tried when the database stops it (a deadlock). */
    private const TRIES = 3;

    public function __construct(private DiscountCodes $codes) {}

    /**
     * @param  array{name?: ?string, email?: ?string, phone?: ?string, user_id?: ?int}  $buyer
     * @param  array<int, array{product: Product|string|int, quantity?: int, amount?: float|string|null, meta?: array}>  $items
     * @param  array{prefix?: ?string, source?: ?string, ref_type?: ?string, ref_id?: ?int, admin?: bool, by?: ?int, notes?: ?string, code?: ?string}  $options  code: a discount code
     *
     * @throws OrderException
     */
    public function create(Organisation $organisation, array $buyer, array $items, array $options = []): Order
    {
        if ($items === []) {
            throw OrderException::for('items', 'Choose at least one item.');
        }
        $admin = (bool) ($options['admin'] ?? false);
        $by = $options['by'] ?? null;

        $productIds = $this->productIds($items);
        $order = DB::transaction(function () use ($organisation, $buyer, $items, $options, $admin, $by, $productIds) {
            $this->lockProducts($productIds);
            $code = $this->hasCode($options) ? $this->codes->open((int) $organisation->id, $options['code'], $buyer['user_id'] ?? null, lock: true) : null;
            [$lines, $reservations] = $this->buildLines($organisation, $items, $admin, $code, new PhasePrices(lock: true));
            $this->assertUsed($code);

            $this->reserve($reservations);

            [$subtotal, $discount, $total] = $this->totals($lines);

            $order = Order::create([
                'organisation_id' => $organisation->id,
                'reference' => $this->nextReference($organisation, $options['prefix'] ?? null),
                'user_id' => $buyer['user_id'] ?? null,
                'buyer_name' => $buyer['name'] ?? null,
                'buyer_email' => $buyer['email'] ?? null,
                'buyer_phone' => $buyer['phone'] ?? null,
                'status' => Order::STATUS_AWAITING_PAYMENT,
                'subtotal' => round($subtotal, 2),
                'discount_total' => round($discount, 2),
                'discount_code' => $code?->code(),
                'total' => round($total, 2),
                'currency' => $lines[0]['currency'] ?? 'INR',
                'source' => $options['source'] ?? null,
                'ref_type' => $options['ref_type'] ?? null,
                'ref_id' => $options['ref_id'] ?? null,
                'notes' => $options['notes'] ?? null,
                'created_by' => $by ?? Author::current(),
                'updated_by' => $by ?? Author::current(),
            ]);

            $this->saveLines($order, $lines, $reservations);
            if ($code) {
                $this->codes->redeem($order, $code);
            }

            $this->history($order, null, Order::STATUS_AWAITING_PAYMENT, $code?->message((string) $order->currency), $by);

            return $order;
        }, self::TRIES);

        static::logInfo('Order created', ['order' => $order->reference, 'total' => (string) $order->total, 'by' => $by]);

        // Nothing to pay (e.g. crew, children only): paid straight away.
        if ((float) $order->total <= 0) {
            return $this->markPaid($order, 'Nothing to pay', $by);
        }

        return $order->fresh('lines');
    }

    /**
     * What the items cost now, with a code: nothing is kept or held. A code that
     * can't be used doesn't stop it; "code" says why.
     *
     * @param  array{admin?: bool, code?: ?string, user_id?: ?int, order?: ?Order}  $options  order: the one being changed
     * @return array{lines: array<int, array>, subtotal: float, discount: float, total: float, code: ?array{code: string, ok: bool, amount: float, message: string}}
     *
     * @throws OrderException when an item can't be bought
     */
    public function quote(Organisation $organisation, array $items, array $options = []): array
    {
        $code = null;
        $refused = null;
        if ($this->hasCode($options)) {
            try {
                $code = $this->codes->open((int) $organisation->id, $options['code'], $options['user_id'] ?? null, for: $options['order'] ?? null);
            } catch (OrderException $e) {
                $refused = $e->getMessage();
            }
        }
        [$lines] = $this->buildLines($organisation, $items, (bool) ($options['admin'] ?? false), $code, new PhasePrices($options['order'] ?? null));
        [$subtotal, $discount, $total] = $this->totals($lines);

        return [
            'lines' => $lines,
            'subtotal' => round($subtotal, 2),
            'discount' => round($discount, 2),
            'total' => round($total, 2),
            'code' => $this->hasCode($options) ? [
                'code' => (string) ProductDiscount::normaliseCode($options['code']),
                'ok' => (bool) $code?->isUsed(),
                'amount' => $code?->amount() ?? 0.0,
                'message' => $refused ?? $code->message($lines[0]['currency'] ?? 'INR'),
            ] : null,
        ];
    }

    /**
     * The order's lines and the stock they hold, from the items (a bundle
     * becomes its items, each at its price in the bundle), with a code taken off.
     *
     * @return array{0: array<int, array>, 1: array<int, int>} [lines, product id => quantity to hold]
     */
    private function buildLines(Organisation $organisation, array $items, bool $admin, ?CodeDiscount $code, PhasePrices $prices): array
    {
        $lines = [];
        $reservations = [];
        $sort = 0;

        foreach ($this->singly($organisation, array_values($items)) as [$i, $item, $quantity]) {
            $product = $this->product($organisation, $item['product'] ?? null, "items.{$i}");
            $meta = (array) ($item['meta'] ?? []);
            $this->assertBuyable($product, $admin, "items.{$i}");

            if ($product->isBundle()) {
                $bundleItems = $product->bundleItems()->with('product')->get();
                if ($bundleItems->isEmpty()) {
                    throw OrderException::for("items.{$i}", "{$product->name} has no items.");
                }
                $reservations[$product->id] = ($reservations[$product->id] ?? 0) + $quantity;
                $drafts = [];
                foreach ($bundleItems as $bundleItem) {
                    $inner = $bundleItem->product;
                    if (! $inner) {
                        throw OrderException::for("items.{$i}", "An item of {$product->name} no longer exists.");
                    }
                    $count = $quantity * max(1, (int) $bundleItem->quantity);
                    $reservations[$inner->id] = ($reservations[$inner->id] ?? 0) + $count;
                    array_push($drafts, ...$this->atTodaysPrice($prices, $inner, $count, (float) $inner->price, (float) $bundleItem->price_in_bundle));
                }
                $meta += ['bundle' => $product->name];
            } else {
                $price = $product->custom_amount ? $this->customAmount($product, $item['amount'] ?? null, "items.{$i}") : (float) $product->price;
                $drafts = $this->atTodaysPrice($prices, $product, $quantity, $price, $price);
                $reservations[$product->id] = ($reservations[$product->id] ?? 0) + $quantity;
            }

            foreach ($code ? $code->apply($product, $quantity, $drafts) : $drafts as $draft) {
                $off = (float) ($draft['code_off'] ?? 0);
                $paid = $draft['price'] - $off;
                $lines[] = $this->line(
                    $draft['product'], $draft['quantity'], $draft['unit_price'], max(0, $draft['unit_price'] - $paid), $paid,
                    $meta + ($draft['phase'] ? ['price_phase' => $draft['phase']] : []) + ($off > 0 ? ['code' => $code->code()] : []), $sort++, $product->isBundle() ? (int) $product->id : null,
                ) + ['code_off' => $off];
            }
        }

        return [$lines, $reservations];
    }

    /**
     * The items as [index, item, quantity], a bundle with an early-bird product
     * inside one at a time: each of them may be at another price.
     *
     * @return array<int, array{0: int, 1: array, 2: int}>
     */
    private function singly(Organisation $organisation, array $items): array
    {
        $out = [];
        foreach ($items as $i => $item) {
            $quantity = max(1, (int) ($item['quantity'] ?? 1));
            $product = $quantity > 1 ? $this->product($organisation, $item['product'] ?? null, "items.{$i}") : null;
            $apart = $product?->isBundle() && $product->bundleItems->contains(fn ($b) => ($b->product?->pricePhases() ?? []) !== []);
            array_push($out, ...($apart ? array_fill(0, $quantity, [$i, $item, 1]) : [[$i, $item, $quantity]]));
        }

        return $out;
    }

    /**
     * So many of a product as draft lines at what they cost now: split where its
     * early-bird price runs out.
     *
     * @return array<int, array{product: Product, quantity: int, unit_price: float, price: float, phase: ?string}>
     */
    private function atTodaysPrice(PhasePrices $prices, Product $product, int $quantity, float $unitPrice, float $price): array
    {
        return array_map(fn (array $part) => [
            'product' => $product,
            'quantity' => $part['quantity'],
            // A phase dearer than the product's own price: that is the price, not a discount.
            'unit_price' => max($unitPrice, $unitPrice - $part['off']),
            'price' => max(0, $price - $part['off']),
            'phase' => $part['label'],
        ], $prices->take($product, $quantity));
    }

    /** The lines as built, saved; the first one keeps what the order holds, given back if it's cancelled. */
    private function saveLines(Order $order, array $lines, array $reservations): void
    {
        foreach ($lines as $index => $line) {
            unset($line['currency'], $line['code_off']);
            if ($index === 0) {
                $line['meta'] = array_merge((array) $line['meta'], ['_reserved' => $reservations]);
            }
            $order->lines()->create($line);
        }
    }

    private function hasCode(array $options): bool
    {
        return ProductDiscount::normaliseCode($options['code'] ?? null) !== null;
    }

    /** @throws OrderException when a code was given and came off nothing */
    private function assertUsed(?CodeDiscount $code): void
    {
        if ($code && ! $code->isUsed()) {
            throw OrderException::for('code', $code->message());
        }
    }

    /**
     * The code of an order being changed: the one given now ('' takes it off), else the
     * one it had if it still works (no reason to refuse the change when it doesn't).
     *
     * @throws OrderException when the one given now doesn't work
     */
    private function codeForChange(Order $order, array $options): ?CodeDiscount
    {
        $given = array_key_exists('code', $options);
        $code = $given ? $options['code'] : $order->discount_code;
        if (! $this->hasCode(['code' => $code])) {
            return null;
        }
        try {
            return $this->codes->open((int) $order->organisation_id, $code, $order->user_id ? (int) $order->user_id : null, lock: true);
        } catch (OrderException $e) {
            if ($given) {
                throw $e;
            }
            static::logInfo('Discount code no longer valid for a changed order', ['order' => $order->reference, 'code' => $code]);

            return null;
        }
    }

    /** @return array{0: float, 1: float, 2: float} [subtotal, discount, total] */
    private function totals(array $lines): array
    {
        return [
            array_sum(array_map(fn ($l) => $l['unit_price'] * $l['quantity'], $lines)),
            array_sum(array_map(fn ($l) => $l['discount'] * $l['quantity'], $lines)),
            array_sum(array_map(fn ($l) => $l['line_total'], $lines)),
        ];
    }

    /**
     * Change an order before it is paid: its lines become the items, at today's
     * prices; the stock it held is given back and the new lines' taken, all at
     * once (sold out: nothing changes). Only while it is changeable (waiting for
     * payment, the payer not yet gone on to pay). Same order: its number and
     * pay link stay. Nothing left to pay: paid straight away.
     *
     * @param  array{admin?: bool, by?: ?int, note?: ?string, code?: ?string}  $options  code: without it the order keeps its own
     *
     * @throws OrderException
     */
    public function change(Order $order, array $items, array $options = []): Order
    {
        if ($items === []) {
            throw OrderException::for('items', 'Choose at least one item.');
        }
        $admin = (bool) ($options['admin'] ?? false);
        $by = $options['by'] ?? null;

        // What it held, and what it will hold.
        $productIds = [...array_keys($order->reserved()), ...$this->productIds($items)];
        $order = DB::transaction(function () use ($order, $items, $admin, $by, $options, $productIds) {
            $this->lockProducts($productIds);
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! $order->isChangeable()) {
                throw OrderException::for('order', $order->paymentStarted() && $order->status === Order::STATUS_AWAITING_PAYMENT
                    ? 'Payment has started for this order: it can no longer be changed. Please contact the organisers.'
                    : "This order is {$order->statusLabel()}: it can't be changed.");
            }
            $organisation = $order->organisation;

            // What it held goes back first, so its own places count as free for the new lines.
            $this->release($order);
            $this->codes->release($order);
            $code = $this->codeForChange($order, $options);
            // Its own early-bird ones count as free for it.
            [$lines, $reservations] = $this->buildLines($organisation, $items, $admin, $code, new PhasePrices($order, lock: true));
            if (array_key_exists('code', $options)) {
                $this->assertUsed($code);
            }
            $code = $code?->isUsed() ? $code : null;
            $this->reserve($reservations);
            [$subtotal, $discount, $total] = $this->totals($lines);

            $before = (float) $order->total;
            $order->lines()->delete();
            $this->saveLines($order, $lines, $reservations);
            if ($code) {
                $this->codes->redeem($order, $code);
            }
            $order->update([
                'subtotal' => round($subtotal, 2),
                'discount_total' => round($discount, 2),
                'discount_code' => $code?->code(),
                'total' => round($total, 2),
                'currency' => $lines[0]['currency'] ?? $order->currency,
                'updated_by' => $by ?? Author::current(),
            ]);
            $money = fn ($v) => number_format((float) $v, 2);
            $note = trim('Changed: '.$money($before).' → '.$money($total).'. '.(string) ($options['note'] ?? '').($code ? ' '.$code->message((string) $order->currency) : ''));
            $this->history($order, $order->status, $order->status, $note, $by);

            return $order;
        }, self::TRIES);

        static::logInfo('Order changed', ['order' => $order->reference, 'total' => (string) $order->total, 'by' => $by]);

        if ((float) $order->total <= 0) {
            return $this->markPaid($order, 'Nothing to pay', $by);
        }

        return $order->fresh('lines');
    }

    /** The time to pay (null: none), set by the module that sells: after it the order can't be paid. */
    public function payBy(Order $order, ?\DateTimeInterface $until): Order
    {
        $order->forceFill(['pay_by' => $until])->save();

        return $order;
    }

    /** The payer goes on to pay ("Continue to payment"): from now on the order can't change. */
    public function startPayment(Order $order, ?int $by = null): Order
    {
        if ($order->payment_started_at === null && $order->status === Order::STATUS_AWAITING_PAYMENT) {
            $order->forceFill(['payment_started_at' => now(), 'updated_by' => $by ?? Author::current()])->save();
            $this->history($order, $order->status, $order->status, 'Payment started: the order can no longer be changed.', $by);
        }

        return $order->fresh();
    }

    /**
     * An admin lets the payer change the order again: only while no payment
     * details were sent (waiting for payment, not under review or rejected).
     *
     * @throws OrderException
     */
    public function unlockPayment(Order $order, ?int $by = null): Order
    {
        if ($order->status !== Order::STATUS_AWAITING_PAYMENT) {
            throw OrderException::for('order', "This order is {$order->statusLabel()}: payment details were sent, so it can't be unlocked.");
        }
        if ($order->payment_started_at !== null) {
            $order->forceFill(['payment_started_at' => null, 'updated_by' => $by ?? Author::current()])->save();
            $this->history($order, $order->status, $order->status, 'Unlocked for changes.', $by);
        }

        return $order->fresh();
    }

    /**
     * Making, changing and cancelling an order lock in the same order, so two at once can't wait
     * for each other: the products first (by id), then the order. (Counting an early-bird price's
     * sales reads the other orders of a product, with that product held.)
     *
     * @param  array<int, int|string>  $ids
     */
    private function lockProducts(array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids !== []) {
            Product::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->pluck('id');
        }
    }

    /**
     * The products the items are, and a bundle's items. Read before the transaction (what is
     * locked in it is then read as it is now); one that can't be found is refused by buildLines().
     *
     * @return array<int, int>
     */
    private function productIds(array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            $product = $item['product'] ?? null;
            $product = match (true) {
                $product instanceof Product => $product,
                is_int($product) => Product::query()->find($product),
                is_string($product) && $product !== '' => Product::query()->where('uid', $product)->first(),
                default => null,
            };
            if ($product) {
                array_push($ids, (int) $product->id, ...($product->isBundle() ? $product->bundleItems()->pluck('product_id')->map(fn ($id) => (int) $id)->all() : []));
            }
        }

        return $ids;
    }

    /** Give back the stock the order holds (kept on its first line). */
    private function release(Order $order): void
    {
        foreach ($order->reserved() as $productId => $quantity) {
            $product = Product::query()->whereKey($productId)->lockForUpdate()->first();
            if ($product && $product->track_stock) {
                $product->forceFill(['stock_reserved' => max(0, (int) $product->stock_reserved - (int) $quantity)])->save();
            }
        }
    }

    /** Proof of payment sent (the payment module). */
    public function markUnderReview(Order $order, ?string $note = null, ?int $by = null): Order
    {
        return $this->move($order, Order::STATUS_UNDER_REVIEW, $note, $by);
    }

    /**
     * Lock an order to mark it paid, in your own transaction. Paying writes dates on the lines of what
     * is valid for a time (e.g. a membership), and someone ordering such a product at an early-bird
     * price holds the product while they read those lines and then their orders. So these products come
     * first, then the order; the other way round the two wait for each other (a deadlock). Nothing is
     * written on other lines (e.g. tickets), so their products aren't held up.
     */
    public function lockToPay(Order $order): Order
    {
        $this->lockProducts($order->lines()->with('product')->get()
            ->filter(fn (OrderLine $line) => $line->product && $line->product->validity !== Product::VALIDITY_NONE)
            ->pluck('product_id')->unique()->all());

        return Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
    }

    /** Paid: the lines get their validity, and OrderPaid is fired once the change is saved. */
    public function markPaid(Order $order, ?string $note = null, ?int $by = null): Order
    {
        $from = null;
        $order = DB::transaction(function () use ($order, $note, $by, &$from) {
            $order = $this->lockToPay($order);
            $this->assertMove($order, Order::STATUS_PAID);
            $from = $order->status;
            $paidAt = now();
            foreach ($order->lines()->with('product')->get() as $line) {
                [$validFrom, $validUntil] = $line->product?->validityFor($paidAt) ?? [null, null];
                $line->update(['valid_from' => $validFrom, 'valid_until' => $validUntil]);
            }
            $order->update(['status' => Order::STATUS_PAID, 'paid_at' => $paidAt, 'updated_by' => $by ?? Author::SYSTEM]);
            $this->history($order, $from, Order::STATUS_PAID, $note, $by);

            return $order;
        }, self::TRIES);

        static::logInfo('Order paid', ['order' => $order->reference, 'by' => $by]);
        OrderStatusChanged::dispatch($order, $from, Order::STATUS_PAID, $note);
        OrderPaid::dispatch($order->fresh('lines'));

        return $order->fresh('lines');
    }

    /** The payment wasn't accepted; the buyer may send proof again. */
    public function reject(Order $order, string $reason, ?int $by = null): Order
    {
        return $this->move($order, Order::STATUS_REJECTED, $reason, $by);
    }

    /** Cancelled: the stock it held and the uses of its code are given back. */
    public function cancel(Order $order, ?string $reason = null, ?int $by = null): Order
    {
        return $this->end($order, $reason, $by);
    }

    /**
     * Cancel an order whose time to pay ran out. It is looked at again once it is locked: when
     * payment details came in the meantime, or it was paid, got a new time or has no limit any
     * more, it stays as it is.
     *
     * @return bool whether it was cancelled
     */
    public function expire(Order $order, ?string $reason = null, ?int $by = null): bool
    {
        return $this->end($order, $reason, $by, fn (Order $now) => $now->timeUp()) !== null;
    }

    /** @param  ?\Closure(Order): bool  $only  asked with the locked order; false: nothing happens (null is returned) */
    private function end(Order $order, ?string $reason, ?int $by, ?\Closure $only = null): ?Order
    {
        $productIds = array_keys($order->reserved());
        $order = DB::transaction(function () use ($order, $reason, $by, $productIds, $only) {
            $this->lockProducts($productIds);
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($only && ! $only($order)) {
                return null;
            }
            $this->assertMove($order, Order::STATUS_CANCELLED);
            $from = $order->status;
            $this->release($order);
            $this->codes->release($order);
            $order->update(['status' => Order::STATUS_CANCELLED, 'updated_by' => $by ?? Author::SYSTEM]);
            $this->history($order, $from, Order::STATUS_CANCELLED, $reason, $by);

            return $order;
        }, self::TRIES);
        if (! $order) {
            return null;
        }
        static::logInfo('Order cancelled', ['order' => $order->reference, 'by' => $by, 'time_ran_out' => $only !== null]);
        OrderStatusChanged::dispatch($order, null, Order::STATUS_CANCELLED, $reason);

        return $order->fresh('lines');
    }

    private function move(Order $order, string $status, ?string $note, ?int $by): Order
    {
        $from = null;
        $order = DB::transaction(function () use ($order, $status, $note, $by, &$from) {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->assertMove($order, $status);
            $from = $order->status;
            $order->update(['status' => $status, 'updated_by' => $by ?? Author::current()]);
            $this->history($order, $from, $status, $note, $by);

            return $order;
        });
        OrderStatusChanged::dispatch($order, $from, $status, $note);

        return $order->fresh('lines');
    }

    private function assertMove(Order $order, string $status): void
    {
        if (! $order->canMoveTo($status)) {
            throw OrderException::for('status', sprintf("This order is %s: it can't be %s.", strtolower($order->statusLabel()), strtolower(Order::LABELS[$status] ?? $status)));
        }
    }

    private function product(Organisation $organisation, Product|string|int|null $product, string $field): Product
    {
        $found = match (true) {
            $product instanceof Product => $product,
            is_int($product) => Product::query()->find($product),
            is_string($product) && $product !== '' => Product::query()->where('uid', $product)->first(),
            default => null,
        };
        if (! $found || (int) $found->organisation_id !== (int) $organisation->id) {
            throw OrderException::for($field, 'This item is not sold here.');
        }

        return $found;
    }

    private function assertBuyable(Product $product, bool $admin, string $field): void
    {
        if (! $product->isActive()) {
            throw OrderException::for($field, "{$product->name} is not available.");
        }
        // Admins may still add after the sale ends (e.g. a late attendee) and add private items (crew).
        if (! $admin && ! $product->isOnSale()) {
            throw OrderException::for($field, "{$product->name} is not on sale now.");
        }
        if (! $admin && $product->isPrivate()) {
            throw OrderException::for($field, 'This item is not sold here.');
        }
    }

    private function customAmount(Product $product, mixed $amount, string $field): float
    {
        if (! is_numeric($amount) || (float) $amount <= 0) {
            throw OrderException::for($field, "Enter the amount for {$product->name}.");
        }
        $amount = round((float) $amount, 2);
        if ($product->min_amount !== null && $amount < (float) $product->min_amount) {
            throw OrderException::for($field, "{$product->name}: at least ".number_format((float) $product->min_amount, 2).'.');
        }
        if ($product->max_amount !== null && $amount > (float) $product->max_amount) {
            throw OrderException::for($field, "{$product->name}: at most ".number_format((float) $product->max_amount, 2).'.');
        }

        return $amount;
    }

    /** Hold the stock (locked rows); sold out → OrderException. */
    private function reserve(array $reservations): void
    {
        foreach ($reservations as $productId => $quantity) {
            $product = Product::query()->whereKey($productId)->lockForUpdate()->first();
            if (! $product || ! $product->track_stock) {
                continue;
            }
            $left = $product->stockLeft();
            if ($left < $quantity) {
                throw OrderException::for('items', $left > 0 ? "Only {$left} left of {$product->name}." : "{$product->name} is sold out.");
            }
            $product->forceFill(['stock_reserved' => (int) $product->stock_reserved + $quantity])->save();
        }
    }

    private function line(Product $product, int $quantity, float $unitPrice, float $discount, float $price, array $meta, int $sort, ?int $bundleId = null): array
    {
        return [
            'product_id' => $product->id,
            'bundle_id' => $bundleId,
            'product_type' => $product->type,
            'description' => $product->name,
            'quantity' => $quantity,
            'unit_price' => round($unitPrice, 2),
            'discount' => round($discount, 2),
            'price' => round($price, 2),
            'line_total' => round($price * $quantity, 2),
            'meta' => $meta ?: null,
            'sort' => $sort,
            'currency' => $product->currency ?: 'INR',
        ];
    }

    /** "TTV-MEET-0042": the organisation's next number for that prefix (locked, so two orders never share one). */
    public function nextReference(Organisation $organisation, ?string $prefix): string
    {
        // No prefix given: commerce's setting (order_reference_prefix, default ORD).
        $prefix = ($prefix === null || trim($prefix) === '') ? (string) ConfProvider::from(Module::COMMERCE)->order_reference_prefix : $prefix;
        $prefix = strtoupper(trim((string) preg_replace('/[^A-Za-z0-9-]+/', '-', $prefix), '-')) ?: 'ORD';
        $prefix = mb_substr($prefix, 0, 32);

        DB::table('order_sequences')->insertOrIgnore([
            'organisation_id' => $organisation->id, 'prefix' => $prefix, 'last_number' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $row = DB::table('order_sequences')->where('organisation_id', $organisation->id)->where('prefix', $prefix)->lockForUpdate()->first();
        $next = (int) $row->last_number + 1;
        DB::table('order_sequences')->where('id', $row->id)->update(['last_number' => $next, 'updated_at' => now()]);

        return sprintf('%s-%04d', $prefix, $next);
    }

    private function history(Order $order, ?string $from, string $to, ?string $note, ?int $by): void
    {
        OrderStatusHistory::create(['order_id' => $order->id, 'from_status' => $from, 'to_status' => $to, 'note' => $note, 'changed_by' => $by]);
    }
}
