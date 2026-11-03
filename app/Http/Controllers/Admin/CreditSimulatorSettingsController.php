<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CreditSimulatorSettingAudit;
use App\Services\CreditSimulatorService;
use App\Services\CreditSimulatorSettings;
use App\Support\BankNameMatcher;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * LF-264 (A1/A2/A3) — os valores regulatórios do simulador de crédito,
 * editáveis sem deploy.
 *
 * O que é editável: os escalões de IMT, as taxas de Imposto do Selo, a
 * confirmação da tabela pela L&F (que faz desaparecer o aviso de "valores
 * indicativos"), a apresentação da TAEG (mostrar/esconder, exemplo
 * representativo, que encargos entram), a vista "Custo total da operação" na
 * página pública e o interruptor geral da página pública.
 *
 * O que NÃO é editável: a TAEG em si — é calculada
 * (CreditSimulatorService::taeg()), nunca escrita à mão.
 *
 * Três guardas contra o cenário que interessa (uma pessoa não técnica pôr
 * números fiscais errados à frente de um cliente, sem ninguém dar por isso):
 *  - H-A: a confirmação da L&F está presa aos valores confirmados e cai
 *    sozinha assim que eles mudam;
 *  - H-B: bloqueio otimista (duas pessoas na mesma página deixam de se
 *    reverter em silêncio) e histórico completo de cada gravação;
 *  - M-B: descontinuidades nas fronteiras dos escalões contínuos são recusadas,
 *    e a página mostra o IMT ANTES/DEPOIS a €150k/€200k/€300k/€500k para que a
 *    tabela errada se veja sem saber ler código.
 */
class CreditSimulatorSettingsController extends Controller
{
    /**
     * Os valores de aquisição da pré-visualização (M-B). Escolhidos para
     * atravessarem escalões diferentes da tabela real: isento, marginal baixo,
     * marginal alto e o topo da progressão.
     */
    private const PREVIEW_VALUES = [150000.0, 200000.0, 300000.0, 500000.0];

    /**
     * Tolerância (€) do salto permitido na fronteira entre escalões contínuos.
     * A tabela oficial é exatamente contínua (o salto é 0,00 € em todas as
     * fronteiras marginais); um euro dá folga a um arredondamento oficial sem
     * deixar passar as descontinuidades de dezenas ou centenas de euros que uma
     * atualização só-de-limites produz.
     */
    private const BOUNDARY_TOLERANCE = 1.0;

    public function index()
    {
        return Inertia::render('Admin/CreditSimulatorSettings', [
            // LF-100597 — ligação «Propostas» atrás de DYNAMIC_FINANCIAL_SETTINGS_ENABLED.
            'dynamicSettingsEnabled' => \App\Support\Features::dynamicFinancialSettings(),
            'settings' => CreditSimulatorSettings::all(),
            'defaults' => CreditSimulatorSettings::defaults(),
            'meta' => CreditSimulatorSettings::meta(),
            // H-B — o formulário devolve esta versão ao gravar; se entretanto
            // outra pessoa gravou, a submissão é recusada em vez de a reverter.
            'version' => CreditSimulatorSettings::version(),
            'previewValues' => self::PREVIEW_VALUES,
        ]);
    }

    /**
     * H-B — histórico, só de leitura. Mesmo padrão da página de comissões
     * (admin.commission-settings.history).
     */
    public function history()
    {
        $audits = CreditSimulatorSettingAudit::with('user:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(30);

        $audits->through(fn (CreditSimulatorSettingAudit $audit) => [
            'id' => $audit->id,
            'created_at' => optional($audit->created_at)->format('d/m/Y H:i'),
            'user_name' => $audit->user?->name ?? 'Sistema',
            'changed_keys' => $audit->changed_keys ?? [],
            'summary' => $audit->summary,
            'old_values' => $audit->old_values,
            'new_values' => $audit->new_values,
        ]);

        return Inertia::render('Admin/CreditSimulatorSettingsHistory', [
            'audits' => $audits,
        ]);
    }

    /**
     * M-B — pré-visualização: o IMT que a tabela PROPOSTA daria, ao lado do que
     * a tabela em vigor dá, nos mesmos valores de aquisição.
     *
     * É a única coisa nesta página que torna uma tabela errada visível a quem
     * não sabe ler escalões: uma tabela plana de 7,5% passa em todas as
     * validações de coerência (é uma tabela válida), mas na pré-visualização
     * salta à vista que o IMT de 180.000 € passaria de 2.508,98 € para
     * 13.500,00 €.
     *
     * Usa `CreditSimulatorService::imtWith()` — o MESMO algoritmo que serve o
     * cliente. Uma pré-visualização com o seu próprio cálculo não provaria nada.
     */
    public function preview(Request $request)
    {
        $validated = $request->validate($this->bracketRules(), $this->bracketMessages());

        $brackets = $this->normalisedBrackets($validated['imt_hpp_continente']);

        try {
            $this->assertBracketsAreSane($brackets);
        } catch (ValidationException $e) {
            return response()->json([
                'ok' => false,
                'errors' => $e->errors(),
            ], 200);
        }

        // Os valores EM VIGOR, lidos da base de dados. A ler `config()` — que no
        // backoffice nunca é hidratada — a coluna "IMT hoje" era o que a tabela
        // DE FÁBRICA daria, e não o que o cliente vê hoje: numa instalação que
        // já tivesse editado a tabela, a comparação inteira estava errada.
        $current = (array) (CreditSimulatorSettings::all()['imt_hpp_continente'] ?? []);

        $rows = array_map(function (array $sample) use ($current, $brackets) {
            $value = $sample['acquisition_value'];
            $before = CreditSimulatorService::imtWith($current, $value);
            $after = CreditSimulatorService::imtWith($brackets, $value);

            return [
                'acquisition_value' => $value,
                'before' => $before,
                'after' => $after,
                'delta' => round($after - $before, 2),
                'scope' => $sample['scope'],
                'label' => $sample['label'],
            ];
        }, $this->previewSamples($current, $brackets));

        return response()->json(['ok' => true, 'rows' => $rows]);
    }

    public function update(Request $request)
    {
        $this->splitDpaPartsText($request);

        $validated = $request->validate(array_merge($this->bracketRules(), [
            'version' => 'nullable|string|max:128',

            'imt_confirmed' => 'required|boolean',
            'imt_confirmed_at' => 'nullable|date|before_or_equal:today|required_if:imt_confirmed,true',

            'selo.aquisicao_pct' => 'required|numeric|min:0|max:30',
            'selo.credito_pct_ate_5_anos' => 'required|numeric|min:0|max:30',
            'selo.credito_pct_5_ou_mais_anos' => 'required|numeric|min:0|max:30',

            'euribor_6m' => 'sometimes|nullable|numeric|min:-2|max:15|decimal:0,4',
            'euribor_12m' => 'sometimes|nullable|numeric|min:-2|max:15|decimal:0,4',

            'taeg_enabled' => 'required|boolean',
            'taeg_charges.seguro_vida' => 'required|boolean',
            'taeg_charges.custos_contratuais' => 'required|boolean',
            'taeg_charges.dpa' => 'required|boolean',
            'taeg_charges.imposto_selo_credito' => 'required|boolean',
            'taeg_charges.impostos_aquisicao' => 'required|boolean',
            'taeg_exemplo_representativo' => 'nullable|string|max:2000',

            'show_total_cost_public' => 'required|boolean',
            'simulador_publico_ativo' => 'required|boolean',

            // LF-100232 — optional so a form without the section keeps what is stored.
            'dpa_composicao' => 'sometimes|array|max:30',
            'dpa_composicao.*.bank' => 'required|string|max:60',
            'dpa_composicao.*.parts' => 'required|array|min:1|max:15',
            'dpa_composicao.*.parts.*' => 'required|string|max:80',
        ]), array_merge($this->bracketMessages(), [
            'dpa_composicao.*.bank.required' => 'Indique o banco em cada linha da composição do DPA.',
            'dpa_composicao.*.parts.required' => 'Indique pelo menos uma parcela do DPA para cada banco.',
            'dpa_composicao.*.parts.min' => 'Indique pelo menos uma parcela do DPA para cada banco.',
            'dpa_composicao.*.parts.*.required' => 'Uma parcela do DPA ficou em branco — preencha-a ou remova-a.',
            'imt_confirmed_at.required_if' => 'Indique a data em que a L&F confirmou a tabela.',
            'imt_confirmed_at.before_or_equal' => 'A data de confirmação não pode ser no futuro.',
            'selo.aquisicao_pct.required' => 'A taxa de Imposto do Selo da aquisição é obrigatória.',
            'selo.credito_pct_ate_5_anos.required' => 'A taxa de Selo para prazos inferiores a 5 anos é obrigatória.',
            'selo.credito_pct_5_ou_mais_anos.required' => 'A taxa de Selo para prazos de 5 ou mais anos é obrigatória.',
            'taeg_exemplo_representativo.max' => 'O exemplo representativo não pode ter mais de 2000 caracteres.',
        ]));

        // H-B — bloqueio otimista. A Alice grava uma taxa; o Bruno, numa página
        // aberta antes disso, grava o Selo e — sem esta guarda — repunha em
        // silêncio a taxa antiga, com o histórico a dizer que fora ele a
        // escrevê-la. Agora a submissão velha é recusada com instruções.
        $this->assertNotStale($validated['version'] ?? null);

        $brackets = $this->normalisedBrackets($validated['imt_hpp_continente']);
        $this->assertBracketsAreSane($brackets);

        $selo = [
            'aquisicao_pct' => (float) $validated['selo']['aquisicao_pct'],
            'credito_pct_ate_5_anos' => (float) $validated['selo']['credito_pct_ate_5_anos'],
            'credito_pct_5_ou_mais_anos' => (float) $validated['selo']['credito_pct_5_ou_mais_anos'],
        ];

        // H-A — a confirmação vale para os valores confirmados e mais nenhuns.
        // O formulário chega SEMPRE com a caixa como estava, por isso deixá-la
        // ficar não é um ato: quem alterar a tabela perde a confirmação, e para
        // a repor tem de gravar outra vez, agora sim deliberadamente. É por isso
        // que a marca "confirmada pela L&F" deixa de poder atestar uma tabela
        // que a L&F nunca viu.
        //
        // UM retrato dos valores em vigor, lido da base de dados, serve as duas
        // perguntas abaixo. Duas leituras seriam duas fotografias — e a decisão
        // de revogar tem de ser tomada sobre uma só.
        $inForce = CreditSimulatorSettings::effective();

        $newFingerprint = CreditSimulatorSettings::fingerprint($brackets, $selo);

        // Falha FECHADA nos dois eixos: sem saber o que está em vigor, assume-se
        // que os valores mudaram e que havia uma confirmação a proteger. O custo
        // de errar assim é um aviso de estimativa a mais; errar ao contrário é a
        // marca da L&F a atestar números que ela nunca viu.
        $valuesChanged = $inForce === null
            || ! hash_equals(CreditSimulatorSettings::fingerprintOf($inForce), $newFingerprint);

        // A confirmação que ESTÁ GRAVADA, não a que "ainda bate certo". Usar
        // aqui `confirmationHolds()` enfraquecia a guarda: uma confirmação sem
        // impressão digital (anterior a H-A, ou posta à mão em SQL) não "batia
        // certo", a guarda não disparava, e a gravação seguinte carimbava-lhe a
        // impressão dos valores NOVOS — abençoando sozinha a tabela alterada.
        $wasConfirmed = $inForce === null || (bool) ($inForce['imt_confirmed'] ?? false);

        $confirmed = (bool) $validated['imt_confirmed'];
        $confirmationRevoked = false;

        // Marcar uma caixa que estava DESmarcada é um ato deliberado de
        // confirmação dos valores desta submissão, e continua a valer. O que
        // aqui cai é a confirmação HERDADA: a que veio marcada do formulário
        // porque já lá estava, sobre uma tabela que entretanto mudou.
        if ($valuesChanged && $confirmed && $wasConfirmed) {
            $confirmed = false;
            $confirmationRevoked = true;
        }

        $summary = $confirmationRevoked
            ? 'Tabela alterada — a confirmação da L&F foi removida.'
            : null;

        $this->assertDpaBanksAreDistinct($validated['dpa_composicao'] ?? []);

        // LF-100232 — only written when the form sent it: a cached form without
        // the section must not freeze the config defaults into the database.
        $dpaComposition = array_key_exists('dpa_composicao', $validated)
            ? ['dpa_composicao' => array_map(fn (array $row) => [
                'bank' => trim($row['bank']),
                'parts' => array_values(array_map('trim', $row['parts'])),
            ], array_values($validated['dpa_composicao']))]
            : [];

        // Nor must the current form, which always sends the list: while nothing is
        // stored and the list is still the factory one, nobody chose it — a later
        // config fix (e.g. "Ortogra") has to keep applying.
        if ($dpaComposition !== []
            && ! array_key_exists('dpa_composicao', CreditSimulatorSettings::storedOrNull() ?? [])
            && json_encode($dpaComposition['dpa_composicao']) === json_encode(CreditSimulatorSettings::all()['dpa_composicao'] ?? null)) {
            $dpaComposition = [];
        }

        $rates = [];
        foreach (['euribor_6m', 'euribor_12m'] as $rate) {
            if (array_key_exists($rate, $validated) && $validated[$rate] !== null) {
                $rates["rates.$rate"] = (float) $validated[$rate];
            }
        }

        CreditSimulatorSettings::put([
            'imt_hpp_continente' => $brackets,
            'imt_confirmed' => $confirmed,
            // Desconfirmar limpa a data: um "confirmada em" pendurado numa
            // tabela por confirmar seria pior do que não ter data nenhuma.
            'imt_confirmed_at' => $confirmed ? ($validated['imt_confirmed_at'] ?? null) : null,
            'imt_confirmed_fingerprint' => $confirmed ? $newFingerprint : null,
            'selo' => $selo,
            'taeg_enabled' => (bool) $validated['taeg_enabled'],
            'taeg_charges' => [
                'seguro_vida' => (bool) $validated['taeg_charges']['seguro_vida'],
                'custos_contratuais' => (bool) $validated['taeg_charges']['custos_contratuais'],
                'dpa' => (bool) $validated['taeg_charges']['dpa'],
                'imposto_selo_credito' => (bool) $validated['taeg_charges']['imposto_selo_credito'],
                'impostos_aquisicao' => (bool) $validated['taeg_charges']['impostos_aquisicao'],
            ],
            'taeg_exemplo_representativo' => (string) ($validated['taeg_exemplo_representativo'] ?? ''),
            'show_total_cost_public' => (bool) $validated['show_total_cost_public'],
            'simulador_publico_ativo' => (bool) $validated['simulador_publico_ativo'],
        ] + $dpaComposition + $rates, $request->user()?->id, $summary, $validated['version'] ?? null);

        if ($confirmationRevoked) {
            return redirect()->back()->with(
                'warning',
                'Valores guardados. Alterou a tabela de IMT ou as taxas de Selo, por isso a confirmação da L&F foi '
                .'removida — a página de resultados volta a avisar que os valores são estimativas. Depois de a L&F '
                .'validar os novos valores, volte aqui e confirme a tabela outra vez.'
            );
        }

        return redirect()->back()->with('success', 'Valores do simulador de crédito atualizados com sucesso.');
    }

    // ---------------------------------------------------------------- interno

    /**
     * Onde amostrar a pré-visualização.
     *
     * Os quatro valores de referência sozinhos deixavam a funcionalidade CEGA
     * exatamente onde ela é mais precisa: são todos ≤ 500.000 €, por isso uma
     * alteração num escalão alto (o 6.º cobre 660.982 €–1.150.853 €) dava
     * "sem alteração" nas quatro linhas. Quem edita ficava sem sinal nenhum
     * vindo da única coisa na página que torna uma tabela errada visível — e
     * "sem alteração" não é silêncio, é uma afirmação errada.
     *
     * Por isso, além dos quatro fixos, amostra-se um valor DENTRO de cada
     * escalão que mudou. Uma alteração pode assim ser irrelevante para os
     * valores de referência, mas nunca invisível.
     *
     * @param  array<int, array<string, mixed>>  $current  escalões em vigor
     * @param  array<int, array<string, mixed>>  $proposed  escalões submetidos
     * @return array<int, array{acquisition_value: float, scope: string, label: ?string}>
     */
    private function previewSamples(array $current, array $proposed): array
    {
        $samples = [];

        foreach (self::PREVIEW_VALUES as $value) {
            $samples[(string) $value] = [
                'acquisition_value' => $value,
                'scope' => 'referencia',
                'label' => null,
            ];
        }

        foreach ($this->changedBracketSamples($current, $proposed) as $sample) {
            // Se um valor de referência já cai no escalão alterado, não se
            // acrescenta uma linha: é essa que passa a dizer o que representa.
            $samples[(string) $sample['acquisition_value']] = $sample;
        }

        $samples = array_values($samples);
        usort($samples, fn (array $a, array $b) => $a['acquisition_value'] <=> $b['acquisition_value']);

        return $samples;
    }

    /**
     * Um valor representativo dentro de cada escalão cuja definição mudou
     * (limite, taxa ou parcela a abater), acrescentado ou removido.
     *
     * @return array<int, array{acquisition_value: float, scope: string, label: ?string}>
     */
    private function changedBracketSamples(array $current, array $proposed): array
    {
        $samples = [];
        $count = max(count($current), count($proposed));

        for ($i = 0; $i < $count; $i++) {
            $before = $current[$i] ?? null;
            $after = $proposed[$i] ?? null;

            if ($before !== null && $after !== null && $this->sameBracket($before, $after)) {
                continue;
            }

            // Escalão removido: o intervalo que ele cobria passa a ser servido
            // por outro, e é nesse intervalo — o da tabela ANTIGA — que a
            // diferença se vê.
            $source = $after === null ? $current : $proposed;
            $lower = $this->bracketLowerBound($source, $i);
            $upper = $source[$i]['limit'] ?? null;
            $upper = $upper === null ? null : (float) $upper;

            $samples[] = [
                'acquisition_value' => $this->representativeValue($lower, $upper),
                'scope' => 'escalao',
                'label' => $this->bracketRangeLabel($i, $lower, $upper),
            ];
        }

        return $samples;
    }

    /** O limite do escalão anterior — 0 € no primeiro. */
    private function bracketLowerBound(array $brackets, int $index): float
    {
        for ($j = $index - 1; $j >= 0; $j--) {
            if (($brackets[$j]['limit'] ?? null) !== null) {
                return (float) $brackets[$j]['limit'];
            }
        }

        return 0.0;
    }

    /**
     * Um valor claramente dentro do escalão: o meio do intervalo, ou 50% acima
     * do início quando o escalão é o aberto do topo.
     */
    private function representativeValue(float $lower, ?float $upper): float
    {
        if ($upper === null) {
            return round(max($lower * 1.5, $lower + 50000.0));
        }

        $mid = round(($lower + $upper) / 2);

        // Escalão estreito de mais para arredondar: fica o meio exato, que por
        // construção cai dentro do intervalo.
        return ($mid > $lower && $mid <= $upper) ? $mid : ($lower + $upper) / 2;
    }

    /** "escalão 6 — aquisições entre 660.982 € e 1.150.853 €". */
    private function bracketRangeLabel(int $index, float $lower, ?float $upper): string
    {
        $eur = fn (float $v) => number_format($v, 0, ',', '.').' €';
        $n = $index + 1;

        if ($upper === null && $lower <= 0.0) {
            // Escalão único a cobrir a tabela inteira (uma tabela plana).
            return "escalão $n — todas as aquisições";
        }
        if ($upper === null) {
            return "escalão $n — aquisições acima de ".$eur($lower);
        }
        if ($lower <= 0.0) {
            return "escalão $n — aquisições até ".$eur($upper);
        }

        return "escalão $n — aquisições entre ".$eur($lower).' e '.$eur($upper);
    }

    /** Dois escalões com a mesma definição (limite, taxa e parcela a abater). */
    private function sameBracket(array $a, array $b): bool
    {
        foreach (['limit', 'rate', 'abate'] as $field) {
            $x = $a[$field] ?? null;
            $y = $b[$field] ?? null;

            if (($x === null) !== ($y === null)) {
                return false;
            }
            if ($x !== null && abs((float) $x - (float) $y) > 0.0001) {
                return false;
            }
        }

        return true;
    }

    /** As regras da tabela de IMT — partilhadas pelo `update` e pelo `preview`. */
    private function bracketRules(): array
    {
        return [
            'imt_hpp_continente' => 'required|array|min:1|max:20',
            'imt_hpp_continente.*.limit' => 'nullable|numeric|min:0|max:999999999',
            // Teto de sanidade: nenhuma taxa marginal de IMT chega perto de 30 %.
            'imt_hpp_continente.*.rate' => 'required|numeric|min:0|max:30',
            'imt_hpp_continente.*.abate' => 'nullable|numeric|min:0|max:999999999',
        ];
    }

    private function bracketMessages(): array
    {
        return [
            'imt_hpp_continente.required' => 'A tabela de IMT não pode ficar vazia.',
            'imt_hpp_continente.*.rate.required' => 'Cada escalão precisa de uma taxa.',
            'imt_hpp_continente.*.rate.max' => 'Uma taxa de IMT acima de 30% é seguramente um engano.',
        ];
    }

    /**
     * LF-100232 — the page edits each bank's parts as "a + b" text; split it here.
     * Not in the page: useForm's transform() (@inertiajs/react 1.2) is dropped when
     * the form data did not change in the render that submits, so the text reached
     * the server and every save was refused.
     */
    private function splitDpaPartsText(Request $request): void
    {
        $rows = $request->input('dpa_composicao');
        if (! is_array($rows)) {
            return;
        }

        $request->merge(['dpa_composicao' => array_map(
            fn ($row) => is_array($row) && is_string($row['parts'] ?? null)
                ? array_replace($row, ['parts' => array_values(array_filter(
                    array_map('trim', explode('+', $row['parts'])),
                    fn (string $part) => $part !== ''
                ))])
                : $row,
            $rows
        )]);
    }

    /**
     * LF-100232 — two rows for the same bank ("Novo Banco" and "NOVOBANCO")
     * would silently keep only the first; refuse instead of guessing.
     */
    private function assertDpaBanksAreDistinct(array $rows): void
    {
        $seen = [];
        foreach (array_values($rows) as $i => $row) {
            $code = BankNameMatcher::canonical($row['bank'] ?? '');
            // "Banco" or "SA" alone normalise to nothing: the row would be saved
            // and then silently dropped on read.
            if ($code === '') {
                throw ValidationException::withMessages([
                    "dpa_composicao.$i.bank" => 'Indique o nome do banco (por exemplo «UCI» ou «Novo Banco»).',
                ]);
            }
            if (isset($seen[$code])) {
                throw ValidationException::withMessages([
                    "dpa_composicao.$i.bank" => 'Este banco já tem uma linha na composição do DPA ('
                        .$rows[$seen[$code]]['bank'].'). Junte as parcelas numa só linha.',
                ]);
            }
            $seen[$code] = $i;
        }
    }

    /**
     * H-B — recusa uma submissão feita a partir de uma página já desatualizada.
     */
    private function assertNotStale(?string $submittedVersion): void
    {
        if ($submittedVersion === null || $submittedVersion === '') {
            // Formulário antigo em cache no browser: não bloqueamos, mas
            // também não fingimos que houve verificação.
            return;
        }

        if (! hash_equals(CreditSimulatorSettings::version(), $submittedVersion)) {
            throw ValidationException::withMessages([
                'version' => 'Estes valores foram alterados por outra pessoa desde que abriu esta página. '
                    .'Recarregue a página para ver a versão atual (e o histórico, para saber o que mudou) e volte '
                    .'a aplicar a sua alteração. Nada foi guardado.',
            ]);
        }
    }

    /**
     * Escalões no formato do motor: limite/taxa/abate numéricos, `null` onde
     * o campo ficou vazio (limite do último escalão, abate dos de taxa única).
     */
    private function normalisedBrackets(array $rows): array
    {
        return array_values(array_map(fn (array $row) => [
            'limit' => ($row['limit'] ?? null) === null || $row['limit'] === '' ? null : (float) $row['limit'],
            'rate' => (float) $row['rate'],
            'abate' => ($row['abate'] ?? null) === null || $row['abate'] === '' ? null : (float) $row['abate'],
        ], $rows));
    }

    /**
     * Coerência da tabela. O algoritmo percorre os escalões por ordem e usa o
     * PRIMEIRO cujo limite não é ultrapassado, por isso uma tabela desordenada
     * não dá um erro — dá silenciosamente o imposto errado.
     */
    private function assertBracketsAreSane(array $brackets): void
    {
        $last = count($brackets) - 1;
        $previousLimit = null;

        foreach ($brackets as $i => $bracket) {
            $limit = $bracket['limit'];

            if ($limit === null && $i !== $last) {
                throw ValidationException::withMessages([
                    "imt_hpp_continente.$i.limit" => 'Só o último escalão pode ficar sem limite superior.',
                ]);
            }
            if ($i === $last && $limit !== null) {
                throw ValidationException::withMessages([
                    "imt_hpp_continente.$last.limit" => 'O último escalão tem de ficar sem limite (aplica-se a tudo acima do anterior).',
                ]);
            }
            if ($limit !== null && $previousLimit !== null && $limit <= $previousLimit) {
                throw ValidationException::withMessages([
                    "imt_hpp_continente.$i.limit" => 'Os limites têm de ser crescentes.',
                ]);
            }
            // Um abate maior do que o imposto do próprio escalão anula o
            // escalão inteiro (o motor trava em 0 €): é sempre um engano.
            if ($limit !== null && $bracket['abate'] !== null && $bracket['abate'] > $limit * $bracket['rate'] / 100 + 0.005) {
                throw ValidationException::withMessages([
                    "imt_hpp_continente.$i.abate" => 'A parcela a abater é maior do que o imposto do escalão — o escalão ficaria sempre a 0 €.',
                ]);
            }

            $previousLimit = $limit ?? $previousLimit;
        }

        $imtAt = fn (array $b, float $value) => max(0.0, $value * $b['rate'] / 100 - ($b['abate'] ?? 0.0));

        for ($i = 0; $i < $last; $i++) {
            $limit = $brackets[$i]['limit'];
            if ($limit === null) {
                continue;
            }
            $next = $i + 1;
            $here = $imtAt($brackets[$i], $limit);
            $there = $imtAt($brackets[$next], $limit);

            // O IMT não pode DESCER quando o valor de aquisição sobe. Basta
            // olhar para as fronteiras: dentro de cada escalão a função é
            // crescente, e o salto perigoso é o do escalão i para o i+1 no
            // limite de i.
            if ($there + 0.005 < $here) {
                throw ValidationException::withMessages([
                    "imt_hpp_continente.$next.abate" => 'Com estes valores o IMT desceria quando o valor de aquisição sobe — reveja a taxa e a parcela a abater deste escalão.',
                ]);
            }

            // M-B — e também não pode SALTAR. Numa tabela de IMT real os
            // escalões marginais encaixam exatamente: no limite de cada
            // escalão, o imposto calculado por ele e pelo seguinte é o mesmo ao
            // cêntimo (é para isso que serve a parcela a abater). Só os
            // escalões de TAXA ÚNICA no topo — os que não têm parcela a abater
            // — saltam, e por isso ficam de fora desta regra.
            //
            // Sem esta guarda, a manutenção anual típica (mexer só nos limites,
            // deixando taxas e parcelas a abater como estavam) era aceite e
            // criava degraus de dezenas ou centenas de euros nas fronteiras:
            // dois compradores com um cêntimo de diferença no preço pagavam
            // impostos muito diferentes, e nada na página o denunciava.
            if ($brackets[$next]['abate'] !== null && abs($there - $here) > self::BOUNDARY_TOLERANCE) {
                throw ValidationException::withMessages([
                    "imt_hpp_continente.$next.abate" => sprintf(
                        'Na fronteira dos %s € o imposto salta de %s € para %s €. Numa tabela de IMT os escalões '
                        .'marginais encaixam ao cêntimo — o limite, a taxa e a parcela a abater andam sempre juntos: '
                        .'ao mudar um, acerte os outros (a parcela a abater deste escalão deve ser %s €), ou deixe '
                        .'este escalão sem parcela a abater se for mesmo de taxa única.',
                        number_format($limit, 2, ',', '.'),
                        number_format($here, 2, ',', '.'),
                        number_format($there, 2, ',', '.'),
                        number_format(round($limit * $brackets[$next]['rate'] / 100 - $here, 2), 2, ',', '.')
                    ),
                ]);
            }
        }
    }
}
