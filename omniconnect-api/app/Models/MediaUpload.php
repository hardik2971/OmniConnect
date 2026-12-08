<?php

namespace App\Models;

use Illuminate\Support\Facades\Storage;

/**
 * A stored file. Inbound WhatsApp media is recorded with disk "meta" and path "meta://media/{id}" until it is
 * downloaded on first view (then moved to the public disk).
 */
class MediaUpload extends TenantModel
{
    protected $casts = ["size" => "integer"];

    public function publicUrl(): ?string
    {
        if ($this->url) {
            return $this->url;
        }

        return $this->disk === "meta" ? null : Storage::disk($this->disk)->url($this->path);
    }
}
