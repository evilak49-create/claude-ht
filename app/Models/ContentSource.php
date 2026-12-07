<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContentSource extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'source_text', 'version', 'pack_source_locale', 'pack_source_text'];

    protected function casts(): array
    {
        return ['version' => 'integer'];
    }
}
