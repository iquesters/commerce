<?php

namespace Iquesters\Commerce;

use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\System\Providers\BaseServiceProvider;

class CommerceServiceProvider extends BaseServiceProvider
{
    // Routes, views, migrations, the seeder command (commerce:seed) and the conf
    // are auto-detected by BaseServiceProvider.

    public function boot(): void
    {
        parent::boot();

        // Uids are UUIDv7 now (foundation Support\Uid): old links with their ULIDs still work.
        Uid::acceptLegacyFor('Iquesters\\Commerce\\Http\\Controllers');
    }
}
