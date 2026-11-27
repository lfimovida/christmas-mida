<?php

namespace App\Http\Middleware;

use App\Support\MidaEventMode;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * LF-1737 — a conta do jantar de Natal (MIDA_EVENT_ACCOUNTS) fica num portátil
 * de restaurante, ligado à televisão. Não pode chegar a mais nada da plataforma,
 * seja qual for o papel que lhe derem:
 *
 *  - com MIDA_EVENT_MODE_ENABLED ligada, só as rotas de que a página do evento
 *    precisa (EVENT_ROUTES, por NOME de rota). Uma página qualquer volta à
 *    página do evento; um pedido JSON ou uma escrita leva 403;
 *  - com a flag desligada e o email ainda na lista (depois de 28/11), só sair:
 *    tudo o resto termina a sessão (página → entrada, o resto → 403). A conta
 *    fica morta mesmo que ninguém a desative.
 *
 * Grupos web e api (bootstrap/app.php), antes do model binding. As outras
 * contas passam sem alteração.
 */
class RestrictMidaEventAccount
{
    public const MESSAGE = 'A conta do jantar de Natal só abre a página da Mida no evento.';

    public const ENDED_MESSAGE = 'A conta do jantar de Natal já não está ativa.';

    /**
     * Tudo o que resources/js/Pages/Mida/Evento.jsx (e o que ele monta) pede:
     * a página e o passo «internet», a conversa (criar + mensagem, com e sem
     * streaming), o token da voz Azure, os GLB do avatar, a fotografia da
     * «História da Mida» (a ligação que a Mida dá quando lha pedem), a guarda
     * do botão Voltar (session.user, carregada em todas as páginas) e sair.
     */
    public const EVENT_ROUTES = [
        'mida.event.show',
        'mida.event.health',
        'mida.event.stage',
        'mida.conversations.store',
        'mida.conversations.messages',
        'mida.conversations.messages.stream',
        'mida.speech.token',
        'mida.visual-assets.current',
        'mida.visual-assets.environment',
        'mida.visual-assets.file',
        'mida.history.photo',
        'session.user',
        'logout',
    ];

    /** Com a flag desligada, a única rota que fica. */
    public const ENDED_ROUTES = ['logout'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();
        if (! MidaEventMode::isListedAccount($user)) {
            return $next($request);
        }

        $name = $request->route()?->getName();
        $page = $request->isMethod('GET') && ! $request->expectsJson();

        if (MidaEventMode::enabled()) {
            if ($name !== null && in_array($name, self::EVENT_ROUTES, true)) {
                return $next($request);
            }
            if ($page) {
                return redirect()->route('mida.event.show');
            }
            abort(403, self::MESSAGE, ['X-Refusal-Reason' => '1']);
        }

        if ($name !== null && in_array($name, self::ENDED_ROUTES, true)) {
            return $next($request);
        }
        Auth::guard('web')->logout();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
        if ($page) {
            return redirect()->route('login');
        }
        abort(403, self::ENDED_MESSAGE, ['X-Refusal-Reason' => '1']);
    }
}
