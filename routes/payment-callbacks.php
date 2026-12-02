<?php

use App\Http\Controllers\PaymentsCallbackController;
use Illuminate\Support\Facades\Route;

Route::post('/payments/callback', PaymentsCallbackController::class);
