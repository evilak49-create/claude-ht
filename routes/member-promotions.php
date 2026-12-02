<?php

use App\Http\Controllers\MemberPromotionsController;
use Illuminate\Support\Facades\Route;

Route::controller(MemberPromotionsController::class)->group(function (): void {
    Route::get('activities/agent-contest', 'contest');
    Route::get('activities/agent-contest/{contest}', 'contest')->whereNumber('contest');
    Route::post('activities/agent-contest/{contest}/claim', 'claimContest')->whereNumber('contest');
    Route::get('activities/golden-egg', 'egg');
    Route::post('activities/golden-egg/smash', 'smash');
    Route::get('activities/invite-tasks', 'tasks');
    Route::post('activities/invite-tasks/{kind}/claim', 'claimTask')->whereIn('kind', ['rental', 'investment']);
    Route::get('team', 'team');
    Route::post('team/commission/claim', 'claimCommission');
});
