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
            'rate' => 'decimal:2', 'transport_charge' => 'decimal:2', 'site_updated_at' => 'datetime', 'mmhe' => 'boolean',
        ];
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class)->withTrashed(); // records keep a deleted machine's ID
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

    /** The MMHE paperwork steps of a job tagged MMHE. Glide left a few jobs with blank repeats, so the first row counts. */
    public function mmhePaperwork(): HasOne
    {
        return $this->hasOne(MmhePaperwork::class, 'job_id')->orderBy('id');
    }

    /** The job's MMHE steps; a blank set when nothing has been ticked yet. */
    public function mmheSteps(): MmhePaperwork
    {
        return $this->mmhePaperwork ?? new MmhePaperwork(['job_id' => $this->id]);
    }

    /** Tagged MMHE with steps still to do: its invoice can't be recorded yet (zul 23 Dec, update-75). */
    public function mmheBlocksInvoice(): bool
    {
        return $this->mmhe && ! $this->mmheSteps()->complete();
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

    /** The site's exact place on Google Maps: the saved link or the coordinates. Null when neither is known. */
    public function siteLink(): ?string
    {
        if ($this->site_map_url) {
            return $this->site_map_url;
        }

        return $this->site_lat && $this->site_lng ? 'https://www.google.com/maps/search/?api=1&query='.$this->site_lat.','.$this->site_lng : null;
    }

    /** The site in one line for a transport message: name and link; the address stands in when there is no link. */
    public function siteText(): string
    {
        $oneLine = fn (?string $s) => trim(preg_replace('/\s+/u', ' ', (string) $s));

        return implode(', ', array_unique(array_filter([$oneLine($this->site_name), $this->siteLink() ?? $oneLine($this->site_address)])));
    }

    /** Link to the site on Google Maps: the saved link, else the coordinates, else a search for the address. */
    public function mapUrl(): ?string
    {
        if ($exact = $this->siteLink()) {
            return $exact;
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

    /**
     * Past the end date with the DEMOB still not done: the machine is still out, so it keeps counting as
     * On rental (zul 25 Dec). Often the client extended and the end date was not updated. Left out when the
     * machine has since been mobilized for another job, as it cannot be at the old site any more.
     */
    public function scopeAwaitingDemob(Builder $q): Builder
    {
        return $q->whereNull('rental_jobs.deleted_at')->where('rental_jobs.status', 'confirmed')
            ->where('rental_jobs.end_date', '<', today()->toDateString())
            ->whereExists(fn ($w) => $w->selectRaw('1')->from('movements as d')->whereColumn('d.job_id', 'rental_jobs.id')
                ->where('d.kind', 'demob')->where('d.status', 'planned')->whereNull('d.deleted_at'))
            ->whereNotExists(fn ($w) => $w->selectRaw('1')->from('movements as d')->whereColumn('d.job_id', 'rental_jobs.id')
                ->where('d.kind', 'demob')->where('d.status', 'done')->whereNull('d.deleted_at'))
            ->whereNotExists(fn ($w) => $w->selectRaw('1')->from('movements as o')->whereColumn('o.machine_id', 'rental_jobs.machine_id')
                ->whereColumn('o.job_id', '!=', 'rental_jobs.id')->where('o.kind', 'mob')->where('o.status', 'done')->whereNull('o.deleted_at')
                ->whereRaw("o.done_at > COALESCE((SELECT MAX(s.done_at) FROM movements s WHERE s.job_id = rental_jobs.id AND s.kind = 'mob'
                    AND s.status = 'done' AND s.deleted_at IS NULL), rental_jobs.end_date)"));
    }

    /** Confirmed jobs with the machine out today: today is in the rental period, or awaitingDemob. */
    public function scopeOnRentNow(Builder $q): Builder
    {
        $today = today()->toDateString();

        return $q->whereNull('rental_jobs.deleted_at')->where('rental_jobs.status', 'confirmed')
            ->where(fn ($w) => $w->where(fn ($p) => $p->where('rental_jobs.start_date', '<=', $today)->where('rental_jobs.end_date', '>=', $today))
                ->orWhereIn('rental_jobs.id', self::awaitingDemobIds()));
    }

    /** @return \Illuminate\Support\Collection<int, int> */
    public static function awaitingDemobIds(): \Illuminate\Support\Collection
    {
        return self::awaitingDemob()->pluck('rental_jobs.id');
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

    /** Days ahead in which a next booking on the same machine is flagged (zul 17 Dec). */
    public const NEXT_JOB_DAYS = 14;

    /**
     * For each running or upcoming job: the next booking (confirmed or tentative) on the same machine
     * that starts within NEXT_JOB_DAYS from today, so the sales PIC knows the end date can't be extended
     * (or another machine must serve that next job). Keyed by job id.
     *
     * @param  iterable<RentalJob>  $jobs
     * @return array<int, RentalJob>
     */
    public static function nextJobsSoon(iterable $jobs): array
    {
        $late = self::awaitingDemobIds()->flip();
        $jobs = collect($jobs instanceof \Illuminate\Contracts\Pagination\Paginator ? $jobs->items() : $jobs)
            ->filter(fn ($j) => in_array($j->phase(), ['on_rent', 'upcoming'], true) || $late->has($j->id));
        if ($jobs->isEmpty()) {
            return [];
        }
        $soon = self::live()->with('client')->whereIn('machine_id', $jobs->pluck('machine_id')->unique())
            ->whereIn('status', ['confirmed', 'tentative'])
            ->whereBetween('start_date', [today()->toDateString(), today()->addDays(self::NEXT_JOB_DAYS)->toDateString()])
            ->orderBy('start_date')->get();
        $out = [];
        foreach ($jobs as $j) {
            $next = $soon->first(fn ($n) => $n->machine_id === $j->machine_id && $n->id !== $j->id && $n->start_date->gt($j->start_date));
            if ($next) {
                $out[$j->id] = $next;
            }
        }

        return $out;
    }
}
