<?php

namespace App\Services\Fine;

use App\Support\SimulationScenarioType;

/**
 * LF-100212 — verificações determinísticas sobre os valores normalizados de um
 * cenário da FINE. O «Rever» confiava só na confiança que o modelo declara
 * (quase sempre 1,0), por isso um valor errado de que o modelo tem a certeza
 * aparecia a 100 %. Aqui o sistema confere o que se pode conferir com contas:
 *
 *  - (a) intervalos plausíveis por campo, por tipo de crédito
 *    (config/fine_checks.php; sem perfil para o tipo, não há intervalos);
 *  - (b) coerência entre campos: a prestação bate com a anuidade de montante,
 *    taxa e prazo; numa taxa variável, a TAN menos o spread dá um indexante
 *    plausível;
 *  - o montante difere do pedido no processo — só NOTA, não «Rever» (LF-1596).
 *
 * Devolve, por campo da FINE, os motivos em pt-PT para a GC saber o que
 * conferir (`review`) e as notas informativas (`notes`). Puro: não sabe nada
 * de confiança nem do mapa — quem aplica é o FineFieldMapper.
 */
class FineValueChecks
{
    public const REASON_INSTALLMENT = 'Prestação não bate certo com montante, TAN e prazo';

    public const REASON_INDEX = 'TAN não bate certo com indexante + spread';

    public const NOTE_PROCESS_AMOUNT = 'O montante da FINE (%s) difere do montante do processo (%s). Confirme qual está correto.';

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
     * @param  array  $process  ['loan_amount' => float|null, 'financing_type' => ?string].
     * @param  string|null  $scenarioType  SimulationScenarioType do cenário (mista, fixa…).
     * @return array{review: array<string, list<string>>, notes: array<string, list<string>>}
     */
    public function reasons(array $extracted, array $process = [], ?string $scenarioType = null): array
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

        // (a) Intervalos por campo, do perfil do tipo de crédito.
        foreach ($this->rangesFor($process['financing_type'] ?? null) as $field => $range) {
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

        // (b) TAN ≈ indexante + spread, SÓ numa taxa variável. A FINE só dá o
        // NOME do indexante, por isso confere-se o indexante que a TAN implica.
        // Numa mista (ou fixa) a TAN é a do período fixo e não tem de bater.
        $fixedMonths = $val('taxa_fixa_meses');
        $hasFixedLeg = ($fixedMonths !== null && $fixedMonths > 0)
            || in_array($scenarioType, [SimulationScenarioType::MISTA, SimulationScenarioType::FIXA], true);
        if ($tan !== null && $spread !== null && ! $hasFixedLeg) {
            [$min, $max] = array_map('floatval', array_values((array) ($this->config['implied_index'] ?? [-0.6, 4.5])));
            $implied = $tan - $spread;
            if ($implied < $min || $implied > $max) {
                $reason = self::REASON_INDEX . ' (TAN − spread = ' . FineFieldMapper::formatPercentPt(round($implied, 3)) . ')';
                $add('tan', $reason);
                $add('spread', $reason);
            }
        }

        // O montante vs. o pedido no processo: só uma nota, mas SEMPRE que
        // diferem (LF-1596). A FINE é a oferta real do banco e pode financiar
        // menos (LTV) ou o pedido estar desatualizado; o que não pode é a coluna
        // do mapa ficar com um montante que a gestora não sabe que mudou.
        $notes = [];
        $requested = isset($process['loan_amount']) && is_numeric($process['loan_amount']) ? (float) $process['loan_amount'] : null;
        if ($amount !== null && $requested !== null && $requested > 0 && round($amount * 100) !== round($requested * 100)) {
            $notes['montante_credito'][] = sprintf(self::NOTE_PROCESS_AMOUNT, self::formatAmountPt($amount), self::formatAmountPt($requested));
        }

        return ['review' => $reasons, 'notes' => $notes];
    }

    /**
     * Os intervalos do tipo de crédito: o perfil do tipo, o perfil por omissão
     * para um tipo vazio ou texto livre antigo, e nenhum para um tipo mapeado a
     * null (sem dados para escolher intervalos).
     */
    private function rangesFor(?string $financingType): array
    {
        $byType = (array) ($this->config['range_profile_by_type'] ?? []);
        $type = trim((string) $financingType);
        $profile = $type !== '' && array_key_exists($type, $byType)
            ? $byType[$type]
            : ($this->config['default_range_profile'] ?? null);

        return $profile === null ? [] : (array) ($this->config['ranges'][$profile] ?? []);
    }

    /**
     * Dinheiro em pt-PT para os avisos: sem grupo até 4 dígitos («1200 €»), com
     * espaço duro a partir de 5 («120 000 €»), decimais só se houver cêntimos.
     */
    public static function formatAmountPt(float $n): string
    {
        $cents = (int) round($n * 100);
        $int = intdiv(abs($cents), 100);
        $dec = abs($cents) % 100;
        $s = strlen((string) $int) >= 5 ? number_format($int, 0, '', "\u{00A0}") : (string) $int;

        return ($cents < 0 ? '-' : '') . $s . ($dec ? ',' . str_pad((string) $dec, 2, '0', STR_PAD_LEFT) : '') . "\u{00A0}€";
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
            // The review row shows the term in years («Duração (anos)»), so the
            // range is written in the same unit: «60 a 480 meses» next to «50»
            // read as too short for a 50-year term.
            'prazo_meses' => FineFieldMapper::formatYears($n) . ' anos',
            'montante_credito', 'prestacao' => number_format($n, 0, ',', '.') . ' €',
            default => FineFieldMapper::formatPercentPt($n),
        };
    }
}
