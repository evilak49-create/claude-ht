<?php

namespace App\Models;

use App\Models\Concerns\HasOrderNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Deposit extends Model
{
    use HasOrderNumber;

    protected const ORDER_PREFIX = 'CZ';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'confirmations' => 'integer',
            'required_confirmations' => 'integer',
            'sweep_attempt' => 'integer',
            'credited_at' => 'datetime',
            'sweep_next_attempt_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function method(): BelongsTo
    {
        return $this->belongsTo(DepositMethod::class, 'deposit_method_id');
    }

    public function depositAddress(): BelongsTo
    {
        return $this->belongsTo(DepositAddress::class);
    }
}
