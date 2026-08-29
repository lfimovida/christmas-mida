<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CreditSimulatorSettingAudit;
use App\Services\CreditSimulatorService;
use App\Services\CreditSimulatorSettings;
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

        $current = (array) config('credit_simulator.imt_hpp_continente', []);

        $rows = array_map(function (float $value) use ($current, $brackets) {
            $before = CreditSimulatorService::imtWith($current, $value);
            $after = CreditSimulatorService::imtWith($brackets, $value);

            return [
                'acquisition_value' => $value,
                'before' => $before,
                'after' => $after,
                'delta' => round($after - $before, 2),
            ];
        }, self::PREVIEW_VALUES);

        return response()->json(['ok' => true, 'rows' => $rows]);
    }

    public function update(Request $request)
    {
        $validated = $request->validate(array_merge($this->bracketRules(), [
            'version' => 'nullable|string|max:128',

            'imt_confirmed' => 'required|boolean',
            'imt_confirmed_at' => 'nullable|date|before_or_equal:today|required_if:imt_confirmed,true',

            'selo.aquisicao_pct' => 'required|numeric|min:0|max:30',
            'selo.credito_pct_ate_5_anos' => 'required|numeric|min:0|max:30',
            'selo.credito_pct_5_ou_mais_anos' => 'required|numeric|min:0|max:30',

            'taeg_enabled' => 'required|boolean',
            'taeg_charges.seguro_vida' => 'required|boolean',
            'taeg_charges.custos_contratuais' => 'required|boolean',
            'taeg_charges.dpa' => 'required|boolean',
            'taeg_charges.imposto_selo_credito' => 'required|boolean',
            'taeg_charges.impostos_aquisicao' => 'required|boolean',
            'taeg_exemplo_representativo' => 'nullable|string|max:2000',

            'show_total_cost_public' => 'required|boolean',
            'simulador_publico_ativo' => 'required|boolean',
        ]), array_merge($this->bracketMessages(), [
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
        $newFingerprint = CreditSimulatorSettings::fingerprint($brackets, $selo);
        $valuesChanged = ! hash_equals(CreditSimulatorSettings::currentFingerprint(), $newFingerprint);

        $confirmed = (bool) $validated['imt_confirmed'];
        $confirmationRevoked = false;

        if ($valuesChanged && $confirmed && CreditSimulatorSettings::confirmationHolds()) {
            $confirmed = false;
            $confirmationRevoked = true;
        }

        $summary = $confirmationRevoked
            ? 'Tabela alterada — a confirmação da L&F foi removida.'
            : null;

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
        ], $request->user()?->id, $summary);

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
