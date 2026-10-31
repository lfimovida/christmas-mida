<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('Profile/Edit', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => session('status'),
            // LF-100331 — o link do microsite vem do helper (hasLiveMicrosite),
            // não do slug cru: um slug antigo de quem saiu da venda abria 404.
            'micrositeUrl' => $request->user()->micrositeUrl(),
            // LF-1493 — só o estado; o ficheiro sai por business-card.show.
            'businessCard' => [
                'userId' => $request->user()->id,
                'has' => (bool) $request->user()->business_card_path,
            ],
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        // Explicitly exclude password to prevent accidental password changes
        $validated = $request->validated();
        unset($validated['password']);
        
        // Log profile update attempt
        Log::info('Profile update attempt', [
            'user_id' => $request->user()->id,
            'user_email' => $request->user()->email,
            'validated_fields' => array_keys($validated),
            'request_has_password' => $request->has('password'),
            'ip' => $request->ip(),
        ]);
        
        $request->user()->fill($validated);

        // LF-100154 — com o User a implementar MustVerifyEmail, pôr isto a null
        // fecha as rotas `verified` até o link ser clicado. Só se faz quando o
        // email de verificação pode mesmo sair (Definições de Email): com o tipo
        // desligado o link nunca chegava e a pessoa ficava trancada fora da
        // própria conta por ter corrigido o email.
        $mustReverify = $request->user()->isDirty('email')
            && \App\Notifications\EmailVerificationNotification::canSend();

        if ($mustReverify) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        if ($mustReverify) {
            $sent = $request->user()->sendEmailVerificationNotification();

            return Redirect::route('verification.notice')
                ->with('status', $sent ? 'verification-link-sent' : 'verification-link-failed');
        }

        return Redirect::route('profile.edit');
    }

    /** LF-100432 — o texto que quem tenta apagar a própria conta lê. */
    public const SELF_DELETE_DISABLED_MESSAGE = 'Para apagar a conta, contacte a administração.';

    /**
     * LF-100432 — decisão do André (30/09): não há apagamento de conta em
     * self-service. Contas apagam-se pela equipa de desenvolvimento, a pedido
     * (o `User::deleting` continua a recusar contas com registos a conservar,
     * ver AccountDeletionGuard). A rota fica para dar esta resposta a quem a
     * chame directamente.
     */
    public function destroy(Request $request): RedirectResponse
    {
        return Redirect::route('profile.edit')->withErrors(['account' => self::SELF_DELETE_DISABLED_MESSAGE]);
    }
}
