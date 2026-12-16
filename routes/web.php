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
    // Deployed topology truth (A-4): Apache/Nginx send GET
    // /activate-invitation to the React SPA (index.html), which handles
    // activation in production — this Laravel view is only reached when
    // Laravel serves the request directly (php artisan serve / no SPA
    // fallback). It is NOT a fallback for a missing frontend build:
    // deploy verification must confirm public/index.html exists, or
    // emailed activation links break. Both pages post to
    // POST /api/v1/invitations/activate with token/email/password.
    return view('auth.activate-invitation', [
        'otpRequired' => app(\App\Services\Auth\FirstLoginOtpService::class)->required(),
    ]);
})->name('invitation.activate');

Route::get('/', function () {
    return view('welcome');
});

// Installer download: serve the real file when present (Hostinger
// public/downloads/), otherwise redirect to the configured hosted
// installer (Render testing / Drive). Never fall through to the SPA
// shell — a download button returning HTML was the 2026-12-16 defect.
Route::get('/downloads/EEV-Workforce-Setup.exe', function () {
    $file = public_path('downloads/EEV-Workforce-Setup.exe');
    // Same filename every release: never let a browser/proxy serve a
    // heuristically cached old installer after a same-name replacement.
    $noStore = ['Cache-Control' => 'no-cache, no-store, must-revalidate', 'Pragma' => 'no-cache', 'Expires' => '0'];
    if (is_file($file)) {
        return response()->download($file, 'EEV-Workforce-Setup.exe', $noStore);
    }
    $url = (string) config('desktop.installer_download_url');
    if (str_starts_with($url, 'https://')) {
        return redirect()->away($url)->withHeaders($noStore);
    }

    return response('The desktop installer has not been published to this portal yet.', 404)
        ->header('Content-Type', 'text/plain')->withHeaders($noStore);
})->name('desktop.installer-download');
