<?php

namespace Iquesters\Commerce\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Iquesters\Commerce\Tests\TestCase;
use Iquesters\Foundation\Testing\StopsMigrations;

/** The data conversions of 22 Dec run again after they stopped halfway: nothing lost, nothing twice. */
class StoppedMigrationsTest extends TestCase
{
    use StopsMigrations;

    public function test_early_bird_prices(): void
    {
        $migration = $this->migration('2026_12_22_000001_product_price_phases_table');
        $migration->down();
        $phases = [['label' => 'Early bird', 'price' => 400, 'until' => '2026-12-20T18:30:00Z', 'first' => null], ['label' => 'Second', 'price' => 450, 'until' => null, 'first' => 50]];
        $product = $this->oldRow('products', ['price_phases' => json_encode($phases)]);

        $this->stopAndRunAgain($migration, '/drop.*`price_phases`/');
        $this->assertSame(['Early bird', 'Second'], DB::table('product_price_phases')->where('product_id', $product)->orderBy('position')->pluck('label')->all());

        $migration->down();
        $this->assertEquals($phases, json_decode(DB::table('products')->where('id', $product)->value('price_phases'), true));
        $migration->up();
    }

    public function test_order_lines(): void
    {
        $migration = $this->migration('2026_12_22_000002_order_line_meta_to_tables');
        $migration->down();
        $order = $this->oldRow('orders', []);
        $line = $this->oldRow('order_lines', ['order_id' => $order, 'meta' => json_encode(['price_phase' => 'Early bird', 'code' => 'TTV10', '_reserved' => ['7' => 2], 'user_id' => 5, 'details' => ['batch' => '1998']])]);

        $this->stopAndRunAgain($migration, '/drop.*`meta`/');
        $row = DB::table('order_lines')->where('id', $line)->first();
        $this->assertSame(['Early bird', 'TTV10'], [$row->price_phase, $row->discount_code]);
        $this->assertSame([2], DB::table('order_reservations')->where('order_id', $order)->pluck('quantity')->map(fn ($n) => (int) $n)->all());
        $metas = DB::table('order_line_metas')->where('ref_parent', $line)->orderBy('meta_key')->get();
        $this->assertSame(['details.batch' => '1998', 'user_id' => '5'], $metas->pluck('meta_value', 'meta_key')->all());
        $this->assertSame([0, 0], $metas->pluck('created_by')->map(fn ($id) => $id === null ? null : (int) $id)->all());
    }

    private function migration(string $name): object
    {
        return require __DIR__."/../../database/migrations/{$name}.php";
    }
}
