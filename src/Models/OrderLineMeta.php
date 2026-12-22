<?php

namespace Iquesters\Commerce\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What the module selling a line notes on it (event: the person, meal, ticket…; payment: the donor…). */
class OrderLineMeta extends Model
{
    protected $table = 'order_line_metas';

    protected $fillable = ['ref_parent', 'meta_key', 'meta_value', 'status', 'created_by', 'updated_by'];

    public function line(): BelongsTo
    {
        return $this->belongsTo(OrderLine::class, 'ref_parent');
    }
}
