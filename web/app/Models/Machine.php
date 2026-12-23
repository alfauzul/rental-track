<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Machine extends Model
{
    public $timestamps = false;

    // No column filter: a value for a column the database lacks (an update SQL not run yet) fails loudly instead of being dropped.
    protected $guarded = [];

    protected function casts(): array
    {
        return ['hidden' => 'boolean', 'in_fleet' => 'boolean', 'current_hourmeter' => 'float', 'pma_expiry' => 'date', 'own_date' => 'date', 'pma_renewal_submitted' => 'date'];
    }

    /** Nominal platform heights in feet offered for the machine category (zul 23 Dec; 30 is in the example list). */
    public const HEIGHTS = [19, 20, 26, 30, 32, 40, 45, 60, 65, 80, 85, 100, 120, 130];

    public const BOOM_STYLES = ['telescopic' => 'Telescopic', 'articulating' => 'Articulating'];

    public const POWERS = ['electric' => 'Electric', 'diesel' => 'Diesel'];

    /** The stored category always follows the fields it is made from. */
    protected static function booted(): void
    {
        static::saving(function (Machine $m) {
            if ($m->isDirty(['machine_type', 'boom_style', 'power', 'platform_height'])) {
                $m->category = self::categoryName($m->machine_type, $m->boom_style, $m->power, $m->platform_height);
            }
        });
    }

    /** E.g. ScissorElectric19, ArticulatingDiesel60, AWPElectric30; null until every part is known. */
    public static function categoryName(?string $type, ?string $boomStyle, ?string $power, int|string|null $height): ?string
    {
        $kind = match ($type) {
            'scissor_lift' => 'Scissor', 'awp' => 'AWP', 'boom_lift' => self::BOOM_STYLES[$boomStyle] ?? null, default => null,
        };

        return $kind && isset(self::POWERS[$power]) && $height ? $kind.self::POWERS[$power].(int) $height : null;
    }

    /** Last quarterly PM, next due date and whether it is overdue (view machine_service_due). */
    public function serviceDue(): HasOne
    {
        return $this->hasOne(MachineServiceDue::class, 'machine_id');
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
