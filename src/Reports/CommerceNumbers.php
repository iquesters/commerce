<?php

namespace Iquesters\Commerce\Reports;

use Illuminate\Support\Carbon;
use Iquesters\Commerce\Models\Order;
use Iquesters\Foundation\Reporting\DashboardNumbers;
use Iquesters\Foundation\Reporting\ReportScope;

/** The commerce dashboard's numbers: this month's sales, and what is still to come. */
class CommerceNumbers implements DashboardNumbers
{
    public function module(): string
    {
        return 'commerce';
    }

    public function reportKey(): ?string
    {
        return 'sales';
    }

    public function numbers(ReportScope $scope): array
    {
        $month = Carbon::now($scope->timezone)->startOfMonth()->utc();
        $orders = fn () => Order::query()->whereIn('organisation_id', $scope->organisationIds);
        $paid = fn () => $orders()->where('status', Order::STATUS_PAID);

        return [
            ['label' => 'Sales', 'value' => (float) $paid()->where('paid_at', '>=', $month)->sum('total'), 'type' => 'money', 'note' => 'Paid this month'],
            ['label' => 'Sales so far', 'value' => (float) $paid()->sum('total'), 'type' => 'money', 'note' => 'All paid orders'],
            ['label' => 'To be checked', 'value' => (float) $orders()->where('status', Order::STATUS_UNDER_REVIEW)->sum('total'), 'type' => 'money', 'note' => 'Payment details sent'],
            ['label' => 'Waiting to be paid', 'value' => (float) $orders()->whereIn('status', [Order::STATUS_AWAITING_PAYMENT, Order::STATUS_REJECTED])->sum('total'), 'type' => 'money', 'note' => 'Orders not paid yet'],
        ];
    }
}
