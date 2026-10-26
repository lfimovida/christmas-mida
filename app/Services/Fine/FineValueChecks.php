<?php

namespace App\Services\Fine;

/**
 * LF-100212 — verificações determinísticas sobre os valores normalizados de um
 * cenário da FINE. O «Rever» confiava só na confiança que o modelo declara
 * (quase sempre 1,0), por isso um valor errado de que o modelo tem a certeza
 * aparecia a 100 %. Aqui o sistema confere o que se pode conferir com contas:
 *
 *  - (a) intervalos plausíveis por campo (config/fine_checks.php);
 *  - (b) coerência entre campos: a prestação bate com a anuidade de montante,
 *    taxa e prazo; a TAN menos o spread dá um indexante plausível;
 *  - o montante bate com o pedido no processo, quando o processo o tem.
 *
 * Devolve, por campo da FINE, os motivos em pt-PT para a GC saber o que
 * conferir. Puro: não sabe nada de confiança nem do mapa — quem aplica é o
 * FineFieldMapper.
 */
class FineValueChecks
{
    public const REASON_INSTALLMENT = 'Prestação não bate certo com montante, TAN e prazo';

    public const REASON_INDEX = 'TAN não bate certo com indexante + spread';

    public const REASON_PROCESS_AMOUNT = 'Montante diferente do pedido no processo';

    /** Nome do campo nos motivos de intervalo. */
    private const FIELD_LABELS = [
        'spread' => 'Spread',
        'tan' => 'TAN',
        'taxa_fixa_taxa' => 'Taxa fixa',
        'prazo_meses' => 'Prazo',
        'montante_credito' => 'Montante',
        'prestacao' => 'Prestação',
    ];

    private readonly array $config;

    public function __construct(?array $config = null)
    {
        $this->config = $config ?? self::defaults();
    }

    /**
     * config('fine_checks') quando há aplicação; nos testes unitários sem
     * contentor, o mesmo ficheiro lido diretamente (um só sítio para os números).
     */
    public static function defaults(): array
    {
        if (function_exists('app') && app()->bound('config')) {
            $config = config('fine_checks');
            if (is_array($config) && $config !== []) {
                return $config;
            }
        }

        return require dirname(__DIR__, 3) . '/config/fine_checks.php';
    }

    /**
     * @param  array  $extracted  {campo: {value, raw}} de um cenário normalizado.
     * @param  array  $process  ['loan_amount' => float|null] — o pedido no processo.
     * @return array<string, list<string>> campo da FINE => motivos.
     */
    public function reasons(array $extracted, array $process = []): array
    {
        $val = fn (string $field): ?float => is_numeric($extracted[$field]['value'] ?? null)
            ? (float) $extracted[$field]['value']
            : null;

        $reasons = [];
        $add = function (string $field, string $reason) use (&$reasons): void {
            if (! in_array($reason, $reasons[$field] ?? [], true)) {
                $reasons[$field][] = $reason;
            }
        };

        // (a) Intervalos por campo.
        foreach ((array) ($this->config['ranges'] ?? []) as $field => $range) {
            $v = $val($field);
            if ($v === null || ! is_array($range) || count($range) !== 2) {
                continue;
            }
            [$min, $max] = array_map('floatval', array_values($range));
            if ($v < $min || $v > $max) {
                $add($field, sprintf(
                    '%s fora do habitual (%s a %s)',
                    self::FIELD_LABELS[$field] ?? $field,
                    $this->formatFor($field, $min),
                    $this->formatFor($field, $max)
                ));
            }
        }

        $amount = $val('montante_credito');
        $term = $val('prazo_meses');
        $installment = $val('prestacao');
        $tan = $val('tan');
        $fixedRate = $val('taxa_fixa_taxa');
        $spread = $val('spread');

        // (b) Prestação ≈ anuidade. Numa taxa mista a prestação inicial é a da
        // taxa fixa, e a FINE nem sempre diz qual das duas a «TAN» é: basta
        // uma das taxas indicadas bater.
        if ($amount > 0 && $term > 0 && $installment > 0) {
            $rates = array_values(array_filter([$tan, $fixedRate], fn ($r) => $r !== null && $r >= 0));
            if ($rates !== []) {
                $tolerance = (float) ($this->config['installment_tolerance'] ?? 0.05);
                $closest = null;
                foreach ($rates as $rate) {
                    $annuity = self::annuity($amount, $rate, (int) round($term));
                    if ($closest === null || abs($installment - $annuity) < abs($installment - $closest)) {
                        $closest = $annuity;
                    }
                }
                if ($closest > 0 && abs($installment - $closest) / $closest > $tolerance) {
                    $add('prestacao', self::REASON_INSTALLMENT . ' (as contas dão ' . FineFieldMapper::formatMoneyPt(round($closest, 2)) . ')');
                }
            }
        }

        // (b) TAN ≈ indexante + spread numa taxa com parte variável. A FINE só
        // dá o NOME do indexante, por isso confere-se o indexante que a TAN
        // implica. Uma taxa fixa durante todo o prazo não tem parte variável.
        $fixedMonths = $val('taxa_fixa_meses');
        $fixedWholeTerm = $fixedMonths !== null && $term !== null && $fixedMonths >= $term;
        if ($tan !== null && $spread !== null && ! $fixedWholeTerm) {
            [$min, $max] = array_map('floatval', array_values((array) ($this->config['implied_index'] ?? [-0.6, 4.5])));
            $implied = $tan - $spread;
            if ($implied < $min || $implied > $max) {
                $reason = self::REASON_INDEX . ' (TAN − spread = ' . FineFieldMapper::formatPercentPt(round($implied, 3)) . ')';
                $add('tan', $reason);
                $add('spread', $reason);
            }
        }

        // O montante vs. o pedido no processo.
        $requested = isset($process['loan_amount']) && is_numeric($process['loan_amount']) ? (float) $process['loan_amount'] : null;
        if ($amount !== null && $requested !== null && $requested > 0) {
            $tolerance = (float) ($this->config['process_amount_tolerance'] ?? 0.30);
            if (abs($amount - $requested) / $requested > $tolerance) {
                $add('montante_credito', self::REASON_PROCESS_AMOUNT . ' (' . FineFieldMapper::formatMoneyPt($requested) . ')');
            }
        }

        return $reasons;
    }

    /** Prestação constante (método francês) de um empréstimo, à taxa anual nominal $ratePct. */
    public static function annuity(float $amount, float $ratePct, int $months): float
    {
        if ($months <= 0) {
            return 0.0;
        }
        $i = $ratePct / 100 / 12;
        if ($i <= 0) {
            return $amount / $months;
        }

        return $amount * $i / (1 - (1 + $i) ** -$months);
    }

    private function formatFor(string $field, float $n): string
    {
        return match ($field) {
            'prazo_meses' => ((int) $n) . ' meses',
            'montante_credito', 'prestacao' => number_format($n, 0, ',', '.') . ' €',
            default => FineFieldMapper::formatPercentPt($n),
        };
    }
}
