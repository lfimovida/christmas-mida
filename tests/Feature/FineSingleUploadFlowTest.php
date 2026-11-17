<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Fine\FineExtractionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1108 — upload ÚNICO de FINEs com atribuição automática do banco.
 *
 * Decisão 28/08 (Francisco): os botões "Analisar FINE" por coluna saem; fica só
 * o "Adiciona mais FINES" em baixo, que passa a correr a extração. A caixa de
 * revisão ganha um dropdown de bancos com o MAIS PROVÁVEL pré-selecionado
 * (BankNameMatcher sobre o mutuante da Secção 1) e escolha manual quando a
 * confiança é baixa.
 *
 * Duas metades:
 *  - servidor: analyzeFine aceita `bank_options` (as colunas do mapa) e devolve
 *    `suggested_bank` — a opção que designa canonicamente o MESMO banco que o
 *    mutuante extraído; null é o sinal de baixa confiança;
 *  - editor: guardas de fonte (como SimMapFinePrefillTest) sobre Detail.jsx,
 *    fixando as linhas cuja remoção traz os bugs de volta — uma FINE escreve
 *    numa ÚNICA coluna (a escolhida no dropdown, invariante da LF-1127), o
 *    aviso «já tinha valores» e o disparo da auto-simulação do seguro (LF-1099).
 */
class FineSingleUploadFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        config(['services.fine.enabled' => true]);
        Storage::fake('private');
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function makeCreditProposal(User $creator, ?User $gc = null): Proposal
    {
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
            'creator_id'         => $creator->id,
            'credit_manager_id'  => $gc?->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
        ]);
    }

    /** Stub the AI/PDF pipeline: the only thing that varies here is mutuante_nome. */
    private function stubExtraction(?string $mutuanteNome): void
    {
        $this->mock(FineExtractionService::class, function ($mock) use ($mutuanteNome) {
            $mock->shouldReceive('extractFromPdf')->andReturn([
                'extracted' => [
                    'mutuante_nome' => ['value' => $mutuanteNome, 'raw' => $mutuanteNome],
                    'prazo_meses'   => ['value' => 360, 'raw' => '360'],
                ],
                'confidence'   => ['mutuante_nome' => 0.99],
                'mapped'       => ['prazo' => ['value' => '30 anos', 'source' => 'prazo_meses', 'confidence' => 0.9]],
                'scenarios'    => [],
                'raw_response' => '{}',
            ]);
        });
    }

    /** @return \Illuminate\Testing\TestResponse */
    private function analyze(?string $mutuanteNome, array $bankOptions = [], array $extra = [])
    {
        $this->stubExtraction($mutuanteNome);

        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'), $gc);

        $payload = ['fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')] + $extra;
        if ($bankOptions !== []) {
            $payload['bank_options'] = $bankOptions;
        }

        return $this->actingAs($gc)->post(route('process.analyze-fine', $proposal->id), $payload);
    }

    // ---- servidor: suggested_bank ---------------------------------------

    public function test_the_matching_column_is_suggested_for_a_long_registered_name(): void
    {
        $this->analyze('Banco Santander Totta, S.A.', ['CGD', 'BPI', 'SANTANDER'])
            ->assertStatus(200)
            ->assertJson([
                'success'        => true,
                'suggested_bank' => 'SANTANDER',
                'fine_bank_name' => 'Banco Santander Totta, S.A.',
            ]);
    }

    /** O resíduo da LF-100132: "Caixa Agrícola" é o CA, não um desconhecido. */
    public function test_caixa_agricola_suggests_the_ca_column(): void
    {
        $this->analyze('Caixa Agrícola', ['CGD', 'BPI', 'CA'])
            ->assertStatus(200)
            ->assertJson(['suggested_bank' => 'CA']);
    }

    public function test_an_unknown_mutuante_yields_no_suggestion(): void
    {
        // null = baixa confiança: o dropdown fica por escolher, a GC decide.
        $this->analyze('Banco Desconhecido Qualquer', ['CGD', 'BPI', 'CA'])
            ->assertStatus(200)
            ->assertJson(['suggested_bank' => null]);
    }

    public function test_an_unreadable_mutuante_yields_no_suggestion(): void
    {
        $this->analyze(null, ['CGD', 'BPI'])
            ->assertStatus(200)
            ->assertJson(['suggested_bank' => null, 'fine_bank_name' => null]);
    }

    public function test_the_atual_pseudo_column_is_never_suggested(): void
    {
        // "ATUAL" (Transferência) é o empréstimo atual do cliente, não um banco.
        $this->analyze('Atual', ['ATUAL', 'CGD'])
            ->assertStatus(200)
            ->assertJson(['suggested_bank' => null]);
    }

    public function test_without_bank_options_the_response_still_works(): void
    {
        // Compatibilidade: um pedido sem bank_options (ou um frontend antigo)
        // continua a analisar; só não há sugestão.
        $this->analyze('Banco BPI', [])
            ->assertStatus(200)
            ->assertJson(['success' => true, 'suggested_bank' => null]);
    }

    public function test_a_target_column_is_no_longer_required_to_analyze(): void
    {
        // O coração da LF-1108: analisar SEM bank_name (a antiga coluna de
        // destino) tem de funcionar — o banco decide-se depois, na revisão.
        $this->analyze('Caixa Geral de Depósitos', ['CGD', 'BPI'])
            ->assertStatus(200)
            ->assertJson(['success' => true, 'suggested_bank' => 'CGD', 'bank_mismatch' => false]);
    }

    // ---- editor: guardas de fonte sobre Detail.jsx -----------------------

    private function detailSource(): string
    {
        return file_get_contents(base_path('resources/js/Pages/ProcessManagement/Detail.jsx'));
    }

    private function slice(string $from, int $length): string
    {
        $src = $this->detailSource();
        $start = strpos($src, $from);
        $this->assertNotFalse($start, "anchor not found in Detail.jsx: {$from}");

        return substr($src, $start, $length);
    }

    /** Decisão 28/08: os botões "Analisar FINE" por coluna saíram de vez. */
    public function test_the_per_column_analyze_buttons_are_gone(): void
    {
        $src = $this->detailSource();

        $this->assertStringNotContainsString('Analisar FINE', $src);
        $this->assertStringNotContainsString('openFinePicker(index)', $src);
    }

    /**
     * Invariante verificado na LF-1127: UMA FINE escreve numa ÚNICA coluna por
     * separador — a do banco ESCOLHIDO no dropdown, resolvida por identidade
     * canónica (nunca por índice). Só existe UMA escrita no loop de aplicação.
     */
    public function test_one_fine_writes_exactly_one_column(): void
    {
        $src = $this->detailSource();

        // LF-100380: a coluna do banco é a da OFERTA escolhida no diálogo (a
        // principal, a da FINE substituída, ou a nova com o seu nome).
        $this->assertStringContainsString('let col = fineTargetColumnIndex(clone, bankName, columnTarget);', $src);
        // Revisão L-17: a coluna criada leva os valores do processo; continua a ser UMA.
        $this->assertStringContainsString('if (col < 0) col = simAppendBankColumn(clone, columnName, fineColumnSeeds);', $src);
        // LF-1163: a escrita passou para simFineApplyCell (que limpa a
        // proveniência do imposto de escritura); continua a ser UMA chamada, na
        // coluna escolhida, e nenhuma escrita direta numa célula sobra no loop.
        // Que o helper só escreve a coluna `col`: tests/js/simMapDeedTaxes.test.mjs.
        $this->assertSame(
            1,
            preg_match_all('/simFineApplyCell\(\s*clone\s*,\s*f\.bucket\s*,\s*f\.col\s*,\s*col\s*,\s*f\.proposed\s*\)/', $src),
            'the FINE apply loop must have exactly one cell write, into the chosen bank column'
        );
        $this->assertSame(1, substr_count($src, 'simFineApplyCell('), 'a second FINE cell write appeared in Detail.jsx');
        $this->assertSame(0, preg_match_all('/clone\[f\.bucket\]\[f\.col\]\[/', $src), 'a direct cell write bypasses simFineApplyCell');
    }

    /** LF-1127 (aprovado): aviso informativo quando o separador já tinha valores. */
    public function test_the_prior_values_toast_is_informational_and_present(): void
    {
        // Do início do cálculo ao disparo das cotações: o bloco cresceu e uma
        // janela fixa de 5000 caracteres já não chegava ao toast.
        $src = $this->detailSource();
        $start = strpos($src, 'let targetHadValues = false;');
        $end = strpos($src, 'runAutoLifeQuotes(autoQuoteTargets);', (int) $start);
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $block = substr($src, $start, $end - $start);

        $this->assertStringContainsString('A coluna deste banco já tinha valores', $block);
        $this->assertStringContainsString("type: 'info'", $block);
        // LF-100211 (U2): mede a COLUNA do banco, não o separador inteiro.
        $this->assertStringContainsString('simColumnIsFilled(next[idx], colBefore)', $block);
        $this->assertStringNotContainsString('if (simScenarioIsFilled(next[idx])) targetHadValues = true;', $block);
    }

    /**
     * LF-100211 (U1): uma análise falhada deixava só um toast de ~4 s. O erro
     * fica ao pé do «Adiciona mais FINES», com «Tentar de novo», até ser fechado
     * ou até outra FINE ser carregada.
     */
    public function test_a_failed_analysis_leaves_a_persistent_inline_error_with_retry(): void
    {
        $src = $this->detailSource();

        $this->assertStringContainsString("setFineError({ message, fileName: file.name || '' });", $src);
        $this->assertStringContainsString('data-testid="fine-analyze-error"', $src);
        $this->assertStringContainsString('Tentar de novo', $src);
        $this->assertStringContainsString('retry: () => analyzeFineFile(lastFineFileRef.current)', $src);
        // Um novo carregamento limpa o erro anterior: depois de guardar o
        // ficheiro (para o «Tentar de novo») e antes de começar a análise. A
        // LF-1405 r2 guarda ali também o separador ativo, por isso a ordem é o
        // que se fixa, não a adjacência.
        $analyze = $this->slice('const analyzeFineFile = async (file) => {', 1200);
        $remember = strpos($analyze, 'lastFineFileRef.current = file;');
        $clear = strpos($analyze, 'setFineError(null);');
        $start = strpos($analyze, 'setFineAnalyzing(true);');
        $this->assertNotFalse($remember);
        $this->assertNotFalse($clear, 'a new upload must clear the previous inline error');
        $this->assertNotFalse($start);
        $this->assertLessThan($clear, $remember, 'the file is kept for the retry before the error is cleared');
        $this->assertLessThan($start, $clear, 'the error is cleared before the new analysis starts');
    }

    /**
     * LF-100211 (U2): aplicar uma FINE já não muda o separador ativo em
     * silêncio — só quando o aberto ficou vazio, e o toast diz para onde.
     */
    public function test_applying_a_fine_keeps_the_active_tab_unless_it_is_empty(): void
    {
        $src = $this->detailSource();
        $block = $this->slice('let keepIdx = activeIdx;', 1200);

        $this->assertStringContainsString('!simScenarioIsFilled(next[activeIdx])', $block);
        $this->assertStringContainsString('Valores aplicados em:', $block);
        $this->assertStringNotContainsString('setActiveIdx(appliedIdx)', $src);
    }

    /** Revisão L-17: a coluna que a FINE cria nasce com os valores do processo. */
    public function test_a_column_created_by_a_fine_is_seeded_with_the_process_values(): void
    {
        $src = $this->detailSource();

        $this->assertStringContainsString('simAppendBankColumn(clone, columnName, fineColumnSeeds)', $src);
        $this->assertStringContainsString('valorAquisicao: defaultAcquisition ? simFmtMoney(simParseNum(defaultAcquisition)) :', $src);
        $this->assertStringContainsString('valorEmprestimo: defaultLoanCapital ? simFmtMoney(simParseNum(defaultLoanCapital)) :', $src);
    }

    /** Revisão L-18: o botão do rascunho diz que está à espera do serviço de IA. */
    public function test_the_ai_draft_button_says_it_is_waiting_for_the_ai_service(): void
    {
        $block = $this->slice('const [aiSlow, setAiSlow] = useState(false);', 400);
        $this->assertStringContainsString('setTimeout(() => setAiSlow(true), 15000)', $block);
        $this->assertStringContainsString("{aiSlow ? 'A aguardar o serviço de IA…' : 'A gerar…'}", $this->detailSource());
    }

    /**
     * LF-100211 (B1): um separador criado por uma FINE não copia as colunas
     * vazias; numa Transferência mantém sempre a ATUAL. A regra está em
     * fineNewScenario (tests/js/simFineNewTab.test.mjs).
     */
    public function test_a_fine_created_tab_only_keeps_the_current_loan_column(): void
    {
        $src = $this->detailSource();

        // O separador de partida é o que estava ativo QUANDO a FINE foi
        // analisada (LF-1405 r2: targetIdx, o mesmo da pré-visualização).
        $this->assertMatchesRegularExpression(
            '/fineNewScenario\(\s*next\[targetIdx\]\s*\|\|\s*next\[0\]\s*,\s*group\.type\s*,\s*\{\s*isTransfer\s*,\s*seeds:\s*fineColumnSeeds\s*,\s*scenarios:\s*next\s*,\s*\.\.\.scenarioExtra\s*\}\s*\)/',
            $src
        );
        $this->assertMatchesRegularExpression('/const targetIdx = fineClampActiveIdx\(fineReview\.activeIdx \?\? activeIdx, next\.length\);/', $src);
        // Nenhum separador novo copia o anterior à mão (sem passar pela regra B1).
        $this->assertDoesNotMatchRegularExpression('/next = \[\.\.\.next, (JSON\.parse|structuredClone|\{\s*\.\.\.next)/', $src);
    }

    /**
     * LF-1099: aplicar uma FINE dispara a simulação automática do NOSSO seguro
     * para a coluna preenchida; a falha deixa a célula manual com "recalcular".
     */
    public function test_applying_a_fine_triggers_the_automatic_life_quote(): void
    {
        $src = $this->detailSource();

        $this->assertStringContainsString('runAutoLifeQuotes(autoQuoteTargets);', $src);
        $this->assertStringContainsString('recalcular', $src);
        // O botão grande por coluna saiu — a simulação é automática.
        $this->assertStringNotContainsString('Simular o nosso seguro', $src);
    }

    /**
     * A auto-cotação nunca escreve por cima de um valor que a GC pôs à mão
     * (célula preenchida sem proveniência do simulador).
     */
    public function test_the_auto_quote_never_overwrites_a_manual_insurance_value(): void
    {
        $block = $this->slice('const manualSeguro =', 400);

        $this->assertStringContainsString('seguroVidaFonte', $block);
        $this->assertStringContainsString('if (!manualSeguro)', $block);
    }

    /** Endurecimento da LF-1127: trocar de processo remonta o cartão do mapa. */
    public function test_the_simulation_map_card_is_keyed_by_proposal(): void
    {
        $this->assertMatchesRegularExpression(
            '/<SimulationMapCard\s+key=\{proposal\?\.id\}/',
            $this->detailSource()
        );
    }

    /** O dropdown de revisão existe e a aplicação exige um banco escolhido. */
    public function test_the_review_dialog_carries_the_bank_dropdown(): void
    {
        $src = $this->detailSource();

        $this->assertStringContainsString('Banco desta FINE', $src);
        $this->assertStringContainsString('changeFineReviewBank', $src);
        $this->assertStringContainsString('disabled={fineSubmitting || !fineReview.bankName || fineChoiceMissing(fineReview)}', $src);
    }

    // ---- revisão 28/08: F3 (coluna ATUAL renomeada) e F4 (mutuante ruído) --

    /**
     * F3 — uma GC renomeia a coluna do empréstimo atual para "BCP ATUAL".
     * Sem a regra do token, "BCP ATUAL" canonicaliza para MILLENNIUM e uma
     * FINE do BCP era confiadamente pré-selecionada por cima da baseline do
     * cliente. A coluna simples "BCP" continua a ser sugerida normalmente.
     */
    public function test_a_gc_renamed_current_loan_column_is_never_suggested(): void
    {
        // Só a coluna renomeada existe: NENHUMA sugestão (baixa confiança).
        $this->analyze('Millennium BCP', ['BCP ATUAL', 'CGD'])
            ->assertStatus(200)
            ->assertJson(['suggested_bank' => null]);
    }

    public function test_the_plain_bank_column_is_still_suggested_next_to_a_renamed_current_one(): void
    {
        $this->analyze('Millennium BCP', ['BCP ATUAL', 'BCP', 'CGD'])
            ->assertStatus(200)
            ->assertJson(['suggested_bank' => 'BCP']);
    }

    /** F3 — o dropdown JS usa o MESMO espelho (nunca `!== 'ATUAL'` a seco). */
    public function test_the_review_dropdown_excludes_renamed_current_loan_columns(): void
    {
        $src = $this->detailSource();

        $this->assertStringContainsString('.filter(b => b && !simBankIsCurrentLoan(b))', $src);
        $this->assertStringNotContainsString("simBankCanonical(b) !== 'ATUAL'", $src);
    }

    /**
     * F4 — mutuante ilegível-mas-não-vazio (ruído de OCR): o servidor não tem
     * sugestão e o editor NÃO pode pré-selecionar a "(nova coluna)" com o nome
     * de lixo — fica por escolher, com o aviso âmbar; a opção de nova coluna
     * continua disponível mas nunca selecionada.
     */
    public function test_an_ocr_noise_mutuante_yields_no_suggestion(): void
    {
        $this->analyze('B4NC0 ~Xy#! Qq', ['CGD', 'BPI', 'CA'])
            ->assertStatus(200)
            ->assertJson([
                'suggested_bank' => null,
                'fine_bank_name' => 'B4NC0 ~Xy#! Qq',
            ]);
    }

    public function test_without_a_suggestion_nothing_is_preselected(): void
    {
        $src = $this->detailSource();

        $this->assertStringContainsString("const initialBank = suggestedBank || '';", $src);
        $this->assertStringNotContainsString(
            'suggestedBank || (newColumnOption',
            $src,
            'a garbage-named "(nova coluna)" must never be preselected — null + amber hint'
        );
    }
}
