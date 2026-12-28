<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Workshop task on a machine (Glide "Status Service"). An open task puts the machine In service. */
class ServiceTask extends Model
{
    use Concerns\HasHelpers;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['done' => 'boolean', 'added_at' => 'datetime', 'done_at' => 'datetime', 'target_date' => 'date'];
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class)->withTrashed(); // records keep a deleted machine's ID
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(RentalJob::class, 'job_id');
    }

    /** Progress notes, newest first. */
    public function updates(): HasMany
    {
        return $this->hasMany(ServiceTaskUpdate::class, 'task_id')->whereNull('deleted_at')->orderByDesc('added_at')->orderByDesc('id');
    }

    /** Attendances, oldest first: a task can take more than one day (update-86). */
    public function visits(): HasMany
    {
        return $this->hasMany(ServiceVisit::class, 'task_id')->whereNull('deleted_at')->orderBy('visited_at')->orderBy('id');
    }

    public function latestUpdate(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(ServiceTaskUpdate::class, 'task_id')->ofMany(['id' => 'max'], fn ($q) => $q->whereNull('deleted_at'));
    }

    public function scopeLive(Builder $q): Builder
    {
        return $q->whereNull('service_tasks.deleted_at');
    }
}
