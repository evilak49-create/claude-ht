<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['provider', 'settings', 'tested_at'])]
#[Hidden(['settings'])]
class StorageProfile extends Model
{
    protected function casts(): array
    {
        return ['settings' => 'encrypted:array', 'tested_at' => 'datetime'];
    }
}
