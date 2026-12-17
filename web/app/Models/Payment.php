<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A payment received against an invoice line. An invoice can be paid in parts. */
class Payment extends Model
{
    public $timestamps = false;

    // No column filter: a value for a column the database lacks (an update SQL not run yet) fails loudly instead of being dropped.
    protected $guarded = [];

    protected function casts(): array
    {
        return ['payment_date' => 'date', 'amount' => 'decimal:2', 'created_at' => 'datetime', 'deleted_at' => 'datetime'];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(InvoiceLine::class, 'line_id');
    }

    public function scopeLive(Builder $q): void
    {
        $q->whereNull('payments.deleted_at');
    }
}
