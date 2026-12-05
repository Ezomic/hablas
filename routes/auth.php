<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\EmailCodeController;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\ConfirmablePasswordController;
use Laravel\Fortify\Http\Controllers\RegisteredUserController;

// Requesting a sign-in code. Fortify still owns POST /login itself; it just
// verifies a code instead of a password (see FortifyServiceProvider).
Route::middleware(['guest', 'throttle:login-code'])
    ->post('login/code', [EmailCodeController::class, 'store'])
    ->name('login.code.store');

// Re-authentication before a sensitive action, replacing password confirmation.
Route::middleware(['auth', 'throttle:login-code'])
    ->post('user/confirm-code', [EmailCodeController::class, 'confirm'])
    ->name('user.confirm-code.store');

// Fortify registers sign-up with no limiter hook either; replaced the same way
// as password.confirm.store below.
Route::middleware(['guest:'.config()->string('fortify.guard'), 'throttle:register'])
    ->post('register', [RegisteredUserController::class, 'store'])
    ->name('register.store');

// Fortify registers this route with no limiter hook. App routes load after
// Fortify's, so declaring the same method, URI and name replaces its route
// with a throttled one.
Route::middleware(['auth', 'throttle:confirm-password'])
    ->post('user/confirm-password', [ConfirmablePasswordController::class, 'store'])
    ->name('password.confirm.store');
