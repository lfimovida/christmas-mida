<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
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
 * representativo, que encargos entram) e a vista "Custo total da operação" na
 * página pública.
 *
 * O que NÃO é editável: a TAEG em si — é calculada
 * (CreditSimulatorService::taeg()), nunca escrita à mão.
 */
class CreditSimulatorSettingsController extends Controller
{
    public function index()
    {
        return Inertia::render('Admin/CreditSimulatorSettings', [
            'settings' => CreditSimulatorSettings::all(),
            'defaults' => CreditSimulatorSettings::defaults(),
            'meta' => CreditSimulatorSettings::meta(),
        ]);
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'imt_hpp_continente' => 'required|array|min:1|max:20',
            'imt_hpp_continente.*.limit' => 'nullable|numeric|min:0|max:999999999',
            // Teto de sanidade: nenhuma taxa marginal de IMT chega perto de 30 %.
            'imt_hpp_continente.*.rate' => 'required|numeric|min:0|max:30',
            'imt_hpp_continente.*.abate' => 'nullable|numeric|min:0|max:999999999',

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
        ], [
            'imt_hpp_continente.required' => 'A tabela de IMT não pode ficar vazia.',
            'imt_hpp_continente.*.rate.required' => 'Cada escalão precisa de uma taxa.',
            'imt_hpp_continente.*.rate.max' => 'Uma taxa de IMT acima de 30% é seguramente um engano.',
            'imt_confirmed_at.required_if' => 'Indique a data em que a L&F confirmou a tabela.',
            'imt_confirmed_at.before_or_equal' => 'A data de confirmação não pode ser no futuro.',
            'selo.aquisicao_pct.required' => 'A taxa de Imposto do Selo da aquisição é obrigatória.',
            'selo.credito_pct_ate_5_anos.required' => 'A taxa de Selo para prazos inferiores a 5 anos é obrigatória.',
            'selo.credito_pct_5_ou_mais_anos.required' => 'A taxa de Selo para prazos de 5 ou mais anos é obrigatória.',
            'taeg_exemplo_representativo.max' => 'O exemplo representativo não pode ter mais de 2000 caracteres.',
        ]);

        $brackets = $this->normalisedBrackets($validated['imt_hpp_continente']);
        $this->assertBracketsAreSane($brackets);

        $confirmed = (bool) $validated['imt_confirmed'];

        CreditSimulatorSettings::put([
            'imt_hpp_continente' => $brackets,
            'imt_confirmed' => $confirmed,
            // Desconfirmar limpa a data: um "confirmada em" pendurado numa
            // tabela por confirmar seria pior do que não ter data nenhuma.
            'imt_confirmed_at' => $confirmed ? ($validated['imt_confirmed_at'] ?? null) : null,
            'selo' => [
                'aquisicao_pct' => (float) $validated['selo']['aquisicao_pct'],
                'credito_pct_ate_5_anos' => (float) $validated['selo']['credito_pct_ate_5_anos'],
                'credito_pct_5_ou_mais_anos' => (float) $validated['selo']['credito_pct_5_ou_mais_anos'],
            ],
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
        ], $request->user()?->id);

        return redirect()->back()->with('success', 'Valores do simulador de crédito atualizados com sucesso.');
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

        // O IMT não pode DESCER quando o valor de aquisição sobe. Basta olhar
        // para as fronteiras: dentro de cada escalão a função é crescente, e o
        // salto perigoso é o do escalão i para o i+1 no limite de i.
        $imtAt = fn (array $b, float $value) => max(0.0, $value * $b['rate'] / 100 - ($b['abate'] ?? 0.0));
        for ($i = 0; $i < $last; $i++) {
            $limit = $brackets[$i]['limit'];
            if ($limit === null) {
                continue;
            }
            if ($imtAt($brackets[$i + 1], $limit) + 0.005 < $imtAt($brackets[$i], $limit)) {
                $next = $i + 1;
                throw ValidationException::withMessages([
                    "imt_hpp_continente.$next.abate" => 'Com estes valores o IMT desceria quando o valor de aquisição sobe — reveja a taxa e a parcela a abater deste escalão.',
                ]);
            }
        }
    }
}
