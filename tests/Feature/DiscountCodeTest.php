<?php

namespace Iquesters\Commerce\Tests\Feature;

use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\Product;
use Iquesters\Commerce\Models\ProductDiscount;
use Iquesters\Commerce\Models\ProductDiscountRedemption;
use Iquesters\Commerce\Services\DiscountCodes;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Commerce\Support\OrderException;
use Iquesters\Commerce\Support\Pricing;
use Iquesters\Commerce\Tests\TestCase;
use Iquesters\Organisation\Models\Organisation;

/** Discount codes on orders: free passes, money off, how often a code can be used, and changing or cancelling the order. */
class DiscountCodeTest extends TestCase
{
    private Organisation $club;

    private Product $pass;

    protected function setUp(): void
    {
        parent::setUp();
        $this->club = $this->makeOrganisation('Alpha Club');
        // An event's ticket.
        $this->pass = $this->makeProduct($this->club, ['name' => 'Pass', 'type' => 'ticket', 'price' => 600, 'ref_type' => 'event', 'ref_id' => 7]);
    }

    private function code(array $about = []): ProductDiscount
    {
        return ProductDiscount::create($about + [
            'organisation_id' => $this->club->id, 'name' => 'Speakers', 'kind' => 'percent', 'value' => 100, 'code' => 'SPEAKER', 'status' => 'active',
        ]);
    }

    private function order(array $items, ?string $code, ?int $userId = null): Order
    {
        return app(OrderService::class)->create($this->club, ['user_id' => $userId, 'name' => 'Rahul Sen'], $items, ['code' => $code]);
    }

    private function people(int $count): array
    {
        return array_map(fn ($i) => ['product' => $this->pass, 'meta' => ['person' => "Person {$i}"]], range(1, $count));
    }

    private function refused(callable $do, string $message): void
    {
        try {
            $do();
            $this->fail("Expected: {$message}");
        } catch (OrderException $e) {
            $this->assertSame(['code' => [$message]], $e->errors);
        }
    }

    public function test_a_free_pass_pays_the_order_at_once(): void
    {
        $code = $this->code();
        // However it is typed.
        $order = $this->order($this->people(2), ' spea ker ');
        $this->assertSame([Order::STATUS_PAID, '0.00', '1200.00', '1200.00', 'SPEAKER'], [$order->status, $order->total, $order->subtotal, $order->discount_total, $order->discount_code]);
        $this->assertTrue($order->isComplimentary());
        $this->assertSame(['600.00', '600.00', '0.00', 'SPEAKER'], [$order->lines[0]->unit_price, $order->lines[0]->discount, $order->lines[0]->line_total, $order->lines[0]->meta['code']]);
        // One use per person.
        $this->assertSame(2, $code->redemptions()->count());
        $this->assertStringContainsString('SPEAKER: free.', $order->histories()->first()->note);
    }

    public function test_money_off(): void
    {
        $this->code(['code' => 'EARLY', 'name' => 'Early', 'value' => 25]);
        $this->code(['code' => 'LESS100', 'name' => '100 off', 'kind' => 'fixed', 'value' => 100]);
        $percent = $this->order($this->people(2), 'early');
        $this->assertSame(['900.00', Order::STATUS_AWAITING_PAYMENT], [$percent->total, $percent->status]);
        $fixed = $this->order($this->people(2), 'LESS100');
        $this->assertSame('1000.00', $fixed->total);
        // Never below nothing.
        $this->code(['code' => 'BIG', 'name' => 'Big', 'kind' => 'fixed', 'value' => 5000]);
        $this->assertSame('0.00', $this->order($this->people(1), 'BIG')->total);
        // No code: the full price, even with an automatic discount around (not taken off orders).
        $this->code(['code' => null, 'name' => 'Automatic', 'value' => 50]);
        $plain = $this->order($this->people(2), '');
        $this->assertSame(['1200.00', null], [$plain->total, $plain->discount_code]);
        $this->assertFalse($plain->isComplimentary());
    }

    public function test_a_code_that_can_t_be_used_says_why(): void
    {
        $this->code(['code' => 'OLD', 'valid_until' => now()->subDay()]);
        $this->code(['code' => 'SOON', 'valid_from' => now()->addDay()]);
        $this->code(['code' => 'OFF', 'status' => 'inactive']);
        $this->code(['code' => 'MEMBERS', 'product_type' => 'membership']);
        $this->code(['code' => 'OTHEREVENT', 'ref_type' => 'event', 'ref_id' => 8]);
        ProductDiscount::create(['organisation_id' => $this->makeOrganisation('Beta')->id, 'name' => 'Theirs', 'kind' => 'percent', 'value' => 100, 'code' => 'THEIRS', 'status' => 'active']);

        $try = fn (string $code) => fn () => $this->order($this->people(1), $code);
        $this->refused($try('NOPE'), 'This code is not valid.');
        $this->refused($try('OLD'), 'This code has ended.');
        $this->refused($try('SOON'), 'This code is not valid.');
        $this->refused($try('OFF'), 'This code is not valid.');
        $this->refused($try('THEIRS'), 'This code is not valid.');
        $this->refused($try('MEMBERS'), "This code isn't for what you chose.");
        $this->refused($try('OTHEREVENT'), "This code isn't for what you chose.");
        // Nothing was made or held.
        $this->assertSame([0, 0], [Order::query()->count(), ProductDiscountRedemption::query()->count()]);
    }

    public function test_a_code_is_used_only_as_often_as_it_may(): void
    {
        $code = $this->code(['max_uses' => 3]);
        $this->order($this->people(2), 'SPEAKER');
        // One use left: the first person is free, the others pay.
        $order = $this->order($this->people(3), 'SPEAKER');
        $this->assertSame(['1200.00', Order::STATUS_AWAITING_PAYMENT], [$order->total, $order->status]);
        $this->assertSame(['0.00', '600.00', '600.00'], $order->lines->pluck('line_total')->all());
        $this->assertStringContainsString('1 of 3', $order->histories()->first()->note);
        $this->assertSame(3, $code->redemptions()->count());
        $this->refused(fn () => $this->order($this->people(1), 'SPEAKER'), 'This code has already been used up.');

        // Per person.
        $this->code(['code' => 'ONCE', 'max_uses_per_user' => 1]);
        $rahul = $this->makeUser()->id;
        $this->assertSame('600.00', $this->order($this->people(2), 'ONCE', $rahul)->total);
        $this->refused(fn () => $this->order($this->people(1), 'ONCE', $rahul), 'This code has already been used up.');
        $this->assertSame('0.00', $this->order($this->people(1), 'ONCE', $this->makeUser()->id)->total);
        // A buyer with no account can't be told apart from the next: no per-person code.
        $this->refused(fn () => $this->order($this->people(1), 'ONCE'), 'Sign in to use this code: it can only be used a set number of times per person.');

        // Several of one item in one line: the line is split.
        $this->code(['code' => 'TWO', 'max_uses' => 2]);
        $bulk = $this->order([['product' => $this->pass, 'quantity' => 5]], 'TWO');
        $this->assertSame([[2, '0.00'], [3, '1800.00']], $bulk->lines->map(fn ($l) => [$l->quantity, $l->line_total])->all());
        $this->assertSame([$this->pass->id => 5], $bulk->lines[0]->meta['_reserved']);
    }

    public function test_only_what_it_is_for_and_never_a_donation(): void
    {
        $this->code(['ref_type' => 'event', 'ref_id' => 7]);
        $lunch = $this->makeProduct($this->club, ['name' => 'T-shirt', 'type' => 'merchandise', 'price' => 400]);
        $gift = $this->makeProduct($this->club, ['name' => 'Donation', 'type' => 'donation', 'custom_amount' => true, 'price' => 0]);
        $order = $this->order([['product' => $this->pass], ['product' => $lunch], ['product' => $gift, 'amount' => 500]], 'SPEAKER');
        $this->assertSame(['0.00', '400.00', '500.00'], $order->lines->pluck('line_total')->all());
        // A code for everything still leaves the donation.
        $this->code(['code' => 'ALL', 'name' => 'All']);
        $this->assertSame('500.00', $this->order([['product' => $lunch], ['product' => $gift, 'amount' => 500]], 'ALL')->total);
        // An item that is free already doesn't use the code up.
        $child = $this->makeProduct($this->club, ['name' => 'Child', 'type' => 'ticket', 'price' => 0]);
        $once = $this->code(['code' => 'LAST', 'name' => 'Last', 'max_uses' => 1]);
        $this->assertSame('0.00', $this->order([['product' => $child], ['product' => $this->pass]], 'LAST')->total);
        $this->assertSame(1, $once->redemptions()->count());

        // Nor does an event's discount reach other products' prices.
        $this->code(['code' => null, 'name' => 'Automatic for the event', 'value' => 50, 'ref_type' => 'event', 'ref_id' => 7]);
        $this->assertSame([300.0, 400.0], [app(Pricing::class)->quote($this->pass)->finalPrice(), app(Pricing::class)->quote($lunch)->finalPrice()]);
    }

    public function test_in_a_bundle(): void
    {
        $membership = $this->makeProduct($this->club, ['name' => 'Membership', 'price' => 400]);
        // ₹1,000 apart, ₹900 together.
        $bundle = $this->makeProduct($this->club, ['name' => 'Pass with membership', 'type' => 'bundle', 'price' => 900]);
        $bundle->bundleItems()->create(['product_id' => $this->pass->id, 'quantity' => 1, 'price_in_bundle' => 550, 'sort' => 0]);
        $bundle->bundleItems()->create(['product_id' => $membership->id, 'quantity' => 1, 'price_in_bundle' => 350, 'sort' => 1]);

        // A code for the event's tickets: the pass inside is free, the membership isn't.
        $this->code(['ref_type' => 'event', 'ref_id' => 7]);
        $order = $this->order([['product' => $bundle]], 'SPEAKER');
        $this->assertSame([['600.00', '600.00', '0.00'], ['400.00', '50.00', '350.00']], $order->lines->map(fn ($l) => [$l->unit_price, $l->discount, $l->line_total])->all());
        $this->assertSame([$bundle->id, $bundle->id], $order->lines->pluck('bundle_id')->all());

        // A code for everything: the whole bundle, one use.
        $half = $this->code(['code' => 'HALF', 'value' => 50]);
        $this->assertSame('450.00', $this->order([['product' => $bundle]], 'HALF')->total);
        $this->assertSame(1, $half->redemptions()->count());
        // A sum off comes off the first items, to the paisa.
        $this->code(['code' => 'SUM', 'kind' => 'fixed', 'value' => 600.01]);
        $sum = $this->order([['product' => $bundle, 'quantity' => 2]], 'SUM');
        $this->assertSame(['599.98', ['0.00', '599.98']], [$sum->total, $sum->lines->pluck('line_total')->all()]);
        // One bundle of two.
        $this->code(['code' => 'ONEONLY', 'max_uses' => 1]);
        $this->assertSame('900.00', $this->order([['product' => $bundle, 'quantity' => 2]], 'ONEONLY')->total);
    }

    public function test_changing_the_order_keeps_changes_or_drops_the_code(): void
    {
        $orders = app(OrderService::class);
        $code = $this->code(['code' => 'HALF', 'value' => 50, 'max_uses' => 2]);
        $order = $this->order($this->people(2), 'HALF');
        $this->assertSame('600.00', $order->total);

        // A guest more: the code stays, its own uses count as free; no third use.
        $order = $orders->change($order, $this->people(3));
        $this->assertSame(['1200.00', 'HALF', 2], [$order->total, $order->discount_code, $code->redemptions()->count()]);
        // Taken off.
        $order = $orders->change($order, $this->people(3), ['code' => '']);
        $this->assertSame(['1800.00', null, 0], [$order->total, $order->discount_code, $code->redemptions()->count()]);
        // A wrong one: refused, nothing changes.
        $this->refused(fn () => $orders->change($order, $this->people(1), ['code' => 'NOPE']), 'This code is not valid.');
        $this->assertSame('1800.00', $order->fresh()->total);
        // Another one.
        $order = $orders->change($order, $this->people(2), ['code' => 'half']);
        $this->assertSame('600.00', $order->total);

        // It ended meanwhile: a change elsewhere doesn't fail, the order loses it.
        $code->update(['valid_until' => now()->subMinute()]);
        $order = $orders->change($order, $this->people(1));
        $this->assertSame(['600.00', null, 0], [$order->total, $order->discount_code, $code->redemptions()->count()]);
    }

    public function test_changing_to_a_free_pass_pays_it(): void
    {
        $this->code();
        $order = app(OrderService::class)->change($this->order($this->people(1), null), $this->people(1), ['code' => 'SPEAKER']);
        $this->assertSame([Order::STATUS_PAID, '0.00'], [$order->status, $order->total]);
    }

    public function test_cancelling_gives_the_uses_back(): void
    {
        $code = $this->code(['value' => 50, 'max_uses' => 1]);
        $order = $this->order($this->people(1), 'SPEAKER');
        $this->assertSame(1, $code->redemptions()->count());
        app(OrderService::class)->cancel($order);
        $this->assertSame(0, $code->redemptions()->count());
        $this->assertSame('300.00', $this->order($this->people(1), 'SPEAKER')->total);
    }

    public function test_a_quote_keeps_nothing_and_says_what_the_code_does(): void
    {
        $code = $this->code(['value' => 50, 'max_uses' => 1]);
        $orders = app(OrderService::class);
        $quote = $orders->quote($this->club, $this->people(2), ['code' => 'speaker']);
        $this->assertSame([1200.0, 300.0, 900.0], [$quote['subtotal'], $quote['discount'], $quote['total']]);
        $this->assertSame(['code' => 'SPEAKER', 'ok' => true, 'amount' => 300.0, 'message' => 'SPEAKER: 50% off for 1 of 2; the code has no more uses.'], $quote['code']);
        $this->assertSame([300.0, 0.0], array_column($quote['lines'], 'code_off'));

        $wrong = $orders->quote($this->club, $this->people(2), ['code' => 'nope']);
        $this->assertSame([1200.0, ['code' => 'NOPE', 'ok' => false, 'amount' => 0.0, 'message' => 'This code is not valid.']], [$wrong['total'], $wrong['code']]);
        $this->assertNull($orders->quote($this->club, $this->people(1))['code']);

        $this->assertSame([0, 0], [Order::query()->count(), $code->redemptions()->count()]);
    }

    public function test_whether_to_ask_for_a_code(): void
    {
        $codes = app(DiscountCodes::class);
        $this->assertFalse($codes->existFor([$this->pass]));
        $code = $this->code(['ref_type' => 'event', 'ref_id' => 8]);
        $this->assertFalse($codes->existFor([$this->pass]));
        $code->update(['ref_id' => 7]);
        $this->assertTrue($codes->existFor([$this->pass]));
        $this->assertFalse($codes->existFor([]));
        // Not yet started: asked already; ended or off: no more.
        $code->update(['valid_from' => now()->addDay()]);
        $this->assertTrue($codes->existFor([$this->pass]));
        $code->update(['valid_from' => null, 'valid_until' => now()->subMinute()]);
        $this->assertFalse($codes->existFor([$this->pass]));
        // An automatic discount isn't a code.
        $code->update(['valid_until' => null, 'code' => null]);
        $this->assertFalse($codes->existFor([$this->pass]));
    }
}
