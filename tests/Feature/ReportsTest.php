<?php

namespace Iquesters\Commerce\Tests\Feature;

use Iquesters\Commerce\Database\Seeders\CommerceSeeder;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Reports\CommerceNumbers;
use Iquesters\Commerce\Reports\SalesReport;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Commerce\Tests\TestCase;
use Iquesters\Foundation\Reporting\Report;
use Iquesters\Foundation\Reporting\ReportScope;
use Iquesters\Organisation\Models\Organisation;

class ReportsTest extends TestCase
{
    private function order(Organisation $organisation, float $price, string $status): Order
    {
        $order = app(OrderService::class)->create($organisation, ['name' => 'Rahul Sen'], [['product' => $this->makeProduct($organisation, ['price' => $price])]], ['prefix' => 'T']);
        $order->forceFill(['status' => $status, 'paid_at' => $status === Order::STATUS_PAID ? now() : null])->saveQuietly();

        return $order;
    }

    public function test_the_dashboard_shows_the_numbers_of_the_organisations_one_administers(): void
    {
        $this->seed(CommerceSeeder::class);
        $mine = $this->makeOrganisation('Mine');
        $other = $this->makeOrganisation('Other');
        $this->order($mine, 1000, Order::STATUS_PAID);
        $this->order($mine, 300, Order::STATUS_UNDER_REVIEW);
        $this->order($mine, 70, Order::STATUS_AWAITING_PAYMENT);
        $this->order($mine, 9, Order::STATUS_CANCELLED);
        $this->order($other, 55555, Order::STATUS_PAID);

        $this->assertSame([1000.0, 1000.0, 300.0, 70.0], array_column((new CommerceNumbers)->numbers(new ReportScope([$mine->id])), 'value'));
        $this->actingAs($this->memberOf($mine, 'admin'))->get('/dashboard/commerce')->assertOk()
            ->assertSee('Sales so far')->assertSee('₹1,000')->assertDontSee('55,555')
            // The report module isn't installed here.
            ->assertDontSee('See the full report');
        // A super-admin chooses an organisation first.
        $this->actingAs($this->makeUser('super-admin'))->get('/dashboard/commerce')->assertOk()->assertDontSee('Sales so far');
    }

    public function test_the_sales_report(): void
    {
        $mine = $this->makeOrganisation('Mine');
        $this->order($mine, 1000, Order::STATUS_PAID);
        $this->order($mine, 300, Order::STATUS_CANCELLED);
        $this->order($this->makeOrganisation('Other'), 500, Order::STATUS_PAID);

        $this->assertContains(SalesReport::class, collect(app()->tagged(Report::TAG))->map(fn ($r) => $r::class)->all());
        $report = new SalesReport;
        $scope = new ReportScope([$mine->id]);
        $query = $report->query($scope);
        foreach ($report->columns($scope) as $key => $column) {
            $query->selectRaw("{$column['sql']} as col_{$key}");
        }
        $rows = $query->orderByRaw($report->rowId())->get();
        $this->assertSame(['1000.00', '300.00'], $rows->pluck('col_amount')->sortDesc()->values()->all());
        $this->assertSame(['membership'], $rows->pluck('col_type')->unique()->all());

        $totals = $report->query($scope);
        foreach ($report->totals() as $key => $total) {
            $totals->selectRaw("{$total['sql']} as t_{$key}");
        }
        $totals = $totals->first();
        $this->assertEquals([1000, 1000, 1, 1], [$totals->t_paid, $totals->t_all, $totals->t_items, $totals->t_orders]);
        $this->assertSame(['Annual membership' => 'Annual membership'], $report->filters($scope)['item']['options']);
        $this->assertArrayNotHasKey('organisation', $report->filters($scope));
        $this->assertArrayNotHasKey('organisation', $report->filters(new ReportScope([$mine->id, 2])), 'chosen at the top of the page');
        $this->assertCount(3, $report->cards($scope));
        foreach ($report->charts() as $chart) {
            $this->assertArrayHasKey($chart['total'], $report->totals());
        }
    }
}
