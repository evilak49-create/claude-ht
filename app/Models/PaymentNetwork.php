<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentNetwork extends Model
{
    public const CODES = ['TRC20', 'BEP20'];

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = ['code'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }
}
