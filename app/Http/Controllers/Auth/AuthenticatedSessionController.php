<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/Login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => session('status'),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        return redirect()->intended(route('homepage', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse|HttpResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        // LF-100558 — o botão «Terminar Sessão» sai por um pedido JSON e depois
        // CARREGA a página de entrada de raiz, a substituir a entrada do
        // histórico (lib/logout.js). Não precisa do redireccionamento, que o
        // XHR seguiria só para deitar fora.
        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->noContent();
        }

        return redirect('/');
    }

    /**
     * LF-100558 — quem está na sessão AGORA, para a guarda do histórico
     * (lib/historyGuard.js): antes de voltar a desenhar uma página guardada no
     * `history.state`, o browser pergunta ao servidor se ainda é a mesma
     * pessoa. Responde também sem sessão (`null`), por isso fica fora do
     * grupo `auth`. Nunca guardado em cache.
     */
    public function current(Request $request): JsonResponse
    {
        return response()
            ->json(['sessionUserId' => $request->user()?->id])
            ->header('Cache-Control', 'no-store, private');
    }
}
