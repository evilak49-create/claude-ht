<?php

namespace App\Models;

use App\Models\Concerns\HasOrderNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvestmentOrder extends Model
{
    use HasOrderNumber;

    protected const ORDER_PREFIX = 'TZ';

    public const STATUSES = ['active' => '收益中', 'exception' => '异常', 'completed' => '已完成'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'next_payout_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
