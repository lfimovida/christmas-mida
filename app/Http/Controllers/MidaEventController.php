<?php

namespace App\Http\Controllers;

use App\Support\MidaAccess;
use App\Support\MidaEventMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * LF-1737 — a página do evento (/mida/evento): a lista de preparação que
 * qualquer pessoa da L&F segue no portátil ligado à televisão, e o palco com a
 * Mida. Só para uma conta em modo evento (flag + lista de contas) que vê a Mida;
 * para toda a gente o resto, 404 — a página não existe.
 */
class MidaEventController extends Controller
{
    public function __construct()
    {
        $user = request()->user();
        if (! MidaEventMode::forUser($user) || ! MidaAccess::forUser($user, request())) {
            abort(404);
        }
    }

    public function show(): Response
    {
        $user = Auth::user();

        return Inertia::render('Mida/Evento', [
            'fallbackVideoUrl' => MidaEventMode::fallbackVideoUrl(),
            // LF-1737 — um botão por jogo da lista (MidaEventGames).
            'games' => \App\Support\MidaEventGames::buttons(),
            'healthUrl' => route('mida.event.health'),
            // André 27/11: a reload picks the stage up where it was (MidaEventStage).
            'stageUrl' => route('mida.event.stage'),
            'savedStage' => \App\Support\MidaEventStage::restore($user),
            'stageBuild' => \App\Support\MidaEventStage::build(),
            // O palco tem a sua Mida; o widget flutuante não monta por cima.
            'suppressMidaMount' => true,
            // Sem aviso de cookies por cima do palco; a página não carrega rastreio.
            'suppressCookieBanner' => true,
            // A conta do evento tem voz e avatar seja qual for o papel
            // (MidaAccess::voiceForUser/avatarForUser); a voz precisa da chave.
            'eventVoice' => MidaAccess::voiceForUser($user, request()) && (bool) config('services.mida.speech.key'),
            'eventAvatar' => MidaAccess::avatarForUser($user, request()),
        ]);
    }

    /** André 27/11: the stage's state, saved as it changes, for a reload. */
    public function saveStage(\Illuminate\Http\Request $request): JsonResponse
    {
        return response()->json(['stage' => \App\Support\MidaEventStage::save($request->user(), $request->all())]);
    }

    /** O passo «internet» da lista: um GET pequeno ao nosso servidor. */
    public function health(): JsonResponse
    {
        return response()->json(['ok' => true])->header('Cache-Control', 'no-store');
    }
}
