<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class MemberApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_uses_invite_and_password_change_revokes_tokens(): void
    {
        $inviter = User::factory()->create(['phone' => '+6581112222', 'invite_code' => 'INVITER2026']);
        $registration = $this->postJson('/api/v1/auth/register', [
            'phone' => '+6583334444',
            'password' => 'member-password',
            'password_confirmation' => 'member-password',
            'invite_code' => 'INVITER2026',
            'phone_country' => 'SG',
            'telegram' => '@member2026',
            'whatsapp' => '+6585556666',
            ...$this->captcha(),
        ])->assertCreated()->assertJsonPath('data.member.phone', '+6583334444')
            ->assertJsonPath('data.member.avatar_country', 'SG')->assertJsonPath('data.member.avatar_preset', null);
        $member = User::query()->where('phone', '+6583334444')->firstOrFail();
        $this->assertSame($inviter->id, $member->inviter_id);
        $this->assertSame('SG', $member->phone_country);
        $this->assertSame('member2026', $member->telegram);
        $this->assertSame('+6585556666', $member->whatsapp);
        $registration->assertJsonMissingPath('data.member.telegram')->assertJsonMissingPath('data.member.whatsapp');
        $this->assertNotSame('member-password', $member->password);
        $this->getJson('/api/v1/me')->assertUnauthorized();

        $this->withToken($registration->json('data.access_token'))
            ->putJson('/api/v1/me/password', [
                'current_password' => 'member-password',
                'password' => 'replacement-password',
                'password_confirmation' => 'replacement-password',
            ])->assertOk();

        $this->getJson('/api/v1/me')->assertUnauthorized();
        $login = $this->postJson('/api/v1/auth/login', [
            'phone' => '+6583334444',
            'password' => 'replacement-password',
        ])->assertOk();
        $this->withToken($login->json('data.access_token'))->postJson('/api/v1/auth/logout')->assertOk();
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_payment_password_still_validates_credentials_without_an_attempt_quota(): void
    {
        $member = User::factory()->create(['password' => 'member-password']);
        $this->withToken($member->issueApiToken());
        $path = '/api/v1/me/payment-password';
        $password = [
            'current_password' => 'member-password',
            'payment_password' => '123456',
            'payment_password_confirmation' => '123456',
        ];

        for ($i = 0; $i < 8; $i++) {
            $this->getJson('/api/v1/withdrawals/settings')->assertOk();
        }

        $this->putJson($path, $password)->assertOk()->assertJsonPath('data.payment_password_set', true);
        $this->assertTrue(Hash::check('123456', $member->refresh()->payment_password));

        for ($i = 0; $i < 9; $i++) {
            $this->putJson($path, ['current_password' => 'wrong-login-password'] + $password)
                ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        }

        $this->putJson($path, $password)->assertOk()->assertJsonPath('data.payment_password_set', true);
        $this->getJson('/api/v1/withdrawals/settings')->assertOk()->assertJsonPath('data.payment_password_set', true);

        $otherMember = User::factory()->create(['password' => 'member-password']);
        $this->withToken($otherMember->issueApiToken())->putJson($path, $password)->assertOk();
    }

    public function test_registration_requires_at_least_one_contact_method(): void
    {
        $url = '/api/v1/auth/register';
        $passwords = ['password' => 'member-password', 'password_confirmation' => 'member-password'];
        $payload = $passwords + ['phone' => '+6583334444'] + $this->captcha();
        $this->postJson($url, $payload + ['telegram' => ' ', 'whatsapp' => null])
            ->assertUnprocessable()->assertJsonValidationErrors(['telegram', 'whatsapp']);
        $this->postJson($url, $payload + ['telegram' => '@member2026'])->assertCreated();
        $this->postJson($url, $passwords + ['phone' => '+6583334445', 'whatsapp' => '+6585556666'] + $this->captcha())->assertCreated();
        $this->assertDatabaseHas('users', ['phone' => '+6583334444', 'telegram' => 'member2026', 'whatsapp' => null]);
        $this->assertDatabaseHas('users', ['phone' => '+6583334445', 'telegram' => null, 'whatsapp' => '+6585556666']);
    }

    public function test_registration_requires_a_fresh_and_correct_image_code(): void
    {
        $payload = ['phone' => '+6583334444', 'password' => 'member-password', 'password_confirmation' => 'member-password', 'telegram' => 'captcha_test'];
        $this->postJson('/api/v1/auth/register', $payload)->assertUnprocessable()->assertJsonValidationErrors('captcha_id');

        $captcha = $this->captcha();
        $this->postJson('/api/v1/auth/register', [...$payload, ...$captcha, 'captcha_answer' => 'NOPE'])
            ->assertUnprocessable()->assertJsonValidationErrors('captcha_answer');
        $this->postJson('/api/v1/auth/register', [...$payload, ...$captcha])
            ->assertUnprocessable()->assertJsonValidationErrors('captcha_answer');

        $captcha = $this->captcha();
        foreach (['A7F', 'A7F9K'] as $invalidLength) {
            $this->postJson('/api/v1/auth/register', [...$payload, ...$captcha, 'captcha_answer' => $invalidLength])
                ->assertUnprocessable()->assertJsonValidationErrors('captcha_answer');
        }
        $this->postJson('/api/v1/auth/register', [...$payload, ...$captcha])->assertCreated();
        $this->postJson('/api/v1/auth/register', [...$payload, ...$captcha, 'phone' => '+6588889999'])
            ->assertUnprocessable()->assertJsonValidationErrors('captcha_answer');
        $this->assertDatabaseCount('users', 1);

        $expired = $this->captcha();
        $this->travel(6)->minutes();
        $this->postJson('/api/v1/auth/register', [...$payload, ...$expired, 'phone' => '+6588889999'])
            ->assertUnprocessable()->assertJsonValidationErrors('captcha_answer');
    }

    public function test_registration_region_returns_only_the_country_from_the_local_database(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->getJson('/api/v1/auth/region')
            ->assertOk()->assertExactJson(['data' => ['country' => null]]);
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])->withHeader('X-Forwarded-For', '1.1.1.1')
            ->getJson('/api/v1/auth/region')->assertOk()->assertExactJson(['data' => ['country' => 'US']]);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:4860:4860::8888'])
            ->getJson('/api/v1/auth/region')->assertOk()->assertExactJson(['data' => ['country' => 'US']]);
    }

    private function captcha(): array
    {
        Str::createRandomStringsUsing(fn (int $length) => substr('A7F9', 0, $length));
        try {
            $response = $this->getJson('/api/v1/auth/register/captcha')->assertOk()->assertJsonMissingPath('data.answer');
        } finally {
            Str::createRandomStringsNormally();
        }
        $this->assertStringStartsWith('data:image/png;base64,', $response->json('data.image'));

        return ['captcha_id' => $response->json('data.id'), 'captcha_answer' => 'a7f9'];
    }

    public function test_home_income_uses_credit_timestamp_in_singapore_and_excludes_deposits(): void
    {
        $member = User::factory()->create();
        $wallet = app(Wallet::class);
        $this->travelTo(now()->parse('2026-12-01T15:59:00Z'));
        $wallet->credit($member->id, 500, 'rental', 'previous-day');
        $this->travelTo(now()->parse('2026-12-01T16:00:00Z'));
        $wallet->credit($member->id, 1200, 'rental', 'today-payout');
        $wallet->credit($member->id, 10000, 'deposit', 'today-deposit');

        $this->withToken($member->issueApiToken())->getJson('/api/v1/home')
            ->assertOk()
            ->assertJsonPath('data.balance_cents', 11700)
            ->assertJsonPath('data.today_income_cents', 1200)
            ->assertJsonPath('data.total_income_cents', 1700);
    }

    public function test_members_can_replace_and_reset_their_own_avatar(): void
    {
        $disk = Storage::fake('public');
        $member = User::factory()->create();
        $other = User::factory()->create();

        $this->post('/api/v1/me/avatar', ['avatar' => UploadedFile::fake()->image('avatar.png')], ['Accept' => 'application/json'])
            ->assertUnauthorized();

        $this->withToken($member->issueApiToken())->getJson('/api/v1/me')
            ->assertOk()->assertJsonPath('data.avatar_url', null);
        $this->post('/api/v1/me/avatar', ['avatar' => UploadedFile::fake()->create('not-an-image.txt')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('avatar');

        $upload = $this->post('/api/v1/me/avatar', ['avatar' => UploadedFile::fake()->image('custom.png', 128, 128)], ['Accept' => 'application/json'])
            ->assertOk();
        $firstPath = $member->fresh()->avatar_path;
        $upload->assertJsonPath('data.avatar_url', '/storage/'.$firstPath);
        $disk->assertExists($firstPath);
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.avatar_url', '/storage/'.$firstPath);

        $this->post('/api/v1/me/avatar', ['avatar' => UploadedFile::fake()->image('replacement.jpg')], ['Accept' => 'application/json'])
            ->assertOk();
        $replacement = $member->fresh()->avatar_path;
        $this->assertNotSame($firstPath, $replacement);
        $disk->assertMissing($firstPath);
        $disk->assertExists($replacement);
        $this->assertNull($other->fresh()->avatar_path);

        $this->postJson('/api/v1/me/avatar', ['avatar_preset' => 17])->assertUnprocessable()->assertJsonValidationErrors('avatar_preset');
        $this->postJson('/api/v1/me/avatar', ['avatar_preset' => 4])->assertOk()
            ->assertJsonPath('data.avatar_url', null)->assertJsonPath('data.avatar_preset', 4);
        $disk->assertMissing($replacement);
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.avatar_url', null)->assertJsonPath('data.avatar_preset', 4);
        $this->postJson('/api/v1/me/avatar', ['avatar_preset' => 2, 'avatar_preset_country' => 'NP'])
            ->assertUnprocessable()->assertJsonValidationErrors('avatar_preset_country');
        $this->postJson('/api/v1/me/avatar', ['avatar_preset' => 3, 'avatar_preset_country' => 'JP'])
            ->assertUnprocessable()->assertJsonValidationErrors('avatar_preset');
        $this->postJson('/api/v1/me/avatar', ['avatar_preset' => 2, 'avatar_preset_country' => 'JP'])->assertOk()
            ->assertJsonPath('data.avatar_preset_country', 'JP');
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.avatar_preset_country', 'JP');
        $this->deleteJson('/api/v1/me/avatar')->assertOk()->assertJsonPath('data.avatar_preset', null)
            ->assertJsonPath('data.avatar_preset_country', null);
    }

    public function test_registration_accepts_an_avatar_preset_or_an_uploaded_photo(): void
    {
        $disk = Storage::fake('public');
        $credentials = ['password' => 'avatar-password', 'password_confirmation' => 'avatar-password', 'telegram' => 'avatar_test'];
        $this->postJson('/api/v1/auth/register', $credentials + $this->captcha() + [
            'phone' => '+819012345678', 'phone_country' => 'JP', 'avatar_country' => 'SG', 'avatar_preset' => 2, 'avatar_preset_country' => 'BR',
        ])->assertCreated()->assertJsonPath('data.member.avatar_country', 'SG')->assertJsonPath('data.member.avatar_preset', 2)
            ->assertJsonPath('data.member.avatar_preset_country', 'BR');

        $this->post('/api/v1/auth/register', $credentials + $this->captcha() + [
            'phone' => '+6582224444', 'phone_country' => 'SG', 'avatar' => UploadedFile::fake()->image('avatar.png'),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.member.avatar_preset', null);
        $disk->assertExists(User::query()->where('phone', '+6582224444')->firstOrFail()->avatar_path);
    }

    public function test_wallet_replay_cannot_credit_twice_and_members_only_see_their_ledger(): void
    {
        $member = User::factory()->create();
        $other = User::factory()->create();
        $wallet = app(Wallet::class);
        $entry = $wallet->credit($member->id, 1500, 'deposit', 'memo-one');
        $this->assertSame($entry->id, $wallet->credit($member->id, 1500, 'deposit', 'memo-one')->id);
        $wallet->credit($other->id, 800, 'deposit', 'memo-two');
        $wallet->debit($member->id, 500, 'investment_purchase', 'order');

        $this->withToken($member->issueApiToken())->getJson('/api/v1/wallet/entries?direction=income')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $entry->id);
        $this->assertSame(1000, $member->fresh()->balance_cents);
    }

    public function test_ledger_date_totals_cover_all_pages_and_use_the_singapore_day(): void
    {
        $member = User::factory()->create();
        $other = User::factory()->create();
        $wallet = app(Wallet::class);
        $this->travelTo(now()->parse('2026-12-03T15:59:59Z'));
        $wallet->credit($member->id, 500, 'deposit', 'before-range');
        $this->travelTo(now()->parse('2026-12-03T16:00:00Z'));
        $wallet->credit($member->id, 4000, 'deposit', 'range-start');
        $wallet->credit($other->id, 10000, 'deposit', 'other-member');
        $this->travelTo(now()->parse('2026-12-04T15:59:59Z'));
        $wallet->credit($member->id, 1200, 'rental', 'range-credit');
        $wallet->debit($member->id, 2000, 'investment_purchase', 'range-debit');
        $this->travelTo(now()->parse('2026-12-04T16:00:00Z'));
        $wallet->credit($member->id, 800, 'deposit', 'after-range');
        $range = '/api/v1/wallet/entries?from=2026-12-04&to=2026-12-04&per_page=1';

        $this->withToken($member->issueApiToken())->getJson($range)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.summary.income_cents', 5200)->assertJsonPath('meta.summary.expense_cents', 2000)
            ->assertJsonPath('meta.days.2026-12-04.count', 3)->assertJsonPath('meta.days.2026-12-04.net_cents', 3200);
        $this->getJson($range.'&direction=income&page=2')
            ->assertOk()->assertJsonPath('data.0.amount_cents', 4000)
            ->assertJsonPath('meta.summary.expense_cents', 2000)
            ->assertJsonPath('meta.days.2026-12-04.count', 2)->assertJsonPath('meta.days.2026-12-04.net_cents', 5200);
        $this->getJson('/api/v1/wallet/entries?from=2026-12-05&to=2026-12-04')
            ->assertUnprocessable()->assertJsonValidationErrors('to');
    }
}
