<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A progress note on a workshop task (what was found, parts ordered, work done), with optional photos on Drive. */
class ServiceTaskUpdate extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['photo_ids' => 'array', 'added_at' => 'datetime', 'edited_at' => 'datetime'];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(ServiceTask::class, 'task_id');
    }

    /** Links that open each photo through the app (staff need no Drive access). */
    public function photoLinks(): array
    {
        return array_map(fn ($id) => route('files.drive', $id), $this->photo_ids ?? []);
    }
}
