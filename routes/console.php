<?php

use App\Models\RentalApplication;
use App\Models\RentalAccount;
use App\Services\BusinessCalendar;
use App\Services\RentalWorkflow;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('rental:settle', function (RentalWorkflow $workflow): int {
    $settled = 0;
    $skipped = 0;
    $failed = false;

    RentalApplication::query()->where('status', 'active')->where('next_payout_at', '<=', now())
        ->chunkById(100, function ($records) use ($workflow, &$settled, &$skipped, &$failed): void {
            foreach ($records as $record) {
                try {
                    while ($result = $workflow->settle($record)) {
                        $settled += (int) ($result === 'paid');
                        $skipped += (int) ($result === 'paused');
                    }
                } catch (Throwable $exception) {
                    report($exception);
                    $this->error($record->getTable().' #'.$record->id.' settlement failed.');
                    $failed = true;
                }
            }
        });

    $this->info("$settled payouts posted.");
    if ($skipped > 0) {
        $this->info("$skipped paused payout days skipped.");
    }

    return $failed ? 1 : 0;
})->purpose('Post due rental payouts');

Artisan::command('member:prune-tokens', function (): void {
    DB::table('member_api_tokens')->where('expires_at', '<=', now())->delete();
})->purpose('Prune expired member API tokens');

Artisan::command('rental:expire-accounts', function (): void {
    $today = now(BusinessCalendar::TIMEZONE)->toDateString();
    RentalAccount::query()->whereIn('status', ['idle', 'rented'])->where('subscription_ends_on', '<', $today)
        ->eachById(fn (RentalAccount $account) => $account->markExpired());
})->purpose('Expire accounts past their subscription date');

Artisan::command('promotion:deliver', function (\App\Services\PromotionTracking $tracking): void {
    $tracking->deliverPending();
})->purpose('Deliver pending channel tracking events');

Schedule::command('promotion:deliver')->everyMinute()->withoutOverlapping();
Schedule::command('rental:settle')->everyMinute()->withoutOverlapping();
Schedule::command('rental:expire-accounts')->everyMinute()->withoutOverlapping();
Schedule::command('promotions:settle-contests')->everyMinute()->withoutOverlapping();
Schedule::command('payments:dispatch')->everyMinute()->withoutOverlapping();
Schedule::command('member:prune-tokens')->daily()->withoutOverlapping();
