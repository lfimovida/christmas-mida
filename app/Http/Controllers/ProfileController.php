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
            // LF-100154 — o endereço novo à espera do link (fora do auth.user).
            'pendingEmail' => $request->user()->pending_email,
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
        
        // LF-1819 — cancelar um pedido de mudança de email (validação de 3/11:
        // não havia forma; voltar a escrever o email antigo deixava o pedido
        // pendente até o link expirar). Só limpa o pedido, nada mais do
        // formulário muda. O link já enviado deixa de servir: o hash do
        // EmailVerificationRequest passa a ser comparado com o email da conta.
        if ($request->boolean('cancel_pending_email')) {
            $user = $request->user();
            if ($user->pending_email) {
                $user->forceFill(['pending_email' => null])->save();

                return Redirect::route('profile.edit')->with('status', 'pending-email-cancelled');
            }

            return Redirect::route('profile.edit');
        }

        $request->user()->fill($validated);

        // LF-100154 — o endereço novo fica em `pending_email` até o link ser
        // clicado; a conta continua no antigo, verificado. Um envio que falha
        // nunca tranca ninguém, e o endereço novo não recebe nada além do link
        // antes de confirmado. Com o tipo `email_verification` desligado nas
        // Definições de Email não há link que possa chegar: o email muda logo,
        // como antes desta correcção (enquanto não pode ser enviada, a
        // verificação não pode ser exigida).
        $user = $request->user();
        if ($user->isDirty('email') && \App\Notifications\EmailVerificationNotification::canSend()) {
            // Limite por pessoa (User::VERIFICATION_EMAILS_PER_HOUR): nada
            // muda, nem o resto do formulário, para o ecrã não mentir.
            if ($user->verificationEmailsExhausted()) {
                return Redirect::route('profile.edit')->with('status', 'verification-link-throttled');
            }

            $newEmail = $user->email;
            $user->email = $user->getOriginal('email');
            $user->pending_email = $newEmail;
            $user->save();

            if (! $user->sendEmailVerificationNotification()) {
                $user->forceFill(['pending_email' => null])->save();

                return Redirect::route('profile.edit')->with('status', 'verification-link-failed');
            }

            return Redirect::route('profile.edit')->with('status', 'pending-email-sent');
        }

        // Um email mudado directamente (tipo desligado) anula um pedido
        // anterior: o link antigo não pode depois levar a conta para lá.
        if ($user->isDirty('email')) {
            $user->pending_email = null;
        }

        $user->save();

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
