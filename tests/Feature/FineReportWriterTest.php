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

    /**
     * The writer must REJECT the draft, with a message containing $needle.
     * Checked outside the try: `fail()` inside it throws an
     * AssertionFailedError — a RuntimeException — which the catch would swallow,
     * and a fail text quoting the draft would then satisfy the needle.
     */
    private function assertDraftRejected(callable $makeMap, string $draft, string $needle): void
    {
        $message = null;
        try {
            (new FineReportWriter($this->fakeProvider($draft)))->writeFor($makeMap(), 0);
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
        }

        $this->assertNotNull($message, "o rascunho tem de ser rejeitado: {$draft}");
        $this->assertStringContainsString($needle, $message, $draft);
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
        $this->bank($p, ['scenario_index' => 0, 'scenario_name' => 'Taxa fixa', 'bank_name' => 'CGD', 'prestacao' => '700,00', 'despesas_totais' => '700,00']);
        $this->bank($p, ['scenario_index' => 1, 'scenario_name' => 'Taxa variável', 'bank_name' => 'BPI', 'prestacao' => '500,00', 'despesas_totais' => '500,00']);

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
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '600,00', 'despesas_totais' => '600,00']);
        $this->bank($p, ['bank_name' => 'BPI', 'prestacao' => '750,00', 'despesas_totais' => '750,00']);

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
            $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '600,00', 'despesas_totais' => '600,00']);
            $this->bank($p, ['bank_name' => 'BPI', 'prestacao' => '750,00', 'despesas_totais' => '750,00']);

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
     * "mais o SPREAD de 0,75%", "mais ou menos"). Each body's map carries the
     * €-amounts the prose quotes (in the GCs' own mixed formats), so this also
     * proves the numeric-provenance guard accepts a faithful draft.
     */
    public function test_factual_real_report_prose_is_never_rejected(): void
    {
        $realBodies = [
            // GC 202 (transferência CGD).
            'Caros Clientes, no seguimento da sua solicitação, de simulação para transferência de CH, enviamos em anexo a FINE, que demonstra a análise efetuada pela CGD. '
            . 'Na CGD, na FINE com taxa fixa, na transferência do Montante 254.588,58€ simulou com um valor de 951,59€, com uma taxa mista, fixa durante 2 anos, de 2,80% e depois passa a taxa variável de 3,246%, com a Euribor a 6 meses, mais o SPRED de 0.65%. '
            . 'A referir que no Millennium BCP, tem taxa variável a 12 meses TAN 3.504%, ficou atualmente a pagar um valor de 1.051,51€. '
            // Revisão M-5: o original dizia «fica a poupar… uma poupança mensal
            // de 99.92€» — a palavra que a decisão da T1 proíbe (a diferença não
            // inclui os seguros atuais) e que a guarda passou a rejeitar.
            . 'Em relação à prestação mensal, passa de 1.051,51€ no Millennium BCP para uma prestação de 951,59€ na CGD, uma prestação inferior em 99.92€. '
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

        // Per-body map fixtures whose cells carry every €-amount the prose
        // quotes (15,00€/50,00€ are the transfer process costs, allowed in the
        // transfer sentence about them — revisão C-1). Body 0 is the transferência: ATUAL 1.051,51 vs CGD
        // 951,59 makes the system-computed saving exactly the quoted 99,92€.
        $fixtures = [
            0 => function () {
                $p = $this->makeTransferProposal();
                $this->bank($p, ['bank_name' => 'ATUAL', 'prestacao' => '1.051,51', 'euribor' => '3,504']);
                // LF-100211 (O3): a guarda passou a ver % e anos — o mapa traz as
                // taxas e o período fixo que a prosa real cita.
                $this->bank($p, ['bank_name' => 'CGD', 'loan_amount' => '254.588,58', 'prestacao' => '951,59', 'seguro_vida' => '30,34', 'despesas_totais' => '981,93', 'spread' => '0,65', 'estrutura_taxa' => 'Fixa 24 meses a 2,80%, depois 3,246% (Euribor a 6 meses + spread 0,65%)']);
                return $p;
            },
            1 => function () {
                $p = $this->makeProposal();
                $this->bank($p, ['bank_name' => 'CGD', 'valor_aquisicao' => '135.000,00', 'loan_amount' => '135.000,00', 'prestacao' => '488,60', 'duracao' => '37 anos (444 meses)', 'spread' => '0,75', 'estrutura_taxa' => 'Fixa 24 meses a 2,8%, depois 3,346% (Euribor a 6 meses + spread 0,75%)', 'seguro_vida' => '7,22', 'outras_obrigacoes' => '915,00', 'despesas_totais' => '600,00']);
                $this->bank($p, ['bank_name' => 'BPI', 'outras_obrigacoes' => '1.023,55', 'despesas_totais' => '650,00']);
                return $p;
            },
            2 => function () {
                $p = $this->makeProposal();
                $this->bank($p, ['bank_name' => 'STD', 'valor_aquisicao' => '350.000,00', 'loan_amount' => '100.000,00', 'prestacao' => '681,00', 'duracao' => '15 anos (180 meses)', 'spread' => '0,80', 'estrutura_taxa' => 'Fixa 24 meses a 2,80%, depois 3,446% (Euribor a 6 meses + spread 0,80%)', 'impostos_escritura' => '110.000,00', 'despesas_totais' => '700,00']);
                return $p;
            },
        ];

        foreach ($realBodies as $i => $body) {
            $p = $fixtures[$i]();

            $writer = new FineReportWriter($this->fakeProvider($body));
            $result = $writer->writeFor($p, 0);

            $this->assertStringContainsString($body, $result['draft'], "real report body {$i} must pass");
        }
    }

    public function test_draft_never_carries_a_recommendation_and_always_gets_the_fixed_closing(): void
    {
        $p = $this->makeProposal();
        // O seguro calculado pelo NOSSO simulador é o que faz o fecho prometer
        // a simulação do Seguro de Vida em anexo (LF-1099).
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '570,00', 'despesas_totais' => '600,00', 'seguro_vida' => '30,34', 'seguro_vida_fonte' => 'simulador_lf']);
        $this->bank($p, ['bank_name' => 'BPI', 'prestacao' => '750,00', 'despesas_totais' => '750,00']);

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

    /**
     * LF-1099 — o fecho só promete "a simulação do Seguro de Vida" em anexo
     * quando o cenário tem pelo menos um seguro calculado pelo NOSSO simulador
     * (o mesmo sinal que faz o envio anexar o PDF). Prometer um anexo que não
     * existe é pior do que omiti-lo.
     */
    public function test_the_insurance_attachment_sentence_is_gated_on_our_simulated_insurance(): void
    {
        // Sem seguro nosso: a frase não entra (o resto do fecho mantém-se).
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '600,00', 'despesas_totais' => '600,00']);
        $result = (new FineReportWriter($this->fakeProvider('Resumo factual.')))->writeFor($p, 0);
        $this->assertStringNotContainsString('simulação do Seguro de Vida', $result['draft']);
        $this->assertStringContainsString('validade de 30 dias', $result['draft']);

        // Um seguro com valor mas SEM proveniência do nosso simulador (valor à
        // mão / legado) também não promete o anexo.
        $p2 = $this->makeProposal();
        $this->bank($p2, ['bank_name' => 'CGD', 'prestacao' => '570,00', 'despesas_totais' => '600,00', 'seguro_vida' => '25,00']);
        $result2 = (new FineReportWriter($this->fakeProvider('Resumo factual.')))->writeFor($p2, 0);
        $this->assertStringNotContainsString('simulação do Seguro de Vida', $result2['draft']);

        // Com o nosso simulador: a frase entra.
        $p3 = $this->makeProposal();
        $this->bank($p3, ['bank_name' => 'CGD', 'prestacao' => '570,00', 'despesas_totais' => '600,00', 'seguro_vida' => '25,00', 'seguro_vida_fonte' => 'simulador_lf']);
        $result3 = (new FineReportWriter($this->fakeProvider('Resumo factual.')))->writeFor($p3, 0);
        $this->assertStringContainsString('Enviamos, ainda, em anexo a simulação do Seguro de Vida, que será efetuado connosco.', $result3['draft']);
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
        $this->assertStringContainsString('Impostos IMT + Imposto do Selo (sobre o valor de aquisição — NÃO incluídos no valor de Escritura acima): 11.000,00', $captured->user);
        // No transferência chrome on an aquisição.
        $this->assertStringNotContainsString('SITUAÇÃO ATUAL', $captured->user);
        $this->assertStringNotContainsString('Diferença de prestação', $captured->user);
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

    /**
     * Staging 28/08, proposal 131 (the real regression): the CGD row had
     * loan_amount NULL, prestacao NULL and the monthly INSTALMENT (495.09€)
     * misfiled in the legacy `mensalidade` column (projected as valor_credito),
     * while four sibling rows carried the LOAN AMOUNT (140000.00) in that same
     * column. The generated draft then said "O montante de empréstimo simulado
     * pelo Banco CGD é de 495,09€" — the instalment relabelled as the loan.
     *
     * Guarantees now: the ambiguous valor_credito cell is NEVER forwarded to
     * the model under any label; a missing montante is an explicit "(em falta)"
     * line; and a draft echoing the misfiled value is rejected by the
     * numeric-provenance guard.
     */
    public function test_legacy_valor_credito_cell_is_never_forwarded_and_missing_montante_is_explicit(): void
    {
        $p = $this->makeProposal();
        // Verbatim proposal-131 CGD row (mensalidade = the misfiled instalment).
        $this->bank($p, ['bank_name' => 'CGD', 'mensalidade' => '495.09€', 'duracao' => '37 anos', 'seguro_vida' => '9.43€', 'multirriscos' => '9.44€', 'custos_operacao' => '915€']);
        // …and a sibling row where the SAME column holds the loan amount.
        $this->bank($p, ['bank_name' => 'BPI', 'prestacao' => '500,00', 'mensalidade' => '140000.00']);

        $captured = new \stdClass();
        $writer = new FineReportWriter($this->fakeProvider('Resumo sem montantes.', $captured));
        $writer->writeFor($p, 0);

        // Revisão R-5: a linha do BPI TEM de ir para o modelo — sem ela o
        // «140000 não é enviado» abaixo passava sem provar nada.
        $this->assertStringContainsString('- Banco: BPI', $captured->user);

        // The ambiguous legacy cell reaches the model under NO label at all.
        $this->assertStringNotContainsString('495', $captured->user);
        $this->assertStringNotContainsString('140000', $captured->user);
        $this->assertStringNotContainsString('Valor do crédito', $captured->user);
        // The missing formula fields are spelled out, not silently skipped.
        $this->assertStringContainsString('Valor do empréstimo (deste banco): ' . FineReportWriter::EM_FALTA, $captured->user);
        $this->assertStringContainsString('Prestação mensal (valor atual do mapa): ' . FineReportWriter::EM_FALTA, $captured->user);
        // Present fields keep their own labels (9.43 is the REAL seguro cell —
        // never invented; its provenance is unconfirmed on this map).
        $this->assertStringContainsString('Prazo / duração: 37 anos', $captured->user);
        $this->assertStringContainsString('proveniência não confirmada, mensal): 9.43€', $captured->user);

        // And the exact staging draft is now rejected: 495,09€ was never sent.
        $writer = new FineReportWriter($this->fakeProvider(
            'O montante de empréstimo simulado pelo Banco CGD é de 495,09€, com uma prestação mensal, pelo prazo de 37 anos.'
        ));
        try {
            $writer->writeFor($p, 0);
            $this->fail('the misfiled instalment relabelled as montante must be rejected');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('495,09€', $e->getMessage());
            $this->assertStringContainsString('não consta do cenário aprovado', $e->getMessage());
        }
    }

    /**
     * Task case (1): loan_amount missing + a value in the legacy mensalidade
     * column + prestacao present → the montante line is "(em falta)" while the
     * prestação keeps its own label and value, and a draft quoting the
     * prestação under its own label passes both guards.
     */
    public function test_missing_loan_amount_keeps_prestacao_correctly_labelled(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'mensalidade' => '140000.00', 'prestacao' => '495,09', 'duracao' => '37 anos', 'despesas_totais' => '510,00']);

        $captured = new \stdClass();
        $writer = new FineReportWriter($this->fakeProvider(
            'O Banco CGD simulou uma prestação mensal de 495,09€, pelo prazo de 37 anos.',
            $captured
        ));
        $result = $writer->writeFor($p, 0);

        $this->assertStringContainsString('Valor do empréstimo (deste banco): ' . FineReportWriter::EM_FALTA, $captured->user);
        $this->assertStringContainsString('Prestação mensal (valor atual do mapa): 495,09', $captured->user);
        $this->assertStringNotContainsString('140000', $captured->user);
        // The correctly-labelled prestação value is provenance-approved.
        $this->assertStringContainsString('prestação mensal de 495,09€', $result['draft']);
    }

    /**
     * Task case (2): the numeric-provenance guard rejects any €-amount absent
     * from the inputs, while every reformatting of a REAL input value passes.
     */
    public function test_numeric_provenance_guard_rejects_amounts_absent_from_the_inputs(): void
    {
        $makeMap = function (): Proposal {
            $p = $this->makeProposal();
            $this->bank($p, ['bank_name' => 'CGD', 'loan_amount' => '140000.00', 'prestacao' => '600,00', 'despesas_totais' => '635,00']);
            return $p;
        };

        // Reformatted real values pass (140000.00 → "140.000,00€"/"140.000€").
        $writer = new FineReportWriter($this->fakeProvider(
            'O montante de empréstimo simulado pelo Banco CGD é de 140.000,00€ (ou seja, 140.000€), com uma prestação mensal de 600€.'
        ));
        $result = $writer->writeFor($makeMap(), 0);
        $this->assertStringContainsString('140.000,00€', $result['draft']);

        // An amount that exists nowhere in the inputs is rejected on the same
        // RuntimeException path the recommendation guard uses (422 upstream).
        $writer = new FineReportWriter($this->fakeProvider(
            'O seguro de vida fica em 9,43€/mês.'
        ));
        try {
            $writer->writeFor($makeMap(), 0);
            $this->fail('an invented €-amount must be rejected');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('9,43€', $e->getMessage());
        }
    }

    /**
     * LF-100211 (O3) — sondas offline de 10/09: «€ 999,99», «999,99 euros» e
     * «999,99 EUR» passavam (a guarda só via «dígitos€»), uma TAN ou um prazo
     * inventados nem eram vistos, e «350 000 €» (milhares com espaço) era
     * rejeitado sem razão.
     */
    public function test_numeric_provenance_guard_reads_euro_words_space_thousands_rates_and_years(): void
    {
        $makeMap = function (): Proposal {
            $p = $this->makeProposal();
            $this->bank($p, ['bank_name' => 'CGD', 'valor_aquisicao' => '350.000,00', 'loan_amount' => '200.000,00', 'prestacao' => '951,59', 'duracao' => '30', 'spread' => '0,75', 'euribor' => '2,955', 'estrutura_taxa' => 'Fixa 24 meses a 2,8%, depois Euribor a 6 meses + spread 0,75%', 'despesas_totais' => '981,93']);
            return $p;
        };

        $faithful = 'Valor de Aquisição: 350 000 €. O montante de empréstimo simulado pelo Banco CGD é de EUR 200.000,00, '
            . 'com uma prestação mensal de 951,59 euros (€ 951,59), pelo prazo de 30 anos, com uma TAN de 2,955% e uma taxa mista, '
            . 'fixa durante 2 anos a 2,8%, passando depois a taxa variável indexada à Euribor a 6 meses com um spread de 0,75 %.';
        $result = (new FineReportWriter($this->fakeProvider($faithful)))->writeFor($makeMap(), 0);
        $this->assertStringContainsString('350 000 €', $result['draft']);

        $invented = [
            'prestação de € 999,99.' => '999,99€',
            'prestação de 999,99 euros.' => '999,99€',
            'prestação de 999,99 EUR.' => '999,99€',
            'com uma TAN de 3,10%.' => '3,10%',
            'pelo prazo de 35 anos.' => '35 anos',
        ];
        // Revisão P-6: com fail() dentro do try, um rascunho aceite só era
        // apanhado pela asserção de «rejeitado» — assertDraftRejected exige a
        // rejeição fora do try.
        foreach ($invented as $draft => $quoted) {
            $this->assertDraftRejected($makeMap, $draft, $quoted);
        }
    }

    /** LF-100211 (S2): um rascunho cortado pelo limite de resposta não passa como bom. */
    public function test_a_draft_cut_by_the_output_limit_is_rejected(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '951,59', 'despesas_totais' => '981,93']);

        $provider = new class implements MidaProvider {
            public function chat(array $messages, array $tools = []): array
            {
                return ['content' => 'O montante de empréstimo simulado pelo Banco CGD tem uma prestação mensal de', 'tool_calls' => [], 'finish_reason' => 'length', 'prompt_tokens' => 1, 'completion_tokens' => 2048, 'total_tokens' => 2049];
            }

            public function name(): string
            {
                return 'fake';
            }
        };

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cortado antes do fim');

        (new FineReportWriter($provider))->writeFor($p, 0);
    }

    /**
     * LF-1126 (Francisco 28/08, real map): the CGD column held Custos
     * Contratuais 202,80€ and DPA 915,00€; asked for ONE per-bank escritura
     * number, the model wrote their sum (1.117,80€) and assertNumericProvenance
     * rejected it — on EVERY regeneration, wedging the GC. The per-column
     * subtotal is now pre-computed in PHP and sent as its own labelled line,
     * so the very draft that used to be rejected passes the guard.
     */
    public function test_lf1126_escritura_subtotal_is_precomputed_and_the_1117_80_draft_passes(): void
    {
        $makeMap = function (): Proposal {
            $p = $this->makeProposal();
            // Francisco's real CGD column (28/08 screenshots / dev proposal 233).
            $this->bank($p, [
                'bank_name'          => 'CGD',
                'valor_aquisicao'    => '260000,00€',
                'loan_amount'        => '200000,00€',
                'prestacao'          => '859,41€',
                'duracao'            => '28',
                'outras_obrigacoes'  => '202,80€',
                'custos_operacao'    => '915,00€',
                'impostos_escritura' => '10822,02€',
                'spread'             => '0,75%',
                'euribor'            => '2,8%',
                'despesas_totais'    => '873,45€',
            ]);
            return $p;
        };

        // The prompt carries the system-computed subtotal under its own label.
        $captured = new \stdClass();
        $writer = new FineReportWriter($this->fakeProvider('ok', $captured));
        $writer->writeFor($makeMap(), 0);
        $this->assertStringContainsString(
            FineReportWriter::ESCRITURA_TOTAL_LABEL . ': 1.117,80€',
            $captured->user
        );

        // The exact draft that used to loop 422s now passes the guard.
        $writer = new FineReportWriter($this->fakeProvider(
            'O valor aproximado a pagar de Escritura é o seguinte: - Banco CGD: 1.117,80€.'
        ));
        $result = $writer->writeFor($makeMap(), 0);
        $this->assertStringContainsString('1.117,80€', $result['draft']);
    }

    /** LF-1126: subtotal degrades per column and never fabricates a 0,00€. */
    public function test_lf1126_escritura_subtotal_single_component_and_absence(): void
    {
        // Only the DPA cell → the subtotal IS the DPA (the GC 234 real report
        // quotes exactly this shape: "- Banco CGD: 915€").
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'custos_operacao' => '915,00€', 'despesas_totais' => '600,00']);

        $captured = new \stdClass();
        (new FineReportWriter($this->fakeProvider('ok', $captured)))->writeFor($p, 0);
        // H2 — o VALOR degrada (é essa a intenção); o RÓTULO tem de degradar
        // com ele. Com o rótulo completo, o email dizia "Custos Contratuais +
        // DPA: 915,00€" faltando-lhe os Custos Contratuais.
        $this->assertStringContainsString('APENAS o DPA', $captured->user);
        $this->assertStringNotContainsString('Custos Contratuais + DPA, JÁ SOMADO', $captured->user);
        $this->assertMatchesRegularExpression('/APENAS o DPA[^\n]*: 915,00€/u', $captured->user);

        // Só os Custos Contratuais → o rótulo diz que o DPA não entrou. É este
        // o caso do incidente: 202,80€ apresentados como o valor de escritura
        // completo, ~915€ abaixo do que o cliente precisa no notário.
        $p3 = $this->makeProposal();
        $this->bank($p3, ['bank_name' => 'CGD', 'outras_obrigacoes' => '202,80€', 'despesas_totais' => '600,00']);

        $capturedCc = new \stdClass();
        (new FineReportWriter($this->fakeProvider('ok', $capturedCc)))->writeFor($p3, 0);
        $this->assertStringContainsString('APENAS Custos Contratuais', $capturedCc->user);
        $this->assertStringContainsString('o DPA não consta do mapa', $capturedCc->user);
        $this->assertMatchesRegularExpression('/APENAS Custos Contratuais[^\n]*: 202,80€/u', $capturedCc->user);

        // Neither cell → no subtotal line at all for the whole (single-bank) map.
        $p2 = $this->makeProposal();
        $this->bank($p2, ['bank_name' => 'CGD', 'prestacao' => '600,00', 'despesas_totais' => '635,00']);

        $captured2 = new \stdClass();
        (new FineReportWriter($this->fakeProvider('ok', $captured2)))->writeFor($p2, 0);
        $this->assertStringNotContainsString('Valor aproximado a pagar de Escritura', $captured2->user);

        // Transferência prompts carry no escritura rows, subtotal included.
        $t = $this->makeTransferProposal();
        $this->bank($t, ['bank_name' => 'ATUAL', 'prestacao' => '1.051,51']);
        $this->bank($t, ['bank_name' => 'CGD', 'prestacao' => '951,59', 'outras_obrigacoes' => '202,80', 'custos_operacao' => '915,00', 'despesas_totais' => '981,93']);

        $captured3 = new \stdClass();
        (new FineReportWriter($this->fakeProvider('ok', $captured3)))->writeFor($t, 0);
        $this->assertStringNotContainsString('Valor aproximado a pagar de Escritura', $captured3->user);
    }

    /**
     * Dentro do MESMO documento, a escritura e a prestação eram lidas por
     * regras diferentes: escrituraCell() tinha a heurística de milhares
     * ("1.500" = mil e quinhentos, porque as GCs escrevem células assim),
     * monthlyTotal() não. A mesma célula valia 1.500,00€ numa linha e 1,50€
     * noutra, no mesmo email.
     */
    public function test_every_map_cell_of_one_document_is_parsed_by_the_same_rule(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, [
            'bank_name'         => 'CGD',
            'prestacao'         => '1.500',
            'seguro_vida'       => '40,00',
            'multirriscos'      => '20,00',
            'outras_obrigacoes' => '1.500',
            // despesas_totais VAZIO de propósito: obriga monthlyTotal a
            // recalcular a partir das parcelas — o caminho onde divergia.
        ]);

        $captured = new \stdClass();
        $result = (new FineReportWriter($this->fakeProvider('ok', $captured)))->writeFor($p, 0);

        // Escritura: "1.500" lido como milhares, como sempre foi.
        $this->assertStringContainsString('1.500,00€', $captured->user);
        // E o total mensal recalculado usa a MESMA leitura: 1500 + 40 + 20.
        $this->assertSame(1560.0, $result['recommendation']['monthly_total']);
    }

    /**
     * O âmbito do número, dito por extenso. O relatório soma Custos
     * Contratuais + DPA; a página do cliente soma essas duas MAIS o IMT/Selo,
     * sob a palavra "escritura" nas duas. Com CC 202,80 + DPA 915,00 + IMT/Selo
     * 8.500,00 são 1.117,80€ ali e 9.617,80€ aqui — nada reconciliava os dois.
     */
    public function test_the_escritura_subtotal_says_it_excludes_the_taxes(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, [
            'bank_name'          => 'CGD',
            'outras_obrigacoes'  => '202,80€',
            'custos_operacao'    => '915,00€',
            'impostos_escritura' => '8500,00€',
            'despesas_totais'    => '600,00',
        ]);

        $captured = new \stdClass();
        (new FineReportWriter($this->fakeProvider('ok', $captured)))->writeFor($p, 0);

        // O subtotal continua a ser 1.117,80€ (CC + DPA)…
        $this->assertStringContainsString(FineReportWriter::ESCRITURA_TOTAL_LABEL . ': 1.117,80€', $captured->user);
        // …e agora diz que os impostos NÃO estão lá dentro, dos dois lados.
        $this->assertStringContainsString('NÃO inclui IMT nem Imposto do Selo', $captured->user);
        $this->assertStringContainsString('NÃO incluídos no valor de Escritura acima', $captured->user);
    }

    /**
     * Review F1 (PR #233): a dot-only-grouped hand-typed cell ("1.500") must be
     * read as PT thousands (1500), not the EN decimal 1.5 — otherwise the
     * subtotal line carries a wrong number the guard then blesses, while the
     * true total keeps getting rejected.
     */
    public function test_lf1126_escritura_subtotal_reads_dot_grouped_thousands_correctly(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, [
            'bank_name'         => 'CGD',
            'outras_obrigacoes' => '1.500',
            'custos_operacao'   => '915,00€',
            'despesas_totais'   => '600,00',
        ]);

        $captured = new \stdClass();
        (new FineReportWriter($this->fakeProvider('ok', $captured)))->writeFor($p, 0);
        $this->assertStringContainsString(FineReportWriter::ESCRITURA_TOTAL_LABEL . ': 2.415,00€', $captured->user);
    }

    /**
     * Review F3 (PR #233): explicit-zero cells are treated as absence — no
     * "…: 0,00€" subtotal line is ever sent to the model.
     */
    public function test_lf1126_escritura_subtotal_omits_explicit_zero(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '600,00', 'outras_obrigacoes' => '0,00€', 'despesas_totais' => '600,00']);

        $captured = new \stdClass();
        (new FineReportWriter($this->fakeProvider('ok', $captured)))->writeFor($p, 0);
        $this->assertStringNotContainsString(FineReportWriter::ESCRITURA_TOTAL_LABEL, $captured->user);
    }

    /**
     * LF-1126 flip side: the guard keeps rejecting foreign values — a sum that
     * is NOT this column's system-computed subtotal is still refused.
     */
    public function test_lf1126_guard_still_rejects_a_sum_that_is_not_the_precomputed_total(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'outras_obrigacoes' => '100,00', 'custos_operacao' => '200,00', 'despesas_totais' => '600,00']);

        // Subtotal here is 300,00€ — quoting the OTHER map's 1.117,80€ must fail.
        $writer = new FineReportWriter($this->fakeProvider(
            'O valor aproximado a pagar de Escritura é o seguinte: - Banco CGD: 1.117,80€.'
        ));
        try {
            $writer->writeFor($p, 0);
            $this->fail('a €-amount that is not in the inputs must still be rejected');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('1.117,80€', $e->getMessage());
            $this->assertStringContainsString('não consta do cenário aprovado', $e->getMessage());
        }
    }

    /** The endpoint turns a provenance rejection into a 422 for the GC. */
    public function test_endpoint_returns_422_when_draft_quotes_an_unknown_amount(): void
    {
        config(['services.fine.enabled' => true]);

        $gc = $this->userWithRole('CEO');
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '600,00', 'despesas_totais' => '635,00']);

        // LF-100211: o FineReportWriter tem binding contextual do provider (espera
        // longa em 429), que ganha a um instance() de MidaProvider — o fake entra
        // pelo próprio writer.
        $this->app->instance(FineReportWriter::class, new FineReportWriter($this->fakeProvider('O montante do empréstimo é de 495,09€.')));

        $this->actingAs($gc)
            ->postJson(route('process.client-report.ai-draft', ['id' => $p->id]), ['scenario_index' => 0])
            ->assertStatus(422)
            ->assertJson(['success' => false]);

        $this->assertNull(ProposalClientReport::where('proposal_id', $p->id)->value('ai_draft'));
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
        $this->assertStringContainsString(FineReportWriter::DIFERENCA_PRESTACAO_LABEL . ': 99,92€ (de 1.051,51€ para 951,59€) — prestação proposta INFERIOR à atual', $captured->user);
        // A palavra "poupança" não entra: a diferença compara PRESTAÇÕES, e os
        // seguros que o cliente paga hoje não constam da coluna «ATUAL».
        $this->assertStringNotContainsString('Poupança', $captured->user);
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
        $this->assertStringContainsString(FineReportWriter::DIFERENCA_PRESTACAO_LABEL . ': 99,92€ (de 1.051,51€ para 951,59€)', $captured->user);
        // A palavra "poupança" não entra: a diferença compara PRESTAÇÕES, e os
        // seguros que o cliente paga hoje não constam da coluna «ATUAL».
        $this->assertStringNotContainsString('Poupança', $captured->user);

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

        // Degrade by omission: no saving line, no invented arithmetic — and
        // (LF-100211 T1) the model is told not to compare at all.
        $this->assertStringNotContainsString('Diferença de prestação', $captured->user);
        $this->assertStringContainsString(FineReportWriter::SEM_COMPARACAO_LABEL, $captured->user);
    }

    /**
     * LF-100211 (T1) — stress test 10/09, processo 263 (só Transferência): 0/3
     * rascunhos aceites. Nenhuma prestação proposta era MENOR do que a atual, a
     * linha de diferença não era enviada, o prompt pedia a comparação na mesma
     * e o modelo subtraía sozinho — a guarda rejeitava sempre. Agora cada banco
     * recebe a sua linha (INFERIOR / SUPERIOR / IGUAL) ou a proibição explícita.
     */
    public function test_transfer_without_lower_prestacao_never_invites_a_subtraction(): void
    {
        $p = $this->makeTransferProposal();
        $this->bank($p, ['bank_name' => 'ATUAL', 'prestacao' => '1.051,51', 'euribor' => '3,504']);
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '1.100,00', 'spread' => '0,65', 'despesas_totais' => '1.130,00']);
        $this->bank($p, ['bank_name' => 'BPI', 'prestacao' => '1.051,51', 'spread' => '0,70', 'despesas_totais' => '1.080,00']);
        $this->bank($p, ['bank_name' => 'STD', 'spread' => '0,80']); // sem prestação

        // Um rascunho fiel: copia a diferença que o sistema calculou.
        $captured = new \stdClass();
        $writer = new FineReportWriter($this->fakeProvider(
            'No seguimento da sua solicitação de simulação para a transferência do seu crédito habitação, enviamos a FINE. '
            . 'Na CGD a prestação mensal seria de 1.100,00€, uma prestação superior em 48,49€ face aos 1.051,51€ atuais. '
            . 'No BPI a prestação mensal seria de 1.051,51€, a mesma prestação.',
            $captured
        ));
        $result = $writer->writeFor($p, 0);

        $this->assertStringContainsString('superior em 48,49€', $result['draft']);
        $this->assertStringContainsString(
            FineReportWriter::DIFERENCA_PRESTACAO_LABEL . ': 48,49€ (de 1.051,51€ para 1.100,00€) — prestação proposta SUPERIOR à atual',
            $captured->user
        );
        $this->assertStringContainsString(
            FineReportWriter::DIFERENCA_PRESTACAO_LABEL . ': 0,00€ (de 1.051,51€ para 1.051,51€) — prestação proposta IGUAL à atual',
            $captured->user
        );
        // O banco sem prestação: nada para comparar, e o prompt di-lo.
        $std = substr($captured->user, strpos($captured->user, '- Banco: STD'));
        $this->assertStringContainsString(FineReportWriter::SEM_COMPARACAO_LABEL, $std);
        $this->assertStringNotContainsString('Diferença de prestação', $std);
        // Nunca «poupança».
        $this->assertStringNotContainsStringIgnoringCase('poupança', $captured->user);

        // Uma subtração que o sistema NÃO enviou continua rejeitada.
        $writer = new FineReportWriter($this->fakeProvider('Na CGD paga mais 49,00€ por mês do que hoje.'));
        try {
            $writer->writeFor($p, 0);
            $this->fail('uma diferença inventada tem de ser rejeitada');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('49,00€', $e->getMessage());
        }
    }

    /**
     * LF-100211 (B1) — stress test 10/09: 7 de 27 rascunhos aceites mudavam a
     * lista de bancos entre execuções, e o do E2E nomeou 6 bancos para 1 oferta.
     * Todos os bancos a mais eram colunas só com o valor do empréstimo herdado do
     * processo. Essas colunas não chegam ao modelo, e a frase de enquadramento
     * (com a lista) é escrita no PHP a partir das colunas enviadas.
     */
    public function test_placeholder_columns_are_not_forwarded_and_the_bank_list_is_built_in_php(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'valor_aquisicao' => '350.000,00', 'loan_amount' => '200.000,00', 'prestacao' => '951,59', 'spread' => '0,75', 'despesas_totais' => '981,93']);
        // Colunas-placeholder: só o que o processo semeia, e o total 0 do editor.
        $this->bank($p, ['bank_name' => 'BPI', 'valor_aquisicao' => '350.000,00', 'loan_amount' => '200.000,00']);
        $this->bank($p, ['bank_name' => 'SANTANDER', 'valor_aquisicao' => '350.000,00', 'loan_amount' => '200.000,00', 'despesas_totais' => '0']);
        $this->bank($p, ['bank_name' => 'UCI', 'loan_amount' => '200.000,00', 'prestacao' => '0,00€', 'estrutura_taxa' => '']);

        $captured = new \stdClass();
        // O modelo desobedece e escreve o seu próprio enquadramento com bancos a mais.
        $writer = new FineReportWriter($this->fakeProvider(
            "No seguimento da sua solicitação de simulação para o financiamento, enviamos as FINEs, que demonstram as análises efetuadas pelos Bancos: CGD, BPI, SANTANDER e UCI. Valor de Aquisição: 350.000,00€.\n\nO montante de empréstimo simulado pelo Banco CGD é de 200.000,00€, com uma prestação mensal de 951,59€.",
            $captured
        ));
        $result = $writer->writeFor($p, 0);

        $this->assertStringContainsString('- Banco: CGD', $captured->user);
        foreach (['BPI', 'SANTANDER', 'UCI'] as $placeholder) {
            $this->assertStringNotContainsString('- Banco: ' . $placeholder, $captured->user, "{$placeholder} não tem oferta");
            $this->assertStringNotContainsString($placeholder, $result['draft'], "{$placeholder} não pode aparecer no rascunho");
        }

        $this->assertStringStartsWith(
            'No seguimento da sua solicitação de simulação para o financiamento, enviamos a FINE, que demonstra a análise efetuada pelo Banco CGD.',
            $result['draft']
        );
        $this->assertSame(1, substr_count($result['draft'], 'No seguimento da sua solicitação'), 'o enquadramento do modelo sai');
        $this->assertStringContainsString('Valor de Aquisição: 350.000,00€.', $result['draft'], 'o resto da primeira linha do modelo fica');
        // Um banco proposto → fecho no singular.
        $this->assertStringContainsString('Em anexo segue a FINE da simulação', $result['draft']);
    }

    public function test_the_php_enquadramento_lists_every_bank_with_an_offer(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '951,59', 'despesas_totais' => '981,93']);
        $this->bank($p, ['bank_name' => 'BPI', 'outras_obrigacoes' => '1.023,55']);
        $this->bank($p, ['bank_name' => 'STD', 'estrutura_taxa' => 'Fixa 24 meses a 2,8%, depois Euribor a 6 meses + spread 0,8%']);

        $writer = new FineReportWriter($this->fakeProvider('O montante de empréstimo simulado pelo Banco CGD tem uma prestação mensal de 951,59€.'));
        $result = $writer->writeFor($p, 0);

        $this->assertStringStartsWith(
            "No seguimento da sua solicitação de simulação para o financiamento, enviamos as FINEs, que demonstram as análises efetuadas pelos Bancos: CGD, BPI e STD.\n\nO montante",
            $result['draft']
        );
    }

    public function test_a_scenario_whose_columns_are_all_placeholders_is_rejected(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'loan_amount' => '200.000,00', 'despesas_totais' => '0,00']);
        $this->bank($p, ['bank_name' => 'BPI', 'loan_amount' => '200.000,00']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Nenhum banco deste cenário tem uma oferta no mapa');

        (new FineReportWriter($this->fakeProvider('unused')))->writeFor($p, 0);
    }

    /**
     * Revisão M-2 — o modelo desobedece e escreve o enquadramento seguido de uma
     * lista ou de uma continuação em minúscula: tirar a frase dele não pode
     * levar os números dos bancos atrás.
     */
    public function test_stripping_the_models_enquadramento_never_eats_the_bank_paragraphs(): void
    {
        $makeMap = function (): Proposal {
            $p = $this->makeProposal();
            $this->bank($p, ['bank_name' => 'CGD', 'valor_aquisicao' => '350.000,00', 'loan_amount' => '200.000,00', 'prestacao' => '951,59', 'spread' => '0,75']);
            return $p;
        };

        // A resposta da revisão: enquadramento terminado em «:» e uma lista.
        $bullets = "No seguimento da sua solicitação de simulação para o financiamento, seguem os valores:\n\n- Banco CGD: montante de 200.000,00€ e prestação mensal de 951,59€;\n- spread de 0,75%.";
        $draft = (new FineReportWriter($this->fakeProvider($bullets)))->writeFor($makeMap(), 0)['draft'];
        // Revisão C-3: os marcadores «- » saem depois da geração; o conteúdo fica.
        $this->assertStringContainsString("\nBanco CGD: montante de 200.000,00€ e prestação mensal de 951,59€;\nspread de 0,75%.", $draft);
        $this->assertSame(1, substr_count($draft, 'No seguimento da sua solicitação'));

        // Continuação em minúscula depois do ponto.
        $lower = 'No seguimento da sua solicitação de simulação para o financiamento, enviamos as FINEs. e no Banco CGD a prestação mensal é de 951,59€.';
        $draft = (new FineReportWriter($this->fakeProvider($lower)))->writeFor($makeMap(), 0)['draft'];
        $this->assertStringContainsString('e no Banco CGD a prestação mensal é de 951,59€.', $draft);

        // Um número antes do fim da primeira frase: não se tira nada.
        $numbers = 'No seguimento da sua solicitação, o Banco CGD simulou 200.000,00€ com uma prestação mensal de 951,59€.';
        $draft = (new FineReportWriter($this->fakeProvider($numbers)))->writeFor($makeMap(), 0)['draft'];
        $this->assertStringContainsString('o Banco CGD simulou 200.000,00€ com uma prestação mensal de 951,59€.', $draft);
    }

    /**
     * Revisão R-3 / R-7 — tirar o enquadramento do modelo só tira a fórmula
     * («… enviamos as FINEs …» ou uma introdução «…:»); «S.A.» não fecha a
     * frase; e uma primeira linha sem ponto final é a frase inteira.
     */
    public function test_the_enquadramento_strip_only_removes_the_formula_and_respects_abbreviations(): void
    {
        $makeMap = function (): Proposal {
            $p = $this->makeProposal();
            $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '951,59']);
            return $p;
        };
        $draftFor = fn (string $reply) => (new FineReportWriter($this->fakeProvider($reply)))->writeFor($makeMap(), 0)['draft'];

        // Conteúdo próprio na primeira linha, sem algarismos: fica.
        $draft = $draftFor("No seguimento da sua solicitação, apresentamos as propostas dos Bancos CGD e BPI, ambas em taxa mista e sem comissão de dossier\nO Banco CGD tem uma prestação mensal de 951,59€.");
        $this->assertStringContainsString('ambas em taxa mista e sem comissão de dossier', $draft);

        // «S.A.» não fecha a frase: sai a fórmula inteira, sem deixar pedaços.
        $draft = $draftFor('No seguimento da sua solicitação de simulação para o financiamento, enviamos as FINEs, que demonstram as análises efetuadas pelos Bancos: Santander Totta, S.A. e Caixa Geral de Depósitos. A prestação mensal no Banco CGD é de 951,59€.');
        $this->assertStringNotContainsString('Santander Totta', $draft);
        $this->assertStringNotContainsString('e Caixa Geral de Depósitos.', $draft);
        $this->assertStringContainsString('A prestação mensal no Banco CGD é de 951,59€.', $draft);

        // R-7: primeira linha sem ponto final — sai a linha inteira.
        $draft = $draftFor("No seguimento da sua solicitação de simulação para o financiamento, enviamos a FINE\nO Banco CGD tem uma prestação mensal de 951,59€.");
        $this->assertSame(1, substr_count($draft, 'No seguimento da sua solicitação'));
        $this->assertStringNotContainsString('enviamos a FINE' . "\n", $draft);
        $this->assertStringContainsString('O Banco CGD tem uma prestação mensal de 951,59€.', $draft);
    }

    /**
     * Revisão Q-4 / Q-6 — a fórmula sai, o conteúdo fica: uma frase com negação
     * ou recusa nunca sai, `;` fecha a frase, e uma frase da fórmula com um
     * número nunca é cortada (a paragem no algarismo não tinha teste).
     */
    public function test_the_enquadramento_strip_keeps_negations_stops_at_semicolons_and_numbers(): void
    {
        $makeMap = function (): Proposal {
            $p = $this->makeProposal();
            $this->bank($p, ['bank_name' => 'CGD', 'loan_amount' => '200.000,00', 'prestacao' => '951,59']);
            return $p;
        };
        $draftFor = fn (string $reply) => (new FineReportWriter($this->fakeProvider($reply)))->writeFor($makeMap(), 0)['draft'];

        $negation = "No seguimento da sua solicitação, não enviamos a FINE do BPI porque o banco recusou o crédito.\nNo Banco CGD a prestação mensal é de 951,59€.";
        $this->assertStringContainsString('não enviamos a FINE do BPI porque o banco recusou o crédito.', $draftFor($negation));

        $semicolon = "No seguimento da sua solicitação, enviamos a FINE da CGD; o BPI ainda não respondeu e o Santander recusou.\nNo Banco CGD a prestação mensal é de 951,59€.";
        $draft = $draftFor($semicolon);
        $this->assertStringContainsString('o BPI ainda não respondeu e o Santander recusou.', $draft);
        $this->assertStringNotContainsString('enviamos a FINE da CGD;', $draft, 'a fórmula até ao `;` sai');

        // Revisão Q-6: a fórmula com um número fica inteira.
        $withNumber = 'No seguimento da sua solicitação, enviamos a FINE da CGD, com uma prestação mensal de 951,59€.';
        $this->assertStringContainsString('enviamos a FINE da CGD, com uma prestação mensal de 951,59€.', $draftFor($withNumber));
    }

    /**
     * Revisão C-3 — resíduos de markdown nos rascunhos de Nova Aquisição
     * (Chrome parte B, processo 214): espaços no fim da linha e marcadores
     * «- Banco X:». Ficam linhas simples; um hífen a meio da linha fica.
     */
    public function test_markdown_residue_is_normalised_after_generation(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'loan_amount' => '135.000,00', 'prestacao' => '951,59', 'outras_obrigacoes' => '915,00']);
        $this->bank($p, ['bank_name' => 'BPI', 'loan_amount' => '135.000,00', 'prestacao' => '990,00', 'outras_obrigacoes' => '1.023,55']);

        $reply = "O valor do montante de empréstimo simulado pelo Banco CGD - 135.000,00€, a prestação mensal é de 951,59€.  \n"
            . "O valor aproximado a pagar de Escritura é o seguinte:  \n"
            . "- Banco CGD: 915,00€  \n"
            . "* Banco BPI: 1.023,55€\n"
            . "  \u{2022} Banco BPI: 1.023,55€";
        $draft = (new FineReportWriter($this->fakeProvider($reply)))->writeFor($p, 0)['draft'];

        $this->assertStringContainsString(
            "simulado pelo Banco CGD - 135.000,00€, a prestação mensal é de 951,59€.\n"
            . "O valor aproximado a pagar de Escritura é o seguinte:\n"
            . "Banco CGD: 915,00€\n"
            . "Banco BPI: 1.023,55€\n"
            . 'Banco BPI: 1.023,55€',
            $draft
        );
        $this->assertDoesNotMatchRegularExpression('/[ \t]+$/m', $draft);
        $this->assertDoesNotMatchRegularExpression('/^\s*[-*\x{2022}]\s/mu', $draft);
    }

    public function test_a_reply_that_is_only_the_enquadramento_is_rejected_as_empty(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '951,59']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('não devolveu texto');

        (new FineReportWriter($this->fakeProvider('No seguimento da sua solicitação de simulação para o financiamento, enviamos a FINE, que demonstra a análise efetuada pelo Banco CGD.')))->writeFor($p, 0);
    }

    /**
     * Revisão M-3 — o BPI só com o que o processo semeia e o IMT/Selo copiado
     * com «copiar para as outras colunas» (ou o multirriscos, o nosso seguro de
     * vida, o total) não é uma oferta do BPI.
     */
    public function test_a_column_with_only_copied_taxes_insurance_or_totals_is_not_an_offer(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'valor_aquisicao' => '350.000,00', 'loan_amount' => '200.000,00', 'prestacao' => '951,59', 'impostos_escritura' => '6.800,00']);
        $this->bank($p, ['bank_name' => 'BPI', 'valor_aquisicao' => '350.000,00', 'loan_amount' => '200.000,00', 'impostos_escritura' => '6.800,00']);
        $this->bank($p, ['bank_name' => 'SANTANDER', 'loan_amount' => '200.000,00', 'multirriscos' => '15,00', 'seguro_vida' => '22,40', 'seguro_vida_fonte' => 'simulador_lf', 'despesas_totais' => '37,40']);
        // Uma célula que É do banco basta (custos contratuais).
        $this->bank($p, ['bank_name' => 'UCI', 'loan_amount' => '200.000,00', 'impostos_escritura' => '6.800,00', 'outras_obrigacoes' => '350,00']);

        $captured = new \stdClass();
        $result = (new FineReportWriter($this->fakeProvider('O montante de empréstimo simulado pelo Banco CGD tem uma prestação mensal de 951,59€.', $captured)))->writeFor($p, 0);

        $this->assertStringNotContainsString('- Banco: BPI', $captured->user);
        $this->assertStringNotContainsString('- Banco: SANTANDER', $captured->user);
        $this->assertStringContainsString('- Banco: UCI', $captured->user);
        $this->assertStringStartsWith(
            'No seguimento da sua solicitação de simulação para o financiamento, enviamos as FINEs, que demonstram as análises efetuadas pelos Bancos: CGD e UCI.',
            $result['draft']
        );
    }

    /**
     * Revisão M-5 — ATUAL 1.051,51, CGD 1.100,00: a diferença (48,49€) está no
     * prompt com «SUPERIOR», e a guarda de números aceitava «uma poupança de
     * 48,49€ face à atual». Nem «poupança», nem «inferior»/«menos» quando
     * nenhuma prestação é mais baixa.
     */
    public function test_a_saving_or_lower_claim_on_a_higher_prestacao_is_rejected(): void
    {
        $makeMap = function (): Proposal {
            $p = $this->makeTransferProposal();
            $this->bank($p, ['bank_name' => 'ATUAL', 'prestacao' => '1.051,51']);
            $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '1.100,00', 'spread' => '0,65']);
            return $p;
        };

        $rejected = [
            'Na CGD a prestação mensal seria de 1.100,00€, uma poupança de 48,49€ face à atual.' => 'poupança',
            'Na CGD o cliente fica a poupar 48,49€ por mês.' => 'poupança',
            'Na CGD a prestação mensal seria de 1.100,00€, uma prestação inferior em 48,49€.' => 'mais baixa',
            'Na CGD paga menos 48,49€ por mês.' => 'mais baixa',
        ];
        foreach ($rejected as $draft => $reason) {
            $this->assertDraftRejected($makeMap, $draft, $reason);
        }

        $accepted = 'Na CGD a prestação mensal seria de 1.100,00€, uma prestação superior em 48,49€; pelo menos o spread é de 0,65%.';
        $result = (new FineReportWriter($this->fakeProvider($accepted)))->writeFor($makeMap(), 0);
        $this->assertStringContainsString('superior em 48,49€', $result['draft']);
    }

    /**
     * Revisão L-16 — a guarda de números rejeitava factos que não são células do
     * mapa («100%», as taxas do Imposto do Selo, a idade do titular, um
     * arredondamento a uma casa) e deixava passar «0,5 anos» pelo ×12 genérico.
     */
    public function test_numeric_provenance_guard_allows_standard_rates_ages_and_rounding_but_not_fractional_years(): void
    {
        $makeMap = function (array $extra = []): Proposal {
            $p = $this->makeProposal();
            $this->bank($p, array_merge(['bank_name' => 'CGD', 'valor_aquisicao' => '350.000,00', 'loan_amount' => '200.000,00', 'prestacao' => '951,59', 'duracao' => '30', 'spread' => '0,75', 'estrutura_taxa' => 'Fixa 24 meses a 2,8%, depois Euribor a 6 meses + spread 0,75%', 'impostos_escritura' => '6.800,00', 'despesas_totais' => '981,93'], $extra));
            return $p;
        };

        $faithful = 'O financiamento não cobre 100% do valor de aquisição. O Imposto do Selo (0,6% sobre o crédito e 0,8% sobre a aquisição) está incluído nos 6.800,00€. '
            . 'Para o titular com 35 anos, a prestação mensal fica em cerca de 951,6€, com taxa fixa durante 2 anos.';
        $result = (new FineReportWriter($this->fakeProvider($faithful)))->writeFor($makeMap(), 0);
        $this->assertStringContainsString('cerca de 951,6€', $result['draft']);

        $rejected = [
            'Com taxa fixa durante 0,5 anos.' => '0,5 anos',
            'A prestação mensal fica em 951,7€.' => '951,7€',
        ];
        foreach ($rejected as $draft => $quoted) {
            $this->assertDraftRejected($makeMap, $draft, $quoted);
        }

        // «2 anos» só vale com 24 meses nas linhas de prazo/estrutura — um «24»
        // noutra célula (seguro de vida 24,00) já não chega.
        $this->assertDraftRejected(
            fn () => $makeMap(['estrutura_taxa' => 'Euribor a 12 meses + spread 0,75%', 'seguro_vida' => '24,00']),
            'Com taxa fixa durante 2 anos.',
            '2 anos'
        );

        // Sem a linha dos impostos (transferência), a taxa do Selo não é um facto do cenário.
        $p = $this->makeTransferProposal();
        $this->bank($p, ['bank_name' => 'ATUAL', 'prestacao' => '1.051,51']);
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '951,59', 'spread' => '0,65']);
        $this->assertDraftRejected(fn () => $p, 'O Imposto do Selo de 0,6% não se aplica.', '0,6%');
    }

    /**
     * Revisão P-2 — a exceção das idades disparava com «com»/«tem» antes de
     * «N anos», a forma natural de escrever um prazo: com Prazo 30 no mapa,
     * «um crédito com 40 anos de prazo» passava. Só uma pista explícita de
     * idade isenta; a oração que fala de prazo/crédito/taxa é verificada.
     */
    public function test_the_age_exemption_needs_an_explicit_age_cue(): void
    {
        $makeMap = function (): Proposal {
            $p = $this->makeProposal();
            $this->bank($p, ['bank_name' => 'CGD', 'valor_aquisicao' => '350.000,00', 'loan_amount' => '200.000,00', 'prestacao' => '951,59', 'duracao' => '30', 'spread' => '0,75', 'estrutura_taxa' => 'Fixa 24 meses a 2,8%, depois Euribor a 6 meses + spread 0,75%', 'despesas_totais' => '981,93']);
            return $p;
        };

        $ages = 'O titular com 35 anos e a cliente tem 42 anos de idade. O segundo proponente com 38 anos, com a idade de 40 anos, '
            . 'fica com uma prestação mensal de 951,59€ pelo prazo de 30 anos.';
        $result = (new FineReportWriter($this->fakeProvider($ages)))->writeFor($makeMap(), 0);
        $this->assertStringContainsString('proponente com 38 anos', $result['draft']);

        $invented = [
            'Um crédito com 40 anos de prazo.' => '40 anos',
            'O empréstimo tem 45 anos.' => '45 anos',
            'Taxa fixa com 10 anos a 2,8%.' => '10 anos',
            'Para o titular com 40 anos de prazo.' => '40 anos',
        ];
        foreach ($invented as $draft => $quoted) {
            $this->assertDraftRejected($makeMap, $draft, $quoted);
        }
    }

    /** Revisão L-10/L-12: só a TAN é oferta; «-»/«n/d» não; estrutura sem algarismos é. */
    public function test_offer_detection_tan_only_digitless_text_and_structure(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '951,59']);
        $this->bank($p, ['bank_name' => 'BPI', 'loan_amount' => '200.000,00', 'prestacao' => '-', 'spread' => 'n/d']);
        $this->bank($p, ['bank_name' => 'UCI', 'euribor' => '3,2']);
        $this->bank($p, ['bank_name' => 'SANTANDER', 'estrutura_taxa' => 'Taxa variável indexada à Euribor']);

        $captured = new \stdClass();
        (new FineReportWriter($this->fakeProvider('O Banco CGD tem uma prestação mensal de 951,59€.', $captured)))->writeFor($p, 0);

        $this->assertStringNotContainsString('- Banco: BPI', $captured->user);
        $this->assertStringContainsString('- Banco: UCI', $captured->user, 'uma coluna só com a TAN é uma oferta');
        $this->assertStringContainsString('- Banco: SANTANDER', $captured->user);
    }

    /**
     * Revisão P-8: uma célula de número com texto E algarismos que não se lê
     * como um só número («35 anos (420 meses)») é uma oferta — a coluna fica no
     * relatório; «n/d» sem algarismos não conta.
     */
    public function test_a_numeric_cell_with_text_and_digits_keeps_the_column(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '951,59']);
        $this->bank($p, ['bank_name' => 'BPI', 'duracao' => '35 anos (420 meses)']);
        $this->bank($p, ['bank_name' => 'UCI', 'duracao' => 'n/d']);

        $captured = new \stdClass();
        (new FineReportWriter($this->fakeProvider('O Banco CGD tem uma prestação mensal de 951,59€.', $captured)))->writeFor($p, 0);

        $this->assertStringContainsString('- Banco: BPI', $captured->user, 'texto com algarismos numa célula de número é uma oferta');
        $this->assertStringNotContainsString('- Banco: UCI', $captured->user);
    }

    /** Revisão L-11: transferência com dois bancos — abertura e fecho no plural. */
    public function test_a_transfer_with_several_banks_closes_in_the_plural(): void
    {
        $p = $this->makeTransferProposal();
        $this->bank($p, ['bank_name' => 'ATUAL', 'prestacao' => '1.051,51']);
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '951,59']);
        $this->bank($p, ['bank_name' => 'BPI', 'prestacao' => '990,00']);

        $draft = (new FineReportWriter($this->fakeProvider('Resumo da transferência.')))->writeFor($p, 0)['draft'];

        $this->assertStringContainsString('pelos Bancos: CGD e BPI.', $draft);
        $this->assertStringContainsString('Em anexo seguem as FINEs com as simulações', $draft);
        $this->assertStringNotContainsString('Em anexo segue a FINE com a simulação', $draft);
    }

    /**
     * Revisão N-1 / R-1 — com nenhuma prestação inferior à atual, a regra
     * rejeitava qualquer «inferior»/«menos» e qualquer «poupança»: um spread
     * mais baixo, «mais ou menos 50,00€» (a prosa real do GC 202), «ao menos»
     * e a «conta poupança» da estrutura da taxa. Só a prestação conta.
     */
    public function test_the_lower_prestacao_rule_only_fires_on_the_prestacao(): void
    {
        $makeMap = function (): Proposal {
            $p = $this->makeTransferProposal();
            $this->bank($p, ['bank_name' => 'ATUAL', 'prestacao' => '1.051,51']);
            $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '1.100,00', 'spread' => '0,65', 'estrutura_taxa' => 'Euribor a 6 meses + spread 0,65% com domiciliação do ordenado e conta poupança']);
            return $p;
        };

        $accepted = [
            'Na CGD a prestação mensal seria de 1.100,00€, uma prestação superior em 48,49€, com um spread inferior de 0,65%.',
            'Na CGD a prestação mensal seria de 1.100,00€. O levantamento da hipoteca tem um custo de mais ou menos 50,00€.',
            'Na CGD a prestação mensal seria de 1.100,00€, mas ao menos o spread é de 0,65%.',
            'Na CGD a prestação mensal seria de 1.100,00€, com um spread de 0,65% com domiciliação do ordenado e conta poupança.',
            'Na CGD a prestação mensal seria de 1.100,00€, com a subscrição de um Plano Poupança Reforma.',
        ];
        foreach ($accepted as $draft) {
            $result = (new FineReportWriter($this->fakeProvider($draft)))->writeFor($makeMap(), 0);
            $this->assertStringContainsString($draft, $result['draft']);
        }

        $this->assertDraftRejected($makeMap, 'Na CGD a prestação mensal seria de 1.100,00€, uma prestação inferior em 48,49€.', 'mais baixa');
        $this->assertDraftRejected($makeMap, 'Na CGD a mensalidade fica mais baixa em 48,49€.', 'mais baixa');
        $this->assertDraftRejected($makeMap, 'Na CGD o cliente passa a pagar menos 48,49€ por mês.', 'mais baixa');
        $this->assertDraftRejected($makeMap, 'Na CGD a prestação mensal seria de 1.100,00€, uma poupança de 48,49€ face à atual.', 'poupança');
    }

    /**
     * Revisão Q-1 — com nenhuma prestação inferior à atual, «inferior/menor/mais
     * barato» antes da prestação rejeitava factos sobre OUTRO atributo (a TAN, o
     * spread, o prazo, a comissão, o custo da avaliação) e «paga menos de
     * spread». Só a guarda da poupança (as outras guardas têm os seus testes).
     */
    public function test_lower_words_about_another_attribute_are_facts_not_a_lower_prestacao(): void
    {
        $guard = new \ReflectionMethod(FineReportWriter::class, 'assertNoSavingsClaim');
        $writer = new FineReportWriter($this->fakeProvider('unused'));
        $check = function (string $draft) use ($guard, $writer): ?string {
            try {
                $guard->invoke($writer, $draft, ['SUPERIOR']);
            } catch (\RuntimeException $e) {
                return $e->getMessage();
            }

            return null;
        };

        $facts = [
            'Na CGD, TAN inferior à atual, com prestação de 1.100,00€.',
            'Na CGD, com um spread inferior, prestação de 1.100,00€.',
            'Na CGD, um prazo menor e prestação de 1.100,00€.',
            'Na CGD, comissão de dossier inferior à atual; a prestação é de 1.100,00€.',
            'O custo da avaliação é mais barato na CGD.',
            'Na CGD paga menos de spread.',
            'Na CGD a prestação com um spread inferior fica em 1.100,00€.',
            'Na CGD o montante do empréstimo é inferior, com uma prestação de 1.100,00€.',
        ];
        foreach ($facts as $draft) {
            $this->assertNull($check($draft), "tem de ser aceite: {$draft}");
        }

        $claims = [
            'Na CGD a prestação é inferior à atual.',
            'Na CGD a mensalidade fica mais baixa.',
            'Na CGD o cliente passa a pagar menos 48,49€ por mês.',
            'Na CGD tem uma menor prestação.',
            'Na CGD a prestação, que é bastante inferior, fica em 1.100,00€.',
            'Na CGD a prestação é mais barata.',
        ];
        foreach ($claims as $draft) {
            $message = $check($draft);
            $this->assertNotNull($message, "tem de ser rejeitado: {$draft}");
            $this->assertStringContainsString('mais baixa', $message, $draft);
        }
    }

    /**
     * Revisão C-1 — processo 214 (Nova Aquisição, nenhum Seguro de Vida no mapa):
     * «O valor do Seguro de Vida junto da L&F fica em 50€/mês» passou porque os
     * custos da transferência (15,00€ / 50,00€) eram sempre permitidos, e o
     * prompt pedia a frase do seguro mesmo sem valor.
     */
    public function test_process_costs_only_count_in_a_transfer_sentence_about_them_and_no_insurance_means_no_insurance_rule(): void
    {
        $makeAcquisition = function (): Proposal {
            $p = $this->makeProposal();
            $this->bank($p, ['bank_name' => 'CGD', 'valor_aquisicao' => '260.000,00', 'loan_amount' => '200.000,00', 'prestacao' => '951,59', 'duracao' => '30']);
            $this->bank($p, ['bank_name' => 'BPI', 'valor_aquisicao' => '260.000,00', 'loan_amount' => '200.000,00', 'prestacao' => '990,00', 'duracao' => '30']);
            return $p;
        };
        $this->assertDraftRejected($makeAcquisition, 'O valor do Seguro de Vida junto da L&F fica em 50€/mês (a confirmar pela Gestora de Crédito).', '50€');
        $this->assertDraftRejected($makeAcquisition, 'A Certidão Permanente custa 15,00€.', '15,00€');

        $makeTransfer = function (): Proposal {
            $p = $this->makeTransferProposal();
            $this->bank($p, ['bank_name' => 'ATUAL', 'prestacao' => '1.051,51']);
            $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '1.100,00', 'spread' => '0,65']);
            return $p;
        };
        $costs = 'Na CGD a prestação mensal seria de 1.100,00€, uma prestação superior em 48,49€. '
            . 'O levantamento da hipoteca tem um custo aproximado de 50,00€ e a Certidão Permanente custa 15,00€.';
        $result = (new FineReportWriter($this->fakeProvider($costs)))->writeFor($makeTransfer(), 0);
        $this->assertStringContainsString('custo aproximado de 50,00€', $result['draft']);
        $this->assertDraftRejected($makeTransfer, 'Na CGD a prestação mensal seria de 1.100,00€. O Seguro de Vida fica em 50,00€/mês.', '50,00€');

        // O prompt: sem nenhum Seguro de Vida nos bancos enviados, a regra manda omitir a frase.
        $captured = new \stdClass();
        (new FineReportWriter($this->fakeProvider('Na CGD a prestação mensal é de 951,59€.', $captured)))->writeFor($makeAcquisition(), 0);
        $this->assertStringNotContainsString('O valor do Seguro de Vida', $captured->system);
        $this->assertStringContainsString('NÃO' . "\n" . '   escrevas nenhuma frase sobre o Seguro de Vida', $captured->system);
        $this->assertStringNotContainsString('__REGRA_SEGURO_VIDA__', $captured->system);

        $p = $makeAcquisition();
        $this->bank($p, ['bank_name' => 'UCI', 'loan_amount' => '200.000,00', 'prestacao' => '980,00', 'seguro_vida' => '30,34']);
        $withInsurance = new \stdClass();
        (new FineReportWriter($this->fakeProvider('Na CGD a prestação mensal é de 951,59€.', $withInsurance)))->writeFor($p, 0);
        $this->assertStringContainsString('O valor do Seguro de Vida', $withInsurance->system);
        $this->assertStringNotContainsString('escrevas nenhuma frase sobre o Seguro de Vida', $withInsurance->system);
    }

    /**
     * Revisão C-2 — processo 214: um só «Valor de Aquisição: 260.000€» (o da CGD)
     * por cima de bancos com 100.000€ e 400.000€. Comum só quando todos os
     * bancos enviados têm o mesmo valor.
     */
    public function test_a_common_valor_de_aquisicao_only_when_every_bank_agrees(): void
    {
        $makeMap = function (): Proposal {
            $p = $this->makeProposal();
            $this->bank($p, ['bank_name' => 'CGD', 'valor_aquisicao' => '260.000,00', 'loan_amount' => '200.000,00', 'prestacao' => '951,59']);
            $this->bank($p, ['bank_name' => 'BPI', 'valor_aquisicao' => '100.000,00', 'loan_amount' => '80.000,00', 'prestacao' => '420,00']);
            $this->bank($p, ['bank_name' => 'UCI', 'valor_aquisicao' => '400.000,00', 'loan_amount' => '300.000,00', 'prestacao' => '1.400,00']);
            return $p;
        };

        $perBank = "No Banco CGD, com um valor de aquisição de 260.000€, a prestação mensal é de 951,59€.\n"
            . 'No Banco BPI, com um valor de aquisição de 100.000€, a prestação mensal é de 420,00€.';
        $captured = new \stdClass();
        $result = (new FineReportWriter($this->fakeProvider($perBank, $captured)))->writeFor($makeMap(), 0);
        $this->assertStringContainsString('valor de aquisição de 100.000€', $result['draft']);
        $this->assertStringContainsString(FineReportWriter::VALOR_AQUISICAO_DIFERE_LABEL, $captured->user);
        $this->assertStringNotContainsString(FineReportWriter::VALOR_AQUISICAO_COMUM_LABEL, $captured->user);

        // Uma linha isolada liga-se ao banco do parágrafo seguinte: com o valor de outro banco, é rejeitada.
        $this->assertDraftRejected($makeMap, "Valor de Aquisição: 260.000€\nNo Banco BPI a prestação mensal é de 420,00€.", 'Banco BPI');

        // Todos iguais: a linha comum leva o valor, e a frase comum é aceite.
        $same = $this->makeProposal();
        $this->bank($same, ['bank_name' => 'CGD', 'valor_aquisicao' => '350.000,00', 'loan_amount' => '200.000,00', 'prestacao' => '951,59']);
        $this->bank($same, ['bank_name' => 'BPI', 'valor_aquisicao' => '350.000,00', 'loan_amount' => '210.000,00', 'prestacao' => '990,00']);
        $common = new \stdClass();
        $draft = (new FineReportWriter($this->fakeProvider("Valor de Aquisição: 350.000€\nNo Banco CGD a prestação mensal é de 951,59€.", $common)))->writeFor($same, 0)['draft'];
        $this->assertStringContainsString('Valor de Aquisição: 350.000€', $draft);
        $this->assertStringContainsString(FineReportWriter::VALOR_AQUISICAO_COMUM_LABEL . ': 350.000,00', $common->user);

        // Um banco sem valor não contradiz os outros: a linha comum fica (como no GC 234).
        $partial = $this->makeProposal();
        $this->bank($partial, ['bank_name' => 'CGD', 'valor_aquisicao' => '350.000,00', 'loan_amount' => '200.000,00', 'prestacao' => '951,59']);
        $this->bank($partial, ['bank_name' => 'BPI', 'loan_amount' => '210.000,00', 'prestacao' => '990,00']);
        $partialPrompt = new \stdClass();
        (new FineReportWriter($this->fakeProvider('No Banco CGD a prestação mensal é de 951,59€.', $partialPrompt)))->writeFor($partial, 0);
        $this->assertStringContainsString(FineReportWriter::VALOR_AQUISICAO_COMUM_LABEL . ': 350.000,00', $partialPrompt->user);
    }

    /**
     * Revisão C-2 (Chrome, processo 214) — a forma real do erro: dois bancos com
     * o mesmo valor de aquisição (250.000€) e um terceiro diferente. Os valores
     * diferem, por isso nunca uma frase comum; cada banco com o seu valor passa.
     */
    public function test_two_banks_sharing_a_valor_de_aquisicao_and_a_third_differing_is_not_common(): void
    {
        $makeMap = function (): Proposal {
            $p = $this->makeProposal();
            $this->bank($p, ['bank_name' => 'CA', 'valor_aquisicao' => '250.000,00', 'loan_amount' => '200.000,00', 'prestacao' => '951,59']);
            $this->bank($p, ['bank_name' => 'BANKINTER', 'valor_aquisicao' => '250.000,00', 'loan_amount' => '210.000,00', 'prestacao' => '990,00']);
            $this->bank($p, ['bank_name' => 'UCI', 'valor_aquisicao' => '400.000,00', 'loan_amount' => '300.000,00', 'prestacao' => '1.400,00']);
            return $p;
        };

        $perBank = "No Banco CA, com um valor de aquisição de 250.000€, a prestação mensal é de 951,59€.\n"
            . "No Banco BANKINTER, com um valor de aquisição de 250.000€, a prestação mensal é de 990,00€.\n"
            . 'No Banco UCI, com um valor de aquisição de 400.000€, a prestação mensal é de 1.400,00€.';
        $captured = new \stdClass();
        $draft = (new FineReportWriter($this->fakeProvider($perBank, $captured)))->writeFor($makeMap(), 0)['draft'];
        $this->assertStringContainsString($perBank, $draft);
        $this->assertStringContainsString(FineReportWriter::VALOR_AQUISICAO_DIFERE_LABEL, $captured->user);
        $this->assertStringNotContainsString(FineReportWriter::VALOR_AQUISICAO_COMUM_LABEL, $captured->user);

        // Sem um só banco a que se ligue (o parágrafo seguinte nomeia dois), lê-se como comum.
        $this->assertDraftRejected($makeMap, "O Valor de Aquisição é de 250.000€.\nNos Bancos CA e UCI a prestação mensal é de 951,59€ e 1.400,00€.", 'Valor de Aquisição comum');
    }

    /**
     * Revisão C-2 (Chrome, staging ccd1ba9a9, processo 214 «Taxa mista 1») — o
     * modelo escreve «Valor de Aquisição: N€» numa linha própria antes do
     * parágrafo do banco, e a guarda rejeitava os 3 rascunhos verdadeiros. O
     * fixture segue a ESTRUTURA do rascunho aceite em bab11253e (bancos e valores
     * do mapa, prosa neutra), incluindo as listas com «- » e espaços no fim de
     * linha (revisão C-3).
     */
    public function test_the_standalone_valor_de_aquisicao_line_belongs_to_the_next_bank_paragraph(): void
    {
        $makeMap = function (): Proposal {
            $p = $this->makeProposal();
            foreach ([
                ['CGD', '260000,00€', '200000,00€', '859,41€', '28', '202,80€', '915,00€', '10822,02€', '0,75%', '2,8%', 'Fixa 24 meses a 2,8%, depois Euribor a 6 meses + spread 0,75%'],
                ['BPI', '100000,00€', '100000,00€', '372,13€', '34', '0,00€', '488,55€', '1400,00€', '0,65%', '2,65%', 'Fixa 36 meses a 3,6%, depois Euribor a 6 meses + spread 0,65%'],
                ['SANTANDER', '255000,00€', '204000,00€', '738,33€', '37', '1016,25€', '225,00€', '2040,00€', '0,8%', '3,336%', 'Fixa 24 meses a 2,8%, depois Euribor a 6 meses + spread 0,8%'],
                ['UCI', '400000,00€', '280000,00€', '1422,46€', '27', '962,00€', '700,00€', '5206,00€', '1,54%', '4,05%', 'Fixa 60 meses a 4,05%, depois Euribor a 6 meses + spread 1,54%'],
                ['CA', '250000,00€', '180000,00€', '597,66€', '37', '608,80€', '250,00€', '1080,00€', '1,15%', '2,9%', 'Fixa 24 meses a 2,9%, depois Euribor a 12 meses + spread 1,15%'],
                ['BANKINTER', '250000,00€', '185168,93€', '647,18€', '35', '0,00€', '375,00€', '0,00€', '0,7%', '2,35%', 'Fixa 24 meses a 2,35%, depois Euribor a 3 meses + spread 0,7%'],
                ['EXEMPLO ATLANTICO S A', '250000,00€', '200000,00€', '821,79€', '30', '480,00€', '1080,00€', '6742,02€', '0,9%', '2,8%', 'Fixa 24 meses a 2,8%, depois Euribor a 6 meses + spread 0,9%'],
            ] as [$name, $acquisition, $loan, $prestacao, $years, $contractual, $dpa, $taxes, $spread, $tan, $structure]) {
                $this->bank($p, ['bank_name' => $name, 'valor_aquisicao' => $acquisition, 'loan_amount' => $loan, 'prestacao' => $prestacao, 'duracao' => $years, 'outras_obrigacoes' => $contractual, 'custos_operacao' => $dpa, 'impostos_escritura' => $taxes, 'spread' => $spread, 'euribor' => $tan, 'estrutura_taxa' => $structure]);
            }
            return $p;
        };

        $paragraph = fn (string $bank, string $loan, string $prestacao, int $years, string $fixed, string $index, string $spread) => "O montante simulado pelo Banco {$bank} é de {$loan}, com uma prestação mensal de {$prestacao}, um prazo de {$years} anos e uma taxa mista, {$fixed}, depois indexada à Euribor a {$index} com um spread de {$spread}.";
        $fixture = "Valor de Aquisição: 260.000€  \n\n"
            . $paragraph('CGD', '200.000€', '859,41€', 28, 'fixa durante 24 meses a 2,8%', '6 meses', '0,75%') . "\n\n"
            . "Valor de Aquisição: 100.000€\n\n"
            . $paragraph('BPI', '100.000€', '372,13€', 34, 'fixa durante 36 meses a 3,6%', '6 meses', '0,65%') . "\n\n"
            . "Valor de Aquisição: 255.000€\n\n"
            . $paragraph('Santander', '204.000€', '738,33€', 37, 'fixa durante 24 meses a 2,8%', '6 meses', '0,8%') . "\n\n"
            . "Valor de Aquisição: 400.000€\n\n"
            . $paragraph('UCI', '280.000€', '1.422,46€', 27, 'fixa durante 60 meses a 4,05%', '6 meses', '1,54%') . "\n\n"
            . "Valor de Aquisição: 250.000€\n\n"
            . $paragraph('CA', '180.000€', '597,66€', 37, 'fixa durante 24 meses a 2,9%', '12 meses', '1,15%') . "\n\n"
            . $paragraph('Bankinter', '185.168,93€', '647,18€', 35, 'fixa durante 24 meses a 2,35%', '3 meses', '0,7%') . "\n\n"
            . $paragraph('Exemplo Atlântico S.A.', '200.000€', '821,79€', 30, 'fixa durante 24 meses a 2,8%', '6 meses', '0,9%') . "\n\n"
            . "O valor aproximado a pagar de Escritura é o seguinte:  \n"
            . "- Banco CGD: 1.117,80€  \n- Banco BPI: 488,55€  \n- Banco Santander: 1.241,25€  \n- Banco UCI: 1.662,00€  \n"
            . "- Banco CA: 858,80€  \n- Banco Bankinter: 375,00€  \n- Banco Exemplo Atlântico S.A.: 1.560,00€\n\n"
            . "Adicionalmente, os impostos IMT e Imposto do Selo sobre o valor de aquisição são:  \n"
            . "- Banco CGD: 10.822,02€  \n- Banco BPI: 1.400,00€  \n- Banco Santander: 2.040,00€  \n- Banco UCI: 5.206,00€  \n"
            . "- Banco CA: 1.080,00€  \n- Banco Exemplo Atlântico S.A.: 6.742,02€";

        $draft = (new FineReportWriter($this->fakeProvider($fixture)))->writeFor($makeMap(), 0)['draft'];
        $this->assertStringContainsString("Valor de Aquisição: 250.000€\n\nO montante simulado pelo Banco CA é de 180.000€", $draft);
        // Revisão C-3 no mesmo fixture: as listas ficam sem «- » e sem espaços no fim da linha.
        $this->assertStringContainsString("O valor aproximado a pagar de Escritura é o seguinte:\nBanco CGD: 1.117,80€\nBanco BPI: 488,55€\n", $draft);
        $this->assertStringContainsString("são:\nBanco CGD: 10.822,02€\n", $draft);
        $this->assertDoesNotMatchRegularExpression('/[ \t]+$/m', $draft);
        $this->assertDoesNotMatchRegularExpression('/^\s*-\s/m', $draft);

        // A linha isolada com o valor de OUTRO banco por cima do parágrafo do CA.
        $this->assertDraftRejected($makeMap, "Valor de Aquisição: 260.000€\n\nO montante simulado pelo Banco CA é de 180.000€.", 'Banco CA');
        // Uma frase comum sem um só banco a que se ligue.
        $this->assertDraftRejected($makeMap, "O Valor de Aquisição é de 250.000€.\n\nOs Bancos CA e UCI simularam 180.000€ e 280.000€.", 'Valor de Aquisição comum');
    }

    /**
     * Revisão T-1 — o banco de um valor de aquisição também vem da frase anterior
     * do mesmo parágrafo e do nome completo do banco (BankNameMatcher); um
     * parágrafo com vários bancos e um «Caixa» sozinho não resolvem nada.
     */
    public function test_acquisition_value_resolves_by_paragraph_and_full_bank_names(): void
    {
        $makeMap = function (): Proposal {
            $p = $this->makeProposal();
            $this->bank($p, ['bank_name' => 'CGD', 'valor_aquisicao' => '260.000,00', 'loan_amount' => '190.000,00', 'prestacao' => '859,41']);
            $this->bank($p, ['bank_name' => 'CA', 'valor_aquisicao' => '250.000,00', 'loan_amount' => '180.000,00', 'prestacao' => '597,66']);
            $this->bank($p, ['bank_name' => 'UCI', 'valor_aquisicao' => '400.000,00', 'loan_amount' => '280.000,00', 'prestacao' => '1.422,46']);
            return $p;
        };

        $accepted = [
            'O montante de empréstimo simulado pelo Banco CGD é de 190.000,00€… O valor de aquisição considerado é de 260.000€.',
            "O montante de empréstimo simulado pelo Banco CGD é de 190.000,00€.\nO valor de aquisição considerado é de 260.000€.",
            'Na Caixa Geral de Depósitos, com um valor de aquisição de 260.000€, o montante simulado é de 190.000,00€.',
            'No Crédito Agrícola, com um valor de aquisição de 250.000€, o montante simulado é de 180.000€.',
        ];
        foreach ($accepted as $reply) {
            $draft = (new FineReportWriter($this->fakeProvider($reply)))->writeFor($makeMap(), 0)['draft'];
            $this->assertStringContainsString($reply, $draft);
        }

        $this->assertDraftRejected($makeMap, 'No Banco CA, com um valor de aquisição de 260.000€, o montante simulado é de 180.000€.', 'Banco CA');
        $this->assertDraftRejected($makeMap, 'O valor de aquisição é de 250.000€. Os Bancos CA e UCI simularam 180.000€ e 280.000€.', 'Valor de Aquisição comum');
        $this->assertDraftRejected($makeMap, 'Na Caixa, com um valor de aquisição de 260.000€, o montante simulado é de 190.000,00€.', 'Valor de Aquisição comum');
    }

    /**
     * Revisão T-2 — **negrito**, __negrito__, títulos «###» e backticks
     * sobreviviam (rascunho com «**Valor de Aquisição:** 250.000€» e «### Banco
     * CGD»). Saem antes das guardas; um * ou _ dentro de uma palavra, os números
     * e o € ficam iguais.
     */
    public function test_bold_headings_and_backticks_are_normalised_before_the_guards(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'valor_aquisicao' => '260.000,00', 'loan_amount' => '190.000,00', 'prestacao' => '859,41']);
        $this->bank($p, ['bank_name' => 'CA', 'valor_aquisicao' => '250.000,00', 'loan_amount' => '180.000,00', 'prestacao' => '597,66']);

        $reply = "**Valor de Aquisição:** `250.000€`\n\n### Banco CA\nO montante simulado é de 180.000€, com __taxa mista__.\nNota: a_b e x*y ficam iguais.";
        $draft = (new FineReportWriter($this->fakeProvider($reply)))->writeFor($p, 0)['draft'];

        $this->assertStringContainsString("Valor de Aquisição: 250.000€\n\nBanco CA\nO montante simulado é de 180.000€, com taxa mista.\nNota: a_b e x*y ficam iguais.", $draft);
        foreach (['**', '__', '###', '`'] as $marker) {
            $this->assertStringNotContainsString($marker, $draft);
        }
    }

    /**
     * Revisão U-1 / F-1 / F-2 — num mapa com a forma do 214: uma linha isolada de
     * Valor de Aquisição vale para TODAS as linhas de banco que se lhe seguem, um
     * título logo acima manda, e só um número colado à frase é um Valor de
     * Aquisição. Aceitar quando o banco anterior OU o seguinte batia deixava
     * passar 260.000€ por cima do BPI (100.000€).
     */
    public function test_a_standalone_acquisition_value_applies_to_every_bank_paragraph_that_follows_it(): void
    {
        $makeMap = function (): Proposal {
            $p = $this->makeProposal();
            $this->bank($p, ['bank_name' => 'CGD', 'valor_aquisicao' => '260.000,00', 'loan_amount' => '200.000,00', 'prestacao' => '859,41', 'impostos_escritura' => '10.822,02']);
            $this->bank($p, ['bank_name' => 'BPI', 'valor_aquisicao' => '100.000,00', 'loan_amount' => '100.000,00', 'prestacao' => '372,13', 'impostos_escritura' => '1.400,00']);
            $this->bank($p, ['bank_name' => 'UCI', 'valor_aquisicao' => '400.000,00', 'loan_amount' => '280.000,00', 'prestacao' => '1.422,46']);
            $this->bank($p, ['bank_name' => 'CA', 'valor_aquisicao' => '250.000,00', 'loan_amount' => '180.000,00', 'prestacao' => '597,66']);
            $this->bank($p, ['bank_name' => 'BANKINTER', 'valor_aquisicao' => '250.000,00', 'loan_amount' => '185.168,93', 'prestacao' => '647,18']);
            return $p;
        };

        $accepted = [
            // Chrome: a linha isolada vale para CA e Bankinter, ambos a 250.000€.
            "Valor de Aquisição: 250.000€\n\nO montante simulado pelo Banco CA é de 180.000€.\n\nO montante simulado pelo Banco BANKINTER é de 185.168,93€.",
            // T-2: a linha exata em negrito, por cima do parágrafo do CA.
            "**Valor de Aquisição:** 250.000€\n\nO montante simulado pelo Banco CA é de 180.000€.",
            // Títulos logo acima, com o valor certo.
            "Banco CGD:\n\nValor de Aquisição: 260.000€\n\nBanco BPI:\n\nValor de Aquisição: 100.000€",
            "Banco CGD:\nValor de Aquisição: 260.000€\nO montante simulado é de 200.000€.",
            // O valor no fim do bloco, sem nada depois.
            "O montante simulado pelo Banco UCI é de 280.000€.\n\nValor de Aquisição: 400.000€",
            // F-1: impostos sobre o valor de aquisição não são um Valor de Aquisição.
            'Adicionalmente, os impostos sobre o valor de aquisição são: BPI 1.400,00€, CGD 10.822,02€.',
            "Adicionalmente, os impostos IMT e Imposto do Selo sobre o valor de aquisição são:\nBanco CGD: 10.822,02€\nBanco BPI: 1.400,00€",
            // F-2: o número que não está colado à frase não conta; o que está antes conta.
            'No Banco BPI, o montante de empréstimo simulado é de 100.000€ para o mesmo valor de aquisição, com uma prestação mensal de 372,13€.',
            'No Banco CA, 250.000€ de valor de aquisição e um montante de 180.000€.',
        ];
        foreach ($accepted as $reply) {
            $draft = (new FineReportWriter($this->fakeProvider($reply)))->writeFor($makeMap(), 0)['draft'];
            $this->assertStringContainsString(str_replace('**', '', $reply), $draft);
        }

        // U-1: o banco anterior batia (CGD), o seguinte não (BPI).
        $this->assertDraftRejected($makeMap, "O montante simulado pelo Banco CGD é de 200.000€.\n\nValor de Aquisição: 260.000€\n\nO montante simulado pelo Banco BPI é de 100.000€.", 'Banco BPI');
        // U-1: o título manda (CGD 260.000€), mesmo com o CA a bater a seguir.
        $this->assertDraftRejected($makeMap, "Banco CGD:\nValor de Aquisição: 250.000€\nO montante simulado pelo Banco CA é de 180.000€.", 'Banco CGD');
        // U-1: o rascunho original do 214 — um só 260.000€ por cima de CGD, BPI e UCI.
        $this->assertDraftRejected($makeMap, "Valor de Aquisição: 260.000€\n\nO montante simulado pelo Banco CGD é de 200.000€.\n\nO montante simulado pelo Banco BPI é de 100.000€.\n\nO montante simulado pelo Banco UCI é de 280.000€.", 'Banco BPI');
        // T-2 antes das guardas: em negrito, com o valor errado, continua a ser visto.
        $this->assertDraftRejected($makeMap, "**Valor de Aquisição:** 260.000€\n\nO montante simulado pelo Banco CA é de 180.000€.", 'Banco CA');
        // F-2: um valor errado colado à frase continua rejeitado.
        $this->assertDraftRejected($makeMap, 'No Banco BPI, com um valor de aquisição de 250.000€, o montante simulado é de 100.000€.', 'Banco BPI');
    }

    /**
     * Revisão V-1…V-4 (última ronda desta guarda) — num mapa com a forma do 214:
     *  - V-1: o valor é o primeiro montante depois da frase sem outro rótulo pelo
     *    meio — as formas naturais por banco com um valor errado eram aceites;
     *  - V-2: parágrafos que continuam numa linha sem banco não cortam a
     *    sequência de bancos a seguir a uma linha isolada;
     *  - V-3: uma frase com vários bancos confere o valor de todos;
     *  - V-4: «impostos … sobre o valor de aquisição: N€» não é um valor.
     */
    public function test_acquisition_claims_read_the_first_amount_wrapped_runs_and_several_banks(): void
    {
        $makeMap = function (): Proposal {
            $p = $this->makeProposal();
            $this->bank($p, ['bank_name' => 'CGD', 'valor_aquisicao' => '260.000,00', 'loan_amount' => '200.000,00', 'prestacao' => '859,41', 'impostos_escritura' => '10.822,02']);
            $this->bank($p, ['bank_name' => 'BPI', 'valor_aquisicao' => '100.000,00', 'loan_amount' => '100.000,00', 'prestacao' => '372,13', 'impostos_escritura' => '1.400,00']);
            $this->bank($p, ['bank_name' => 'UCI', 'valor_aquisicao' => '400.000,00', 'loan_amount' => '280.000,00', 'prestacao' => '1.422,46']);
            $this->bank($p, ['bank_name' => 'CA', 'valor_aquisicao' => '250.000,00', 'loan_amount' => '180.000,00', 'prestacao' => '597,66']);
            $this->bank($p, ['bank_name' => 'BANKINTER', 'valor_aquisicao' => '250.000,00', 'loan_amount' => '185.168,93', 'prestacao' => '647,18']);
            return $p;
        };
        $accept = function (string $reply) use ($makeMap): void {
            $draft = (new FineReportWriter($this->fakeProvider($reply)))->writeFor($makeMap(), 0)['draft'];
            $this->assertStringContainsString($reply, $draft);
        };

        // V-1: cada forma natural com o valor errado (250.000€) é rejeitada; com o certo (100.000€), aceite.
        foreach ([
            'O valor de aquisição do Banco BPI é de %s.',
            'O valor de aquisição no BPI é de %s.',
            'Valor de aquisição (BPI): %s',
            'Valor de Aquisição – Banco BPI: %s',
            'O valor de aquisição considerado pelo BPI é de %s.',
            'O valor de aquisição, no Banco BPI, é de %s.',
        ] as $form) {
            $this->assertDraftRejected($makeMap, sprintf($form, '250.000€'), 'Banco BPI');
            $accept(sprintf($form, '100.000€'));
        }

        // V-1: outro rótulo entre a frase e o número — não é um Valor de Aquisição (sem a regra, 372,13€ seria o do BPI).
        $accept('No Banco BPI, o valor de aquisição e a prestação mensal de 372,13€ constam da FINE.');

        // V-2: o 214 original com os parágrafos a continuar numa linha sem banco — rejeitado nas três formas.
        $cgd = "O montante simulado pelo Banco CGD é de 200.000€.\nA prestação mensal é de 859,41€.";
        $bpi = "O montante simulado pelo Banco BPI é de 100.000€.\nA prestação mensal é de 372,13€.";
        $uci = "O montante simulado pelo Banco UCI é de 280.000€.\nA prestação mensal é de 1.422,46€.";
        $this->assertDraftRejected($makeMap, "Valor de Aquisição: 260.000€\n\n{$cgd}\n\n{$bpi}\n\n{$uci}", 'Banco BPI');
        $this->assertDraftRejected($makeMap, "Valor de Aquisição: 260.000€\n\n{$cgd}\n{$bpi}\n{$uci}", 'Banco BPI');
        $this->assertDraftRejected($makeMap, "Valor de Aquisição: 260.000€\n{$cgd}\n{$bpi}\n{$uci}", 'Banco BPI');
        // Revisão W-3: sem linha em branco a seguir à linha do valor, mas com parágrafos separados — a linha
        // que é só o valor não herda o banco (CGD) do parágrafo em que está.
        $this->assertDraftRejected($makeMap, "Valor de Aquisição: 260.000€\n{$cgd}\n\n{$bpi}\n\n{$uci}", 'Banco BPI');
        // …e aceite com a linha certa por cima de cada parágrafo, com e sem linhas em branco.
        $accept("Valor de Aquisição: 260.000€\n\n{$cgd}\n\nValor de Aquisição: 100.000€\n\n{$bpi}\n\nValor de Aquisição: 400.000€\n\n{$uci}");
        $accept("Valor de Aquisição: 260.000€\n{$cgd}\nValor de Aquisição: 100.000€\n{$bpi}\nValor de Aquisição: 400.000€\n{$uci}");

        // V-3: vários bancos na frase — todos têm de bater.
        $accept('No CA e no Bankinter, com um valor de aquisição de 250.000€, o montante simulado é de 180.000€.');
        $this->assertDraftRejected($makeMap, 'Na CGD e no BPI, com um valor de aquisição de 260.000€, o montante simulado é de 200.000€.', 'Banco BPI');

        // V-4: impostos sobre o valor de aquisição, com o montante logo a seguir.
        $accept('Os impostos IMT e Selo sobre o valor de aquisição: 10.822,02€.');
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
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '570,00', 'seguro_vida' => '25,00', 'despesas_totais' => '600,00']);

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
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '600,00', 'despesas_totais' => '600,00']);

        ProposalClientReport::create([
            'proposal_id' => $p->id,
            'body'        => 'Texto escrito à mão pela GC.',
            'status'      => 'draft',
        ]);

        // LF-100211: o FineReportWriter tem binding contextual do provider (espera
        // longa em 429), que ganha a um instance() de MidaProvider — o fake entra
        // pelo próprio writer.
        $this->app->instance(FineReportWriter::class, new FineReportWriter($this->fakeProvider('Rascunho da Mida.')));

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

    // LF-100233 — deleteFine never touches the map (the GC may have corrected
    // values by hand), so hasOffer() alone cannot tell a genuine offer from one
    // whose supporting FINE is gone. writeFor() must exclude it instead of
    // reporting it as if a FINE still backed it.

    private function fine(Proposal $p, array $attrs = []): \App\Models\BankFine
    {
        return \App\Models\BankFine::create(array_merge([
            'proposal_id' => $p->id,
            'path'        => 'fines/test-' . uniqid() . '.pdf',
        ], $attrs));
    }

    public function test_bank_whose_source_fine_was_deleted_is_excluded_from_the_draft(): void
    {
        $p = $this->makeProposal();
        $fine = $this->fine($p, ['bank_name' => 'BPI']);
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '600,00', 'despesas_totais' => '600,00']);
        $this->bank($p, ['bank_name' => 'BPI', 'prestacao' => '700,00', 'despesas_totais' => '700,00', 'source_bank_fine_id' => $fine->id]);
        $fine->delete(); // deleteFine() never touches the map — BPI's cells survive

        $captured = new \stdClass();
        $writer = new FineReportWriter($this->fakeProvider('Resumo por banco.', $captured));
        $result = $writer->writeFor($p, 0);

        $this->assertSame(['BPI'], $result['excluded_banks']);
        $this->assertStringNotContainsString('BPI', $captured->user);
        $this->assertStringContainsString('CGD', $captured->user);
    }

    public function test_bank_whose_source_fine_still_exists_is_not_excluded(): void
    {
        $p = $this->makeProposal();
        $fine = $this->fine($p, ['bank_name' => 'CGD']);
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '600,00', 'despesas_totais' => '600,00', 'source_bank_fine_id' => $fine->id]);

        $writer = new FineReportWriter($this->fakeProvider('Resumo por banco.'));
        $result = $writer->writeFor($p, 0);

        $this->assertSame([], $result['excluded_banks']);
    }

    public function test_bank_whose_source_fine_was_purged_is_excluded_like_a_deleted_one(): void
    {
        // Uma FINE expurgada por RGPD (linha fica, ficheiro não) já não sustenta
        // a oferta — conta como apagada, como no finesForScenario.
        $p = $this->makeProposal();
        $live = $this->fine($p, ['bank_name' => 'CGD']);
        $purged = $this->fine($p, ['bank_name' => 'BPI']);
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '600,00', 'despesas_totais' => '600,00', 'source_bank_fine_id' => $live->id]);
        $this->bank($p, ['bank_name' => 'BPI', 'prestacao' => '700,00', 'despesas_totais' => '700,00', 'source_bank_fine_id' => $purged->id]);
        $purged->forceFill(['purged_at' => now()])->save();

        $captured = new \stdClass();
        $result = (new FineReportWriter($this->fakeProvider('Resumo por banco.', $captured)))->writeFor($p, 0);

        // Âncora: a CGD, com FINE viva, segue; só a BPI sai.
        $this->assertStringContainsString('CGD', $captured->user);
        $this->assertSame(['BPI'], $result['excluded_banks']);
        $this->assertStringNotContainsString('BPI', $captured->user);
    }

    public function test_bank_never_tracked_by_a_fine_is_not_treated_as_orphaned(): void
    {
        // A manually-typed column (no source_bank_fine_id at all) is a
        // legitimate map entry, per design — never a "deleted FINE" false
        // positive.
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '600,00', 'despesas_totais' => '600,00']);

        $writer = new FineReportWriter($this->fakeProvider('Resumo por banco.'));
        $result = $writer->writeFor($p, 0);

        $this->assertSame([], $result['excluded_banks']);
        $this->assertStringContainsString('CGD', $result['draft']);
    }

    public function test_all_banks_orphaned_rejects_with_a_specific_message(): void
    {
        $p = $this->makeProposal();
        $fine = $this->fine($p, ['bank_name' => 'CGD']);
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '600,00', 'despesas_totais' => '600,00', 'source_bank_fine_id' => $fine->id]);
        $fine->delete();

        $writer = new FineReportWriter($this->fakeProvider('unused'));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('perderam a FINE');
        $writer->writeFor($p, 0);
    }

    public function test_endpoint_reports_excluded_banks_in_the_response(): void
    {
        config(['services.fine.enabled' => true]);

        $gc = $this->userWithRole('CreditTeamManager');
        $p = $this->makeProposal();
        $p->forceFill(['credit_manager_id' => $gc->id])->save();
        $fine = $this->fine($p, ['bank_name' => 'BPI']);
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '600,00', 'despesas_totais' => '600,00']);
        $this->bank($p, ['bank_name' => 'BPI', 'prestacao' => '700,00', 'despesas_totais' => '700,00', 'source_bank_fine_id' => $fine->id]);
        $fine->delete();

        $this->app->instance(FineReportWriter::class, new FineReportWriter($this->fakeProvider('Resumo por banco.')));

        $res = $this->actingAs($gc)->postJson(route('process.client-report.ai-draft', ['id' => $p->id]), ['scenario_index' => 0]);

        $res->assertOk()->assertJson(['success' => true, 'excluded_banks' => ['BPI']]);
    }

    public function test_endpoint_creates_a_report_row_when_none_exists(): void
    {
        config(['services.fine.enabled' => true]);

        $gc = $this->userWithRole('CEO');
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '600,00', 'despesas_totais' => '600,00']);

        $this->assertDatabaseMissing('proposal_client_reports', ['proposal_id' => $p->id]);

        // LF-100211: o FineReportWriter tem binding contextual do provider (espera
        // longa em 429), que ganha a um instance() de MidaProvider — o fake entra
        // pelo próprio writer.
        $this->app->instance(FineReportWriter::class, new FineReportWriter($this->fakeProvider('Rascunho novo.')));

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
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '600,00', 'despesas_totais' => '600,00']);
        // LF-100211: o FineReportWriter tem binding contextual do provider (espera
        // longa em 429), que ganha a um instance() de MidaProvider — o fake entra
        // pelo próprio writer.
        $this->app->instance(FineReportWriter::class, new FineReportWriter($this->fakeProvider('ok')));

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
        // LF-100211: o FineReportWriter tem binding contextual do provider (espera
        // longa em 429), que ganha a um instance() de MidaProvider — o fake entra
        // pelo próprio writer.
        $this->app->instance(FineReportWriter::class, new FineReportWriter($this->fakeProvider('unused')));

        $this->actingAs($gc)
            ->postJson(route('process.client-report.ai-draft', ['id' => $p->id]), ['scenario_index' => 0])
            ->assertNotFound();
    }
}
