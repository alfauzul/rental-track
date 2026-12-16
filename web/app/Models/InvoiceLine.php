<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Billing lines with their stage, from the invoice_status view (read-only here; accounts screens come in Phase 3). */
class InvoiceLine extends Model
{
    protected $table = 'invoice_status';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['due_date' => 'date', 'period_start' => 'date', 'period_end' => 'date', 'invoice_date' => 'date', 'invoiced' => 'boolean', 'payment_received' => 'boolean'];
    }
}
