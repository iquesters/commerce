<?php

use Illuminate\Database\Migrations\Migration;
use Iquesters\Foundation\Database\SchemaHardening;

/**
 * One value per product and key, as the other meta tables have (foundation's SchemaHardening:
 * a key saved twice keeps its newest row; there were none on the databases checked).
 */
return new class extends Migration
{
    public function up(): void
    {
        SchemaHardening::uniqueMetaKeys('product_metas');
    }

    public function down(): void
    {
        SchemaHardening::dropUniqueMetaKeys('product_metas');
    }
};
