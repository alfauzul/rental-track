<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class Machine extends Model
{
    // A deleted machine (update-131) leaves every list and pick list; its jobs, moves and reports stay and still show its ID.
    use SoftDeletes;

    public $timestamps = false;

    // No column filter: a value for a column the database lacks (an update SQL not run yet) fails loudly instead of being dropped.
    protected $guarded = [];

    protected function casts(): array
    {
        return ['hidden' => 'boolean', 'in_fleet' => 'boolean', 'current_hourmeter' => 'float', 'pma_expiry' => 'date', 'own_date' => 'date', 'pma_renewal_submitted' => 'date',
            'mmhe_epass_tracked' => 'boolean', 'mmhe_epass_expiry' => 'date'];
    }

    /**
     * Sort key for categories (zul 23 Dec): AWP, Scissor, Telescopic, Articulating, then other names;
     * within each the height at the end, low to high, whatever the prime mover.
     */
    public static function categoryOrder(string $category): array
    {
        $kind = 9;
        foreach (['AWP', 'Scissor', 'Telescopic', 'Articulating'] as $i => $prefix) {
            if (stripos($category, $prefix) === 0) {
                $kind = $i;
            }
        }

        return [$kind, preg_match('/(\d+)\D*$/', $category, $m) ? (int) $m[1] : PHP_INT_MAX, strtolower($category)];
    }

    /** Last quarterly PM, next due date and whether it is overdue (view machine_service_due). */
    public function serviceDue(): HasOne
    {
        return $this->hasOne(MachineServiceDue::class, 'machine_id');
    }

    /** The report of the last quarterly, semi-annual, third quarterly or annual PM: the one the next PM date counts from. */
    public function lastPm(): ?InspectionReport
    {
        $no = $this->serviceDue?->last_pm_report;

        return $no ? InspectionReport::live()->completed()->where('machine_id', $this->id)->where('report_no', $no)->orderByDesc('report_date')->first() : null;
    }

    /**
     * The most recent hourmeter reading (->hours, ->at): the newest by date among MOB, DEMOB and service reports (PM, PDI, RI).
     * Newest, not highest: a typing mistake years ago (20,209 h for 2,020.9 h) must not count as the reading today.
     */
    public function latestReading(): ?object
    {
        $reports = DB::table('inspection_reports')->where('machine_id', $this->id)->whereNull('deleted_at')->where('hourmeter', '>', 0)
            ->selectRaw('hourmeter AS hours, report_date AS at');
        $row = DB::table('movements')->where('machine_id', $this->id)->whereNull('deleted_at')->where('status', 'done')->where('hourmeter', '>', 0)
            ->selectRaw('hourmeter AS hours, COALESCE(done_at, planned_date) AS at')
            ->unionAll($reports)->orderByDesc('at')->orderByDesc('hours')->first();

        return $row ? (object) ['hours' => (float) $row->hours, 'at' => $row->at ? \Carbon\CarbonImmutable::parse($row->at) : null] : null;
    }

    /** Keeps current_hourmeter (fleet list, service due, job page) equal to the most recent reading. Call after a reading is saved or taken back. */
    public function syncHourmeter(): void
    {
        $reading = $this->latestReading();
        if ($reading && $reading->hours !== $this->current_hourmeter) {
            $this->update(['current_hourmeter' => $reading->hours]);
        }
    }

    /** Form rule for a chosen machine: not a deleted one, except the machine the record already has. */
    public static function existsRule(?int $keep = null): Exists
    {
        return Rule::exists('machines', 'id')->where(fn ($q) => $q->where(fn ($w) => $w->whereNull('deleted_at')->when($keep, fn ($k) => $k->orWhere('id', $keep))));
    }

    /**
     * What still has to be finished before this machine can be deleted, as short texts; empty = it can go.
     * Otherwise it would drop off the schedule while it is out or booked, or leave work open on a machine nobody can find.
     *
     * @return list<string>
     */
    public function deleteBlockers(): array
    {
        $count = fn (int $n, string $one, string $many) => $n ? $n.' '.($n === 1 ? $one : $many) : null;
        $out = RentalJob::onRentNow()->where('machine_id', $this->id)->pluck('id');
        $coming = RentalJob::live()->with('movements')->where('machine_id', $this->id)->whereIn('status', ['confirmed', 'tentative'])
            ->where('end_date', '>=', today()->toDateString())->whereNotIn('id', $out)->get()
            ->reject(fn ($j) => $j->phase() === 'ended')->count(); // back before the end date

        return array_values(array_filter([
            $out->isNotEmpty() ? 'it is on rental now ('.RentalJob::find($out->first())->number().')' : null,
            $count($coming, 'upcoming or tentative rental job', 'upcoming or tentative rental jobs'),
            $count(ServiceCall::live()->where('machine_id', $this->id)->where('closed', false)->count(), 'open service call', 'open service calls'),
            $count(ServiceTask::live()->where('machine_id', $this->id)->where('done', false)->count(), 'open workshop task', 'open workshop tasks'),
            $count(InspectionReport::live()->where('machine_id', $this->id)->where('status', 'draft')->count(), 'unfinished service report', 'unfinished service reports'),
        ]));
    }

    /** Active machines: the ones availability checks, the schedule and new jobs offer. Inactive = hidden. */
    public function scopeRentable(Builder $q): Builder
    {
        return $q->where('hidden', false);
    }

    /** Days before the PMA expiry date when it shows as near expiry. */
    public const PMA_NEAR_DAYS = 90; // zul 19 Dec: "near to expiry (within 90 days)"

    /** PMA, PM and service monitoring apply to own fleet machines only, not cross rent (zul 19 Dec). */
    public function monitored(): bool
    {
        return $this->ownership === 'own_fleet';
    }

    /** 'expired', 'near' (within PMA_NEAR_DAYS) or null (valid, no PMA date, or a cross rent machine). */
    public function pmaState(): ?string
    {
        if (! $this->pma_expiry || ! $this->monitored()) {
            return null;
        }
        if ($this->pma_expiry->lt(today())) {
            return 'expired';
        }

        return $this->pma_expiry->lte(today()->addDays(self::PMA_NEAR_DAYS)) ? 'near' : null;
    }

    /** Days until the MMHE e-Pass expires (0 = today, negative = days since it expired), or null when it is not tracked. */
    public function epassDays(): ?int
    {
        return $this->mmhe_epass_tracked && $this->mmhe_epass_expiry ? (int) today()->diffInDays($this->mmhe_epass_expiry, false) : null;
    }

    /** The counter on the MMHE e-Pass page and the machine page. */
    public function epassText(): ?string
    {
        $days = $this->epassDays();

        return match (true) {
            $days === null => null,
            $days === 0 => 'Expires today',
            $days > 0 => $days.($days === 1 ? ' day' : ' days').' to expiry',
            default => 'Expired for '.-$days.($days === -1 ? ' day' : ' days'),
        };
    }

    public function label(): string
    {
        return trim($this->unit_id.($this->model ? ' · '.$this->model : ''));
    }

    /** Link to open a document: files the app put in Drive open through the app (staff need no Drive access). */
    public function docUrl(string $field): ?string
    {
        $url = $this->{$field};
        $id = \App\Support\GoogleDrive::idFrom($url);

        return $id ? route('files.drive', $id) : $url;
    }
}
