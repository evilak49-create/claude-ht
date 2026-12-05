<?php

use App\Http\Controllers\AdminSecurityController;
use App\Http\Middleware\EnforceAdminSession;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect('/admin'));

Route::middleware([EnforceAdminSession::class])->prefix('admin/security')->group(function (): void {
    Route::get('/', [AdminSecurityController::class, 'show'])->name('admin.security.setup');
    Route::post('/', [AdminSecurityController::class, 'update'])->middleware('throttle:6,1,admin-security-setup:')
        ->name('admin.security.update');
});
