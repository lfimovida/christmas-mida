<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Models\ProposalClientReport;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Fine\FineReportWriter;
use App\Services\Mida\Contracts\MidaProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100091 — Mida writes the FINE report from the GC-APPROVED simulation map.
 *
 * Behavioural guarantees (the AI call is faked, so we assert our own logic):
 *  - the AUDIT-ONLY recommendation metadata is the cheapest bank by RECURRING
 *    monthly cost, a one-off escritura cost never flips it (blocker 1), the
 *    map's despesas_totais is authoritative over the naive part-sum (blocker
 *    2), and it never crosses scenario boundaries (blocker 5);
 *  - calibration 28/08 (real GC reports in /root/Shared): the DRAFT never
 *    contains a recommendation/ranking — a model output recommending any bank
 *    is rejected — and the deterministic closing boilerplate (anexos,
 *    Multirriscos, "meras simulações", 30 dias) is always appended in PHP;
 *  - the transferência variant separates the «ATUAL» column, pre-computes the
 *    monthly saving in PHP, and closes with the process costs (certidão
 *    permanente / levantamento de hipoteca); missing data degrades by omission;
 *  - the generate endpoint writes ONLY ai_draft, never body, sends no mail, and
 *    records audit fields;
 *  - authorization is enforced and the feature flag gates the endpoint.
 */
class FineReportWriterTest extends TestCase
{
    use RefreshDatabase;

    private function fakeProvider(string $reply, ?\stdClass $captured = null): MidaProvider
    {
        $captured = $captured ?? new \stdClass();
        $captured->system = null;
        $captured->user = null;

        return new class($captured, $reply) implements MidaProvider {
            public function __construct(private \stdClass $captured, private string $reply)
            {
            }

            public function chat(array $messages, array $tools = []): array
            {
                foreach ($messages as $m) {
                    if (($m['role'] ?? null) === 'system') {
                        $this->captured->system = $m['content'];
                    }
                    if (($m['role'] ?? null) === 'user') {
                        $this->captured->user = $m['content'];
                    }
                }

                return [
                    'content' => $this->reply,
                    'tool_calls' => [],
                    'finish_reason' => 'stop',
                    'prompt_tokens' => 0,
                    'completion_tokens' => 0,
                    'total_tokens' => 0,
                ];
            }

            public function name(): string
            {
                return 'fake-model';
            }
        };
    }

    private function makeProposal(): Proposal
    {
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'stage'              => 'Documentos Aprovados',
            'priority'           => 'media',
        ]);
    }

    private function makeTransferProposal(): Proposal
    {
        $p = $this->makeProposal();
        FundingProposal::create([
            'proposal_id'       => $p->id,
            'requested_capital' => 250000,
            'financing_type'    => 'Transferência',
        ]);

        return $p;
    }

    private function bank(Proposal $p, array $attrs): FundingSimulationMap
    {
        return FundingSimulationMap::create(array_merge([
            'proposal_id'    => $p->id,
            'scenario_index' => 0,
        ], $attrs));
    }

    private function userWithRole(string $role): User
    {
        Role::findOrCreate($role, 'web');
        $u = User::factory()->create();
        $u->assignRole($role);
        return $u;
    }

    public function test_writer_recommends_cheapest_by_recurring_monthly_cost(): void
    {
        $p = $this->makeProposal();
        // despesas_totais is the recurring monthly total; CGD cheaper.
        $this->bank($p, ['bank_name' => 'CGD', 'loan_amount' => '150.000,00', 'prestacao' => '620,00', 'seguro_vida' => '25,00', 'multirriscos' => '15,00', 'despesas_totais' => '660,00', 'spread' => '0,90', 'euribor' => '3,20']);
        $this->bank($p, ['bank_name' => 'BPI', 'loan_amount' => '150.000,00', 'prestacao' => '700,00', 'seguro_vida' => '30,00', 'multirriscos' => '18,00', 'despesas_totais' => '748,00', 'spread' => '1,20', 'euribor' => '3,20']);

        $captured = new \stdClass();
        $writer = new FineReportWriter($this->fakeProvider('Resumo por banco.', $captured));
        $result = $writer->writeFor($p, 0);

        $this->assertSame('CGD', $result['recommendation']['bank_name']);
        // Map values reached the model; rate labelled TAN (not "Euribor + spread").
        $this->assertStringContainsString('CGD', $captured->user);
        $this->assertStringContainsString('TAN (taxa anual nominal do mapa)', $captured->user);
        $this->assertStringContainsString('Valor do empréstimo (deste banco)', $captured->user);
        $this->assertSame($writer->systemPrompt(), $captured->system);
        // Calibration 28/08: the recommendation is AUDIT METADATA only — the
        // draft itself never carries a recommendation.
        $this->assertStringNotContainsStringIgnoringCase('recomenda', $result['draft']);
    }

    public function test_despesas_totais_is_authoritative_over_the_naive_sum(): void
    {
        $p = $this->makeProposal();
        // If the naive part-sum were used, BPI (parts 500) would beat CGD (parts
        // 900). despesas_totais says the opposite — CGD 600 < BPI 650 — and MUST win.
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '860,00', 'seguro_vida' => '20,00', 'multirriscos' => '20,00', 'despesas_totais' => '600,00']);
        $this->bank($p, ['bank_name' => 'BPI', 'prestacao' => '470,00', 'seguro_vida' => '15,00', 'multirriscos' => '15,00', 'despesas_totais' => '650,00']);

        $writer = new FineReportWriter($this->fakeProvider('x'));
        $result = $writer->writeFor($p, 0);

        $this->assertSame('CGD', $result['recommendation']['bank_name']);
        $this->assertEqualsWithDelta(600.0, $result['recommendation']['monthly_total'], 0.001);
    }

    public function test_one_off_escritura_cost_never_flips_the_recommendation(): void
    {
        $p = $this->makeProposal();
        // No despesas_totais → fallback recurring sum. CGD monthly 680 (+ huge
        // one-off 5000 in outras_obrigacoes) vs BPI monthly 738. The one-off must
        // NOT be added — CGD stays the pick.
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '640,00', 'seguro_vida' => '25,00', 'multirriscos' => '15,00', 'outras_obrigacoes' => '5.000,00', 'custos_operacao' => '900,00']);
        $this->bank($p, ['bank_name' => 'BPI', 'prestacao' => '698,00', 'seguro_vida' => '25,00', 'multirriscos' => '15,00', 'outras_obrigacoes' => '0,00']);

        $writer = new FineReportWriter($this->fakeProvider('x'));
        $result = $writer->writeFor($p, 0);

        $this->assertSame('CGD', $result['recommendation']['bank_name']);
        $this->assertEqualsWithDelta(680.0, $result['recommendation']['monthly_total'], 0.001);
    }

    public function test_recommendation_never_crosses_scenario_boundaries(): void
    {
        $p = $this->makeProposal();
        // Scenario 0: CGD 700. Scenario 1: BPI 500 (globally cheaper). The report
        // for scenario 0 must recommend CGD, never the cheaper bank in scenario 1.
        $this->bank($p, ['scenario_index' => 0, 'scenario_name' => 'Taxa fixa', 'bank_name' => 'CGD', 'despesas_totais' => '700,00']);
        $this->bank($p, ['scenario_index' => 1, 'scenario_name' => 'Taxa variável', 'bank_name' => 'BPI', 'despesas_totais' => '500,00']);

        $writer = new FineReportWriter($this->fakeProvider('x'));

        $s0 = $writer->writeFor($p, 0);
        $this->assertSame('CGD', $s0['recommendation']['bank_name']);
        $this->assertSame(0, $s0['scenario_index']);

        $s1 = $writer->writeFor($p, 1);
        $this->assertSame('BPI', $s1['recommendation']['bank_name']);
        $this->assertSame(1, $s1['scenario_index']);
    }

    public function test_model_recommending_any_bank_is_rejected(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'despesas_totais' => '600,00']);
        $this->bank($p, ['bank_name' => 'BPI', 'despesas_totais' => '750,00']);

        // Calibration 28/08: the real reports never recommend a bank. A model
        // recommending the NON-cheapest bank is rejected…
        $writer = new FineReportWriter($this->fakeProvider('Recomendamos o BPI como melhor opção.'));
        try {
            $writer->writeFor($p, 0);
            $this->fail('a model-authored recommendation must be rejected');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('factual', $e->getMessage());
        }

        // …and so is one recommending the bank the audit rule would pick: NO
        // recommendation belongs in the draft, full stop.
        $writer = new FineReportWriter($this->fakeProvider('Aconselhamos a CGD, a opção mais vantajosa.'));
        $this->expectException(\RuntimeException::class);
        $writer->writeFor($p, 0);
    }

    /**
     * Review 28/08 (MED): the old check only rejected a recommendation KEYWORD
     * in the same sentence as a BANK NAME — ten recommendation phrasings walked
     * straight through ("a primeira proposta apresentada", "as melhores
     * condições", …). The check is now document-level: the calibrated draft
     * must NEVER contain recommendation phrasing at all, bank named or not.
     */
    public function test_recommendation_phrasing_is_rejected_document_wide_even_without_a_bank_name(): void
    {
        $bypasses = [
            'Sugiro que escolha a primeira proposta apresentada.',
            'Sugerimos avançar com esta simulação.',
            'A nossa sugestão recai sobre a segunda proposta.',
            'Recomendamos a proposta com a prestação mais baixa.',
            'Aconselhamos a avançar já com o processo.',
            'Caso opte pela primeira proposta, terá menores encargos.',
            'A primeira proposta apresenta as melhores condições.',
            'Esta é a opção mais vantajosa para si.',
            'É preferível a proposta mais económica.',
            'Seria a escolha ideal para o seu perfil.',
            'Apresentamos em primeiro lugar o banco com a prestação mais baixa.',
        ];

        foreach ($bypasses as $sentence) {
            $p = $this->makeProposal();
            $this->bank($p, ['bank_name' => 'CGD', 'despesas_totais' => '600,00']);
            $this->bank($p, ['bank_name' => 'BPI', 'despesas_totais' => '750,00']);

            $writer = new FineReportWriter($this->fakeProvider("Resumo factual.\n{$sentence}\nMais um parágrafo."));
            try {
                $writer->writeFor($p, 0);
                $this->fail("bypass sentence must be rejected: {$sentence}");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('factual', $e->getMessage(), $sentence);
            }
        }
    }

    /**
     * The flip side: the STRICTLY FACTUAL prose of the three real GC reports
     * (/root/Shared, calibration 28/08) must all pass the document-level check
     * — including the phrases nearest the keyword list ("para a sua melhor
     * análise", "prestação mensal de 951,59€", "poupança mensal de 99,92€",
     * "mais o SPREAD de 0,75%", "mais ou menos").
     */
    public function test_factual_real_report_prose_is_never_rejected(): void
    {
        $realBodies = [
            // GC 202 (transferência CGD).
            'Caros Clientes, no seguimento da sua solicitação, de simulação para transferência de CH, enviamos em anexo a FINE, que demonstra a análise efetuada pela CGD. '
            . 'Na CGD, na FINE com taxa fixa, na transferência do Montante 254.588,58€ simulou com um valor de 951,59€, com uma taxa mista, fixa durante 2 anos, de 2,80% e depois passa a taxa variável de 3,246%, com a Euribor a 6 meses, mais o SPRED de 0.65%. '
            . 'A referir que no Millennium BCP, tem taxa variável a 12 meses TAN 3.504%, ficou atualmente a pagar um valor de 1.051,51€. '
            . 'Em relação à prestação mensal, fica a poupar, passando de 1.051,51€ no Millennium BCP, para uma prestação de 951,59€ na CGD, que faz uma poupança mensal de 99.92€. '
            . 'Em relação ao Seguro de Vida Habitação, na Real Vida Seguros, ficaria 30.34€/mês. '
            . 'A nível da transferência do CH, a única despesa que vai ter com o processo é o pagamento da Certidão Permanente no valor de 15,00€ e o levantamento da hipoteca do outro banco, que tem um custo de mais ou menos 50,00€. '
            . 'Enviamos o presente e-mail para a sua melhor análise e aguardamos uma resposta da sua parte.',
            // GC 234 (aquisição CGD/STD/BPI).
            'Cara Cliente, no seguimento, da sua solicitação de simulação para o financiamento, enviamos as FINEs, que demonstram as análises efetuadas, pelo seguinte Banco: CGD, STD e BPI. '
            . 'Valor de Aquisição: 135.000€. O valor do montante de empréstimo simulado pelo Banco CGD - 135.000,00€, a mensalidade fica no valor de 488.60€, a simulação foi efetuada para 37 anos (444 Meses), com uma taxa mista, fixa durante 2 anos, de 2,8% e depois passa a taxa variável de 3,346% com a Euribor a 6 meses mais SPREAD de 0.75%. '
            . 'O valor a pagar mais ou menos, de Escritura é o seguinte: - Banco CGD: 915€ - Banco BPI: 1023.55€. '
            . 'O valor do Seguro de Vida junto da L&F para as simulações de todos os bancos fica a 7.22€/Mensal para os 135.000€ de emprestimo.',
            // GC LFS.08.001 (aquisição, três bancos + impostos).
            'Cara Cliente, no seguimento, da sua solicitação de simulação para o financiamento, enviamos as FINEs, que demonstram as análises efetuadas, pelo seguinte Banco: CGD, STD e BPI. '
            . 'Valor de Aquisição: 350.000€. O valor do montante de empréstimo simulado pelo Banco STD - 100.000,00€, a mensalidade fica no valor de 681€, a simulação foi efetuada para 15 anos (180 Meses), com uma taxa mista, fixa durante 2 anos, de 2,80% e depois passa a taxa variável de 3,446% com a Euribor a 6 meses mais SPREAD de 0.80%. '
            . 'Impostos sobre o valor de aquisição de 350.000€ e empréstimo de 110.000€. '
            . 'Em anexo seguem as FINEs das simulações todas, para que possa verificar todos os pormenores e, ainda, os valores necessários para a aquisição, que terá de proceder ao pagamento de emolumentos e os impostos queira sempre confirmar junto das entidades competentes.',
        ];

        foreach ($realBodies as $i => $body) {
            $p = $this->makeProposal();
            $this->bank($p, ['bank_name' => 'CGD', 'despesas_totais' => '600,00']);

            $writer = new FineReportWriter($this->fakeProvider($body));
            $result = $writer->writeFor($p, 0);

            $this->assertStringContainsString($body, $result['draft'], "real report body {$i} must pass");
        }
    }

    public function test_draft_never_carries_a_recommendation_and_always_gets_the_fixed_closing(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'despesas_totais' => '600,00']);
        $this->bank($p, ['bank_name' => 'BPI', 'despesas_totais' => '750,00']);

        $writer = new FineReportWriter($this->fakeProvider('Resumo factual por banco.'));
        $result = $writer->writeFor($p, 0);

        // No recommendation block, no ranking language.
        $this->assertStringNotContainsStringIgnoringCase('recomenda', $result['draft']);
        $this->assertStringNotContainsStringIgnoringCase('melhor banco', $result['draft']);

        // The deterministic aquisição closing (real-report boilerplate).
        $this->assertStringContainsString('Em anexo seguem as FINEs das simulações', $result['draft']);
        $this->assertStringContainsString('simulação do Seguro de Vida', $result['draft']);
        $this->assertStringContainsString('Seguro Multirriscos, será efetuado junto da Instituição', $result['draft']);
        $this->assertStringContainsString('meras simulações; para aprovação é necessário ter o imóvel', $result['draft']);
        $this->assertStringContainsString('validade de 30 dias', $result['draft']);
    }

    public function test_aquisicao_prompt_carries_the_calibrated_structure_data(): void
    {
        $p = $this->makeProposal();
        FundingProposal::create(['proposal_id' => $p->id, 'requested_capital' => 350000, 'financing_type' => 'Nova Aquisição']);
        $this->bank($p, [
            'bank_name'          => 'CGD',
            'valor_aquisicao'    => '350.000,00',
            'loan_amount'        => '110.000,00',
            'prestacao'          => '749,10',
            'duracao'            => '15 anos (180 meses)',
            'spread'             => '0,75',
            'estrutura_taxa'     => 'Mista: fixa 2 anos a 2,8%, depois variável Euribor 6M',
            'outras_obrigacoes'  => '915,00',
            'impostos_escritura' => '11.000,00',
            'despesas_totais'    => '835,00',
        ]);

        $captured = new \stdClass();
        $writer = new FineReportWriter($this->fakeProvider('ok', $captured));
        $writer->writeFor($p, 0);

        $this->assertStringContainsString('TIPO DE PROCESSO: Aquisição', $captured->user);
        $this->assertStringContainsString('Valor de aquisição: 350.000,00', $captured->user);
        $this->assertStringContainsString('Prazo / duração: 15 anos (180 meses)', $captured->user);
        $this->assertStringContainsString('Estrutura da taxa: Mista', $captured->user);
        $this->assertStringContainsString('Custos Contratuais (custo único, na escritura): 915,00', $captured->user);
        $this->assertStringContainsString('Impostos IMT + Imposto do Selo (sobre o valor de aquisição): 11.000,00', $captured->user);
        // No transferência chrome on an aquisição.
        $this->assertStringNotContainsString('SITUAÇÃO ATUAL', $captured->user);
        $this->assertStringNotContainsString('Poupança mensal', $captured->user);
    }

    public function test_missing_impostos_escritura_is_omitted_not_invented(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '700,00', 'despesas_totais' => '735,00']);

        $captured = new \stdClass();
        $writer = new FineReportWriter($this->fakeProvider('ok', $captured));
        $writer->writeFor($p, 0);

        $this->assertStringNotContainsString('IMT', $captured->user);
        $this->assertStringNotContainsString('Valor de aquisição:', $captured->user);
    }

    public function test_transferencia_separates_the_atual_column_and_precomputes_the_saving(): void
    {
        $p = $this->makeTransferProposal();
        // The client's current loan — deliberately the "cheapest" row, to prove
        // it can never win the audit recommendation nor pose as a bank.
        $this->bank($p, ['bank_name' => 'ATUAL', 'prestacao' => '1.051,51', 'despesas_totais' => '500,00', 'euribor' => '3,504']);
        $this->bank($p, ['bank_name' => 'CGD', 'loan_amount' => '254.588,58', 'prestacao' => '951,59', 'duracao' => '35 anos (420 meses)', 'spread' => '0,65', 'despesas_totais' => '981,93']);

        $captured = new \stdClass();
        $writer = new FineReportWriter($this->fakeProvider('Resumo da transferência.', $captured));
        $result = $writer->writeFor($p, 0);

        // Prompt: transfer variant, ATUAL is the baseline — not a proposed bank.
        $this->assertStringContainsString('TIPO DE PROCESSO: Transferência', $captured->user);
        $this->assertStringContainsString('SITUAÇÃO ATUAL DO CLIENTE', $captured->user);
        $this->assertStringNotContainsString('- Banco: ATUAL', $captured->user);
        // The monthly saving is PRE-COMPUTED in PHP (1.051,51 − 951,59 = 99,92),
        // and every money value carries the PT thousands separator so the model
        // sees ONE format ("1.051,51€", matching the hand-typed map cells).
        $this->assertStringContainsString('Poupança mensal face à prestação atual (calculada pelo sistema): 99,92€ (de 1.051,51€ para 951,59€)', $captured->user);
        // Aquisição-only rows stay out of a transferência prompt.
        $this->assertStringNotContainsString('Valor de aquisição', $captured->user);
        $this->assertStringNotContainsString('IMT', $captured->user);

        // Audit metadata: ATUAL (cheapest despesas) must NOT be "recommended".
        $this->assertSame('CGD', $result['recommendation']['bank_name']);

        // Closing: the transferência process costs + boilerplate, and none of
        // the aquisição-only lines.
        $this->assertStringContainsString('Certidão Permanente, no valor de 15,00€', $result['draft']);
        $this->assertStringContainsString('levantamento da hipoteca junto do banco atual, com um custo aproximado de 50,00€', $result['draft']);
        $this->assertStringContainsString('Em anexo segue a FINE com a simulação', $result['draft']);
        $this->assertStringContainsString('meras simulações', $result['draft']);
        $this->assertStringContainsString('validade de 30 dias', $result['draft']);
        $this->assertStringNotContainsString('necessário ter o imóvel', $result['draft']);
        $this->assertStringNotContainsString('valores necessários para a aquisição', $result['draft']);
    }

    /**
     * Review 28/08 (MED): a GC renames the baseline column to note which bank
     * holds the current loan ("BCP ATUAL") — BankNameMatcher canonicalizes
     * that to the BCP bank, which turned the client's CURRENT loan into a
     * competing offer and lost the savings baseline. Any header containing the
     * token "atual" is the baseline.
     */
    public function test_renamed_atual_column_is_still_the_current_loan_baseline(): void
    {
        $p = $this->makeTransferProposal();
        $this->bank($p, ['bank_name' => 'BCP ATUAL', 'prestacao' => '1.051,51', 'despesas_totais' => '500,00', 'euribor' => '3,504']);
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '951,59', 'despesas_totais' => '981,93']);

        $captured = new \stdClass();
        $writer = new FineReportWriter($this->fakeProvider('Resumo da transferência.', $captured));
        $result = $writer->writeFor($p, 0);

        // Baseline, not an offer: it feeds the SITUAÇÃO ATUAL block and the
        // pre-computed saving, and never appears as a proposed bank.
        $this->assertStringContainsString('SITUAÇÃO ATUAL DO CLIENTE', $captured->user);
        $this->assertStringNotContainsString('- Banco: BCP ATUAL', $captured->user);
        $this->assertStringContainsString('Poupança mensal face à prestação atual (calculada pelo sistema): 99,92€ (de 1.051,51€ para 951,59€)', $captured->user);

        // Excluded from the audit metric even though it is the cheapest row.
        $this->assertSame('CGD', $result['recommendation']['bank_name']);
    }

    public function test_transferencia_without_current_prestacao_omits_the_saving(): void
    {
        $p = $this->makeTransferProposal();
        $this->bank($p, ['bank_name' => 'ATUAL', 'euribor' => '3,504']); // no prestação
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '951,59', 'despesas_totais' => '981,93']);

        $captured = new \stdClass();
        $writer = new FineReportWriter($this->fakeProvider('ok', $captured));
        $writer->writeFor($p, 0);

        // Degrade by omission: no saving line, no invented arithmetic.
        $this->assertStringNotContainsString('Poupança mensal', $captured->user);
    }

    public function test_transferencia_with_only_the_atual_column_is_rejected(): void
    {
        $p = $this->makeTransferProposal();
        $this->bank($p, ['bank_name' => 'ATUAL', 'prestacao' => '1.051,51']);

        $writer = new FineReportWriter($this->fakeProvider('unused'));

        $this->expectException(\RuntimeException::class);
        $writer->writeFor($p, 0);
    }

    public function test_row_340_never_claims_the_fines_life_insurance_is_ours_without_provenance(): void
    {
        // On main the provenance column is absent, so the seguro line must be
        // labelled unconfirmed — never "nosso — Real Vida".
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'seguro_vida' => '25,00', 'despesas_totais' => '600,00']);

        $captured = new \stdClass();
        $writer = new FineReportWriter($this->fakeProvider('x', $captured));
        $writer->writeFor($p, 0);

        $this->assertStringContainsString('proveniência não confirmada', $captured->user);
        $this->assertStringNotContainsString('nosso — Real Vida', $captured->user);
    }

    public function test_writer_throws_when_map_is_empty(): void
    {
        $p = $this->makeProposal();
        $writer = new FineReportWriter($this->fakeProvider('unused'));

        $this->expectException(\RuntimeException::class);
        $writer->writeFor($p, null);
    }

    public function test_endpoint_writes_ai_draft_never_touches_body_and_records_audit(): void
    {
        config(['services.fine.enabled' => true]);
        Mail::fake();

        $gc = $this->userWithRole('CreditTeamManager');
        $p = $this->makeProposal();
        // The GC must be within the process scope (same guard as saveClientReport).
        $p->forceFill(['credit_manager_id' => $gc->id])->save();
        $this->bank($p, ['bank_name' => 'CGD', 'despesas_totais' => '600,00']);

        ProposalClientReport::create([
            'proposal_id' => $p->id,
            'body'        => 'Texto escrito à mão pela GC.',
            'status'      => 'draft',
        ]);

        $this->app->instance(MidaProvider::class, $this->fakeProvider('Rascunho da Mida.'));

        $res = $this->actingAs($gc)->postJson(route('process.client-report.ai-draft', ['id' => $p->id]), ['scenario_index' => 0]);

        $res->assertOk()->assertJson(['success' => true]);

        $report = ProposalClientReport::where('proposal_id', $p->id)->first();
        $this->assertStringContainsString('Rascunho da Mida.', $report->ai_draft); // written
        $this->assertSame('Texto escrito à mão pela GC.', $report->body);          // NEVER overwritten
        $this->assertSame('draft', $report->status);                               // not "sent"
        $this->assertSame($gc->id, $report->updated_by);                           // audit
        $this->assertSame('fake-model', $report->ai_draft_model);                  // audit
        $this->assertSame('CGD', $report->ai_draft_recommendation['bank_name']);   // audit
        $this->assertNotNull($report->ai_draft_generated_at);

        // Draft generation sends nothing — the "Enviar" gate is untouched.
        Mail::assertNothingSent();
    }

    public function test_endpoint_creates_a_report_row_when_none_exists(): void
    {
        config(['services.fine.enabled' => true]);

        $gc = $this->userWithRole('CEO');
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'despesas_totais' => '600,00']);

        $this->assertDatabaseMissing('proposal_client_reports', ['proposal_id' => $p->id]);

        $this->app->instance(MidaProvider::class, $this->fakeProvider('Rascunho novo.'));

        $this->actingAs($gc)
            ->postJson(route('process.client-report.ai-draft', ['id' => $p->id]), ['scenario_index' => 0])
            ->assertOk();

        $report = ProposalClientReport::where('proposal_id', $p->id)->first();
        $this->assertNotNull($report);
        $this->assertStringContainsString('Rascunho novo.', $report->ai_draft);
        $this->assertTrue(in_array($report->body, [null, ''], true)); // no body invented
        $this->assertSame('draft', $report->status);
    }

    public function test_endpoint_authorization_matrix(): void
    {
        config(['services.fine.enabled' => true]);
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'despesas_totais' => '600,00']);
        $this->app->instance(MidaProvider::class, $this->fakeProvider('ok'));

        // A Consultant passes checkAccess but is not a bank manager → 403.
        $consultant = $this->userWithRole('Consultant');
        $this->actingAs($consultant)
            ->postJson(route('process.client-report.ai-draft', ['id' => $p->id]), ['scenario_index' => 0])
            ->assertForbidden();

        // An UNRELATED CreditTeamManager — not the credit_manager, not the
        // creator, not assigned — passes the role gate but must be stopped by
        // the per-process scope guard (same as saveClientReport). Review 28/08
        // blocker: without assertBankManagerProcessScope any GC could generate
        // (and read back) the AI draft of any process in the system.
        $unrelatedGc = $this->userWithRole('CreditTeamManager');
        $this->actingAs($unrelatedGc)
            ->postJson(route('process.client-report.ai-draft', ['id' => $p->id]), ['scenario_index' => 0])
            ->assertForbidden();

        // The GC the process is assigned to IS allowed.
        $assignedGc = $this->userWithRole('CreditTeamManager');
        $p->forceFill(['credit_manager_id' => $assignedGc->id])->save();
        $this->actingAs($assignedGc)
            ->postJson(route('process.client-report.ai-draft', ['id' => $p->id]), ['scenario_index' => 0])
            ->assertOk();

        // CEO is allowed on any process.
        $ceo = $this->userWithRole('CEO');
        $this->actingAs($ceo)
            ->postJson(route('process.client-report.ai-draft', ['id' => $p->id]), ['scenario_index' => 0])
            ->assertOk();
    }

    public function test_endpoint_is_404_when_feature_flag_off(): void
    {
        config(['services.fine.enabled' => false]);

        $gc = $this->userWithRole('CreditTeamManager');
        $p = $this->makeProposal();
        $this->app->instance(MidaProvider::class, $this->fakeProvider('unused'));

        $this->actingAs($gc)
            ->postJson(route('process.client-report.ai-draft', ['id' => $p->id]), ['scenario_index' => 0])
            ->assertNotFound();
    }
}
