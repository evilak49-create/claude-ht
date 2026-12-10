<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;

#[Fillable(['name', 'email', 'phone', 'phone_country', 'telegram', 'whatsapp', 'password', 'invite_code', 'inviter_id'])]
#[Hidden(['password', 'remember_token', 'payout_address', 'telegram', 'whatsapp', 'payment_password', 'promotion_tracking_context'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'disabled_at' => 'immutable_datetime',
            'last_login_at' => 'immutable_datetime',
            'temporary_password_expires_at' => 'immutable_datetime',
            'payment_password' => 'hashed',
            'promotion_tracking_context' => 'encrypted:array',
            'password' => 'hashed',
            'balance_cents' => 'integer',
            'first_rental_at' => 'immutable_datetime',
            'first_investment_at' => 'immutable_datetime',
        ];
    }

    public function inviter(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(self::class, 'inviter_id');
    }

    public function promotionChannel(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(PromotionChannel::class);
    }

    public function invitees(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(self::class, 'inviter_id');
    }

    public function issueApiToken(): string
    {
        $token = bin2hex(random_bytes(32));

        DB::table('member_api_tokens')->insert([
            'user_id' => $this->getKey(),
            'digest' => hash('sha256', $token),
            'expires_at' => now()->addDays(30),
        ]);

        return $token;
    }

    public function inviteUrl(): ?string
    {
        if (! $this->invite_code) {
            return null;
        }

        $host = PromotionDomain::query()->where('enabled', true)->inRandomOrder()->value('host');
        $baseUrl = $host === null ? rtrim(config('member.frontend_url'), '/') : 'https://'.$host;

        return $baseUrl.'/?invite='.rawurlencode($this->invite_code);
    }

    public function maskedPhone(): ?string
    {
        return $this->phone ? substr(ltrim($this->phone, '+'), 0, 3).'****'.substr($this->phone, -4) : null;
    }
}
