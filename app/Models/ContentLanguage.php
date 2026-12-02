<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContentLanguage extends Model
{
    protected $primaryKey = 'code';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['code', 'label', 'enabled', 'sort_order', 'pack', 'pack_version'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'pack' => 'array', 'pack_version' => 'integer'];
    }
}
