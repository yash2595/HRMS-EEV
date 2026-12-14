<?php

use App\Http\Controllers\Api\V1\AdmsController;
use App\Http\Controllers\Api\V1\MfaController;
use App\Http\Controllers\Api\V1\PasswordRecoveryController;
use App\Http\Controllers\Auth\AuthenticatedSessionController as SecureAuthenticatedSessionController;
use App\Http\Controllers\Auth\LoginRequirementsController;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;

Route::post('/login', [AuthenticatedSessionController::class, 'store'])
    ->middleware(['guest:web', 'throttle:login'])->name('login.store');
Route::post('/auth/login-requirements', LoginRequirementsController::class)
    ->middleware('throttle:login-requirements')->name('login.requirements');
Route::post('/logout', [SecureAuthenticatedSessionController::class, 'destroy'])
    ->middleware('auth:web')->name('logout');
Route::post('/two-factor-challenge', [MfaController::class, 'challenge'])
    ->middleware(['guest:web', 'throttle:two-factor'])->name('two-factor.login.store');

Route::post('/forgot-password', [PasswordRecoveryController::class, 'forgot'])->middleware('throttle:5,1,password-recovery-forgot');
Route::post('/reset-password', [PasswordRecoveryController::class, 'reset'])->middleware('throttle:10,1,password-recovery-reset');

Route::prefix('iclock')->middleware('throttle:300,1')->group(function (): void {
    Route::get('/cdata', [AdmsController::class, 'handshake'])->name('adms.handshake');
    Route::post('/cdata', [AdmsController::class, 'cdata'])->name('adms.cdata');
    Route::get('/getrequest', [AdmsController::class, 'getrequest'])->name('adms.getrequest');
    Route::post('/devicecmd', [AdmsController::class, 'devicecmd'])->name('adms.devicecmd');
    Route::get('/cdata.aspx', [AdmsController::class, 'handshake'])->name('adms.handshake.aspx');
    Route::post('/cdata.aspx', [AdmsController::class, 'cdata'])->name('adms.cdata.aspx');
    Route::get('/getrequest.aspx', [AdmsController::class, 'getrequest'])->name('adms.getrequest.aspx');
    Route::post('/devicecmd.aspx', [AdmsController::class, 'devicecmd'])->name('adms.devicecmd.aspx');
});

Route::get('/activate-invitation', function () {
    // Served by Laravel (not the React SPA) so the emailed activation link
    // works even when the Vite frontend is not running. The page posts to
    // POST /api/v1/invitations/activate with token/email/password.
    return view('auth.activate-invitation', [
        'otpRequired' => app(\App\Services\Auth\FirstLoginOtpService::class)->required(),
    ]);
})->name('invitation.activate');

Route::get('/', function () {
    return view('welcome');
});
