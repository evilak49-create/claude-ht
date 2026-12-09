<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class RentalAccount extends Model
{
    public const STATUSES = ['idle' => '闲置中', 'rented' => '已出租', 'expired' => '已过期', 'picked_up' => '已提货'];

    public const PROVIDERS = ['gmail' => '谷歌', 'outlook' => 'Outlook'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['subscription_ends_on' => 'immutable_date'];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(RentalApplication::class, 'rental_application_id');
    }

    public static function register(RentalApplication $application, ?string $endsOn): self
    {
        return self::query()->firstOrCreate(['rental_application_id' => $application->id], [
            'email' => $application->account_email,
            'provider' => $application->mailbox_provider,
            'subscription_ends_on' => $endsOn,
        ]);
    }

    public function markRented(): void
    {
        $this->newQuery()->whereKey($this->id)->where('status', 'idle')->update(['status' => 'rented']);
    }

    public function markExpired(): void
    {
        DB::transaction(function (): void {
            $this->application()->lockForUpdate()->firstOrFail();
            if ($this->newQuery()->whereKey($this->id)->where('status', '!=', 'picked_up')->update(['status' => 'expired'])) {
                $this->application()->update(['mailbox_reservation' => null]);
            }
        }, 3);
    }
}
