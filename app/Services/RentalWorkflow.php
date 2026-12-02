<?php

namespace App\Services;

use App\Models\InvestmentOrder;
use App\Models\InvestmentProject;
use App\Models\RentalApplication;
use App\Models\RentalProject;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RentalWorkflow
{
    private const MAX_JSON_CENTS = 9007199254740991;

    public function __construct(
        private readonly Wallet $wallet,
        private readonly ContentCatalog $content,
        private readonly Promotions $promotions,
    ) {}

    public function apply(User $member, array $data, string $language): RentalApplication
    {
        return DB::transaction(function () use ($member, $data, $language): RentalApplication {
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

            $rules = [];
            foreach ($project->application_fields as $field) {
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

            if (array_diff_key($data['account_data'], $rules)) {
                throw ValidationException::withMessages(['account_data' => '申请包含当前项目未配置的字段。']);
            }

            $details = Validator::make(['account_data' => $data['account_data']], collect($rules)
                ->mapWithKeys(fn (array $rule, string $key) => ["account_data.$key" => $rule])->all())->validate();

            return RentalApplication::query()->create([
                'user_id' => $member->id,
                'rental_project_id' => $project->id,
                'project_name' => $project->name,
                'icon_url' => $project->icon_url,
                'cost_cents' => $project->cost_cents,
                'daily_cents' => $project->daily_cents,
                'days' => $project->days,
                'account_data' => $details['account_data'] ?? [],
                'application_fields' => $project->application_fields,
                'terms_version' => $terms['version'],
                'terms_snapshot' => $terms['text'],
            ])->refresh();
        }, 3);
    }

    public function review(int $id, int $administratorId, bool $approve, ?string $reason = null): void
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
            }

            $application->save();
            if ($approve && $user->first_rental_at === null) {
                $user->forceFill(['first_rental_at' => $now])->save();
                $this->promotions->inviteQualified($user, 'rental');
            }
        }, 3);
    }

    public function invest(User $member, array $data): InvestmentOrder
    {
        return DB::transaction(function () use ($member, $data): InvestmentOrder {
            $member = User::query()->lockForUpdate()->findOrFail($member->id);
            $project = InvestmentProject::query()->lockForUpdate()->findOrFail($data['project_id']);
            if (! $project->is_open) {
                throw new BusinessRule('project_closed', '项目暂未开放。');
            }

            if ($project->price_cents !== (int) $data['price_cents'] || $project->daily_cents !== (int) $data['daily_cents'] || $project->days !== (int) $data['days']) {
                throw new BusinessRule('project_quote_changed', '项目条件已更新，请重新确认。', $project->quote());
            }

            $largestAmountPerShare = max($project->price_cents, $project->daily_cents * $project->days);
            if ((int) $data['shares'] > intdiv(self::MAX_JSON_CENTS, $largestAmountPerShare)) {
                throw ValidationException::withMessages(['shares' => '总金额超过单笔订单支持的范围。']);
            }

            $order = InvestmentOrder::query()->create([
                'user_id' => $member->id,
                'investment_project_id' => $project->id,
                'project_name' => $project->name,
                'icon_url' => $project->icon_url,
                'price_cents' => $project->price_cents,
                'daily_cents' => $project->daily_cents,
                'shares' => (int) $data['shares'],
                'days' => $project->days,
                'next_payout_at' => BusinessCalendar::firstPayout(now()),
            ]);
            $this->wallet->debit($member->id, $project->price_cents * $order->shares, 'investment_purchase', (string) $order->id);

            if ($member->first_investment_at === null) {
                $member->forceFill(['first_investment_at' => $order->created_at])->save();
                $this->promotions->inviteQualified($member, 'investment');
            }

            return $order->refresh();
        }, 3);
    }

    public function changeInvestmentStatus(int $id, int $administratorId, ?string $reason): void
    {
        DB::transaction(function () use ($id, $administratorId, $reason): void {
            $order = InvestmentOrder::query()->lockForUpdate()->findOrFail($id);
            $expected = $reason === null ? 'exception' : 'active';
            if ($order->status !== $expected) {
                throw new BusinessRule('investment_status_changed', '此订单的状态已变化，请刷新后重试。');
            }

            $order->update([
                'status' => $reason === null ? 'active' : 'exception',
                'exception_reason' => $reason,
                'updated_by' => $administratorId,
            ]);
        }, 3);
    }

    public function settle(RentalApplication|InvestmentOrder $record): bool
    {
        return DB::transaction(function () use ($record): bool {
            User::query()->lockForUpdate()->findOrFail($record->user_id);
            $record = $record->newQuery()->lockForUpdate()->findOrFail($record->id);
            if ($record->status !== 'active' || $record->next_payout_at === null || $record->next_payout_at->isFuture()) {
                return false;
            }

            $rental = $record instanceof RentalApplication;
            $amount = $record->daily_cents * ($rental ? 1 : $record->shares);
            $day = $record->paid_days + 1;
            $entry = $this->wallet->credit($record->user_id, $amount, $rental ? 'rental' : 'investment', "$record->id:$day", [
                'payout_day' => $day,
                'scheduled_at' => $record->next_payout_at->toISOString(),
            ]);
            $this->promotions->accrueCommission($entry);
            $completed = $day >= $record->days;
            $record->update([
                'paid_days' => $day,
                'received_cents' => $record->received_cents + $amount,
                'status' => $completed ? ($rental ? 'expired' : 'completed') : 'active',
                'completed_at' => $completed ? now() : null,
                'next_payout_at' => $completed ? null : $record->next_payout_at->addDay(),
            ]);

            return true;
        }, 3);
    }
}
