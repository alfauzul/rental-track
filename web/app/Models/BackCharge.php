<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A charge to the client on top of the rental (repairs, fuel, extra MOB...), billed on its own invoice. */
class BackCharge extends Model
{
    public const LISTS = ['all' => 'All', 'to_issue' => 'To issue', 'issued' => 'Issued'];

    public $timestamps = false;

    // No column filter: a value for a column the database lacks (an update SQL not run yet) fails loudly instead of being dropped.
    protected $guarded = [];

    protected function casts(): array
    {
        return ['issued' => 'boolean', 'invoice_date' => 'date', 'created_at' => 'datetime', 'deleted_at' => 'datetime'];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(RentalJob::class, 'job_id');
    }
}
