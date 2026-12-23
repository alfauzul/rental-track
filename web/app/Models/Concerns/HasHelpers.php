<?php

namespace App\Models\Concerns;

use App\Models\Staff;

/** "Who helped" (update-77): a JSON list of staff ids in the helpers column. */
trait HasHelpers
{
    protected function initializeHasHelpers(): void
    {
        $this->mergeCasts(['helpers' => 'array']);
    }

    /** "Ali, Abu", or an empty string. */
    public function helperNames(): string
    {
        return $this->helpers ? Staff::whereIn('id', $this->helpers)->orderBy('name')->pluck('name')->implode(', ') : '';
    }
}
