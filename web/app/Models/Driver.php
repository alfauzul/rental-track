<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Driver extends Model
{
    public $timestamps = false;

    // No column filter: a value for a column the database lacks (an update SQL not run yet) fails loudly instead of being dropped.
    protected $guarded = [];

    public function scopeLive(Builder $q): Builder
    {
        return $q->whereNull('deleted_at');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(Movement::class)->whereNull('deleted_at');
    }

    /** The vehicle in the Vehicle list with this driver's usual plate no. */
    public function vehicle(): ?Vehicle
    {
        return $this->plate_no
            ? Vehicle::live()->whereRaw("UPPER(REPLACE(plate_no, ' ', '')) = ?", [Vehicle::plateKey($this->plate_no)])->first()
            : null;
    }
}
