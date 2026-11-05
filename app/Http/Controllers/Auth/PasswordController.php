<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Auth\Recaller;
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
        $user = $request->user();
        $oldRememberToken = (string) $user->getRememberToken();
        $user->endAllSessions($request->session()->getId());

        // O token novo invalidou também o «lembrar-me» deste dispositivo:
        // se o cookie do pedido era válido para ESTE utilizador, recebe um
        // novo (como o logoutOtherDevices do Laravel faz). A duração segue a
        // do guard (auth.guards.<guard>.remember, por omissão 576000 min);
        // o getRememberDuration() do SessionGuard é protegido.
        $guard = Auth::guard();
        if ($guard instanceof SessionGuard && is_string($cookie = $request->cookies->get($guard->getRecallerName()))) {
            $recaller = new Recaller($cookie);
            if ($recaller->valid()
                && (string) $recaller->id() === (string) $user->getAuthIdentifier()
                && $oldRememberToken !== ''
                && hash_equals($oldRememberToken, $recaller->token())) {
                $minutes = config('auth.guards.'.config('auth.defaults.guard').'.remember', 576000);
                $guard->getCookieJar()->queue($guard->getCookieJar()->make(
                    $guard->getRecallerName(),
                    $user->getAuthIdentifier().'|'.$user->getRememberToken().'|'.$user->getAuthPassword(),
                    $minutes
                ));
            }
        }

        return back();
    }
}
