<?php

namespace App\Http\Controllers;

use App\Services\Mida\Browser\MidaBrowser;
use App\Support\MidaAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * LF-1676 fase 1 — os passos de uma corrida da Mida no browser da pessoa.
 * Cada corrida é desta pessoa (MidaBrowser::find); flag desligada ou sem a
 * capacidade = 404.
 */
class MidaBrowserController extends Controller
{
    public function step(Request $request, string $run, MidaBrowser $browser): JsonResponse
    {
        $state = $this->ownedRun($request, $run, $browser);
        $observation = $request->validate([
            'observation' => 'present|array',
            'observation.url' => 'nullable|string|max:2048',
            'observation.title' => 'nullable|string|max:500',
            'observation.text' => 'nullable|string|max:20000',
            'observation.links' => 'nullable|array|max:300',
            'observation.error' => 'nullable|string|max:60',
            'observation.download' => 'nullable|array',
            // LF-100716: a extensão diz se está na web inteira (opção ligada); sem isso, regras da lista.
            'observation.web' => 'nullable|boolean',
            // LF-100715: os campos (número, nome, tipo; nunca um valor) e se a página pede login.
            'observation.fields' => 'nullable|array|max:30',
            'observation.login' => 'nullable|boolean',
        ])['observation'];

        return response()->json($browser->step($state, $observation));
    }

    public function stop(Request $request, string $run, MidaBrowser $browser): JsonResponse
    {
        $state = $this->ownedRun($request, $run, $browser);

        return response()->json($browser->stop($state, 'Parou o controlo do browser.'));
    }

    private function ownedRun(Request $request, string $run, MidaBrowser $browser): array
    {
        $user = $request->user();
        abort_unless(MidaBrowser::allows($user) && MidaAccess::chatForUser($user, $request), 404);

        return $browser->find($run, $user) ?? abort(404);
    }
}
