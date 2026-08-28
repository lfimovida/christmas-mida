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
        return $this->slice('let idx = group.type', 1800);
    }

    /** The builder that decides which fields come pre-checked in the dialog. */
    private function buildFieldsBlock(): string
    {
        return $this->slice('const seededFromProcess = {', 1800);
    }

    /**
     * Bug 1. An untyped, still-empty tab must be adopted, never left behind.
     * simScenarioIsFilled is the same predicate the tab strip uses for its
     * "vazio" badge, and it already ignores valorAquisicao/valorEmprestimo —
     * the seeds — so a tab holding only those still counts as empty.
     */
    public function test_a_fine_adopts_an_empty_untyped_scenario_instead_of_appending(): void
    {
        $branch = $this->scenarioTargetBranch();

        $this->assertStringContainsString('simScenarioIsFilled', $branch);
        $this->assertStringContainsString('!s.type', $branch);
        $this->assertMatchesRegularExpression(
            '/next\[adoptIdx\]\s*=\s*\{[^}]*type:\s*group\.type/',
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
            '/next\[adoptIdx\]\s*=\s*\{[^}]*name:\s*\'\'/',
            $this->scenarioTargetBranch()
        );
    }

    /** Appending stays the fallback — only when nothing is adoptable. */
    public function test_appending_a_new_scenario_is_still_the_fallback(): void
    {
        $branch = $this->scenarioTargetBranch();

        $this->assertStringContainsString('blankScenarioLike', $branch);
        $this->assertMatchesRegularExpression(
            '/adoptIdx\s*>=\s*0/',
            $branch,
            'adoption must be tried before appending'
        );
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
            '/checked:\s*current === \'\'\s*\|\|\s*current == null\s*\|\|\s*isUntouchedSeed\(key, current\)/',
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
}
