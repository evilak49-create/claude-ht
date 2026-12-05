<?php

use App\Http\Controllers\MemberSupportController;
use App\Http\Controllers\AnnouncementController;
use Illuminate\Support\Facades\Route;

Route::get('support/conversation', [MemberSupportController::class, 'conversation']);
Route::post('support/messages', [MemberSupportController::class, 'send'])->middleware('throttle:12,1,member-support-send:');
Route::post('support/handoff/{exchange}', [MemberSupportController::class, 'memberHandoff'])->whereNumber('exchange');
Route::get('member/announcements', [AnnouncementController::class, 'index']);
Route::post('announcements/{announcement}/dismiss', [AnnouncementController::class, 'dismiss'])->whereNumber('announcement');
