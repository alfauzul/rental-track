<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/** PM / PDI / Receiving / other inspection report (Service App), PM-B-/PM-S- numbered. */
class InspectionReport extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public const KINDS = ['pm' => 'PM', 'pdi' => 'PDI', 'receiving' => 'Receiving', 'others' => 'Others'];

    protected function casts(): array
    {
        return ['report_date' => 'datetime', 'hourmeter' => 'float', 'general_checks' => 'array'];
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(RentalJob::class, 'job_id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(Photo::class, 'report_id')->orderBy('slot');
    }

    public function parts()
    {
        return DB::table('parts_replaced')->where('report_id', $this->id)->pluck('part_name');
    }

    public function scopeLive(Builder $q): Builder
    {
        return $q->whereNull('inspection_reports.deleted_at');
    }
}
