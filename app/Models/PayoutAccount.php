<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayoutAccount extends Model
{
    protected $fillable = ['token', 'network', 'address', 'signing_account', 'enabled', 'is_default', 'uses_split_key'];
    protected $hidden = ['signing_account'];

    protected function casts(): array
    {
        return ['signing_account' => 'encrypted', 'enabled' => 'boolean', 'is_default' => 'boolean', 'uses_split_key' => 'boolean'];
    }

    public function withdrawals(): HasMany
    {
        return $this->hasMany(Withdrawal::class);
    }

    public function fundedSweeps(): HasMany
    {
        return $this->hasMany(SweepBatch::class, 'fee_account_id');
    }
}
