<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Workshop task on a machine (Glide "Status Service"). An open task puts the machine In service. */
class ServiceTask extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['done' => 'boolean', 'added_at' => 'datetime', 'done_at' => 'datetime', 'target_date' => 'date'];
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(RentalJob::class, 'job_id');
    }

    public function scopeLive(Builder $q): Builder
    {
        return $q->whereNull('service_tasks.deleted_at');
    }
}
