<?php

namespace App\Models;

use App\Models\Concerns\HasOrderNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class RentalApplication extends Model
{
    use HasOrderNumber;

    protected const ORDER_PREFIX = 'ZL';

    public const STATUSES = ['pending' => '待审核', 'active' => '出租中', 'expired' => '已到期', 'rejected' => '审核未通过', 'cancelled' => '已取消'];

    protected $guarded = [];

    protected $hidden = ['account_data', 'terms_snapshot', 'submission_ip', 'submission_country', 'mailbox_reservation', 'mailbox_credentials'];

    protected function casts(): array
    {
        return [
            'account_data' => 'encrypted:array',
            'mailbox_credentials' => 'encrypted:array',
            'application_fields' => 'array',
            'approved_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'next_payout_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'commission_paused_at' => 'immutable_datetime',
            'skipped_payout_days' => 'array',
        ];
    }

    public function processedPayoutDays(): int
    {
        return $this->paid_days + count($this->skipped_payout_days ?? []);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function rentalProject(): BelongsTo
    {
        return $this->belongsTo(RentalProject::class);
    }

    public function shopItem(): HasOne
    {
        return $this->hasOne(ShopItem::class);
    }

    public function rentalAccount(): HasOne
    {
        return $this->hasOne(RentalAccount::class);
    }
}
