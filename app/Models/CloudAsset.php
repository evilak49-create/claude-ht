<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['storage_profile_id', 'object_key', 'url', 'url_hash'])]
class CloudAsset extends Model
{
    public function storageProfile(): BelongsTo
    {
        return $this->belongsTo(StorageProfile::class);
    }
}
