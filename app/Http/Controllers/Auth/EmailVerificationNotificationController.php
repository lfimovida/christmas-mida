<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class EmailVerificationNotificationController extends Controller
{
    /**
     * Send a new email verification notification.
     */
    public function store(Request $request): RedirectResponse
    {
        // LF-100154 — com um email novo à espera, o reenvio é para esse.
        if (! $request->user()->pending_email && $request->user()->hasVerifiedEmail()) {
            return redirect()->intended(route('homepage', absolute: false));
        }

        // LF-100154 — devolve false quando as Definições de Email o têm
        // desligado ou o envio falhou: o ecrã não pode dizer «enviado».
        if ($request->user()->verificationEmailsExhausted()) {
            return back()->with('status', 'verification-link-throttled');
        }

        $sent = $request->user()->sendEmailVerificationNotification();

        return back()->with('status', $sent ? 'verification-link-sent' : 'verification-link-failed');
    }
}
