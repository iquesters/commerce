<?php

namespace Iquesters\Commerce;

use Illuminate\Support\Facades\DB;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Reports\CommerceNumbers;
use Iquesters\Commerce\Reports\SalesReport;
use Iquesters\Commerce\Support\AccountData;
use Iquesters\Commerce\Support\CommerceNotifications;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Reporting\DashboardNumbers;
use Iquesters\Foundation\Reporting\Report;
use Iquesters\Foundation\Support\Deploying;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\System\Providers\BaseServiceProvider;
use Iquesters\UserInterface\Support\RecordComponents;

class CommerceServiceProvider extends BaseServiceProvider
{
    // Routes, views, migrations, the seeder command (commerce:seed) and the conf
    // are auto-detected by BaseServiceProvider.

    public function register(): void
    {
        parent::register();

        // Its numbers on the module's dashboard, and its reports (drawn by iquesters/report, if installed).
        $this->app->tag([CommerceNumbers::class], DashboardNumbers::TAG);
        $this->app->tag([SalesReport::class], Report::TAG);
    }

    public function boot(): void
    {
        parent::boot();

        // Uids are UUIDv7 now (foundation Support\Uid): old links with their ULIDs still work.
        Uid::acceptLegacyFor('Iquesters\\Commerce\\Http\\Controllers', '2026_12_09_000002_commerce_uids_to_uuid7');

        // Deleting or merging accounts (foundation AccountLifecycle): a payment being checked
        // waits, orders kept with the buyer as "Deleted user", or moved.
        AccountData::register();

        // A new version went live: the time to pay stood still meanwhile (foundation Deploying).
        Deploying::whenOver('commerce', fn (int $seconds) => Order::query()
            ->whereIn('status', [Order::STATUS_AWAITING_PAYMENT, Order::STATUS_REJECTED])
            ->where('pay_by', '>', Deploying::since())
            ->update(['pay_by' => DB::raw('DATE_ADD(pay_by, INTERVAL '.$seconds.' SECOND)')]));

        // Its actions in the activity log, in words (Support\CommerceActivity, OrderAdminController).
        ActivityLog::actions('commerce', [
            'product_created' => 'Added a product',
            'product_changed' => 'Changed a product',
            'product_deleted' => 'Deleted a product',
            'discount_created' => 'Added a discount',
            'discount_changed' => 'Changed a discount',
            'discount_deleted' => 'Deleted a discount',
            'order_cancelled' => 'Cancelled an order',
        ]);

        // What its lists show for a record, in a row and opened (records/{type}/{summary|details}).
        $components = $this->app->make(RecordComponents::class);
        $components->register('product.summary', 'commerce::records.product.summary', 'summary', 'Product (status badge, type, price, stock)');
        $components->register('product.details', 'commerce::records.product.details', 'details', 'Product with its price, stock and a bundle\'s products');
        $components->register('order.summary', 'commerce::records.order.summary', 'summary', 'Order (reference, status badge, buyer, total)');
        $components->register('order.details', 'commerce::records.order.details', 'details', 'Order with its items, buyer and history');

        // Its message: an admin cancelled an order.
        CommerceNotifications::register();
    }
}
