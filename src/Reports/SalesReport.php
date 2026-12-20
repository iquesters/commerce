<?php

namespace Iquesters\Commerce\Reports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\Product;
use Iquesters\Foundation\Reporting\Report;
use Iquesters\Foundation\Reporting\ReportScope;

/** What was sold: one row per line of an order (a ticket, a membership, a donation…). */
class SalesReport extends Report
{
    private const TONES = [
        Order::STATUS_AWAITING_PAYMENT => 'wait',
        Order::STATUS_UNDER_REVIEW => 'wait',
        Order::STATUS_PAID => 'good',
        Order::STATUS_REJECTED => 'bad',
        Order::STATUS_CANCELLED => 'off',
    ];

    public function key(): string
    {
        return 'sales';
    }

    public function title(): string
    {
        return 'Sales';
    }

    public function group(): string
    {
        return 'Money';
    }

    public function description(): string
    {
        return 'Everything people ordered: tickets, memberships, donations and more.';
    }

    public function icon(): string
    {
        return 'fas fa-cart-shopping';
    }

    public function query(ReportScope $scope): Builder
    {
        return DB::table('order_lines')
            ->join('orders', 'orders.id', '=', 'order_lines.order_id')
            ->join('organisations', 'organisations.id', '=', 'orders.organisation_id')
            ->whereIn('orders.organisation_id', $scope->organisationIds);
    }

    public function dateColumn(): string
    {
        return 'orders.created_at';
    }

    public function dateLabel(): string
    {
        return 'Order date';
    }

    public function columns(ReportScope $scope): array
    {
        return [
            'date' => ['label' => 'Date', 'type' => 'datetime', 'sql' => 'orders.created_at'],
            'reference' => ['label' => 'Order', 'type' => 'text', 'sql' => 'orders.reference', 'search' => true],
            'type' => ['label' => 'Type', 'type' => 'status', 'sql' => 'order_lines.product_type', 'options' => $this->types()],
            'item' => ['label' => 'Item', 'type' => 'text', 'sql' => 'order_lines.description', 'search' => true],
            'buyer' => ['label' => 'Buyer', 'type' => 'text', 'sql' => 'orders.buyer_name', 'search' => true],
            'email' => ['label' => 'Email', 'type' => 'text', 'sql' => 'orders.buyer_email', 'search' => true, 'default' => false],
            'phone' => ['label' => 'Mobile', 'type' => 'text', 'sql' => 'orders.buyer_phone', 'search' => true, 'default' => false],
            'organisation' => ['label' => 'Organisation', 'type' => 'text', 'sql' => 'organisations.name', 'default' => count($scope->organisationIds) > 1],
            'quantity' => ['label' => 'Quantity', 'type' => 'number', 'sql' => 'order_lines.quantity'],
            'price' => ['label' => 'Price', 'type' => 'money', 'sql' => 'order_lines.unit_price', 'default' => false],
            'code' => ['label' => 'Code used', 'type' => 'text', 'sql' => 'orders.discount_code', 'search' => true, 'default' => false],
            'paid_on' => ['label' => 'Paid on', 'type' => 'datetime', 'sql' => 'orders.paid_at', 'default' => false],
            'status' => ['label' => 'Status', 'type' => 'status', 'sql' => 'orders.status', 'options' => $this->statuses()],
            'amount' => ['label' => 'Amount', 'type' => 'money', 'sql' => 'order_lines.line_total'],
        ];
    }

    public function filters(ReportScope $scope): array
    {
        $filters = [
            'type' => ['label' => 'Type', 'all' => 'All types', 'sql' => 'order_lines.product_type', 'options' => array_map(fn ($t) => $t[0], $this->types())],
            'status' => ['label' => 'Status', 'all' => 'All statuses', 'sql' => 'orders.status', 'options' => Order::LABELS],
            'item' => ['label' => 'Item', 'all' => 'All items', 'sql' => 'order_lines.description', 'options' => $this->query($scope)
                ->select('order_lines.description')->distinct()->orderBy('order_lines.description')->limit(200)->pluck('description', 'description')->all()],
        ];
        if (count($scope->organisationIds) > 1) {
            $filters['organisation'] = ['label' => 'Organisation', 'all' => 'All organisations', 'sql' => 'organisations.uid',
                'options' => DB::table('organisations')->whereIn('id', $scope->organisationIds)->orderBy('name')->pluck('name', 'uid')->all()];
        }

        return $filters;
    }

    public function quickFilters(): array
    {
        return [
            ['label' => 'Paid', 'set' => ['status' => Order::STATUS_PAID]],
            ['label' => 'Waiting to be paid', 'set' => ['status' => Order::STATUS_AWAITING_PAYMENT]],
        ];
    }

    public function totals(): array
    {
        return [
            'paid' => ['label' => 'Paid', 'type' => 'money', 'sql' => "COALESCE(SUM(CASE WHEN orders.status = 'paid' THEN order_lines.line_total ELSE 0 END), 0)"],
            'all' => ['label' => 'All orders', 'type' => 'money', 'sql' => "COALESCE(SUM(CASE WHEN orders.status <> 'cancelled' THEN order_lines.line_total ELSE 0 END), 0)"],
            'items' => ['label' => 'Items', 'type' => 'number', 'sql' => "COALESCE(SUM(CASE WHEN orders.status <> 'cancelled' THEN order_lines.quantity ELSE 0 END), 0)"],
            'orders' => ['label' => 'Orders', 'type' => 'number', 'sql' => "COUNT(DISTINCT CASE WHEN orders.status <> 'cancelled' THEN orders.id END)"],
        ];
    }

    public function cards(ReportScope $scope): array
    {
        [$month, , $review, $waiting] = (new CommerceNumbers)->numbers($scope);

        return [
            $waiting + ['icon' => 'far fa-hourglass-half'],
            $review + ['icon' => 'far fa-clock'],
            $month + ['icon' => 'fas fa-indian-rupee-sign', 'main' => true],
        ];
    }

    public function charts(): array
    {
        return [
            ['key' => 'time', 'title' => 'Orders over time', 'type' => 'line', 'total' => 'all'],
            ['key' => 'type', 'title' => 'By type', 'type' => 'donut', 'total' => 'all', 'by' => 'order_lines.product_type', 'options' => $this->types()],
            ['key' => 'item', 'title' => 'Best sellers', 'type' => 'bar', 'total' => 'all', 'by' => 'order_lines.description'],
        ];
    }

    public function rowId(): ?string
    {
        return 'orders.uid';
    }

    public function detailUrl(string $id): ?string
    {
        return Route::has('orders.summary') ? route('orders.summary', $id, false) : null;
    }

    /** @return array<string, array{0: string, 1: string}> */
    private function types(): array
    {
        return collect(Product::TYPES)->mapWithKeys(fn (string $type) => [$type => [ucfirst($type), 'plain']])->all();
    }

    /** @return array<string, array{0: string, 1: string}> */
    private function statuses(): array
    {
        return collect(Order::LABELS)->map(fn (string $label, string $status) => [$label, self::TONES[$status] ?? 'off'])->all();
    }
}
