<?php

namespace Iquesters\Commerce\Services;

use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\Product;
use Iquesters\Commerce\Models\ProductDiscount;
use Iquesters\Commerce\Models\ProductDiscountRedemption;
use Iquesters\Commerce\Support\CodeDiscount;
use Iquesters\Commerce\Support\OrderException;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * Discount codes on orders (a free pass is a code for 100% off): finds the
 * code, says how often it can still be used, and keeps each use. Only codes:
 * an organisation's automatic discounts aren't taken off orders.
 */
class DiscountCodes
{
    use Loggable;

    /**
     * The code, ready to be taken off an order's lines.
     *
     * @param  ?int  $userId  the buyer (a code may be limited per person)
     * @param  bool  $lock  inside the order's transaction: two buyers can't both take the last use
     * @param  ?Order  $for  the order being changed: the uses it has don't count
     *
     * @throws OrderException when there is no such code now
     */
    public function open(int $organisationId, ?string $code, ?int $userId = null, bool $lock = false, ?Order $for = null): CodeDiscount
    {
        $code = ProductDiscount::normaliseCode($code);
        $discount = $code === null ? null : ProductDiscount::query()
            ->where('code', $code)
            ->where(fn ($q) => $q->whereNull('organisation_id')->orWhere('organisation_id', $organisationId))
            ->orderByRaw('organisation_id is null')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();
        if (! $discount || ! $discount->isRunning()) {
            throw OrderException::for('code', $discount?->hasEnded() ? 'This code has ended.' : 'This code is not valid.');
        }
        // Limited per person: only a signed-in buyer can be told apart from the next one.
        if ($discount->max_uses_per_user !== null && $userId === null) {
            throw OrderException::for('code', 'Sign in to use this code: it can only be used a set number of times per person.');
        }

        return new CodeDiscount($discount, $this->usesLeft($discount, $userId, $for, $lock));
    }

    /** Is there a code for any of these products (so a form asks for one)? */
    public function existFor(iterable $products): bool
    {
        $products = collect($products);
        if ($products->isEmpty()) {
            return false;
        }

        return ProductDiscount::query()
            ->whereNotNull('code')
            ->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('organisation_id')->orWhereIn('organisation_id', $products->pluck('organisation_id')->unique()->all()))
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', now()))
            ->get()
            ->contains(fn (ProductDiscount $discount) => $products->contains(fn (Product $product) => $this->fitsPartOf($discount, $product)));
    }

    /** The order's uses of the code, kept. */
    public function redeem(Order $order, CodeDiscount $code): void
    {
        foreach ($code->uses() as $use) {
            ProductDiscountRedemption::create($use + [
                'product_discount_id' => $code->discount->id,
                'user_id' => $order->user_id,
                'subject_type' => $order->getMorphClass(),
                'subject_id' => $order->id,
            ]);
        }
        static::logInfo('Discount code used', ['order' => $order->reference, 'code' => $code->code(), 'uses' => count($code->uses()), 'amount' => $code->amount()]);
    }

    /** The order doesn't use it any more (changed or cancelled): its uses are free again. */
    public function release(Order $order): void
    {
        $gone = $order->redemptions()->delete();
        if ($gone) {
            static::logInfo('Discount code uses given back', ['order' => $order->reference, 'uses' => $gone]);
        }
    }

    /** $lock: the code's row is locked; the uses are counted as committed now (a locking read). */
    private function usesLeft(ProductDiscount $discount, ?int $userId, ?Order $for, bool $lock = false): ?int
    {
        $uses = fn () => $discount->redemptions()
            ->when($for, fn ($q) => $q->whereNot(fn ($q) => $q->where('subject_type', $for->getMorphClass())->where('subject_id', $for->id)))
            ->when($lock, fn ($q) => $q->sharedLock());
        $left = [];
        if ($discount->max_uses !== null) {
            $left[] = $discount->max_uses - $uses()->count();
        }
        if ($discount->max_uses_per_user !== null && $userId !== null) {
            $left[] = $discount->max_uses_per_user - $uses()->where('user_id', $userId)->count();
        }

        return $left === [] ? null : max(0, min($left));
    }

    private function fitsPartOf(ProductDiscount $discount, Product $product): bool
    {
        return $discount->fits($product)
            || ($product->isBundle() && $product->bundleItems->contains(fn ($item) => $item->product && $discount->fits($item->product)));
    }
}
