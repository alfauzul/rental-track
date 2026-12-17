<?php

namespace App\Support;

use App\Models\RentalJob;
use Illuminate\Support\Collection;

/** The "Rental job" box on New invoice / New backcharge: type a job no. (RJ-00123), with suggestions. */
class JobPicker
{
    /** Jobs worth suggesting: not deleted, ended within the last two years or still running. */
    public static function options(): Collection
    {
        return RentalJob::with('client', 'machine')->whereNull('deleted_at')
            ->where('end_date', '>=', today()->subYears(2)->toDateString())
            ->orderByDesc('id')->get();
    }

    public static function find(?string $typed): ?RentalJob
    {
        if (! $typed || ! preg_match('/^\s*(?:RJ-?)?0*(\d+)/i', $typed, $m)) {
            return null;
        }

        return RentalJob::whereNull('deleted_at')->find((int) $m[1]);
    }
}
