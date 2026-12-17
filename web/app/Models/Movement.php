<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A machine going to site (mob), coming back (demob) or moving between sites. */
class Movement extends Model
{
    public $timestamps = false;

    // No column filter: a value for a column the database lacks (an update SQL not run yet) fails loudly instead of being dropped.
    protected $guarded = [];

    public const KINDS = ['mob' => 'MOB', 'demob' => 'DEMOB', 'location_transfer' => 'Location transfer'];

    protected function casts(): array
    {
        return ['planned_date' => 'date', 'done_at' => 'datetime', 'hourmeter' => 'float'];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(RentalJob::class, 'job_id');
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function scopeLive(Builder $q): Builder
    {
        return $q->whereNull('movements.deleted_at');
    }

    public function isLate(): bool
    {
        return $this->status === 'planned' && $this->planned_date && $this->planned_date->lt(today());
    }

    /** Undo is for mistakes noticed soon after: done within the last UNDO_DAYS days. Older ones are history. */
    public const UNDO_DAYS = 7;

    public function canUndo(): bool
    {
        return $this->status === 'done' && $this->done_at && $this->done_at->gte(now()->subDays(self::UNDO_DAYS));
    }
}
