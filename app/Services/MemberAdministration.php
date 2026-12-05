<?php

namespace App\Services;

use App\Models\Administrator;
use App\Models\RentalApplication;
use App\Models\ShopItem;
use App\Models\User;
use App\Models\Withdrawal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MemberAdministration
{
    public function resetLogin(Administrator $actor, User $member): string
    {
        abort_unless($actor->allows('members.status'), 403);
        $temporary = Str::random(20);

        DB::transaction(function () use ($actor, $member, $temporary): void {
            $locked = User::query()->lockForUpdate()->findOrFail($member->id);
            $locked->forceFill(['password' => $temporary, 'temporary_password_expires_at' => now()->addMinutes(30)])->save();
            $this->revoke($locked);
            $this->record($actor, $locked, 'reset_login_password');
        }, 3);

        return $temporary;
    }

    public function resetPayment(Administrator $actor, User $member): void
    {
        abort_unless($actor->allows('members.status'), 403);
        DB::transaction(function () use ($actor, $member): void {
            $locked = User::query()->lockForUpdate()->findOrFail($member->id);
            $locked->forceFill(['payment_password' => null])->save();
            $this->record($actor, $locked, 'reset_payment_password');
        }, 3);
    }

    public function changeStatus(Administrator $actor, User $member, bool $disabled, string $reason): void
    {
        abort_unless($actor->allows('members.status'), 403);
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => '请填写操作原因。']);
        }

        DB::transaction(function () use ($actor, $member, $disabled, $reason): void {
            $locked = User::query()->lockForUpdate()->findOrFail($member->id);
            if (($locked->disabled_at !== null) === $disabled) {
                return;
            }
            $cutoff = now()->toImmutable();
            $locked->forceFill(['disabled_at' => $disabled ? $cutoff : null])->save();
            if ($disabled) {
                $this->revoke($locked);
                RentalApplication::query()->where('user_id', $locked->id)->whereIn('status', ['pending', 'active'])
                    ->eachById(fn (RentalApplication $order) => app(RentalWorkflow::class)->cancel($order->id, $actor->id, $cutoff));
                ShopItem::query()->whereHas('shopOrder', fn ($query) => $query->where('user_id', $locked->id))
                    ->whereIn('state', ['owned', 'rented', 'awaiting_delivery'])->update(['state' => 'cancelled']);
                Withdrawal::query()->where('user_id', $locked->id)->where(function ($query): void {
                    $query->where('status', 'review')->orWhere(fn ($pending) => $pending->where('status', 'transfer')->whereNull('next_attempt_at'));
                })->update(['status' => 'cancelled', 'failure_reason' => '会员账号禁用', 'reviewed_by' => $actor->id, 'reviewed_at' => $cutoff]);
            }
            $this->record($actor, $locked, $disabled ? 'disable' : 'restore', trim($reason));
        }, 3);
    }

    private function revoke(User $member): void
    {
        DB::table('member_api_tokens')->where('user_id', $member->id)->delete();
    }

    private function record(Administrator $actor, User $member, string $action, ?string $reason = null): void
    {
        DB::table('member_admin_events')->insert([
            'user_id' => $member->id, 'administrator_id' => $actor->id, 'action' => $action, 'reason' => $reason, 'created_at' => now(),
        ]);
    }
}
