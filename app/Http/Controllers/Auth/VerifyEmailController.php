<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\RedirectResponse;

class VerifyEmailController extends Controller
{
    /**
     * Mark the authenticated user's email address as verified.
     */
    public function __invoke(EmailVerificationRequest $request): RedirectResponse
    {
        // LF-100154 — o link de um email novo pedido no perfil (o
        // EmailVerificationRequest já comparou o hash com esse endereço).
        if ($request->user()->pending_email) {
            if (! $request->user()->confirmPendingEmail()) {
                return redirect()->route('profile.edit')->with('status', 'pending-email-taken');
            }
            event(new Verified($request->user()));

            return redirect()->route('profile.edit')->with('status', 'email-changed');
        }

        if ($request->user()->hasVerifiedEmail()) {
            return redirect()->intended(route('homepage', absolute: false).'?verified=1');
        }

        if ($request->user()->markEmailAsVerified()) {
            event(new Verified($request->user()));
        }

        return redirect()->intended(route('homepage', absolute: false).'?verified=1');
    }
}
