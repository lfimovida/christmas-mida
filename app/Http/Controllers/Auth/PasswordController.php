<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rules\Password;

class PasswordController extends Controller
{
    /**
     * Update the user's password.
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        Log::info('Legitimate password change via PasswordController', [
            'user_id' => $request->user()->id,
        ]);

        $request->user()->update([
            'password' => $validated['password'], // hashed cast handles hashing automatically
        ]);

        // LF-100648 — quem muda a password (p.ex. por suspeita de roubo da
        // conta) termina as outras sessões e invalida os cookies «lembrar-me»;
        // a sessão atual continua.
        $request->user()->endAllSessions($request->session()->getId());

        // O token novo invalidou também o «lembrar-me» deste dispositivo:
        // quem entrou com ele recebe um cookie novo (como o logoutOtherDevices
        // do Laravel faz).
        $guard = Auth::guard();
        if ($guard instanceof SessionGuard && $request->cookies->has($guard->getRecallerName())) {
            $user = $request->user();
            $guard->getCookieJar()->queue($guard->getCookieJar()->forever(
                $guard->getRecallerName(),
                $user->getAuthIdentifier().'|'.$user->getRememberToken().'|'.$user->getAuthPassword()
            ));
        }

        return back();
    }
}
