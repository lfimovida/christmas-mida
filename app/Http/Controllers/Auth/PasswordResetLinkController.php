<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\ReleaseClientEarly;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class PasswordResetLinkController extends Controller
{
    /**
     * Display the password reset link request view.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/ForgotPassword', [
            'status' => session('status'),
        ]);
    }

    /**
     * Handle an incoming password reset link request.
     */
    public function store(Request $request): RedirectResponse
    {
        $request->merge(['email' => $request->email ? Str::lower($request->email) : '']);
        $validated = $request->validate([
            'email' => 'required|string|email',
        ]);

        // LF-100648 — o envio corre DEPOIS de a resposta sair: com a fila
        // `sync` (sem worker), gerar o token e mandar o email só acontecia a
        // contas que existem, e o tempo de resposta denunciava quem tem conta.
        // ReleaseClientEarly porque em produção (Apache mod_php) o
        // terminating() sozinho não liberta o cliente.
        //
        // LF-100369 G9 — por isso a resposta é a MESMA quer a conta exista quer
        // não (e quando o pedido foi travado por ter sido feito há pouco, que
        // só acontece a contas que existem): antes, um email desconhecido dava
        // «Utilizador não está registado», o que revelava quem tem conta. O
        // broker só devolve RESET_LINK_SENT, INVALID_USER ou RESET_THROTTLED.
        ReleaseClientEarly::afterResponse(static function () use ($validated) {
            Password::sendResetLink($validated);
        });

        return back()->with('status', __('passwords.sent'));
    }
}
