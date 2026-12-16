<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Client extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    public function scopeLive(Builder $q): Builder
    {
        return $q->whereNull('deleted_at');
    }
}
