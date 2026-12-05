<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PayoutAccount extends Model
{
    protected $fillable = ['token', 'network', 'address', 'signing_account', 'enabled', 'is_default'];
    protected $hidden = ['signing_account'];

    protected function casts(): array
    {
        return ['signing_account' => 'encrypted', 'enabled' => 'boolean', 'is_default' => 'boolean'];
    }
}
