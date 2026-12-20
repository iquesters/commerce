<?php

namespace Iquesters\Commerce;

use Iquesters\Commerce\Reports\CommerceNumbers;
use Iquesters\Commerce\Reports\SalesReport;
use Iquesters\Commerce\Support\AccountData;
use Iquesters\Foundation\Reporting\DashboardNumbers;
use Iquesters\Foundation\Reporting\Report;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\System\Providers\BaseServiceProvider;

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
    }
}
