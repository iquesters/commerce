<?php

namespace Iquesters\Commerce\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Iquesters\Commerce\Events\OrderPaid;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\Product;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Commerce\Support\OrderException;
use Iquesters\Commerce\Tests\TestCase;
use Iquesters\Organisation\Models\Organisation;
use Illuminate\Support\Str;
use Iquesters\Commerce\Database\Seeders\CommerceSeeder;
use Iquesters\UserInterface\Support\RecordComponents;

/** Orders: bundles, references, sale windows, visibility, amounts, stock and statuses. */
class OrderTest extends TestCase
{
    private function orders(): OrderService
    {
        return app(OrderService::class);
    }

    /** The meet: pass ₹600, membership ₹300 (₹0 in the bundle), the bundle ₹600. */
    private function meetProducts($organisation): array
    {
        $pass = $this->makeProduct($organisation, ['name' => 'Meet pass', 'type' => 'ticket', 'price' => 600]);
        $membership = $this->makeProduct($organisation, ['name' => 'Membership 2027', 'type' => 'membership', 'price' => 300,
            'validity' => Product::VALIDITY_FIXED, 'valid_from' => '2027-01-01', 'valid_until' => '2027-12-31']);
        $bundle = $this->makeProduct($organisation, ['name' => 'Pass with membership', 'type' => 'bundle', 'price' => 600]);
        $bundle->bundleItems()->create(['product_id' => $pass->id, 'quantity' => 1, 'price_in_bundle' => 600, 'sort' => 0]);
        $bundle->bundleItems()->create(['product_id' => $membership->id, 'quantity' => 1, 'price_in_bundle' => 0, 'sort' => 1]);

        return [$pass, $membership, $bundle];
    }

    public function test_an_order_changes_before_payment_starts_and_then_stays(): void
    {
        $organisation = $this->makeOrganisation();
        [$pass, $membership, $bundle] = $this->meetProducts($organisation);
        // 3 passes in all.
        $pass->forceFill(['track_stock' => true, 'stock_quantity' => 3])->save();

        $order = $this->orders()->create($organisation, ['name' => 'Rahul Sen'], [
            ['product' => $bundle, 'meta' => ['person' => 'Rahul']],
            ['product' => $pass, 'meta' => ['person' => 'Priya']],
        ]);
        $this->assertSame([2, '1200.00'], [(int) $pass->fresh()->stock_reserved, $order->total]);
        $this->assertTrue($order->isChangeable());

        // Add a guest: same order, same number, today's prices; its own places count as free.
        $changed = $this->orders()->change($order, [
            ['product' => $bundle, 'meta' => ['person' => 'Rahul']],
            ['product' => $pass, 'meta' => ['person' => 'Priya']],
            ['product' => $pass, 'meta' => ['person' => 'Amit']],
        ], ['note' => 'Added Amit.']);
        $this->assertSame([$order->id, $order->reference, '1800.00'], [$changed->id, $changed->reference, $changed->total]);
        $this->assertSame(3, (int) $pass->fresh()->stock_reserved);
        $this->assertSame(4, $changed->lines()->count());
        $this->assertStringContainsString('Changed: 1,200.00 → 1,800.00. Added Amit.', $changed->histories()->get()->last()->note);

        // Sold out for one more: nothing changes (the order keeps what it had).
        try {
            $this->orders()->change($changed, [
                ['product' => $bundle], ['product' => $pass], ['product' => $pass], ['product' => $pass],
            ]);
            $this->fail('Sold out.');
        } catch (OrderException $e) {
            $this->assertStringContainsString('Meet pass', $e->getMessage());
        }
        $this->assertSame([3, '1800.00', 4], [(int) $pass->fresh()->stock_reserved, $changed->fresh()->total, $changed->lines()->count()]);

        // Remove a guest: the place goes back.
        $this->orders()->change($changed, [['product' => $bundle, 'meta' => ['person' => 'Rahul']], ['product' => $pass, 'meta' => ['person' => 'Priya']]]);
        $this->assertSame((int) auth()->id(), (int) $changed->fresh()->updated_by);
        $this->assertNotNull($changed->fresh()->updated_by);
        $this->assertSame([2, '1200.00'], [(int) $pass->fresh()->stock_reserved, $changed->fresh()->total]);

        // "Continue to payment": no more changes.
        $started = $this->orders()->startPayment($changed->fresh());
        $this->assertTrue($started->paymentStarted());
        $this->assertFalse($started->isChangeable());
        $this->expectException(OrderException::class);
        $this->orders()->change($started, [['product' => $pass]]);
    }

    public function test_an_admin_unlocks_only_while_no_payment_details_were_sent(): void
    {
        $organisation = $this->makeOrganisation();
        [$pass] = $this->meetProducts($organisation);
        $order = $this->orders()->startPayment($this->orders()->create($organisation, [], [['product' => $pass]]));

        $unlocked = $this->orders()->unlockPayment($order);
        $this->assertTrue($unlocked->isChangeable());
        $this->assertSame(0, (int) $unlocked->fresh()->updated_by);
        $this->assertNotNull($unlocked->fresh()->updated_by, 'nobody signed in: the system');
        $this->assertSame('Unlocked for changes.', $unlocked->histories()->get()->last()->note);

        // Payment details sent (under review): it stays.
        $this->orders()->markUnderReview($this->orders()->startPayment($unlocked));
        $this->expectException(OrderException::class);
        $this->orders()->unlockPayment($order->fresh());
    }

    public function test_a_bundle_becomes_one_line_per_item_with_its_discount_and_the_reference_counts_up(): void
    {
        $organisation = $this->makeOrganisation();
        [$pass, $membership, $bundle] = $this->meetProducts($organisation);

        $order = $this->orders()->create($organisation, ['name' => 'Rahul Sen', 'phone' => '9800000001'], [
            ['product' => $bundle, 'meta' => ['attendee' => 'Rahul Sen', 'meal' => 'veg']],
            ['product' => $pass->uid, 'meta' => ['attendee' => 'Spouse', 'meal' => 'non-veg']],
        ], ['prefix' => 'ttv meet', 'source' => 'event_registration']);

        $this->assertSame('TTV-MEET-0001', $order->reference);
        $this->assertSame(Order::STATUS_AWAITING_PAYMENT, $order->status);
        $this->assertSame([['Meet pass', '600.00', '0.00', '600.00'], ['Membership 2027', '300.00', '300.00', '0.00'], ['Meet pass', '600.00', '0.00', '600.00']],
            $order->lines->map(fn ($l) => [$l->description, $l->unit_price, $l->discount, $l->price])->all());
        $this->assertSame(['1500.00', '300.00', '1200.00'], [$order->subtotal, $order->discount_total, $order->total]);
        $this->assertSame('Pass with membership', $order->lines[1]->meta['bundle']);

        $this->assertSame('TTV-MEET-0002', $this->orders()->create($organisation, [], [['product' => $pass]], ['prefix' => 'TTV-MEET'])->reference);
        $this->assertSame('ORD-0001', $this->orders()->create($organisation, [], [['product' => $pass]])->reference);
    }

    public function test_paying_fills_the_validity_and_fires_order_paid(): void
    {
        Event::fake([OrderPaid::class]);
        $organisation = $this->makeOrganisation();
        [, , $bundle] = $this->meetProducts($organisation);
        $order = $this->orders()->create($organisation, [], [['product' => $bundle]]);

        $order = $this->orders()->markUnderReview($order, 'UTR 123456789012');
        $order = $this->orders()->reject($order, 'Amount does not match');
        $this->assertSame(Order::STATUS_REJECTED, $order->status);
        $order = $this->orders()->markUnderReview($order, 'Sent again');
        $order = $this->orders()->markPaid($order, 'Verified', 1);

        $this->assertSame(Order::STATUS_PAID, $order->status);
        $this->assertNotNull($order->paid_at);
        $membershipLine = $order->lines->firstWhere('product_type', 'membership');
        $this->assertSame(['2027-01-01', '2027-12-31'], [$membershipLine->valid_from->format('Y-m-d'), $membershipLine->valid_until->format('Y-m-d')]);
        Event::assertDispatched(OrderPaid::class, fn ($e) => $e->order->is($order));
        $this->assertSame(['awaiting_payment', 'under_review', 'rejected', 'under_review', 'paid'], $order->histories->pluck('to_status')->all());

        // Paid: nothing moves it any more.
        $this->expectException(OrderException::class);
        $this->orders()->cancel($order);
    }

    public function test_a_free_order_is_paid_at_once(): void
    {
        Event::fake([OrderPaid::class]);
        $organisation = $this->makeOrganisation();
        $crew = $this->makeProduct($organisation, ['name' => 'Crew', 'type' => 'ticket', 'price' => 0, 'visibility' => Product::VISIBILITY_PRIVATE]);

        $order = $this->orders()->create($organisation, ['name' => 'Sound man'], [['product' => $crew]], ['admin' => true]);

        $this->assertSame(Order::STATUS_PAID, $order->status);
        Event::assertDispatched(OrderPaid::class);
    }

    public function test_private_and_off_sale_products_only_for_admins(): void
    {
        $organisation = $this->makeOrganisation();
        $crew = $this->makeProduct($organisation, ['name' => 'Crew', 'type' => 'ticket', 'price' => 10, 'visibility' => Product::VISIBILITY_PRIVATE]);
        $closed = $this->makeProduct($organisation, ['name' => 'Early bird', 'type' => 'ticket', 'price' => 500, 'sale_until' => now()->subDay()]);

        foreach ([$crew, $closed] as $product) {
            try {
                $this->orders()->create($organisation, [], [['product' => $product]]);
                $this->fail("{$product->name} was sold to the public.");
            } catch (OrderException $e) {
                $this->assertArrayHasKey('items.0', $e->errors);
            }
            $this->assertNotNull($this->orders()->create($organisation, [], [['product' => $product]], ['admin' => true]));
        }

        // Another organisation's product is never sold here.
        $this->expectException(OrderException::class);
        $this->orders()->create($this->makeOrganisation('Other'), [], [['product' => $closed]], ['admin' => true]);
    }

    public function test_a_donation_respects_its_limits(): void
    {
        $organisation = $this->makeOrganisation();
        $donation = $this->makeProduct($organisation, ['name' => 'Donation', 'type' => 'donation', 'price' => 0, 'custom_amount' => true, 'min_amount' => 50, 'max_amount' => 100000]);

        foreach ([null, 10, 200000] as $amount) {
            try {
                $this->orders()->create($organisation, [], [['product' => $donation, 'amount' => $amount]]);
                $this->fail("Amount {$amount} was accepted.");
            } catch (OrderException) {
            }
        }
        $this->assertSame('500.00', $this->orders()->create($organisation, [], [['product' => $donation, 'amount' => 500]])->total);
    }

    public function test_stock_is_held_and_given_back_on_cancel(): void
    {
        $organisation = $this->makeOrganisation();
        $seat = $this->makeProduct($organisation, ['name' => 'Auditorium seat', 'type' => 'ticket', 'price' => 100, 'track_stock' => true, 'stock_quantity' => 2]);

        $first = $this->orders()->create($organisation, [], [['product' => $seat, 'quantity' => 2]]);
        $this->assertSame(0, $seat->fresh()->stockLeft());

        try {
            $this->orders()->create($organisation, [], [['product' => $seat]]);
            $this->fail('Sold beyond the stock.');
        } catch (OrderException $e) {
            $this->assertStringContainsString('sold out', $e->getMessage());
        }

        $this->orders()->cancel($first, 'Changed plans');
        $this->assertSame(2, $seat->fresh()->stockLeft());
    }

    public function test_an_order_out_of_time_is_only_cancelled_while_nothing_was_paid_or_sent(): void
    {
        $organisation = $this->makeOrganisation();
        $seat = $this->makeProduct($organisation, ['name' => 'Seat', 'type' => 'ticket', 'price' => 100, 'track_stock' => true, 'stock_quantity' => 9]);
        $late = function () use ($organisation, $seat): Order {
            $order = $this->orders()->create($organisation, [], [['product' => $seat]]);

            return $this->orders()->payBy($order, now()->subMinute());
        };

        // Each of these is loaded while it waits for payment, and changes before it is cancelled.
        [$sent, $paid, $renewed, $unlimited, $due] = [$late(), $late(), $late(), $late(), $late()];
        $this->orders()->markUnderReview(Order::query()->find($sent->id), 'UTR 123456789012');
        $this->orders()->markPaid(Order::query()->find($paid->id));
        $this->orders()->payBy(Order::query()->find($renewed->id), now()->addMinutes(20));
        $this->orders()->payBy(Order::query()->find($unlimited->id), null);

        $this->assertSame([Order::STATUS_AWAITING_PAYMENT, Order::STATUS_AWAITING_PAYMENT], [$sent->status, $paid->status]);
        $this->assertSame([false, false, false, false, true], array_map(fn (Order $order) => $this->orders()->expire($order, 'Not paid in time'), [$sent, $paid, $renewed, $unlimited, $due]));
        $this->assertSame(
            [Order::STATUS_UNDER_REVIEW, Order::STATUS_PAID, Order::STATUS_AWAITING_PAYMENT, Order::STATUS_AWAITING_PAYMENT, Order::STATUS_CANCELLED],
            array_map(fn (Order $order) => $order->fresh()->status, [$sent, $paid, $renewed, $unlimited, $due]),
        );
        // Only the cancelled one gives its seat back.
        $this->assertSame(5, $seat->fresh()->stockLeft());
        // An order that never had a limit isn't out of time either.
        $this->assertFalse($this->orders()->expire($this->orders()->create($organisation, [], [['product' => $seat]])));
    }

    public function test_paying_locks_what_is_valid_for_a_time_before_the_order_as_ordering_does(): void
    {
        $organisation = $this->makeOrganisation();
        [$pass, $membership] = $this->meetProducts($organisation);
        $locks = function (Product $product) use ($organisation): array {
            $order = $this->orders()->create($organisation, ['name' => 'Rahul Sen'], [['product' => $product]]);
            $tables = [];
            DB::listen(function ($query) use (&$tables) {
                if (str_contains($query->sql, 'for update')) {
                    $tables[] = preg_match('/from [`"](\w+)[`"]/', $query->sql, $found) ? $found[1] : '?';
                }
            });
            $this->orders()->markPaid($order);
            $seen = $tables;
            $tables = null;

            return [$seen, $order->fresh()->status];
        };

        $this->assertSame([['orders'], Order::STATUS_PAID], $locks($pass));
        $this->assertSame([['products', 'orders'], Order::STATUS_PAID], $locks($membership));
    }

    public function test_admins_manage_bundles_and_see_their_organisations_orders(): void
    {
        $organisation = $this->makeOrganisation();
        [$pass, $membership] = $this->meetProducts($organisation);
        $admin = $this->memberOf($organisation, 'admin');
        $this->actingAs($admin);

        $bundle = ['organisation_id' => $organisation->id, 'name' => 'Pass + membership', 'type' => 'bundle', 'kind' => 'virtual', 'price' => 600];
        // The items' prices in the bundle must add up to its price.
        $this->postJson('/products', $bundle + ['bundle_items' => [
            ['product_id' => $pass->id, 'price_in_bundle' => 400], ['product_id' => $membership->id, 'price_in_bundle' => 100],
        ]])->assertStatus(422)->assertJsonValidationErrors('bundle_items');
        $uid = $this->postJson('/products', $bundle + ['bundle_items' => [
            ['product_id' => $pass->id, 'price_in_bundle' => 400], ['product_id' => $membership->id, 'price_in_bundle' => 200],
        ]])->assertCreated()->json('data.uid');
        $this->getJson("/products/data/{$uid}")->assertJsonCount(2, 'response_schema.data.bundle_items');

        $order = $this->orders()->create($organisation, ['name' => 'Ann'], [['product' => $uid]]);
        $other = $this->orders()->create($this->makeOrganisation('Other'), [], [['product' => $this->makeProduct(Organisation::where('name', 'Other')->first(), ['price' => 5])]]);
        $this->getJson('/orders/data')->assertOk()->assertJsonCount(1, 'response_schema.data')
            ->assertJsonPath('response_schema.data.0.reference', $order->reference);
        $this->get("/orders/{$order->uid}/summary")->assertOk()->assertSee('Membership 2027')->assertSee('−INR 100.00');
        $this->getJson("/orders/data/{$other->uid}")->assertNotFound();

        $this->postJson("/orders/{$order->uid}/cancel", ['reason' => 'Duplicate'])->assertOk();
        $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->status);
    }

    public function test_an_opened_order_counts_all_pieces_of_an_item_and_shows_the_member_details(): void
    {
        $organisation = $this->makeOrganisation();
        $pass = $this->makeProduct($organisation, ['name' => 'Pass', 'type' => 'ticket', 'price' => 600]);
        $pack = $this->makeProduct($organisation, ['name' => 'Pack', 'type' => 'bundle', 'price' => 500]);
        $pack->bundleItems()->create(['product_id' => $pass->id, 'quantity' => 2, 'price_in_bundle' => 250, 'sort' => 0]);
        $this->actingAs($this->memberOf($organisation, 'admin'));
        $order = $this->orders()->create($organisation, ['name' => 'Ann'], [
            ['product' => $pack, 'meta' => ['member_details' => ['summary' => 'ISC 2005', 'class_left' => ['12']]]],
        ]);

        $opened = $this->getJson("/orders/data/{$order->uid}")->assertOk()->json('response_schema.data');
        $item = $opened['items'][0];
        $this->assertSame(['2 × INR 600.00', 'INR 1,200.00', 'INR 700.00', 'INR 500.00'], [$item['count_label'], $item['full_label'], $item['off_label'], $item['total_label']]);
        $this->assertSame(['INR 1,200.00', 'INR 700.00'], [$opened['subtotal_label'], $opened['discount_label']]);
        $this->assertSame([['label' => 'Member Details', 'value' => 'ISC 2005']], $item['notes']);
    }

    public function test_an_order_reads_as_a_card_in_the_list_and_opened(): void
    {
        $organisation = $this->makeOrganisation();
        [, , $bundle] = $this->meetProducts($organisation);
        $this->actingAs($this->memberOf($organisation, 'admin'));
        $uid = (string) Str::uuid7();
        $order = $this->orders()->create($organisation, ['name' => 'Ann', 'phone' => '+91 98000 00001'], [
            ['product' => $bundle, 'meta' => ['person' => 'Rahul Sen', 'role' => 'guest', 'email' => 'rahul@example.test', 'ticket' => $bundle->name, 'user_id' => 7, 'registration' => $uid, 'details' => ['year' => '2021']]],
        ]);

        $row = $this->getJson('/orders/data')->assertOk()->json('response_schema.data.0');
        $this->assertSame(['waiting', '2 items', 'Ann'], [$row['status_tone'], $row['lines_label'], $row['buyer_name']]);
        $this->assertArrayNotHasKey('items', $row);

        $opened = $this->getJson("/orders/data/{$order->uid}")->assertOk()->json('response_schema.data');
        $this->assertCount(2, $opened['items']);
        foreach ($opened['items'] as $item) {
            $this->assertSame('Rahul Sen', $item['for']);
            // Only what people read: no ids, no lists, nothing twice (the bundle's name); an email as it was typed.
            $this->assertSame([['label' => 'Role', 'value' => 'Guest'], ['label' => 'Email', 'value' => 'rahul@example.test']], $item['notes']);
            $this->assertSame($bundle->name, $item['bundle']);
        }
        $this->assertSame((float) $order->discount_total > 0, $opened['discount_label'] !== null);
        $this->assertSame(['Awaiting payment', 'hourglass-half', 'warning'], [$opened['history'][0]['label'], $opened['history'][0]['icon'], $opened['history'][0]['colour']]);
        // The payment in its status' colour; an item with its kind's icon.
        $this->assertSame('warning', $opened['payment_colour']);
        $this->assertEqualsCanonicalizing(['ticket', 'id-card'], array_column($opened['items'], 'icon'));
        $this->assertSame(Order::STATUSES, array_keys(Order::TONES));
    }

    public function test_the_orders_list_uses_its_components_also_one_made_earlier(): void
    {
        $this->seed(CommerceSeeder::class);
        $table = fn () => DB::table('table_schemas')->where('slug', CommerceSeeder::ORDER_TABLE);
        $schema = json_decode($table()->value('schema'), true);
        $this->assertSame(['order.summary', ['component' => 'order.details']], [$schema['row_component'], $schema['record'][0]]);
        foreach (['order.summary' => 'summary', 'order.details' => 'details'] as $key => $kind) {
            $this->assertSame($kind, app(RecordComponents::class)->all()[$key]['kind']);
            preg_match('/data-component-bindings>(.*?)<\/script>/s', app(RecordComponents::class)->template($key)['html'], $found);
            $this->assertIsArray(json_decode($found[1], true), $key);
            $this->assertStringContainsString('class="badge text-bg-__TONE__', json_decode($found[1], true)['__STATUS__']['template']);
        }

        // As a live site has it: no row component, the order as a page part.
        $earlier = $schema;
        unset($earlier['row_component']);
        $earlier['record'][0] = ['html' => '/orders/{uid}/summary', 'title' => 'Order'];
        $table()->update(['schema' => json_encode($earlier)]);
        $this->seed(CommerceSeeder::class);
        $this->assertEquals($schema, json_decode($table()->value('schema'), true));
    }
}
