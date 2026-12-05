<?php

use App\Http\Controllers\PublicContentController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\MemberSupportController;
use Illuminate\Support\Facades\Route;

Route::get('languages', [PublicContentController::class, 'languages']);
Route::get('languages/{code}/pack', [PublicContentController::class, 'pack'])->name('content.language-pack');
Route::get('content', [PublicContentController::class, 'content']);
Route::get('content/versions', [PublicContentController::class, 'versions']);
Route::get('announcements', [AnnouncementController::class, 'index']);
Route::get('help/articles', [PublicContentController::class, 'articles']);
Route::get('help/articles/{slug}', [PublicContentController::class, 'article']);
Route::get('help/payout-address', [PublicContentController::class, 'payoutAddress']);
Route::post('support/guest', [MemberSupportController::class, 'guest'])->middleware('throttle:guest-support');
Route::get('support/guest/conversation', [MemberSupportController::class, 'guestConversation'])->middleware('throttle:60,1,guest-support-conversation:');
Route::post('support/guest/handoff/{exchange}', [MemberSupportController::class, 'guestHandoff'])->middleware('throttle:60,1,guest-support-handoff:')->whereNumber('exchange');
