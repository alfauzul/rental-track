<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The MMHE procedure of one rental job: five steps ticked in order, most with a document number (update-74). */
class MmhePaperwork extends Model
{
    protected $table = 'mmhe_paperwork';

    public $timestamps = false;

    // No column filter: a value for a column the database lacks (an update SQL not run yet) fails loudly instead of being dropped.
    protected $guarded = [];

    /** Tick column => [step name, number column, number label], in the order the steps must follow (zul 23 Dec). */
    public const STEPS = [
        'so_issued' => ['SO Issuance', 'so_no', 'SO number'],
        'issue_note' => ['Issue Note', 'issue_note_no', 'Issue Note Number'],
        'soc_wdr_submitted' => ['SOC + WDR Submission', 'soc_wdr_no', 'SOC + WDR number'],
        'soc_wdr_approved' => ['SOC + WDR Approval', null, null],
        'cpc_submitted' => ['CPC Submission', 'cpc_id', 'CPC Id'],
    ];

    protected function casts(): array
    {
        return array_fill_keys(array_keys(self::STEPS), 'boolean') + ['updated_at' => 'datetime'];
    }

    public function doneCount(): int
    {
        return count(array_filter(array_keys(self::STEPS), fn ($k) => $this->{$k}));
    }

    public function percent(): int
    {
        return (int) round($this->doneCount() / count(self::STEPS) * 100);
    }

    public function complete(): bool
    {
        return $this->doneCount() === count(self::STEPS);
    }

    /** Name of the first step not ticked yet, or null when all are done. */
    public function nextStep(): ?string
    {
        foreach (self::STEPS as $key => [$name]) {
            if (! $this->{$key}) {
                return $name;
            }
        }

        return null;
    }
}
