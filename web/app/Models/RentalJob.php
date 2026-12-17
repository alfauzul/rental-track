<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class RentalJob extends Model
{
    // No column filter: a value for a column the database lacks (an update SQL not run yet) fails loudly instead of being dropped.
    protected $guarded = [];

    public const TYPES = ['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly'];

    public const PER = ['daily' => 'day', 'weekly' => 'week', 'monthly' => 'month'];

    public const STATUSES = ['tentative' => 'Tentative', 'confirmed' => 'Confirmed', 'cancelled' => 'Cancelled'];

    public const TRANSPORT = ['delivery' => 'Delivery by us', 'self_collect' => 'Client self-collect'];

    protected function casts(): array
    {
        return [
            'start_date' => 'date', 'end_date' => 'date', 'mob_date' => 'date', 'demob_date' => 'date',
            'rate' => 'decimal:2', 'transport_charge' => 'decimal:2',
        ];
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(Movement::class, 'job_id')->whereNull('deleted_at')->orderBy('planned_date');
    }

    public function remarksLog(): HasMany
    {
        return $this->hasMany(JobRemark::class, 'job_id')->whereNull('deleted_at')->latest('created_at');
    }

    /** Machine swap: the job of the broken-down machine that this job continues. */
    public function replacedJob(): BelongsTo
    {
        return $this->belongsTo(RentalJob::class, 'replaced_job_id');
    }

    /** Machine swap: the job that continues this rental on the replacement machine. */
    public function replacement(): HasOne
    {
        return $this->hasOne(RentalJob::class, 'replaced_job_id')->whereNull('deleted_at');
    }

    /** Link to the site on Google Maps: the saved link, else the coordinates, else a search for the address. */
    public function mapUrl(): ?string
    {
        if ($this->site_map_url) {
            return $this->site_map_url;
        }
        if ($this->site_lat && $this->site_lng) {
            return 'https://www.google.com/maps/search/?api=1&query='.$this->site_lat.','.$this->site_lng;
        }
        $where = trim(($this->site_address ?: $this->site_name) ?? '');

        return $where !== '' ? 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($where) : null;
    }

    public function invoiceLines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class, 'job_id')->orderBy('due_date');
    }

    public function scopeLive(Builder $q): Builder
    {
        return $q->whereNull('rental_jobs.deleted_at');
    }

    /** on_rent, upcoming, ended, tentative or cancelled: what the lists and chips show. */
    public function phase(): string
    {
        if ($this->status !== 'confirmed') {
            return $this->status;
        }
        if ($this->start_date->gt(today())) {
            return 'upcoming';
        }

        return $this->end_date->lt(today()) ? 'ended' : 'on_rent';
    }

    public function rateText(): string
    {
        return 'RM '.number_format((float) $this->rate, 2).' / '.(self::PER[$this->rental_type] ?? $this->rental_type);
    }

    public function number(): string
    {
        return 'RJ-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    /** "5 Jan" this year, "5 Jan 2027" otherwise. */
    public static function day(?\DateTimeInterface $d): string
    {
        if (! $d) {
            return '–';
        }

        return $d->format('Y') === today()->format('Y') ? $d->format('j M') : $d->format('j M Y');
    }
}
