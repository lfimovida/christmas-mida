<?php

namespace App\Http\Controllers;

use App\Support\MidaEventMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * LF-1737 — a entrada no jantar sem palavra-passe (André 24/11: «I won't be
 * there»). A pessoa da L&F abre UMA ligação (ou o QR dela) no portátil e fica
 * na conta do evento, já na página do evento.
 *
 * A ligação vem de `php artisan mida:event-link`: assinada (middleware
 * signed:relative), caduca no fim da janela (MIDA_EVENT_UNTIL) e leva a chave
 * MidaEventMode::linkKey(). Só abre a conta do evento (a primeira de
 * MIDA_EVENT_ACCOUNTS), só se for uma conta de evento (Consultant e nada
 * mais, sem equipa: isSafeEntryAccount), e só com o modo ligado e dentro da janela. Serve mais
 * do que uma vez, de propósito: se o portátil reiniciar a meio do jantar, a
 * mesma ligação volta a entrar. A conta continua confinada à página do evento
 * (RestrictMidaEventAccount) e fecha-se sozinha no fim da janela.
 */
class MidaEventEntryController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $user = MidaEventMode::enabled() ? MidaEventMode::entryAccount() : null;
        if ($user === null || ! hash_equals(MidaEventMode::linkKey(), (string) $request->query('k', ''))
            || ! MidaEventMode::isSafeEntryAccount($user)) {
            abort(404);
        }
        if (Auth::check() && (int) Auth::id() !== (int) $user->id) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
        }
        // Sem «lembrar-me» (t43): um cookie de longa duração sobreviveria à conta
        // sair da lista. A sessão só caduca por inatividade (SESSION_LIFETIME) e o
        // palco fala com o servidor a toda a hora; se caducar, a mesma ligação volta.
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect()->route('mida.event.show');
    }
}
