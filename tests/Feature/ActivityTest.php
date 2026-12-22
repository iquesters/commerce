<?php

namespace Iquesters\Commerce\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Iquesters\Commerce\Database\Seeders\CommerceSeeder;
use Iquesters\Commerce\Models\Product;
use Iquesters\Commerce\Models\ProductDiscount;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Commerce\Tests\TestCase;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Models\Activity;
use Iquesters\Organisation\Models\Organisation;

/** Who changed a price, a discount or cancelled an order (foundation's activity log). */
class ActivityTest extends TestCase
{
    private Organisation $organisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CommerceSeeder::class);
        $this->organisation = $this->makeOrganisation();
        $this->actingAs($this->memberOf($this->organisation, 'admin'));
        Activity::query()->delete();
    }

    /** @return array<int, array{0: string, 1: array<string, string>}> action, details (without the device) */
    private function entries(): array
    {
        return Activity::query()->orderBy('id')->get()
            ->map(fn (Activity $a) => [$a->action, array_diff_key($a->metaValues(), array_flip(ActivityLog::DEVICE_KEYS))])->all();
    }

    private function assertNowhere(string ...$words): void
    {
        $rows = json_encode([DB::table('activities')->get(), DB::table('activity_metas')->get()]);
        foreach ($words as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $rows);
        }
    }

    public function test_a_product_with_its_old_and_new_price(): void
    {
        $values = ['organisation_id' => $this->organisation->id, 'name' => 'Annual', 'type' => 'membership', 'kind' => 'virtual', 'price' => 1200,
            'validity' => 'fixed', 'valid_from' => '2027-01-01', 'valid_until' => '2027-12-31', 'track_stock' => true, 'stock_quantity' => 50, 'early_bird' => false];
        $this->postJson('/products', $values)->assertCreated();
        $product = Product::query()->sole();
        $this->putJson("/products/{$product->uid}", $values)->assertOk(); // nothing changed
        $this->assertEquals([['commerce.product_created', ['name' => 'Annual', 'type' => 'membership', 'price' => '1200.00', 'currency' => 'INR', 'status' => 'active']]], $this->entries());

        $this->putJson("/products/{$product->uid}", ['price' => 1500, 'stock_quantity' => 40, 'valid_until' => '2028-01-31', 'description' => 'Ask rahul@ttv.test'] + $values)->assertOk();
        // Only a price step: the product's own columns stay as they are.
        $this->putJson("/products/{$product->uid}", ['price' => 1500, 'stock_quantity' => 40, 'valid_until' => '2028-01-31', 'description' => 'Ask rahul@ttv.test',
            'early_bird' => true, 'early_price' => 1000, 'early_first' => 20] + $values)->assertOk();

        $this->assertEquals([
            ['commerce.product_changed', ['old.price' => '1200.00', 'new.price' => '1500.00', 'old.valid_until' => '2027-12-31', 'new.valid_until' => '2028-01-31',
                'old.stock_quantity' => '50', 'new.stock_quantity' => '40', 'also_changed' => 'description']],
            ['commerce.product_changed', ['new.price_steps' => 'Early bird 1000.00, first 20']],
        ], array_slice($this->entries(), 1));
        $entry = Activity::query()->latest('id')->first();
        $this->assertSame([$product->uid, $this->organisation->id, auth()->id()], [$entry->record_uid, (int) $entry->organisation_id, (int) $entry->user_id]);
        $this->assertSame(auth()->id(), (int) $entry->created_by);
        $this->assertNowhere('rahul', 'ttv.test');
    }

    public function test_a_bundles_items_saved_again_are_no_change(): void
    {
        $pass = $this->makeProduct($this->organisation, ['name' => 'Pass', 'type' => 'ticket', 'price' => 500]);
        $plan = $this->makeProduct($this->organisation, ['name' => 'Plan', 'price' => 600]);
        $values = fn (int $first, int $second) => ['organisation_id' => $this->organisation->id, 'name' => 'Both', 'type' => 'bundle', 'kind' => 'virtual', 'price' => 1000,
            'bundle_items' => [['product_id' => $pass->id, 'price_in_bundle' => $first], ['product_id' => $plan->id, 'price_in_bundle' => $second]]];
        $this->postJson('/products', $values(400, 600))->assertCreated();
        $bundle = Product::query()->where('type', 'bundle')->sole();
        $this->putJson("/products/{$bundle->uid}", $values(400, 600))->assertOk();
        $this->putJson("/products/{$bundle->uid}", $values(500, 500))->assertOk();

        $entries = $this->entries();
        // The two made by code (as the event module does) are not an admin's save.
        $this->assertSame(['commerce.product_created', 'commerce.product_changed'], array_column($entries, 0));
        $this->assertEquals(['old.bundle_items' => "1 × product {$pass->id} at 400.00; 1 × product {$plan->id} at 600.00",
            'new.bundle_items' => "1 × product {$pass->id} at 500.00; 1 × product {$plan->id} at 500.00"], $entries[1][1]);
    }

    public function test_a_discount_without_its_code_and_name(): void
    {
        Log::spy();
        $values = ['organisation_id' => $this->organisation->id, 'name' => 'For Rahul Sen', 'kind' => 'percent', 'value' => 20, 'code' => 'RAHUL-FREE', 'valid_until' => '2027-01-31T18:00'];
        $this->postJson('/products/discounts', $values)->assertCreated();
        $discount = ProductDiscount::query()->sole();
        $url = "/products/discounts/{$discount->uid}";
        $this->putJson($url, $values)->assertOk(); // nothing changed
        $this->putJson($url, ['value' => 100, 'code' => 'RAHUL-2', 'status' => 'inactive'] + $values)->assertOk();
        $this->putJson($url, ['value' => 100, 'code' => 'RAHUL-2', 'status' => 'inactive', 'name' => 'For Asha Rao'] + $values)->assertOk();
        $discount->delete();

        $this->assertEquals([
            ['commerce.discount_created', ['kind' => 'percent', 'value' => '20.00', 'status' => 'active', 'with_a_code' => 'Yes']],
            ['commerce.discount_changed', ['old.value' => '20.00', 'new.value' => '100.00', 'old.status' => 'active', 'new.status' => 'inactive', 'also_changed' => 'code']],
            ['commerce.discount_changed', ['also_changed' => 'name']],
            ['commerce.discount_deleted', []],
        ], $this->entries());
        $this->assertSame([$this->organisation->id], Activity::query()->distinct()->pluck('organisation_id')->map(fn ($id) => (int) $id)->all());
        $this->assertNowhere('rahul', 'asha');
        Log::shouldHaveReceived('info')->withArgs(fn ($line, $context = []) => str_contains($line, 'Discount changed') && ! str_contains(json_encode($context), 'RAHUL'))->twice();
    }

    public function test_an_order_cancelled_by_an_admin_is_an_entry_and_every_cancelled_one_a_log_line(): void
    {
        Log::spy();
        $product = $this->makeProduct($this->organisation);
        $orders = app(OrderService::class);
        $order = fn () => $orders->create($this->organisation, ['name' => 'Rahul Sen', 'email' => 'rahul@ttv.test', 'phone' => '+919800000001'], [['product' => $product]]);

        $first = $order();
        $this->postJson("/orders/{$first->uid}/cancel", ['reason' => 'Rahul asked for it'])->assertOk();
        $this->postJson("/orders/{$first->uid}/cancel", ['reason' => 'Again'])->assertUnprocessable();
        $orders->cancel($order(), 'By another module');

        $this->assertEquals([['commerce.order_cancelled', ['order' => $first->reference, 'total' => '1000.00', 'currency' => 'INR', 'old.status' => 'awaiting_payment', 'new.status' => 'cancelled']]], $this->entries());
        $this->assertSame($first->uid, Activity::query()->value('record_uid'));
        $this->assertNowhere('rahul', 'ttv.test', '9800000001');
        Log::shouldHaveReceived('info')->withArgs(fn ($line, $context = []) => str_contains($line, 'Order cancelled') && ! str_contains(json_encode($context), 'ahul'))->twice();
    }
}
