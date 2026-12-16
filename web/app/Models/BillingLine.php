<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A billing line as stored (table invoice_lines), for writing. Lines from Glide have a glide_row_id;
 * lines made by the billing engine (App\Billing\Billing) do not, and only those are ever changed by it.
 */
class BillingLine extends Model
{
    protected $table = 'invoice_lines';

    public const CREATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'due_date' => 'date', 'period_start' => 'date', 'period_end' => 'date', 'invoice_date' => 'date',
            'payment_date' => 'date', 'cn_date' => 'date', 'invoice_first_at' => 'datetime', 'flag_at' => 'datetime', 'flag_ack_at' => 'datetime', 'invoice_updated_at' => 'datetime', 'payment_updated_at' => 'datetime', 'deleted_at' => 'datetime',
            'invoiced' => 'boolean', 'payment_received' => 'boolean', 'cn_issued' => 'boolean',
        ];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(RentalJob::class, 'job_id');
    }
}
