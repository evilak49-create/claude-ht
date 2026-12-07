<?php

use App\Http\Controllers\MemberAccountController;
use App\Http\Controllers\MemberProjectsController;
use App\Http\Controllers\MemberShopController;
use App\Http\Controllers\MemberWalletController;
use App\Http\Controllers\RentalOutlookController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('promotion/visit', \App\Http\Controllers\PromotionVisitController::class);
    Route::post('auth/register', [MemberAccountController::class, 'register']);
    Route::get('auth/register/captcha', [MemberAccountController::class, 'registrationCaptcha']);
    Route::get('auth/region', [MemberAccountController::class, 'registrationRegion']);
    Route::post('auth/login', [MemberAccountController::class, 'login']);

    require __DIR__.'/content-public.php';
    Route::get('rentals/showcase', [MemberProjectsController::class, 'rentalShowcase']);
    Route::get('rentals/outlook/callback', [RentalOutlookController::class, 'callback']);
    require __DIR__.'/payment-callbacks.php';

    Route::middleware('member')->group(function (): void {
        Route::get('me', [MemberAccountController::class, 'profile']);
        Route::get('promotion/events', [\App\Http\Controllers\PromotionVisitController::class, 'index']);
        Route::post('promotion/events/ack', [\App\Http\Controllers\PromotionVisitController::class, 'acknowledge']);
        Route::post('me/avatar', [MemberAccountController::class, 'uploadAvatar']);
        Route::delete('me/avatar', [MemberAccountController::class, 'resetAvatar']);
        Route::put('me/password', [MemberAccountController::class, 'password']);
        Route::put('me/payment-password', [MemberAccountController::class, 'paymentPassword']);
        Route::post('auth/logout', [MemberAccountController::class, 'logout']);
        Route::get('home', [MemberWalletController::class, 'home']);
        Route::get('wallet/entries', [MemberWalletController::class, 'index']);
        Route::get('wallet/entries/{entry}', [MemberWalletController::class, 'show'])->whereNumber('entry');

        Route::get('rentals/projects', [MemberProjectsController::class, 'rentalProjects']);
        Route::get('rentals/projects/{project}', [MemberProjectsController::class, 'rentalProject'])->whereNumber('project');
        Route::get('rentals/applications', [MemberProjectsController::class, 'rentals']);
        Route::get('rentals/applications/{application}', [MemberProjectsController::class, 'rental'])->whereNumber('application');
        Route::post('rentals/applications', [MemberProjectsController::class, 'apply'])->middleware('member.idempotent');
        Route::post('rentals/outlook/authorize', [RentalOutlookController::class, 'authorizeMailbox']);
        Route::get('rentals/outlook/status', [RentalOutlookController::class, 'status']);

        Route::prefix('shop')->controller(MemberShopController::class)->group(function (): void {
            Route::get('products', 'products');
            Route::get('orders', 'records');
            Route::post('orders', 'buy')->middleware('member.idempotent');
            Route::get('items/{item}', 'record')->whereNumber('item');
            Route::post('items/{item}/rent', 'rent')->whereNumber('item')->middleware('member.idempotent');
            Route::post('items/{item}/pickup', 'pickup')->whereNumber('item')->middleware('member.idempotent');
            Route::get('items/{item}/delivery', 'delivery')->whereNumber('item');
        });

        require __DIR__.'/member-payments.php';
        require __DIR__.'/member-promotions.php';
        require __DIR__.'/member-support.php';
    });
});
