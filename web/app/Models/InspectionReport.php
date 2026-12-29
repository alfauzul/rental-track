<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

/** PM / PDI / Receiving / other inspection report (Service App), PM-B-/PM-S- numbered. */
class InspectionReport extends Model
{
    use Concerns\HasHelpers;

    public $timestamps = false;

    protected $guarded = [];

    public const OWN_CUSTOMER = 'Own fleet';

    public const KINDS = ['pm' => 'PM', 'pdi' => 'PDI', 'receiving' => 'Receiving', 'others' => 'Others'];

    /**
     * Client on a report of one of our machines: always "Own fleet", not typed (zul 28 Dec). A report completed
     * before and reopened, or a draft of a cross rent machine, keeps the name it already has.
     */
    public function ownCustomer(?Machine $machine): ?string
    {
        $keep = $this->glide_row_id !== null || $this->completed_at !== null || ($machine && $machine->ownership !== 'own_fleet');

        return $keep ? $this->customer : self::OWN_CUSTOMER;
    }

    /**
     * MOB / DEMOB is only asked and shown on "Others": an RI always follows a DEMOB, a PDI always comes before a MOB, and
     * a PM depends on neither (zul 28 Dec, update-127). Values saved on older reports stay in the table.
     */
    public function hasMoveField(): bool
    {
        return $this->kind === 'others';
    }

    /** AWPs have no hour meter: the field is off, and not needed to complete (zul 29 Dec, update-142). */
    public function hasHourmeter(): bool
    {
        return $this->machine_type !== 'awp';
    }

    /** Claimable / Non-Claimable a new report starts with (zul 29 Dec, update-142). */
    public static function defaultCategory(bool $clientMachine): string
    {
        return $clientMachine ? 'Claimable' : 'Non-Claimable';
    }

    protected function casts(): array
    {
        return ['report_date' => 'datetime', 'completed_at' => 'datetime', 'updated_at' => 'datetime', 'checked_by_date' => 'date', 'pma_expiry' => 'date',
            'hourmeter' => 'float', 'general_checks' => 'array', 'client_machine' => 'boolean'];
    }

    /** DC / RT / AC (update-46); older boom reports only have the boom type (DC / RT; IC until update-137). null = not known: every item shows. */
    public function power(): ?string
    {
        $p = \App\Support\Checklists::power($this->machine_type, $this->power_type);
        if ($p === null && $this->machine_type === 'boom_lift') {
            $p = ['RT' => 'RT', 'IC' => 'RT', 'DC' => 'DC'][strtoupper((string) $this->boom_type)] ?? null;
        }

        return $p;
    }

    /** The checklist sections of this report (kind, PM interval and power option). */
    public function sections(): array
    {
        return \App\Support\Checklists::forReport($this->machine_type, $this->kind, $this->inspection_type, $this->power());
    }

    /** Came over from Glide and was not changed in the app since (the app always sets updated_at). */
    public function fromGlide(): bool
    {
        return ! $this->isDraft() && $this->updated_at === null;
    }

    /**
     * The sections as shown for reading. A Glide report also keeps every answer that today's checklist would leave out
     * (engine items on a DC boom, an annual item answered at 500 h).
     */
    public function sectionsFor(array $answers): array
    {
        $shown = $this->sections();
        if (! $this->fromGlide()) {
            return $shown;
        }
        $out = [];
        foreach (\App\Support\Checklists::sections($this->machine_type, $this->power_type) as $section => $items) {
            $keys = array_column($shown[$section] ?? [], 'key');
            $items = array_filter($items, fn ($it) => in_array($it['key'], $keys, true) || \App\Support\Checklists::answer($answers, $section, $it));
            if ($items) {
                $out[$section] = array_values($items);
            }
        }

        return $out;
    }

    /** Fleet unit ID, or "Client's machine" for a machine that is not ours. */
    public function unitLabel(): string
    {
        return $this->client_machine ? "Client's machine" : ($this->machine->unit_id ?? '–');
    }

    public function modelName(): ?string
    {
        return $this->client_machine ? $this->client_model : $this->machine?->model;
    }

    public function serialNo(): ?string
    {
        return $this->client_machine ? $this->client_serial_no : $this->machine?->serial_no;
    }

    /** Drive folder for photos and the PDF: Machines/<unit>/<report no> or Client machines/<report no>. */
    public function driveFolder(): string
    {
        return $this->client_machine || ! $this->machine
            ? \App\Support\GoogleDrive::clientReportFolder($this->report_no)
            : \App\Support\GoogleDrive::reportFolder($this->machine->unit_id, $this->report_no);
    }

    /** The Drive folder that holds driveFolder(). */
    public function driveParent(): string
    {
        return $this->client_machine || ! $this->machine
            ? \App\Support\GoogleDrive::clientFolder()
            : \App\Support\GoogleDrive::machineFolder($this->machine->unit_id);
    }

    /** File name part after the report no.: unit ID, or the client's model. */
    public function fileLabel(): string
    {
        return $this->client_machine ? trim('Client '.($this->client_model ?? '')) : ($this->machine->unit_id ?? 'machine');
    }

    /** Where the browser gets a signature ('inspected' or 'checked'): a drawn one as is, one on Drive through the app. */
    public function signatureSrc(string $who): ?string
    {
        $url = $this->{$who.'_signature_url'};
        $id = \App\Support\GoogleDrive::idFrom($url);

        return $id ? route('files.drive', $id) : $url;
    }

    /** What was done, in words: "Quarterly service", "Annual service", "Pre-delivery inspection"... (notifications, popup). */
    public function workName(): string
    {
        if ($this->kind === 'pm') {
            $t = strtolower(trim(explode('/', (string) $this->inspection_type)[0]));
            $name = match (true) {
                str_contains($t, 'first quarterly') => 'First quarterly service',
                str_contains($t, 'third quarterly') => 'Third quarterly service',
                str_contains($t, 'quarterly') => 'Quarterly service',
                str_contains($t, 'semi') => 'Semi-annual service',
                str_contains($t, 'annual') => 'Annual service',
                str_contains($t, 'monthly') => 'Monthly service',
                str_contains($t, 'daily') => 'Daily service',
                default => 'PM service',
            };

            return $name;
        }

        return ['pdi' => 'Pre-delivery inspection', 'receiving' => 'Receiving inspection'][$this->kind] ?? 'Inspection';
    }

    /** The quarterly PMs in the order they are done: 250, 500, 750 and 1000 hours, then from the start again. */
    public const PM_CYCLE = ['Quarterly', 'Semi-Annual', 'Third-Quarterly', 'Annual'];

    /** Which PM of the cycle this was, or null for a daily or monthly check. "Fourth Quarterly / Every 1000 Hours" (Glide) is the annual one. */
    public function pmType(): ?string
    {
        $t = strtolower((string) $this->inspection_type);

        return match (true) {
            str_contains($t, 'semi') => 'Semi-Annual',
            str_contains($t, 'third quarterly') => 'Third-Quarterly',
            str_contains($t, 'fourth quarterly'), str_contains($t, 'annual') => 'Annual',
            str_contains($t, 'quarterly') => 'Quarterly',
            default => null,
        };
    }

    /** The PM that follows this one in the cycle. */
    public function nextPmType(): ?string
    {
        $i = array_search($this->pmType(), self::PM_CYCLE, true);

        return $i === false ? null : self::PM_CYCLE[($i + 1) % count(self::PM_CYCLE)];
    }

    /** "EB12-45D" or "Client's machine Z-45/25J". */
    public function machineName(): string
    {
        return $this->client_machine ? trim("Client's machine ".($this->client_model ?? '')) : ($this->machine->unit_id ?? 'Machine');
    }

    /**
     * Where "Open PDF" goes: always through the app, never straight to the Drive copy (it is private to the company account).
     * Every completed report has one: a Glide report that came without a PDF gets it made from its saved answers (update-120).
     */
    public function pdfLink(): ?string
    {
        return $this->pdf_url || (! $this->isDraft() && \App\Support\Checklists::supports($this->machine_type)) ? route('service.reports.pdf', $this) : null;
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
        return $this->belongsTo(Machine::class)->withTrashed(); // records keep a deleted machine's ID
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(RentalJob::class, 'job_id');
    }

    /** A PDI made from a PM shows the PM's photos (App\Support\PmPdi). */
    public function photos(): HasMany
    {
        return $this->hasMany(Photo::class, 'report_id', 'photo_report_id')->orderBy('slot');
    }

    public function getPhotoReportIdAttribute(): ?int
    {
        return $this->combined_pm_id ?? $this->id;
    }

    /** The PM this PDI was made from (update-141). */
    public function combinedPm(): BelongsTo
    {
        return $this->belongsTo(self::class, 'combined_pm_id');
    }

    /** The PDI made from this PM (update-141). */
    public function combinedPdi(): HasOne
    {
        return $this->hasOne(self::class, 'combined_pm_id')->whereNull('deleted_at');
    }

    /** The next report no. of a machine type (PM-B-0001...). Call it in a transaction. */
    public static function nextNumber(?string $type): string
    {
        $prefix = \App\Support\Checklists::PREFIX[$type] ?? 'PM-O-';
        $last = self::where('report_no', 'like', $prefix.'%')->lockForUpdate()
            ->selectRaw('max(cast(substring(report_no, ?) as unsigned)) n', [strlen($prefix) + 1])->value('n');

        return $prefix.str_pad((string) ((int) $last + 1), 4, '0', STR_PAD_LEFT);
    }

    public function parts()
    {
        return DB::table('parts_replaced')->where('report_id', $this->id)->pluck('part_name');
    }

    public function scopeCompleted(Builder $q): Builder
    {
        return $q->where('inspection_reports.status', 'completed');
    }

    /** PM reports, plus the quarterly to annual PMs that the Service App filed under Others: those count as the last PM too. */
    public function scopePmWork(Builder $q): Builder
    {
        return $q->where(fn ($w) => $w->where('inspection_reports.kind', 'pm')
            ->orWhereRaw("inspection_reports.inspection_type REGEXP 'quarterly|semi-annually|annually'"));
    }

    public function scopeLive(Builder $q): Builder
    {
        return $q->whereNull('inspection_reports.deleted_at');
    }
}
