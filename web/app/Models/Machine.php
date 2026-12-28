<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

class Machine extends Model
{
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
