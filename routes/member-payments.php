<?php

use App\Http\Controllers\MemberPaymentsController;
use Illuminate\Support\Facades\Route;

Route::get('/deposits/methods', [MemberPaymentsController::class, 'depositMethods']);
Route::post('/deposits/address', [MemberPaymentsController::class, 'depositAddress'])->middleware('throttle:30,1,member-deposit-address:');
Route::get('/deposits/status', [MemberPaymentsController::class, 'deposits']);
Route::get('/deposits/records', [MemberPaymentsController::class, 'depositRecords']);
Route::post('/deposits/checks', [MemberPaymentsController::class, 'startDepositCheck'])->middleware('throttle:10,1,member-deposit-check:');
Route::get('/deposits/checks', [MemberPaymentsController::class, 'depositCheck']);
Route::get('/payout-address', [MemberPaymentsController::class, 'payoutAddress']);
Route::put('/payout-address', [MemberPaymentsController::class, 'savePayoutAddress'])->middleware('throttle:10,1,member-payout-address:');
Route::get('/withdrawals/settings', [MemberPaymentsController::class, 'withdrawalSettings']);
Route::get('/withdrawals/records', [MemberPaymentsController::class, 'withdrawalRecords']);
Route::post('/withdrawals/quote', [MemberPaymentsController::class, 'withdrawalQuote']);
Route::post('/withdrawals', [MemberPaymentsController::class, 'submitWithdrawal'])->middleware('throttle:15,1,member-withdrawal-submit:');
Route::get('/withdrawals/{withdrawal}', [MemberPaymentsController::class, 'showWithdrawal'])->whereNumber('withdrawal');
