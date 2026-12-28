<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A breakdown / service request on a machine (Glide "ServiceCalls"). */
class ServiceCall extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    /** Calls Glide never closed, untouched for this many days, sit in "Not closed in Glide" instead of Open. */
    public const STALE_DAYS = 60;

    public const CATEGORIES = ['Engine', 'Electrical Components', 'Electrical Wiring', 'Charger / Battery', 'Hose & Fittings',
        'Hydraulic Components', 'Mechanical', 'Tyre', 'Structure / Body', 'Operator error', 'Others'];

    /** Repair photos (update-65), up to MAX_PHOTOS of each. */
    public const PHOTO_SLOTS = ['before' => 'Before repair', 'after' => 'After repair'];

    public const MAX_PHOTOS = 10;

    /** What was done: the closing remarks, or before closing what each visit says. */
    public function workText(): string
    {
        return $this->service_remarks ?: $this->visits->pluck('work_done')->filter()->implode("\n");
    }

    protected function casts(): array
    {
        return ['reported_at' => 'datetime', 'attended_at' => 'datetime', 'closed_at' => 'datetime', 'closed' => 'boolean',
            'chargeable' => 'boolean', 'closed_by_sales' => 'boolean', 'in_house' => 'boolean', 'machine_hours' => 'float', 'amount_to_charge' => 'float'];
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class)->withTrashed(); // records keep a deleted machine's ID
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(RentalJob::class, 'job_id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(Photo::class)->orderBy('id');
    }

    /** Oldest first: visit 1, 2, 3... */
    public function visits(): HasMany
    {
        return $this->hasMany(ServiceVisit::class, 'call_id')->whereNull('deleted_at')->orderBy('visited_at')->orderBy('id');
    }

    /** Lists and the status use attended_at / attended_by: they follow the first visit. */
    public function syncAttended(): void
    {
        $first = $this->visits()->first();
        $this->update(['attended_at' => $first?->visited_at, 'attended_by' => $first?->attended_by]);
    }

    /** The one photo or video per slot kept from Glide, or null. @return array{url: string, video: bool}|null */
    public function glidePhoto(string $slot): ?array
    {
        $url = $this->{'photo_'.$slot.'_url'};
        if (! $url) {
            return null;
        }
        $id = \App\Support\GoogleDrive::idFrom($url);

        return ['url' => $id ? route('files.drive', $id) : $url,
            'video' => $id ? \App\Support\GlideMove::isVideo($id) : (bool) preg_match('/\.(mp4|mov)$/i', $url)];
    }

    public function number(): string
    {
        return 'SC-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    public function scopeLive(Builder $q): Builder
    {
        // Glide's sheet has ~2,400 blank rows (only a row id): no machine, no issue, no date. Leave them out.
        return $q->whereNull('service_calls.deleted_at')
            ->where(fn ($w) => $w->whereNotNull('service_calls.machine_id')->orWhereNotNull('service_calls.issue')->orWhereNotNull('service_calls.reported_at'));
    }

    /** Not closed, and either recent or already attended. */
    public function scopeOpen(Builder $q): Builder
    {
        return $q->where('closed', false)->where(fn ($w) => $w->whereNotNull('attended_at')
            ->orWhere('reported_at', '>=', now()->subDays(self::STALE_DAYS))->orWhereNull('reported_at'));
    }

    public function scopeStale(Builder $q): Builder
    {
        return $q->where('closed', false)->whereNull('attended_at')->where('reported_at', '<', now()->subDays(self::STALE_DAYS));
    }

    /** new, attended, closed or stale: what the chips show. */
    public function state(): string
    {
        return match (true) {
            $this->closed => 'closed',
            $this->attended_at !== null => 'attended',
            $this->reported_at && $this->reported_at->lt(now()->subDays(self::STALE_DAYS)) => 'stale',
            default => 'new',
        };
    }

    public const STATES = ['new' => ['New', 'red'], 'attended' => ['Attended', 'orange'], 'closed' => ['Closed', 'green'], 'stale' => ['Not closed in Glide', 'grey']];
}
