<?php

namespace App\Services\Insurance;

use Carbon\CarbonImmutable;

/**
 * Limites de subscrição dos produtos Real Vida que os simuladores validam
 * ANTES de chamar a seguradora (LF-1153 idade, LF-1154 capital).
 *
 * TODOS estes valores estão a confirmar com a Real Vida (LF-100173 §8) — são
 * defaults defensáveis, não a tabela comercial. Enquanto não houver resposta a
 * regra é:
 *  - idade mínima = maioridade — um menor não pode ser tomador de um seguro,
 *    e o simulador público aceitava 11 anos sem objeção (LF-1153);
 *  - idade máxima generosa — antes barrar um cliente legítimo do que deixar
 *    passar; se a seguradora recusar uma idade que nós aceitámos, a recusa
 *    chega agora como 422 em português, não como 500 com a string crua;
 *  - capital mínimo do Vida Pleno = 120 000 € — o valor que o controlador já
 *    enviava em silêncio quando o pedido era inferior, e que a API devolvia
 *    como capital «ajustado» sem o dizer (LF-1154).
 *
 * Quando a Real Vida confirmar os limites, muda-se AQUI e nos testes; os
 * simuladores e as mensagens leem estas constantes.
 */
final class ProductLimits
{
    /** Acidentes Pessoais (APG) — a confirmar com a Real Vida (LF-100173 §8). */
    public const PERSONAL_ACCIDENTS_MIN_AGE = 18;
    public const PERSONAL_ACCIDENTS_MAX_AGE = 70;

    /** Vida Pleno (fulllife) — a confirmar com a Real Vida (LF-100173 §8). */
    public const VIDA_PLENO_MIN_AGE = 18;
    public const VIDA_PLENO_MAX_AGE = 70;

    /**
     * Vida Pleno — capital seguro que a seguradora parecia impor como mínimo.
     *
     * NÃO é uma regra nossa: NADA é recusado com base neste número (M1 da
     * revisão do #337). Serve só para reconhecer o ajuste da seguradora e
     * dizer «ajustou o capital para o mínimo do produto: 120 000 €» em vez de
     * «de X para Y» — se o valor vier a ser outro, a frase muda sozinha.
     * O mínimo real continua POR CONFIRMAR: a sondagem à API de 20/09 não
     * chegou a correr (fulllife e saúde a responder 500/502 ao fim de ~25 s).
     * TODO(LF-100173 §8): sondar quando a Real Vida estiver de pé.
     */
    public const VIDA_PLENO_MIN_CAPITAL = 120000;

    /**
     * Idade completa numa data de nascimento (hoje, no fuso da aplicação), ou
     * null quando o valor não é uma data. Aceita o ISO com hora que os
     * formulários enviam (`toISOString()`), só o dia conta.
     */
    public static function ageAt(mixed $birthDate, ?CarbonImmutable $on = null): ?int
    {
        if (! is_string($birthDate) || trim($birthDate) === '') {
            return null;
        }

        try {
            $birth = CarbonImmutable::parse($birthDate)->startOfDay();
        } catch (\Throwable) {
            return null;
        }

        $on = ($on ?? CarbonImmutable::today())->startOfDay();
        if ($birth->greaterThan($on)) {
            return null;
        }

        return (int) $birth->diffInYears($on);
    }

    /** «Limite de idade entre os 18 e os 70 anos» — a frase dos 422 de idade. */
    public static function ageLimitMessage(int $min, int $max): string
    {
        return sprintf('Limite de idade entre os %d e os %d anos', $min, $max);
    }

    /** 120000 → «120 000 €», o formato pt-PT das mensagens sobre capitais. */
    public static function euros(int|float $amount): string
    {
        $decimals = (float) $amount === floor((float) $amount) ? 0 : 2;

        return number_format((float) $amount, $decimals, ',', ' ') . ' €';
    }
}
