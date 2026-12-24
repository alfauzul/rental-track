<?php

namespace App\Models;

use App\Models\Concerns\HasHelpers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One visit to a service call (update-77) or one attendance to a workshop task (update-86). Each takes as many as it needs until it is closed. */
class ServiceVisit extends Model
{
    use HasHelpers;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['visited_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime'];
    }

    public function call(): BelongsTo
    {
        return $this->belongsTo(ServiceCall::class, 'call_id');
    }

    /** The workshop task, when it is an attendance to one (update-86) and not a visit to a service call. */
    public function task(): BelongsTo
    {
        return $this->belongsTo(ServiceTask::class, 'task_id');
    }

    /** Made from the attendance recorded before update-77: stays off the timesheets. */
    public function isImported(): bool
    {
        return $this->created_at === null;
    }

    /** Glide kept only the day for most visits. */
    public function when(): string
    {
        return $this->visited_at->format($this->isImported() && $this->visited_at->format('H:i') === '00:00' ? 'j M Y' : 'j M Y, g:i A');
    }

    public function scopeLive(Builder $q): Builder
    {
        return $q->whereNull('service_visits.deleted_at');
    }
}
