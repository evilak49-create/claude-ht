<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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
        ])->assertCreated()->assertJsonPath('data.member.phone', '+6583334444');
        $member = User::query()->where('phone', '+6583334444')->firstOrFail();
        $this->assertSame($inviter->id, $member->inviter_id);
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

    public function test_home_income_uses_credit_timestamp_in_singapore_and_excludes_deposits(): void
    {
        $member = User::factory()->create();
        $wallet = app(Wallet::class);
        $this->travelTo(now()->parse('2026-12-01T15:59:00Z'));
        $wallet->credit($member->id, 500, 'rental', 'previous-day');
        $this->travelTo(now()->parse('2026-12-01T16:00:00Z'));
        $wallet->credit($member->id, 1200, 'investment', 'today-payout');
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

        $this->deleteJson('/api/v1/me/avatar')->assertOk()->assertJsonPath('data.avatar_url', null);
        $disk->assertMissing($replacement);
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.avatar_url', null);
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
}
