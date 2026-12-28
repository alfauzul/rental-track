<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read-only view: service due per machine (next PM = the last quarterly PM + the months in Settings > Service). */
class MachineServiceDue extends Model
{
    protected $table = 'machine_service_due';

    protected $primaryKey = 'machine_id';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['overdue' => 'boolean', 'on_rent' => 'boolean', 'last_pm_date' => 'date', 'next_pm_due' => 'date', 'hours_since_pm' => 'float'];
    }
}
