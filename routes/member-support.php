<?php

use App\Http\Controllers\MemberSupportController;
use Illuminate\Support\Facades\Route;

Route::get('support/conversation', [MemberSupportController::class, 'conversation']);
Route::post('support/messages', [MemberSupportController::class, 'send'])->middleware('throttle:12,1');
