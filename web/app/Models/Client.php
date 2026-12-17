<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Client extends Model
{
    public $timestamps = false;

    // No column filter: a value for a column the database lacks (an update SQL not run yet) fails loudly instead of being dropped.
    protected $guarded = [];

    public function jobs(): HasMany
    {
        return $this->hasMany(RentalJob::class)->whereNull('deleted_at');
    }

    public function scopeLive(Builder $q): Builder
    {
        return $q->whereNull('deleted_at');
    }
}
