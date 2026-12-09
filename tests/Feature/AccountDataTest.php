<?php

namespace Iquesters\Commerce\Tests\Feature;

use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Commerce\Tests\TestCase;
use Iquesters\Foundation\Support\AccountLifecycle;

/** Orders' part in deleting an account and merging two (foundation AccountLifecycle). */
class AccountDataTest extends TestCase
{
    private function order(int $userId, string $status = Order::STATUS_AWAITING_PAYMENT): Order
    {
        $organisation = $this->makeOrganisation();
        $order = app(OrderService::class)->create(
            $organisation,
            ['user_id' => $userId, 'name' => 'Asha Roy', 'email' => 'asha@example.test', 'phone' => '9800000001'],
            [['product' => $this->makeProduct($organisation)]],
            ['prefix' => 'T']
        );
        if ($status !== Order::STATUS_AWAITING_PAYMENT) {
            $order->update(['status' => $status]);
        }

        return $order->fresh();
    }

    public function test_a_payment_being_checked_holds_the_deletion_up(): void
    {
        $asha = $this->makeUser();
        $order = $this->order($asha->id, Order::STATUS_UNDER_REVIEW);

        $blockers = AccountLifecycle::blockersFor($asha->id);
        $this->assertCount(1, $blockers);
        $this->assertStringContainsString("Your payment for order {$order->reference}", $blockers[0]);
        $this->assertStringContainsString('is being checked', $blockers[0]);
    }

    public function test_deleting_keeps_the_orders_without_the_buyer_and_cancels_unpaid_ones(): void
    {
        $asha = $this->makeUser();
        $unpaid = $this->order($asha->id);
        $paid = $this->order($asha->id, Order::STATUS_PAID);

        AccountLifecycle::erase($asha->id);

        $unpaid = $unpaid->fresh();
        $this->assertSame(Order::STATUS_CANCELLED, $unpaid->status);
        $paid = $paid->fresh();
        $this->assertSame(Order::STATUS_PAID, $paid->status);
        foreach ([$unpaid, $paid] as $order) {
            $this->assertSame('Deleted user', $order->buyer_name);
            $this->assertNull($order->buyer_email);
            $this->assertNull($order->buyer_phone);
        }
    }

    public function test_merging_moves_the_orders(): void
    {
        $old = $this->makeUser();
        $keep = $this->makeUser();
        $order = $this->order($old->id, Order::STATUS_PAID);

        $this->assertSame([], AccountLifecycle::move($old->id, $keep->id));
        $this->assertSame($keep->id, (int) $order->fresh()->user_id);
    }
}
