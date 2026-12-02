<?php

use App\Models\InvestmentOrder;
use App\Models\RentalApplication;
use App\Services\RentalWorkflow;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('rental:settle', function (RentalWorkflow $workflow): int {
    $settled = 0;
    $failed = false;

    foreach ([RentalApplication::query(), InvestmentOrder::query()] as $query) {
        $query->where('status', 'active')->where('next_payout_at', '<=', now())->chunkById(100, function ($records) use ($workflow, &$settled, &$failed): void {
            foreach ($records as $record) {
                try {
                    while ($workflow->settle($record)) {
                        $settled++;
                    }
                } catch (Throwable $exception) {
                    report($exception);
                    $this->error($record->getTable().' #'.$record->id.' settlement failed.');
                    $failed = true;
                }
            }
        });
    }

    $this->info("$settled payouts posted.");

    return $failed ? 1 : 0;
})->purpose('Post due rental and investment payouts');

Artisan::command('member:prune-tokens', function (): void {
    DB::table('member_api_tokens')->where('expires_at', '<=', now())->delete();
})->purpose('Prune expired member API tokens');

Schedule::command('rental:settle')->everyMinute()->withoutOverlapping();
Schedule::command('promotions:settle-contests')->everyMinute()->withoutOverlapping();
Schedule::command('payments:dispatch')->everyMinute()->withoutOverlapping();
Schedule::command('member:prune-tokens')->daily()->withoutOverlapping();
