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
        return ['report_date' => 'datetime', 'completed_at' => 'datetime', 'updated_at' => 'datetime', 'checked_by_date' => 'date',
            'hourmeter' => 'float', 'general_checks' => 'array'];
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    /** item => ['result' => pass|fail|na|null, 'value' => ?string] for one section, or all sections keyed "section|item". */
    public function answers(): array
    {
        $out = [];
        foreach (DB::table('checklist_answers')->where('report_id', $this->id)->orderBy('id')->get() as $a) {
            $out[$a->section][$a->item] = ['result' => $a->result, 'value' => $a->value];
        }

        return $out;
    }

    /** label => voltage */
    public function batteries()
    {
        return DB::table('battery_readings')->where('report_id', $this->id)->orderBy('id')->pluck('voltage', 'label');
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

    public function scopeCompleted(Builder $q): Builder
    {
        return $q->where('inspection_reports.status', 'completed');
    }

    public function scopeLive(Builder $q): Builder
    {
        return $q->whereNull('inspection_reports.deleted_at');
    }
}
