<?php

namespace App\Models;

use App\Support\GoogleDrive;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Vehicle extends Model
{
    public $timestamps = false;

    // No column filter: a value for a column the database lacks (an update SQL not run yet) fails loudly instead of being dropped.
    protected $guarded = [];

    protected $casts = ['image_urls' => 'array', 'tonne' => 'float'];

    /** Common lorry types; any other text is kept as typed. */
    public const TYPES = ['Self Loader', 'Low Loader', 'Car Carrier', 'Crane Loader', 'Lorry'];

    public function scopeLive(Builder $q): Builder
    {
        return $q->whereNull('deleted_at');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(Movement::class)->whereNull('deleted_at');
    }

    /** Plate no. without spaces, upper case: "BNM 8619" and "bnm8619" are the same lorry. */
    public static function plateKey(?string $plate): string
    {
        return strtoupper(str_replace(' ', '', (string) $plate));
    }

    /** Drivers whose usual plate no. is this vehicle's. */
    public function drivers()
    {
        return Driver::live()->whereRaw("UPPER(REPLACE(plate_no, ' ', '')) = ?", [self::plateKey($this->plate_no)])->orderBy('name')->get();
    }

    /** Photo links the browser can show: Drive photos go through the app, old Glide links stay as they are. */
    public function photos(): array
    {
        return array_values(array_map(fn ($u) => ($id = GoogleDrive::idFrom($u)) ? route('files.drive', $id) : $u, array_filter($this->image_urls ?? [])));
    }
}
