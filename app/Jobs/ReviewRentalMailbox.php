<?php

namespace App\Jobs;

use App\Models\RentalApplication;
use App\Models\User;
use App\Services\RentalMailbox;
use App\Services\RentalMailRules;
use App\Services\RentalWorkflow;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class ReviewRentalMailbox implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $timeout = 90;

    public int $uniqueFor = 300;

    public function __construct(public readonly int $applicationId) {}

    public function uniqueId(): string
    {
        return (string) $this->applicationId;
    }

    public function handle(RentalMailbox $mailbox, RentalWorkflow $workflow): void
    {
        $application = RentalApplication::query()->with('rentalProject')->find($this->applicationId);
        if (! $application || ($application->status !== 'pending' && ! $application->approved_at) || $application->mail_review_result !== null) {
            return;
        }

        try {
            [$date, $reason] = $this->review($application, $mailbox);
        } catch (Throwable) {
            [$date, $reason] = [null, '邮箱读取或邮件分析失败'];
        }

        DB::transaction(function () use ($application, $date, $reason, $workflow): void {
            User::query()->lockForUpdate()->findOrFail($application->user_id);
            $application = RentalApplication::query()->lockForUpdate()->findOrFail($application->id);
            if ($application->mail_review_result !== null || ! in_array($application->status, ['pending', 'active', 'expired'], true)) {
                return;
            }
            $application->update([
                'mail_review_result' => $reason === null ? 'success' : 'failed',
                'mail_review_reason' => $reason, 'subscription_ends_on' => $date,
            ]);
            if ($application->status === 'pending' && $reason === null) {
                $workflow->review($application->id, null, true);
            } elseif ($date !== null) {
                $application->rentalAccount()->whereNull('subscription_ends_on')->update(['subscription_ends_on' => $date]);
            }
        }, 3);
    }

    public function failed(): void
    {
        RentalApplication::query()->whereKey($this->applicationId)->where('status', 'pending')->whereNull('mail_review_result')
            ->update(['mail_review_result' => 'failed', 'mail_review_reason' => '邮箱审核未完成']);
    }

    private function review(RentalApplication $application, RentalMailbox $mailbox): array
    {
        $pattern = $application->rentalProject?->subscription_date_pattern;
        if (blank($pattern)) {
            return [null, '项目未配置订阅日期正则'];
        }
        foreach ($mailbox->messages($application) as $message) {
            $plain = html_entity_decode(strip_tags(preg_replace('/<\/?(?:br|p|div|tr|li)\b[^>]*>/i', "\n", $message['html'])), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $captured = RentalMailRules::extract($pattern, $plain)
                ?? RentalMailRules::extract($pattern, RentalMailRules::normalizeLanguage($plain));
            if ($captured === null) {
                continue;
            }
            if (! $message['authenticated']) {
                return [null, '订阅邮件发件身份无法验证'];
            }
            $date = RentalMailRules::date(RentalMailRules::normalizeLanguage($captured));
            if ($date === null) {
                return [null, '订阅到期日期不明确'];
            }
            $minimum = $application->rentalProject->minimum_subscription_days;
            $remaining = RentalMailRules::remainingDays($date);

            return [$date, $remaining > $minimum ? null : "剩余 {$remaining} 天，项目要求大于 {$minimum} 天"];
        }

        return [null, '未找到匹配的订阅邮件'];
    }
}
