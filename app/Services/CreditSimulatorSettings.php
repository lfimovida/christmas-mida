<?php

namespace App\Services;

use App\Models\CreditSimulatorSetting;
use App\Models\CreditSimulatorSettingAudit;
use App\Support\BankNameMatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * LF-264 (A1/A2/A3) — fonte de verdade dos valores regulatórios do simulador.
 *
 * Desenho deliberado: a base de dados é a fonte de verdade, mas o CONSUMIDOR
 * desses valores continua a ser `config('credit_simulator.*')`. `apply()` puxa
 * as linhas da tabela para dentro da config em runtime, e por isso:
 *
 *  - CreditSimulatorService (o algoritmo de IMT/Selo, verificado e correto)
 *    fica INTOCADO — só os números mudam, como pedido;
 *  - config/credit_simulator.php continua a ser o default único: sem tabela
 *    (migração ainda por correr, ou base de dados em baixo) o simulador
 *    comporta-se exatamente como antes em vez de rebentar.
 */
class CreditSimulatorSettings
{
    public const TABLE = 'credit_simulator_settings';

    /** As chaves geridas pela página de backoffice. */
    public const KEYS = [
        'rates.euribor_6m',
        'rates.euribor_12m',
        'imt_hpp_continente',
        'imt_confirmed',
        'imt_confirmed_at',
        // H-A — impressão digital dos valores que a L&F confirmou. Ver
        // fingerprint(): a confirmação vale para ESTES valores e mais nenhuns.
        'imt_confirmed_fingerprint',
        'selo',
        'taeg_enabled',
        'taeg_charges',
        'taeg_exemplo_representativo',
        'show_total_cost_public',
        // Interruptor geral da superfície PÚBLICA do simulador.
        'simulador_publico_ativo',
        // LF-100232 — composição da linha DPA por banco (Mapa de Simulações).
        'dpa_composicao',
    ];

    /** Os valores de fábrica (config/credit_simulator.php). */
    public static function defaults(): array
    {
        $defaults = [];
        foreach (self::KEYS as $key) {
            $defaults[$key] = config('credit_simulator.'.$key);
        }

        return $defaults;
    }

    /**
     * O que está guardado na base de dados, ou `null` quando NÃO SE CONSEGUE
     * SABER (a leitura rebentou).
     *
     * A distinção entre `[]` e `null` é o que permite a H-A falhar para o lado
     * seguro. `[]` é uma resposta: não há nada guardado, valem os defaults —
     * que trazem `imt_confirmed => false`. `null` é a ausência de resposta, e
     * quem pergunta "a confirmação da L&F ainda vale?" tem de a ler como "não".
     *
     * Sem cache de propósito: são uma ou duas linhas lidas uma vez por pedido,
     * e um valor em cache num processo de longa duração seria configuração
     * velha a sair para um cliente.
     *
     * @return array<string, mixed>|null
     */
    public static function storedOrNull(): ?array
    {
        try {
            if (! Schema::hasTable(self::TABLE)) {
                // Migração ainda por correr: sabe-se que não há nada guardado.
                return [];
            }

            return CreditSimulatorSetting::query()
                ->whereIn('key', self::KEYS)
                ->get()
                ->mapWithKeys(fn (CreditSimulatorSetting $row) => [$row->key => $row->value])
                ->all();
        } catch (\Throwable $e) {
            Log::warning('Simulador de crédito: configuração indisponível, a usar os valores por defeito', [
                'motivo' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * O que está guardado, degradando para [] — e portanto para os defaults —
     * quando a leitura falha.
     *
     * @return array<string, mixed>
     */
    public static function stored(): array
    {
        return self::storedOrNull() ?? [];
    }

    /**
     * OS VALORES EM VIGOR — a fonte de verdade, lida da base de dados, ou
     * `null` quando não se consegue determinar.
     *
     * H-A (correção) — este método existe para que nada que decida sobre a
     * CONFIRMAÇÃO DA L&F tenha de passar por `config()`. `config()` só tem os
     * valores em vigor depois de alguém chamar `apply()`, e `apply()` só é
     * chamado por CreditSimulatorController — nunca no caminho do backoffice.
     * Uma verificação de segurança que depende de outro caminho de código ter
     * corrido primeiro não é uma verificação: é uma coincidência.
     *
     * @return array<string, mixed>|null
     */
    public static function effective(): ?array
    {
        $stored = self::storedOrNull();

        if ($stored === null) {
            return null;
        }

        return self::normalised(array_replace(self::defaults(), $stored));
    }

    /** Valores efetivos: defaults sobrepostos pelo que estiver guardado. */
    public static function all(): array
    {
        return self::effective() ?? self::normalised(self::defaults());
    }

    /**
     * Tipos estáveis, venham os valores da config ou de uma volta pelo JSON.
     *
     * `json_encode(106346.0)` dá `106346`, que volta a entrar como int — e a
     * partir daí o mesmo escalão tem tipos diferentes conforme tenha ou não
     * passado pela base de dados. Nada disto muda a aritmética, mas muda
     * comparações e o que sai no payload, por isso normaliza-se à entrada.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function normalised(array $values): array
    {
        foreach (['rates.euribor_6m', 'rates.euribor_12m'] as $key) {
            if (array_key_exists($key, $values)) {
                $values[$key] = (float) $values[$key];
            }
        }
        $float = fn ($v) => $v === null || $v === '' ? null : (float) $v;

        if (is_array($values['imt_hpp_continente'] ?? null)) {
            $values['imt_hpp_continente'] = array_values(array_map(fn ($bracket) => [
                'limit' => $float($bracket['limit'] ?? null),
                'rate' => (float) ($bracket['rate'] ?? 0),
                'abate' => $float($bracket['abate'] ?? null),
            ], $values['imt_hpp_continente']));
        }

        if (is_array($values['selo'] ?? null)) {
            $values['selo'] = array_map(fn ($v) => (float) $v, $values['selo']);
        }

        if (is_array($values['taeg_charges'] ?? null)) {
            $values['taeg_charges'] = array_map(fn ($v) => (bool) $v, $values['taeg_charges']);
        }

        // Só se normaliza o que vier: `all()` traz sempre o conjunto completo,
        // mas fingerprint() passa por aqui só os valores fiscais e não pode
        // sair daqui com chaves que não pediu (nem rebentar por não as trazer).
        foreach (['imt_confirmed', 'taeg_enabled', 'show_total_cost_public'] as $flag) {
            if (array_key_exists($flag, $values)) {
                $values[$flag] = (bool) $values[$flag];
            }
        }
        // O interruptor público falha para LIGADO: uma linha em falta ou
        // ilegível não pode apagar a página pública sem ninguém a ter desligado.
        if (array_key_exists('simulador_publico_ativo', $values)) {
            $values['simulador_publico_ativo'] = $values['simulador_publico_ativo'] === null
                ? true
                : (bool) $values['simulador_publico_ativo'];
        }

        if (array_key_exists('dpa_composicao', $values)) {
            $values['dpa_composicao'] = self::normalisedDpaComposition($values['dpa_composicao']);
        }

        if (array_key_exists('taeg_exemplo_representativo', $values)) {
            $values['taeg_exemplo_representativo'] = (string) ($values['taeg_exemplo_representativo'] ?? '');
        }

        foreach (['imt_confirmed_at', 'imt_confirmed_fingerprint'] as $nullableString) {
            if (! array_key_exists($nullableString, $values)) {
                continue;
            }
            $values[$nullableString] = $values[$nullableString] === null || $values[$nullableString] === ''
                ? null
                : (string) $values[$nullableString];
        }

        return $values;
    }

    /**
     * H-A — impressão digital dos valores fiscais (escalões de IMT + Selo).
     *
     * A confirmação da L&F deixou de ser uma marca solta: fica presa a ESTES
     * números. Guardamo-la ao confirmar, e a página de resultados só diz
     * "confirmada pela L&F" se a impressão digital continuar a bater certo com
     * os valores em vigor — o que também apanha uma alteração feita por fora do
     * backoffice (SQL à mão, tinker), não só pelo formulário.
     *
     * A normalização passa primeiro para que a mesma tabela dê sempre a mesma
     * impressão, tenha ou não feito a volta pelo JSON (106346.0 vs 106346).
     */
    public static function fingerprint(array $brackets, array $selo): string
    {
        $normalised = self::normalised([
            'imt_hpp_continente' => $brackets,
            'selo' => $selo,
        ]);

        ksort($normalised['selo']);

        return hash('sha256', json_encode([
            $normalised['imt_hpp_continente'],
            $normalised['selo'],
        ]));
    }

    /**
     * A impressão digital de um conjunto de valores já resolvido (o que sai de
     * `effective()` / `all()`).
     *
     * Existe para que quem já tem o retrato dos valores em vigor não tenha de
     * voltar à base de dados — duas leituras seriam duas fotografias, e entre
     * elas a tabela pode mudar.
     *
     * @param  array<string, mixed>  $values
     */
    public static function fingerprintOf(array $values): string
    {
        return self::fingerprint(
            (array) ($values['imt_hpp_continente'] ?? []),
            (array) ($values['selo'] ?? [])
        );
    }

    /**
     * A impressão digital dos valores atualmente em vigor, ou `null` quando não
     * se conseguem determinar.
     *
     * LIA A CONFIG ATÉ AQUI, e era esse o defeito H-A que a validação em browser
     * apanhou: no backoffice a config nunca é hidratada, por isso comparava-se a
     * tabela submetida com os valores de FÁBRICA em vez dos valores em vigor.
     */
    public static function currentFingerprint(): ?string
    {
        $effective = self::effective();

        return $effective === null ? null : self::fingerprintOf($effective);
    }

    /**
     * A confirmação da L&F vale para os valores em vigor?
     *
     * `false` quando nunca foi confirmada, quando não há impressão digital
     * guardada (confirmação antiga, anterior a H-A), quando os valores mudaram
     * desde a confirmação, e — desde a correção — quando os valores em vigor não
     * se conseguem sequer ler. Falhar para "não confirmada" é o lado seguro:
     * mostra o aviso de estimativa a mais, nunca a menos.
     *
     * Tudo sai de UM retrato dos valores em vigor, lido da base de dados: a
     * marca e os números que ela atesta têm de vir da mesma leitura.
     */
    public static function confirmationHolds(): bool
    {
        $effective = self::effective();

        if ($effective === null) {
            return false;
        }

        return self::confirmationHoldsFor($effective);
    }

    /**
     * A mesma pergunta, sobre um retrato dos valores que quem chama já tem.
     *
     * @param  array<string, mixed>  $values
     */
    public static function confirmationHoldsFor(array $values): bool
    {
        if (! ($values['imt_confirmed'] ?? false)) {
            return false;
        }

        $stored = $values['imt_confirmed_fingerprint'] ?? null;

        return is_string($stored) && $stored !== '' && hash_equals($stored, self::fingerprintOf($values));
    }

    /**
     * H-B — a versão dos valores guardados, para bloqueio otimista.
     *
     * É o resumo do CONJUNTO de valores, não um `updated_at`: os timestamps do
     * MySQL têm granularidade de um segundo (duas gravações no mesmo segundo
     * dariam a mesma versão) e, ao resumir os valores, duas pessoas que
     * gravem exatamente a mesma alteração não colidem — o que se quer impedir é
     * escrever por cima do trabalho de outra pessoa, não gravar duas vezes.
     */
    public static function version(): string
    {
        $stored = self::stored();
        ksort($stored);

        return hash('sha256', json_encode($stored));
    }

    /**
     * LF-100232 — rows of {bank, parts[]}: trimmed, empty parts and banks with
     * no parts dropped, one row per canonical bank (the first one wins). The
     * row keeps the bank as typed; matching is canonical (BankNameMatcher).
     *
     * @return list<array{bank: string, parts: list<string>}>
     */
    private static function normalisedDpaComposition(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }

        $out = [];
        $seen = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $bank = trim((string) ($row['bank'] ?? ''));
            $parts = array_values(array_filter(
                array_map(fn ($part) => trim((string) $part), is_array($row['parts'] ?? null) ? $row['parts'] : []),
                fn (string $part) => $part !== ''
            ));
            $code = BankNameMatcher::canonical($bank);
            if ($code === '' || $parts === [] || isset($seen[$code])) {
                continue;
            }
            $seen[$code] = true;
            $out[] = ['bank' => $bank, 'parts' => $parts];
        }

        return $out;
    }

    /**
     * LF-100232 — the DPA parts per canonical bank code ("NOVOBANCO" => [...]),
     * for the map editor. A bank that is not here keeps
     * the generic DPA row.
     *
     * @return array<string, list<string>>
     */
    public static function dpaCompositionsByBank(): array
    {
        $byBank = [];
        foreach (self::all()['dpa_composicao'] ?? [] as $row) {
            $byBank[BankNameMatcher::canonical($row['bank'])] = $row['parts'];
        }

        return $byBank;
    }

    /** Puxa os valores efetivos para dentro da config do pedido. */
    public static function apply(): void
    {
        foreach (self::all() as $key => $value) {
            config()->set('credit_simulator.'.$key, $value);
        }
    }

    /**
     * Grava as chaves indicadas, registando o autor e o histórico.
     *
     * H-B — atómico e auditado:
     *  - TRANSAÇÃO: sem ela, uma falha a meio do ciclo deixava o IMT gravado e
     *    o Selo por gravar, e o simulador passava a servir metade de cada
     *    tabela — uma combinação que ninguém escolheu nem consegue ver;
     *  - HISTÓRICO: cada gravação guarda o conjunto ANTERIOR de valores, quem
     *    gravou e quando, para que uma tabela errada em produção se possa
     *    reconstituir e reverter (mesmo padrão de commission_setting_audits).
     *
     * @param  array<string, mixed>  $values
     */
    public static function put(array $values, ?int $userId, ?string $summary = null, ?string $expectedVersion = null): void
    {
        DB::transaction(function () use ($values, $userId, $summary, $expectedVersion) {
            CreditSimulatorSetting::whereIn('key', self::KEYS)->orderBy('key')->lockForUpdate()->get();
            if ($expectedVersion !== null && ! hash_equals(self::version(), $expectedVersion)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'version' => 'Os valores foram alterados entretanto. Recarregue e reveja a alteração.',
                ]);
            }
            $previous = self::effective();
            if ($previous === null) {
                throw new \RuntimeException('Não foi possível ler os valores em vigor.');
            }
            $changed = [];

            foreach ($values as $key => $value) {
                if (! in_array($key, self::KEYS, true)) {
                    continue;
                }
                if (json_encode($previous[$key] ?? null) !== json_encode($value)) {
                    $changed[] = $key;
                }
                CreditSimulatorSetting::updateOrCreate(
                    ['key' => $key],
                    ['value' => $value, 'updated_by' => $userId]
                );
            }

            // Uma gravação que não muda nada não merece uma linha de histórico.
            if ($changed !== []) {
                CreditSimulatorSettingAudit::create([
                    'changed_by' => $userId,
                    'changed_keys' => $changed,
                    'old_values' => $previous,
                    'new_values' => array_replace($previous, array_intersect_key($values, array_flip(self::KEYS))),
                    'summary' => $summary,
                    'created_at' => now(),
                ]);
            }
        });

        Log::info('Simulador de crédito: valores regulatórios alterados', [
            'utilizador' => $userId,
            'chaves' => array_values(array_intersect(array_keys($values), self::KEYS)),
        ]);

        self::apply();
    }

    /**
     * "Última atualização / por quem" para a página de backoffice.
     *
     * @return array{updated_at: ?string, updated_by: ?string}
     */
    public static function meta(): array
    {
        try {
            if (! Schema::hasTable(self::TABLE)) {
                return ['updated_at' => null, 'updated_by' => null];
            }

            $row = CreditSimulatorSetting::with('updatedBy')
                ->whereNotNull('updated_by')
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->first();

            if (! $row) {
                return ['updated_at' => null, 'updated_by' => null];
            }

            return [
                'updated_at' => optional($row->updated_at)->format('d/m/Y H:i'),
                'updated_by' => $row->updatedBy?->name,
            ];
        } catch (\Throwable $e) {
            return ['updated_at' => null, 'updated_by' => null];
        }
    }

    /**
     * O que a página de resultados precisa de saber sobre a apresentação.
     *
     * @param  bool  $public  a superfície pública respeita
     *                        `show_total_cost_public`; a interna mostra sempre o custo total.
     * @return array<string, mixed>
     */
    public static function display(bool $public): array
    {
        // H-A — tudo o que esta página afirma sai do MESMO retrato dos valores
        // em vigor, lido da base de dados. Antes lia-se `config()`, que só está
        // hidratada se `apply()` tiver corrido; aqui tinha corrido, mas fazer
        // depender uma afirmação de "a L&F validou estes números" de quem
        // chamou o quê primeiro é frágil de mais para uma garantia ao cliente.
        $values = self::all();

        // A marca de confirmação só é mostrada se ainda descrever ESTES valores.
        $confirmed = self::confirmationHoldsFor($values);
        $confirmedAt = $confirmed ? ($values['imt_confirmed_at'] ?? null) : null;

        return [
            'taegEnabled' => (bool) ($values['taeg_enabled'] ?? false),
            'taegIncludes' => self::taegChargeLabels(charges: (array) ($values['taeg_charges'] ?? [])),
            'exemploRepresentativo' => (string) ($values['taeg_exemplo_representativo'] ?? ''),
            'showTotalCost' => $public ? (bool) ($values['show_total_cost_public'] ?? false) : true,
            'imtConfirmed' => $confirmed,
            'imtConfirmedAt' => $confirmedAt ? self::formatDate((string) $confirmedAt) : null,
        ];
    }

    /**
     * Etiquetas PT dos encargos incluídos na TAEG (nota junto ao valor).
     *
     * M-A — `$lifeIncluded` diz se o prémio do seguro de vida entrou MESMO no
     * cálculo deste cenário. Com `null` (default) a lista descreve só a
     * configuração, que é o que a página mostrava antes de haver cenários — e
     * era isso que a fazia prometer "inclui seguro de vida" ao lado de uma TAEG
     * calculada sem prémio nenhum, porque a cotação daquele cenário tinha
     * falhado.
     *
     * `$acquisitionTaxesIncluded` faz o mesmo para o IMT + Selo da aquisição,
     * que numa transferência ou medida 100% vêm a zero do breakdown e não
     * entram na TAEG (LF-100235).
     *
     * `$charges` deixa quem já tem os valores em vigor passá-los explicitamente;
     * sem ele mantém-se a leitura da config, que é o que o motor
     * (CreditSimulatorService) faz — nesse caminho `apply()` correu de certeza,
     * porque é o construtor do próprio controlador que o chama.
     *
     * @param  array<string, mixed>|null  $charges
     */
    public static function taegChargeLabels(
        ?bool $lifeIncluded = null,
        ?bool $acquisitionTaxesIncluded = null,
        ?array $charges = null
    ): array {
        $charges ??= (array) config('credit_simulator.taeg_charges', []);
        $labels = [
            'seguro_vida' => 'seguro de vida',
            'custos_contratuais' => 'custos contratuais',
            'dpa' => 'DPA',
            'imposto_selo_credito' => 'Imposto do Selo do crédito',
            'impostos_aquisicao' => 'IMT e Selo da aquisição',
        ];

        $included = ['capital e juros'];
        foreach ($labels as $key => $label) {
            $on = (bool) ($charges[$key] ?? false);
            if ($key === 'seguro_vida' && $lifeIncluded !== null) {
                $on = $on && $lifeIncluded;
            }
            // LF-100235 — numa transferência ou medida 100% não há compra a
            // tributar: o IMT e o Selo da aquisição vêm a ZERO do breakdown e
            // não entram na TAEG, mas a frase anunciava-os na mesma. Mesmo
            // remédio do M-A (seguro de vida): a lista descreve o que ENTROU no
            // cálculo DESTE cenário, não o que está ligado na configuração.
            if ($key === 'impostos_aquisicao' && $acquisitionTaxesIncluded !== null) {
                $on = $on && $acquisitionTaxesIncluded;
            }
            if ($on) {
                $included[] = $label;
            }
        }

        return $included;
    }

    private static function formatDate(string $date): string
    {
        try {
            return \Illuminate\Support\Carbon::parse($date)->format('d/m/Y');
        } catch (\Throwable $e) {
            return $date;
        }
    }
}
