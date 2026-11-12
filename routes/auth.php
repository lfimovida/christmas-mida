<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\ConfirmablePasswordController;
use App\Http\Controllers\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Auth\EmailVerificationPromptController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Auth\VerifyEmailController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('iniciar-sessao', [AuthenticatedSessionController::class, 'create'])
        ->name('login');

    Route::post('iniciar-sessao', [AuthenticatedSessionController::class, 'store']);

    Route::get('recuperar-password', [PasswordResetLinkController::class, 'create'])
        ->name('password.request');

    Route::post('recuperar-password', [PasswordResetLinkController::class, 'store'])
        ->middleware('throttle:password-reset-request')
        ->name('password.email');

    Route::get('redefinir-password/{token}', [NewPasswordController::class, 'create'])
        ->name('password.reset');

    Route::post('redefinir-password', [NewPasswordController::class, 'store'])
        ->middleware('throttle:password-reset-submit')
        ->name('password.store');
});

// Staff creation for day-to-day use lives at /equipa/criar (StaffController, guarded by
// the 'staff.access' middleware). This route is the SuperAdmin-only escape hatch and is the
// only path that can mint a SuperAdmin, so BOTH verbs must carry the role guard: gating only
// the GET hides the form while leaving the POST that actually creates the user wide open.
Route::middleware(['auth', 'role:SuperAdmin'])->group(function () {

    Route::get('registar', [RegisteredUserController::class, 'create'])
        ->name('register');

    Route::post('registar', [RegisteredUserController::class, 'store'])
        ->name('register.store');
});

Route::middleware('auth')->group(function () {

    Route::get('verificar-email', EmailVerificationPromptController::class)
        ->name('verification.notice');

    Route::get('verificar-email/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:email-verification-verify'])
        ->name('verification.verify');

    Route::post('email/notificacao-verificacao', [EmailVerificationNotificationController::class, 'store'])
        ->middleware('throttle:email-verification-send')
        ->name('verification.send');

    Route::get('confirmar-password', [ConfirmablePasswordController::class, 'show'])
        ->name('password.confirm');

    Route::post('confirmar-password', [ConfirmablePasswordController::class, 'store']);

    Route::put('password', [PasswordController::class, 'update'])->name('password.update');

    Route::post('sair', [AuthenticatedSessionController::class, 'destroy'])
        ->name('logout');
});

// LF-100558 — quem está na sessão agora (ou null), para a guarda do botão
// Voltar. Fora dos grupos de propósito: tem de responder também sem sessão.
Route::get('sessao/utilizador', [AuthenticatedSessionController::class, 'current'])
    ->middleware('throttle:session-user')
    ->name('session.user');
