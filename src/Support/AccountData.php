<?php

namespace Iquesters\Commerce\Support;

use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\ProductDiscountRedemption;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Foundation\Support\AccountLifecycle;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * This module's part when someone deletes their account or merges two (foundation
 * AccountLifecycle, run by user-management):
 *   - blocker: an order whose payment is being checked;
 *   - eraser:  orders stay (the organisation's money records) with the buyer as "Deleted
 *     user" and no email or mobile; one still waiting for payment is cancelled, so its
 *     stock comes back and nobody chases it;
 *   - mover:   orders and discount uses move to the kept account.
 */
final class AccountData
{
    use Loggable;

    public const DELETED_NAME = 'Deleted user';

    public static function register(): void
    {
        if (! class_exists(AccountLifecycle::class)) {
            return;
        }
        AccountLifecycle::blocker('commerce', fn (int $userId) => self::blockers($userId));
        AccountLifecycle::eraser('commerce', fn (int $userId) => self::erase($userId));
        AccountLifecycle::mover('commerce', fn (int $from, int $to) => self::move($from, $to));
    }

    /** @return array<int, string> */
    public static function blockers(int $userId): array
    {
        return Order::query()->where('user_id', $userId)->where('status', Order::STATUS_UNDER_REVIEW)->get()
            ->map(fn (Order $order) => "Your payment for order {$order->reference} ({$order->currency} ".number_format((float) $order->total, 2).') is being checked. Try again once it is.')
            ->all();
    }

    public static function erase(int $userId): void
    {
        $orders = app(OrderService::class);
        foreach (Order::query()->where('user_id', $userId)->whereIn('status', [Order::STATUS_AWAITING_PAYMENT, Order::STATUS_REJECTED])->get() as $order) {
            try {
                $orders->cancel($order, 'The buyer deleted their account.');
            } catch (\Throwable $e) {
                static::logWarning('A deleted account\'s unpaid order was not cancelled: '.$e->getMessage(), ['order_id' => $order->id]);
            }
        }

        Order::query()->where('user_id', $userId)->update([
            'buyer_name' => self::DELETED_NAME,
            'buyer_email' => null,
            'buyer_phone' => null,
            'notes' => null,
        ]);
    }

    /** @return array<int, string> */
    public static function move(int $from, int $to): array
    {
        Order::query()->where('user_id', $from)->update(['user_id' => $to]);
        ProductDiscountRedemption::query()->where('user_id', $from)->update(['user_id' => $to]);

        return [];
    }
}
