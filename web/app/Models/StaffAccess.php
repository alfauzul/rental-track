<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A per-person override of a role's default access to one module. */
class StaffAccess extends Model
{
    protected $table = 'staff_access';

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = null;

    protected $fillable = ['staff_id', 'module', 'level'];
}
