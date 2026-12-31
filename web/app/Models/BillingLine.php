<?php

namespace App\Models;

use App\Billing\Billing;
use App\Billing\DailySummary;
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

    // No column filter: a value for a column the database lacks (an update SQL not run yet) fails loudly instead of being dropped.
    protected $guarded = [];

    /** A new entry is emailed at once, but not the next periods of running rentals: those are in the morning list. */
    protected static function booted(): void
    {
        static::created(fn (self $l) => Billing::inDailyRun() || DailySummary::entryAdded((int) $l->id));
    }

    protected function casts(): array
    {
        return [
            'due_date' => 'date', 'period_start' => 'date', 'period_end' => 'date', 'invoice_date' => 'date',
            'payment_date' => 'date', 'cn_date' => 'date', 'invoice_first_at' => 'datetime', 'flag_at' => 'datetime', 'flag_ack_at' => 'datetime', 'invoice_updated_at' => 'datetime', 'payment_updated_at' => 'datetime', 'deleted_at' => 'datetime',
            'invoiced' => 'boolean', 'payment_received' => 'boolean', 'cn_issued' => 'boolean', 'manual' => 'boolean',
        ];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(RentalJob::class, 'job_id');
    }

    /** Net amount to be paid: the invoiced amount less any credit note. */
    public function netAmount(): float
    {
        return (float) ($this->invoiced_amount ?? $this->amount_to_invoice) - (float) ($this->cn_amount ?? 0);
    }

    /**
     * Sets "payment received" from the payment records: received once they add up to the net amount, dated
     * by the latest payment. Called after a payment or credit note is added or removed.
     */
    public function refreshPaid(string $by): void
    {
        $live = Payment::where('line_id', $this->id)->whereNull('deleted_at');
        $paid = (float) (clone $live)->sum('amount');
        $last = (clone $live)->orderByDesc('payment_date')->orderByDesc('id')->first();
        $full = $this->invoiced && $paid > 0 && $paid >= $this->netAmount() - 0.005;
        $this->update([
            'payment_received' => $full,
            'payment_date' => $full ? $last?->payment_date : null,
            'payment_received_by' => $full ? $last?->created_by : null,
            'payment_updated_at' => now(), 'updated_by' => $by,
        ]);
    }
}
