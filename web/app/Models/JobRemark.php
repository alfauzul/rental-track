<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JobRemark extends Model
{
    public $timestamps = false;

    // No column filter: a value for a column the database lacks (an update SQL not run yet) fails loudly instead of being dropped.
    protected $guarded = [];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'edited_at' => 'datetime'];
    }

    /** The person who wrote it, or an admin. Notes the app writes itself (swaps, undo) are not edited. */
    public function canEdit(?Staff $me): bool
    {
        if (! $me) {
            return false;
        }

        return $me->isAdmin() || ($this->author !== null && strcasecmp(trim($this->author), trim($me->name)) === 0);
    }
}
