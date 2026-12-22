<?php

use App\Http\Controllers\Api\V1\MfaController;
use App\Http\Controllers\ReadinessController;
use App\Http\Controllers\Api\V1\PasswordRecoveryController;
use App\Http\Controllers\Auth\AuthenticatedSessionController as SecureAuthenticatedSessionController;
use App\Http\Controllers\Auth\LoginRequirementsController;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;

// Readiness probe (S2): /up is liveness only (PHP booted, 200 even with
// the DB down); /ready proves the database answers. Session middleware
// is excluded so a DB outage yields a clean 503 JSON, not a session
// store 500 (production SESSION_DRIVER=database).
Route::get('/ready', ReadinessController::class)
    ->withoutMiddleware([
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
        \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
    ])->name('ready');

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
Route::get('/downloads/{installer}', function (string $installer) {
    // Visible name is E2V; the legacy EEV filename stays as an alias so
    // old links/bookmarks keep working. Download always presents E2V.
    abort_unless(in_array($installer, ['E2V-Workforce-Setup.exe', 'EEV-Workforce-Setup.exe'], true), 404);
    $file = public_path('downloads/E2V-Workforce-Setup.exe');
    if (! is_file($file)) {
        $file = public_path('downloads/EEV-Workforce-Setup.exe');
    }
    // Same filename every release: never let a browser/proxy serve a
    // heuristically cached old installer after a same-name replacement.
    $noStore = ['Cache-Control' => 'no-cache, no-store, must-revalidate', 'Pragma' => 'no-cache', 'Expires' => '0'];
    if (is_file($file)) {
        return response()->download($file, 'E2V-Workforce-Setup.exe', $noStore);
    }
    $url = (string) config('desktop.installer_download_url');
    if (str_starts_with($url, 'https://')) {
        return redirect()->away($url)->withHeaders($noStore);
    }

    return response('The desktop installer has not been published to this portal yet.', 404)
        ->header('Content-Type', 'text/plain')->withHeaders($noStore);
})->name('desktop.installer-download');
