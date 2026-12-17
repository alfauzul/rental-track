<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Report / service call photo. Glide data points at Cloudinary copies until they move to Drive. */
class Photo extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public function url(): ?string
    {
        return $this->drive_file_id ? route('files.drive', $this->drive_file_id) : $this->source_url;
    }
}
