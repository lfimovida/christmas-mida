<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * LF-1138 — «Junta-te à minha equipa»: a candidatura no microsite de um diretor
 * (POST /consultor/{slug}/candidatura).
 *
 * É o formulário público de recrutamento (RecrutamentoController: os mesmos
 * campos, o mesmo currículo cifrado, os mesmos limites por IP e por email, o
 * mesmo honeypot), com duas diferenças: o candidato entra no funil em nome do
 * diretor dono da página (owner_id), que é avisado por email, e o
 * consentimento RGPD é conferido no servidor, como no «Contacte-me» do
 * microsite. Só os microsites de quem recruta (User::micrositeRecruits) aceitam
 * candidaturas: o de um consultor responde 404, como um slug desconhecido.
 *
 * O diretor sai SEMPRE do slug (findMicrositeAgent); nenhum id do pedido decide
 * a quem fica o candidato.
 */
class MicrositeRecruitmentController extends RecrutamentoController
{
    /** A mensagem de sucesso, à parte do «Contacte-me» da mesma página. */
    public const SUCCESS_SESSION_KEY = 'microsite_recruitment_success';

    public function apply(Request $request, string $slug)
    {
        $director = User::findMicrositeAgent($slug);
        if (! $director || ! $director->micrositeRecruits()) {
            abort(404);
        }

        return $this->receiveApplication(
            $request,
            $director,
            fn () => redirect()->route('microsite.show', $director->microsite_slug)
                ->with(self::SUCCESS_SESSION_KEY, 'Obrigado! A sua candidatura foi enviada. Entrarei em contacto consigo brevemente.'),
            ['rgpd' => 'accepted'],
            ['rgpd.accepted' => 'É necessário aceitar a Política de Privacidade para enviar a candidatura.'],
        );
    }
}
