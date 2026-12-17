<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Billing lines with their stage and net amount, from the invoice_status view (read-only; write through BillingLine). */
class InvoiceLine extends Model
{
    protected $table = 'invoice_status';

    public const STAGES = ['to_be_invoiced' => 'To invoice', 'pending_payment' => 'Awaiting payment', 'payment_overdue' => 'Payment overdue', 'payment_received' => 'Paid'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'due_date' => 'date', 'period_start' => 'date', 'period_end' => 'date', 'invoice_date' => 'date', 'payment_date' => 'date',
            'cn_date' => 'date', 'invoice_first_at' => 'datetime', 'flag_at' => 'datetime', 'flag_ack_at' => 'datetime', 'invoice_updated_at' => 'datetime', 'payment_updated_at' => 'datetime', 'payment_due_date' => 'date', 'invoiced' => 'boolean', 'payment_received' => 'boolean', 'cn_issued' => 'boolean',
        ];
    }

    /** Credit-note lists: CNs still to issue, and CNs issued. */
    public const CN_LISTS = ['to_issue' => 'To issue', 'issued' => 'Issued'];

    /**
     * Credit notes. To issue: the app's credit lines (early end) without a CN no. yet, and Glide lines with a
     * CN amount or number but not marked issued. Issued: every CN recorded on an invoice (the copy kept on
     * a credit line is left out, so each CN is listed once).
     */
    public function scopeCreditNotes(Builder $q, string $list): void
    {
        if ($list === 'issued') {
            $q->whereNull('credit_for_id')->where('cn_issued', true);
        } else {
            $q->where(fn ($w) => $w->where(fn ($a) => $a->whereNotNull('credit_for_id')->whereNull('cn_no'))
                ->orWhere(fn ($a) => $a->whereNull('credit_for_id')->where('cn_issued', false)->where(fn ($b) => $b->whereNotNull('cn_no')->orWhere('cn_amount', '>', 0))));
        }
    }

    /** The CN amount: recorded amount, or for a credit line not issued yet, what the app worked out. */
    public function cnAmount(): float
    {
        return $this->cn_amount !== null ? (float) $this->cn_amount : abs((float) $this->amount_to_invoice);
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(RentalJob::class, 'job_id');
    }

    /**
     * Lines at one stage. Written on the base columns rather than `stage = ?`: the view's text
     * collation depends on how the server created it, and comparing it can fail.
     */
    public function scopeAtStage(Builder $q, string $stage): void
    {
        match ($stage) {
            // Glide added a negative line whenever a job was cut short; those are adjustments, not invoices to issue.
            // The app's own credit lines (early end) stay here until their CN is recorded.
            'to_be_invoiced' => $q->where('invoiced', false)->where(fn ($w) => $w
                ->where(fn ($a) => $a->whereNull('credit_for_id')->where(fn ($b) => $b->whereNull('amount_to_invoice')->orWhere('amount_to_invoice', '>', 0)))
                ->orWhere(fn ($a) => $a->whereNotNull('credit_for_id')->whereNull('cn_no'))),
            'payment_received' => $q->where('invoiced', true)->where('payment_received', true),
            'payment_overdue' => $q->where('invoiced', true)->where('payment_received', false)->whereRaw('payment_due_date < CURRENT_DATE'),
            'pending_payment' => $q->where('invoiced', true)->where('payment_received', false)
                ->where(fn ($w) => $w->whereNull('payment_due_date')->orWhereRaw('payment_due_date >= CURRENT_DATE')),
            default => $q->whereRaw('1 = 0'),
        };
    }

    /** What the line is worth now: the invoiced amount once invoiced, else the amount the rules give. */
    public function amount(): float
    {
        return (float) ($this->invoiced ? $this->invoiced_amount : $this->amount_to_invoice);
    }

    /** Flagged for accounts (e.g. machine swapped) and not yet acknowledged. */
    public function needsAttention(): bool
    {
        return $this->flag_note && ! $this->flag_ack_at;
    }

    public function stageClass(): string
    {
        return match ($this->stage) {
            'to_be_invoiced', 'payment_overdue' => 'orange',
            'payment_received' => 'green',
            default => '',
        };
    }
}
