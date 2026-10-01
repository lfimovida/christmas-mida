<?php

namespace App\Exceptions;

/**
 * LF-100406 — não há credenciais da Real Vida neste ambiente, por isso a
 * cotação nem sequer foi pedida.
 *
 * Antes disto a app pedia um token com Username/Password vazios, a Real Vida
 * respondia 400 e ficava um ERROR no log (e um evento no GlitchTip) por cada
 * visita à página de Acidentes Pessoais — nas stagings e no ensaio do go-live,
 * que correm sem RV_*. O aviso fica agora a cargo de `RealVidaCredentials`
 * (um WARNING por dia, não um ERROR por pedido).
 *
 * ESTENDE `InsurerUnavailableException` de propósito: para o visitante é o
 * mesmo 503 «Não foi possível contactar a seguradora», fora do GlitchTip, e
 * todos os `catch` que já tratam a seguradora em baixo tratam também este caso.
 * Como é (via a mãe) uma `\RuntimeException`, o
 * `ProcessManagementController::quoteLifeInsurance()` mostra a mensagem à
 * Gestora de Crédito — por isso é uma frase em pt-PT, sem nada do ambiente.
 */
class InsurerNotConfiguredException extends InsurerUnavailableException
{
    public function __construct()
    {
        parent::__construct('O simulador da Real Vida não está configurado neste ambiente. Preencha o valor do seguro à mão.');
    }
}
