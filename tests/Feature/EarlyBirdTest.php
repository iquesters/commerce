<?php

namespace Iquesters\Commerce\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Iquesters\Commerce\Models\Product;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Commerce\Tests\TestCase;

/** Prices that switch by themselves: early bird until a time, or for the first so many. */
class EarlyBirdTest extends TestCase
{
    private function orders(): OrderService
    {
        return app(OrderService::class);
    }

    public function test_a_price_lasts_until_its_time(): void
    {
        $club = $this->makeOrganisation();
        $until = now()->addDays(5)->startOfSecond();
        $product = $this->makeProduct($club, ['price' => 600, 'price_phases' => [['price' => 500, 'until' => $until->toIso8601ZuluString()], ['label' => 'Second lot', 'price' => 550, 'until' => $until->copy()->addDays(5)->toIso8601ZuluString()]]]);

        $this->assertSame(500.0, $product->priceNow());
        $this->assertStringStartsWith('Early bird until', $product->phaseText());
        $this->assertStringEndsWith('then ₹550', $product->phaseText());
        $order = $this->orders()->create($club, ['name' => 'A'], [['product' => $product, 'quantity' => 2]]);
        $this->assertSame(['1200.00', '200.00', '1000.00'], [$order->subtotal, $order->discount_total, $order->total]);
        $this->assertSame('Early bird', $order->lines->first()->meta['price_phase']);

        $this->travelTo($until->copy()->addSecond());
        $this->assertSame([550.0, 'Second lot'], [$product->fresh()->priceNow(), $product->fresh()->phaseNow()->label]);
        $this->travelTo($until->copy()->addDays(6));
        $this->assertSame(600.0, $product->fresh()->priceNow());
        $this->assertNull($product->fresh()->phaseText());
        $this->assertSame('600.00', $this->orders()->create($club, ['name' => 'B'], [['product' => $product]])->total);
        // Before paying, a changed order is at today's price.
        $this->assertSame('1200.00', $this->orders()->change($order->fresh(), [['product' => $product, 'quantity' => 2]])->total);
    }

    public function test_a_price_is_for_the_first_so_many(): void
    {
        $club = $this->makeOrganisation();
        $product = $this->makeProduct($club, ['price' => 600, 'price_phases' => [['price' => 500, 'first' => 3]]]);

        $two = $this->orders()->create($club, ['name' => 'A'], [['product' => $product, 'quantity' => 2]]);
        $this->assertSame('1000.00', $two->total);

        // One left at ₹500: the rest at ₹600, on two lines.
        $three = $this->orders()->create($club, ['name' => 'B'], [['product' => $product, 'quantity' => 3]]);
        $this->assertSame(['1700.00', 2], [$three->total, $three->lines->count()]);
        $this->assertSame([600.0, null], [$product->fresh()->priceNow(), $product->fresh()->phaseText()]);

        // Changing an order: its own early-bird ones count as free for it (the ₹600 ones sold since don't count).
        $quote = $this->orders()->quote($club, [['product' => $product->fresh()]], ['order' => $two]);
        $this->assertSame(500.0, $quote['total']);
        $this->assertSame('1600.00', $this->orders()->change($two->fresh(), [['product' => $product->fresh(), 'quantity' => 3]])->total);

        // Cancelled: its early-bird ones are for the next people.
        $this->orders()->cancel($two->fresh());
        $this->assertSame(500.0, $product->fresh()->priceNow());
        $this->assertSame('1000.00', $this->orders()->create($club, ['name' => 'C'], [['product' => $product->fresh(), 'quantity' => 2]])->total);
        $this->assertSame(600.0, $product->fresh()->priceNow());
    }

    public function test_every_change_locks_the_products_first_then_the_order(): void
    {
        $club = $this->makeOrganisation();
        $one = $this->makeProduct($club, ['name' => 'One', 'price' => 600, 'price_phases' => [['price' => 500, 'first' => 3]]]);
        $two = $this->makeProduct($club, ['name' => 'Two', 'price' => 300]);
        $locks = function (callable $do): array {
            $seen = [];
            DB::listen(function ($query) use (&$seen) {
                if (preg_match('/from `(products|orders)`.*(for update)/s', $query->sql, $m)) {
                    $seen[] = [$m[1], $query->sql];
                }
            });
            $do();
            DB::getEventDispatcher()?->forget(QueryExecuted::class);

            return $seen;
        };

        // Both products by id, however they were chosen; then what each step needs, held already.
        $order = null;
        $create = $locks(function () use (&$order, $club, $one, $two) {
            $order = $this->orders()->create($club, ['name' => 'A'], [['product' => $two], ['product' => $one]]);
        });
        $this->assertSame('products', $create[0][0]);
        preg_match('/in \(([\d, ]+)\).*order by `id` asc/s', $create[0][1], $ids);
        $this->assertEqualsCanonicalizing([$one->id, $two->id], array_map('intval', explode(',', $ids[1] ?? '')));
        $change = $locks(fn () => $this->orders()->change($order->fresh(), [['product' => $one]]));
        $this->assertSame(['products', 'orders'], array_slice(array_column($change, 0), 0, 2));
        $cancel = $locks(fn () => $this->orders()->cancel($order->fresh()));
        $this->assertSame(['products', 'orders'], array_slice(array_column($cancel, 0), 0, 2));
        $this->assertSame(500.0, $one->fresh()->priceNow());
    }

    public function test_a_bundle_is_cheaper_by_what_its_items_are(): void
    {
        $club = $this->makeOrganisation();
        $pass = $this->makeProduct($club, ['name' => 'Pass', 'type' => 'ticket', 'price' => 600, 'price_phases' => [['price' => 500, 'first' => 1]]]);
        $membership = $this->makeProduct($club, ['name' => 'Membership', 'price' => 300]);
        $bundle = $this->makeProduct($club, ['name' => 'Pass with membership', 'type' => 'bundle', 'price' => 700]);
        $bundle->bundleItems()->create(['product_id' => $pass->id, 'quantity' => 1, 'price_in_bundle' => 600, 'sort' => 0]);
        $bundle->bundleItems()->create(['product_id' => $membership->id, 'quantity' => 1, 'price_in_bundle' => 100, 'sort' => 1]);

        $this->assertSame(600.0, $bundle->priceNow());
        // Two: one at the early-bird price.
        $order = $this->orders()->create($club, ['name' => 'A'], [['product' => $bundle, 'quantity' => 2]]);
        $this->assertSame('1300.00', $order->total);
        $this->assertSame(700.0, $bundle->fresh()->priceNow());
    }

    public function test_the_product_form_sets_it(): void
    {
        $club = $this->makeOrganisation();
        $this->actingAs($this->makeUser('super-admin'));
        $values = ['organisation_id' => $club->id, 'name' => 'Membership 2027', 'type' => 'membership', 'kind' => 'virtual', 'price' => 600];

        $this->postJson('/products', $values + ['early_bird' => true, 'early_price' => 700])->assertStatus(422)->assertJsonValidationErrors(['early_price', 'early_until']);
        $this->postJson('/products', $values + ['early_bird' => true, 'early_price' => 500, 'early_first' => 20])->assertCreated();
        $product = Product::query()->sole();
        $this->assertSame(500.0, $product->priceNow());

        // A form that doesn't say keeps it; unticked takes it off.
        $this->putJson('/products/'.$product->uid, $values)->assertOk();
        $this->assertSame(500.0, $product->fresh()->priceNow());
        $this->putJson('/products/'.$product->uid, $values + ['early_bird' => false])->assertOk();
        $this->assertSame(600.0, $product->fresh()->priceNow());
    }
}
