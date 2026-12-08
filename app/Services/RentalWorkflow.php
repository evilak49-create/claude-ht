<?php

namespace App\Services;

use App\Models\RentalApplication;
use App\Models\RentalAccount;
use App\Models\RentalProject;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RentalWorkflow
{
    public function __construct(
        private readonly Wallet $wallet,
        private readonly ContentCatalog $content,
        private readonly Promotions $promotions,
        private readonly RentalOutlook $outlook,
    ) {}

    public function apply(User $member, array $data, string $language, ?string $submissionIp = null): RentalApplication
    {
        $submissionCountry = IpCountry::resolve($submissionIp);

        return DB::transaction(function () use ($member, $data, $language, $submissionIp, $submissionCountry): RentalApplication {
            $project = RentalProject::query()->lockForUpdate()->findOrFail($data['project_id']);
            if (! $project->is_open) {
                throw new BusinessRule('project_closed', '项目暂未开放。');
            }

            if ($project->daily_cents !== (int) $data['daily_cents'] || $project->days !== (int) $data['days']) {
                throw new BusinessRule('project_quote_changed', '项目条件已更新，请重新确认。', $project->quote());
            }

            $terms = $this->content->text('rental.terms', $language);
            if (blank($terms['text'])) {
                throw new BusinessRule('terms_unavailable', '租赁条款尚未发布。');
            }
            if ($terms['version'] !== (int) $data['terms_version']) {
                throw new BusinessRule('rental_terms_changed', '租赁条款已更新，请重新阅读并确认。', $terms);
            }

            $usesMailbox = filled($project->official_mail_domain) || ($data['mailbox_submission'] ?? false);
            $mailbox = $usesMailbox ? $this->mailbox($member, $project, $data['account_data']) : [];
            $fields = $mailbox ? [['key' => 'email', 'label' => '邮箱', 'type' => 'email', 'required' => true]] : $project->application_fields;
            $rules = [];
            foreach ($fields as $field) {
                $rules[$field['key']] = [
                    ($field['required'] ?? false) ? 'required' : 'nullable',
                    'string',
                    'max:'.($field['type'] === 'textarea' ? 2000 : 255),
                    ...match ($field['type']) {
                        'email' => ['email'],
                        'number' => ['numeric'],
                        default => [],
                    },
                ];
            }

            if (! $mailbox && array_diff_key($data['account_data'], $rules)) {
                throw ValidationException::withMessages(['account_data' => '申请包含当前项目未配置的字段。']);
            }

            $details = Validator::make(['account_data' => $data['account_data']], collect($rules)
                ->mapWithKeys(fn (array $rule, string $key) => ["account_data.$key" => $rule])->all())->validate();

            return RentalApplication::query()->create([
                'submission_ip' => $submissionIp,
                'submission_country' => $submissionCountry,
                'user_id' => $member->id,
                'rental_project_id' => $project->id,
                'project_name' => $project->name,
                'icon_url' => $project->icon_url,
                'cost_cents' => $project->cost_cents,
                'daily_cents' => $project->daily_cents,
                'days' => $project->days,
                'account_data' => $details['account_data'] ?? [],
                'application_fields' => $fields,
                'terms_version' => $terms['version'],
                'terms_snapshot' => $terms['text'],
            ] + $mailbox)->refresh();
        }, 3);
    }

    private function mailbox(User $member, RentalProject $project, array $values): array
    {
        $email = is_string($values['email'] ?? null) ? strtolower(trim($values['email'])) : '';
        $provider = RentalMailRules::provider($email);
        $outlookAvailable = $this->outlook->configured();
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254 || ! $provider
            || (! $outlookAvailable && RentalMailRules::domain($email) !== 'gmail.com')) {
            throw ValidationException::withMessages([
                'account_data.email' => $outlookAvailable ? '请填写 Gmail 或 Outlook 邮箱。' : '请使用 @gmail.com 邮箱。',
            ]);
        }
        $reservation = hash('sha256', $project->id.':'.$email);
        if (RentalApplication::query()->where('mailbox_reservation', $reservation)->exists()) {
            throw new BusinessRule('rental_mailbox_in_use', '该邮箱已在本项目提交申请或入库。');
        }
        if ($provider === 'gmail') {
            $password = is_string($values['app_password'] ?? null) ? str_replace(' ', '', $values['app_password']) : '';
            if (! preg_match('/\A[a-zA-Z0-9]{16}\z/', $password)) {
                throw ValidationException::withMessages(['account_data.app_password' => '请填写 16 位 Google 应用专用密码。']);
            }
            $credential = ['app_password' => $password];
        } else {
            $credential = $this->outlook->credential($member->id, $project->id, $email);
            if (! $credential) {
                throw ValidationException::withMessages(['account_data.email' => '请先授权该 Outlook 邮箱。']);
            }
        }

        return [
            'account_email' => $email, 'mailbox_provider' => $provider, 'mailbox_credentials' => $credential,
            'mailbox_reservation' => $reservation,
        ];
    }

    public function review(int $id, ?int $administratorId, bool $approve, ?string $reason = null): void
    {
        if (! $approve && blank($reason)) {
            throw ValidationException::withMessages(['reason' => '请填写审核未通过的原因。']);
        }
        $userId = RentalApplication::query()->findOrFail($id)->user_id;

        DB::transaction(function () use ($id, $userId, $administratorId, $approve, $reason): void {
            $user = User::query()->lockForUpdate()->findOrFail($userId);
            $application = RentalApplication::query()->lockForUpdate()->findOrFail($id);
            if ($application->status !== 'pending') {
                throw new BusinessRule('rental_already_reviewed', '该申请已审核。');
            }

            $now = now();
            $application->fill([
                'status' => $approve ? 'active' : 'rejected',
                'reviewed_at' => $now,
                'reviewed_by' => $administratorId,
                'review_reason' => $approve ? null : trim($reason),
            ]);

            if ($approve) {
                $firstPayout = BusinessCalendar::firstPayout($now);
                $application->fill([
                    'approved_at' => $now,
                    'next_payout_at' => $firstPayout,
                    'expires_at' => $firstPayout->addDays($application->days - 1),
                ]);
            } else {
                $application->mailbox_reservation = null;
                $application->mailbox_credentials = null;
            }

            $application->save();
            if ($approve && $application->account_email && $application->mailbox_provider) {
                RentalAccount::register($application, $application->subscription_ends_on);
            }
            if ($approve && $user->first_rental_at === null) {
                $user->forceFill(['first_rental_at' => $now])->save();
                app(PromotionTracking::class)->member($user, 'first_rental');
                $this->promotions->inviteQualified($user, 'rental');
            }
        }, 3);
    }

    public function settle(RentalApplication $record): string|false
    {
        return DB::transaction(function () use ($record): string|false {
            User::query()->lockForUpdate()->findOrFail($record->user_id);
            $record = $record->newQuery()->lockForUpdate()->findOrFail($record->id);

            return $this->settleThrough($record, now());
        }, 3);
    }

    public function setCommissionPaused(RentalApplication $record, bool $paused): bool
    {
        return DB::transaction(function () use ($record, $paused): bool {
            User::query()->lockForUpdate()->findOrFail($record->user_id);
            $record = $record->newQuery()->lockForUpdate()->findOrFail($record->id);
            if ($record->status !== 'active' || $record->next_payout_at === null) {
                return false;
            }

            $cutoff = now()->toImmutable();
            // Due days use the state in effect before the administrator's change.
            while ($this->settleThrough($record, $cutoff)) {
            }
            if ($record->status !== 'active') {
                return false;
            }
            if ($paused !== ($record->commission_paused_at !== null)) {
                $record->update(['commission_paused_at' => $paused ? $cutoff : null]);
            }

            return true;
        }, 3);
    }

    public function cancel(int $id, int $administratorId, ?DateTimeInterface $cutoff = null): void
    {
        $cutoff ??= now();
        $userId = RentalApplication::query()->findOrFail($id)->user_id;
        DB::transaction(function () use ($id, $administratorId, $cutoff, $userId): void {
            User::query()->lockForUpdate()->findOrFail($userId);
            $record = RentalApplication::query()->lockForUpdate()->findOrFail($id);
            if ($record->status === 'cancelled') {
                return;
            }
            if (! in_array($record->status, ['active', 'pending'], true)) {
                throw new BusinessRule('rental_cannot_cancel', '只有待审核或出租中的订单可以取消。');
            }

            while ($this->settleThrough($record, $cutoff)) {
                // Finish prior due days under the current pause state.
            }

            $record->update([
                'status' => 'cancelled',
                'cancelled_at' => $cutoff,
                'cancelled_by' => $administratorId,
                'completed_at' => $cutoff,
                'next_payout_at' => null,
                'commission_paused_at' => null,
            ]);
        }, 3);
    }

    private function settleThrough(RentalApplication $record, DateTimeInterface $cutoff): string|false
    {
        if ($record->status !== 'active' || $record->next_payout_at === null || $record->next_payout_at->gt($cutoff)) {
            return false;
        }

        $day = $record->processedPayoutDays() + 1;
        $paused = $record->commission_paused_at !== null && $record->next_payout_at->gte($record->commission_paused_at);
        if ($paused) {
            $payout = ['skipped_payout_days' => [...($record->skipped_payout_days ?? []), $day]];
        } else {
            $amount = $record->daily_cents;
            $entry = $this->wallet->credit($record->user_id, $amount, 'rental', "$record->id:$day", [
                'payout_day' => $day,
                'scheduled_at' => $record->next_payout_at->toISOString(),
            ]);
            $this->promotions->accrueCommission($entry);
            $payout = ['paid_days' => $record->paid_days + 1, 'received_cents' => $record->received_cents + $amount];
        }
        $completed = $day >= $record->days;
        $record->update($payout + [
            'status' => $completed ? 'expired' : 'active',
            'completed_at' => $completed ? now() : null,
            'next_payout_at' => $completed ? null : $record->next_payout_at->addDay(),
            'commission_paused_at' => $completed ? null : $record->commission_paused_at,
        ]);

        return $paused ? 'paused' : 'paid';
    }
}
