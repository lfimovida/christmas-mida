<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The two FINE bugs L&F hit on 26/08, both in the Mapa de Simulações.
 *
 * 1. "o sistema apaga sempre a parcela anterior" / "meti novamente o BPI apagou
 *    tudo" / "meti o santander apareceu os restantes". Nothing was ever deleted
 *    — verified in the DB after each of four submissions. Every process starts
 *    with one untyped, empty tab ("Cenário 1"); a FINE carrying a scenario type
 *    appended a SECOND tab beside it and switched there, leaving the empty one
 *    behind as the permanent FIRST tab. Clicking it showed a blank map, which
 *    reads exactly like deletion, and the next FINE switched back and made the
 *    data "reappear".
 *
 * 2. Only the FIRST bank got the FINE's "Valor de Aquisição" and "Valor do
 *    empréstimo". Both are seeded on every scenario from the process, so the
 *    "never overwrite what the GC typed" rule read the seed as her work and left
 *    them unchecked for every later bank. Measured on process 5012: Santander
 *    255.000/204.000 against 2.000/950.000 on CGD, CA and Bankinter — the map
 *    compared one real loan against the placeholder on the other three.
 *
 * Detail.jsx has no JS harness here, so — like SimMapConflictRecoveryTest and
 * SimMapPayloadCoverageTest — these are source-level guards, each pinning the
 * one line whose removal brings the bug back.
 */
class SimMapFinePrefillTest extends TestCase
{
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

    /** The branch that decides which scenario tab a FINE group lands on. */
    private function scenarioTargetBranch(): string
    {
        return $this->slice('const targets = fineGroupTargets(next', 2400);
    }

    /** The builder that decides which fields come pre-checked in the dialog. */
    private function buildFieldsBlock(): string
    {
        return $this->slice('const seededFromProcess = {', 2600);
    }

    /**
     * Bug 1. An untyped, still-empty tab must be adopted, never left behind.
     * simScenarioIsFilled is the same predicate the tab strip uses for its
     * "vazio" badge, and it already ignores valorAquisicao/valorEmprestimo —
     * the seeds — so a tab holding only those still counts as empty.
     */
    public function test_a_fine_adopts_an_empty_untyped_scenario_instead_of_appending(): void
    {
        // Revisão O-1: a escolha do separador vive em fineGroupTargets (testada
        // em tests/js/fineReviewTargets.test.mjs); aqui fica a aplicação.
        $targets = file_get_contents(base_path('resources/js/lib/fineReview.js'));
        $this->assertStringContainsString('simScenarioIsFilled', $targets);
        $this->assertStringContainsString('!types[i]', $targets);

        $branch = $this->scenarioTargetBranch();
        $this->assertMatchesRegularExpression(
            '/next\[idx\]\s*=\s*\{[^}]*type:\s*group\.type/',
            $branch,
            'the adopted tab must take the FINE scenario type'
        );
    }

    /**
     * The adopted tab must drop its "Cenário 1" name, or the strip keeps calling
     * a mista offer "Cenário 1".
     */
    public function test_the_adopted_scenario_loses_its_placeholder_name(): void
    {
        $this->assertMatchesRegularExpression(
            '/next\[idx\]\s*=\s*\{[^}]*name:\s*\'\'/',
            $this->scenarioTargetBranch()
        );
    }

    /** Appending stays the fallback — only when nothing is adoptable. */
    public function test_appending_a_new_scenario_is_still_the_fallback(): void
    {
        $branch = $this->scenarioTargetBranch();

        // LF-1405: o separador novo parte do destino da FINE (targetIdx).
        $this->assertStringContainsString('fineNewScenario(next[targetIdx] || next[0], group.type, { isTransfer, seeds: fineColumnSeeds, scenarios: next, ...scenarioExtra })', $branch);
        $this->assertMatchesRegularExpression(
            "/target\\.kind === 'adopt'[\\s\\S]*target\\.kind === 'new'/",
            $branch,
            'adoption must be tried before appending'
        );
    }

    /**
     * Revisão O-1: a pré-visualização (buildFineGroups) e a aplicação resolvem o
     * separador de cada bloco com o MESMO helper — antes a pré-visualização usava
     * o primeiro separador do tipo e a aplicação um separador novo.
     */
    public function test_the_review_bank_options_come_from_every_tab(): void
    {
        // Revisão O-2: com «Cenário 1» aberto, um banco com coluna só noutro
        // separador não era reconhecido. fineBankOptions: tests/js/fineBankOptions.test.mjs.
        $analyze = $this->slice('const analyzeFineFile = async', 4000);

        // LF-100380: com as FINEs, para uma coluna só de oferta aparecer pelo banco.
        $this->assertStringContainsString('const mapBanks = fineBankOptions(scenariosRef.current, activeIdx, bankFines);', $analyze);
        $this->assertStringContainsString("for (const b of mapBanks.slice(0, 50)) {", $analyze);
        $this->assertStringContainsString('const columnOptions = mapBanks', $analyze);
        $this->assertStringNotContainsString('for (const b of banks)', $analyze);
    }

    public function test_the_review_preview_and_the_apply_resolve_the_same_target_tab(): void
    {
        $src = $this->detailSource();

        $this->assertSame(2, substr_count($src, 'fineGroupTargets('), 'buildFineGroups and applyFineReview');
        $this->assertStringNotContainsString('scenariosRef.current.find(s => s.type === group.type)', $src);
        $preview = $this->slice('const buildFineGroups = ', 5000);
        // LF-1405: os dois partem do separador ativo QUANDO a FINE foi analisada
        // (o índice guardado na revisão), limitado da mesma forma. A escolha do
        // destino a partir desse índice é testada em tests/js/fineReviewTargets.test.mjs.
        $this->assertStringContainsString('fineGroupTargets(scenariosRef.current, groups, fineClampActiveIdx(scenarioOpts.activeIdx ?? activeIdx, scenariosRef.current.length), scenarioOpts)', $preview);
        $this->assertStringContainsString("isNew: !!group.type && target.kind !== 'existing'", $preview);

        $apply = $this->slice('const targetIdx = fineClampActiveIdx(', 400);
        $this->assertStringStartsWith('const targetIdx = fineClampActiveIdx(fineReview.activeIdx ?? activeIdx, next.length);', $apply);
        $this->assertStringContainsString('const targets = fineGroupTargets(next, groups || [], targetIdx, {', $apply);
    }

    /**
     * LF-1405: a FINE vai para o cenário ATIVO no mapa. O índice é lido quando
     * a análise começa (mudar de separador durante «A analisar…» não muda o
     * destino) e guardado na revisão; cada reconstrução da pré-visualização
     * (trocar o banco, o tipo de cenário, a escolha do conflito) tem de o levar,
     * senão a pré-visualização mostra um separador e a aplicação escreve noutro.
     */
    public function test_the_fine_targets_the_tab_active_when_it_was_analysed(): void
    {
        $analyze = $this->slice('const analyzeFineFile = async', 6000);
        $this->assertStringContainsString('const analysedIdx = activeIdx;', $analyze);
        $this->assertStringContainsString('groups: buildFineGroups(rawGroups, initialBank, threshold, undefined, { activeIdx: analysedIdx }),', $analyze);
        $this->assertStringContainsString('activeIdx: analysedIdx,', $analyze);

        $this->assertStringContainsString('activeIdx: review.activeIdx,', $this->slice('const fineReviewScenarioOpts = (review) => ({', 300));

        preg_match_all('/(?<!const )\bbuildFineGroups\(([^\n]*)/', $this->detailSource(), $calls);
        $this->assertGreaterThanOrEqual(4, count($calls[1]), 'the rebuild paths were not found');
        foreach ($calls[1] as $args) {
            $this->assertMatchesRegularExpression('/activeIdx: (analysedIdx|prev\.activeIdx)|fineReviewScenarioOpts\(/', $args, "buildFineGroups without the stored active tab: {$args}");
        }
    }

    /**
     * Bug 2. A cell still holding the process seed is nobody's edit, so the
     * FINE's own figure must come pre-checked.
     */
    public function test_the_process_seed_does_not_count_as_a_gc_edit(): void
    {
        $block = $this->buildFieldsBlock();

        $this->assertStringContainsString('valorAquisicao: defaultAcquisition', $block);
        $this->assertStringContainsString('valorEmprestimo: defaultLoanCapital', $block);
        $this->assertStringContainsString('isUntouchedSeed', $block);
    }

    /** The pre-check rule itself must consult the seed test. */
    public function test_the_checked_default_consults_the_seed_test(): void
    {
        $this->assertMatchesRegularExpression(
            '/checked:\s*!conflict\s*&&\s*\(current === \'\'\s*\|\|\s*current == null\s*\|\|\s*isUntouchedSeed\(key, current\)\)/',
            $this->buildFieldsBlock()
        );
    }

    /**
     * A real edit must still be protected: the seed test compares the cell
     * against the seed, so anything else stays unchecked.
     */
    public function test_a_value_the_gc_typed_is_still_left_unchecked(): void
    {
        $block = $this->buildFieldsBlock();

        $this->assertMatchesRegularExpression(
            '/String\(current\)\.trim\(\)\s*===\s*String\(seededFromProcess\[key\]\)\.trim\(\)/',
            $block,
            'the seed test must be an equality check against the seed, not a blanket pre-check'
        );
        $this->assertStringContainsString("seededFromProcess[key] !== ''", $block);
    }

    /**
     * The "N cenário(s) criado(s)" toast must count actual appends. Computing it
     * up front overcounted as soon as adoption existed.
     */
    public function test_the_created_counter_is_incremented_where_scenarios_are_appended(): void
    {
        $src = $this->detailSource();

        $this->assertStringContainsString('let created = 0;', $src);
        $this->assertStringContainsString('created += 1;', $src);
        $this->assertStringNotContainsString(
            'const created = Object.entries(',
            $src,
            'the pre-computed counter is what overcounted; it must not come back'
        );
    }

    /** LF-100451 — a ligação à UI: o conflito vem do valor do pedido e o aviso do desvio. */
    public function test_the_acquisition_precedence_and_stale_banner_are_wired(): void
    {
        $src = $this->detailSource();

        $this->assertStringContainsString(
            "key === 'valorAquisicao' ? fineAcquisitionConflict(info.value, defaultAcquisition) : null",
            $src
        );
        $this->assertStringContainsString('f.conflict &&', $src);
        $this->assertStringContainsString('fica o do pedido', $src);
        $this->assertStringContainsString('simAcquisitionDrift(scenarios, defaultAcquisition)', $src);
        $this->assertMatchesRegularExpression('/acquisitionDrift\.length > 0 && \(/', $src);
        $this->assertStringContainsString('simApplyAcquisition(prev, defaultAcquisition)', $src);
    }
}
