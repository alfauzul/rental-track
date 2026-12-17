<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Vehicle extends Model
{
    public $timestamps = false;

    // No column filter: a value for a column the database lacks (an update SQL not run yet) fails loudly instead of being dropped.
    protected $guarded = [];
}
