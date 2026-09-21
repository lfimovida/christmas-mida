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
     * Vida Pleno — capital seguro MÍNIMO do produto, em euros.
     *
     * É um limite real da Real Vida, apurado contra a API a sério — não um
     * palpite nosso:
     *  - o commit que o introduziu (183116bbb, 03/12/2025, André) di-lo em
     *    tantas palavras: «If capital < 120000, send 120000 to API (minimum
     *    required), but keep original in formData for storage» — o chão foi
     *    estabelecido empiricamente contra a API;
     *  - o próprio ecrã já ensinava os valores que a API aceita: a sugestão do
     *    erro `capital_invalid` em SimulatorVP.jsx é «experimente valores como
     *    120.000€, 150.000€ ou 200.000€».
     *
     * O que o LF-1154 proibiu NÃO foi o limite: foi a forma como era aplicado
     * (subida silenciosa de 100 000 → 120 000, com a página a mostrar o valor
     * ajustado como se fosse o pedido). Agora é uma recusa visível: 422 com a
     * mensagem no campo do capital, mais a dica no formulário.
     *
     * Só no simulador PÚBLICO (M3): o staff cota o que introduzir.
     *
     * POR CONFIRMAR (LF-100173 §8): a fronteira exacta — 119 999 é recusado?
     * e 100 000? As sondagens de 20/09 não conseguiram arbitrar (fulllife a
     * responder 500/502 ao fim de ~25 s e, mais tarde, 503 do IIS para todos
     * os capitais testados: 120k, 100k, 60k, 50k).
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
