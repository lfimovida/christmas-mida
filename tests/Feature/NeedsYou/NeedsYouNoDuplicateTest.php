<?php

namespace Tests\Feature\NeedsYou;

use App\Models\FineExtraction;
use App\Services\NeedsYou\Support\CreditSide;

/**
 * §6 — um registo nunca aparece duas vezes: uma GC com processos em todas as
 * etapas do lado GC (e uma FINE por conferir, e um relatório por escrever).
 */
class NeedsYouNoDuplicateTest extends NeedsYouTestCase
{
    public function test_no_subject_appears_twice_and_the_total_is_the_sum_of_counts(): void
    {
        $gc = $this->user('CreditTeamManager');

        foreach (CreditSide::stagesFor(CreditSide::GC) as $i => $stage) {
            $process = $this->creditProcess(['credit_manager_id' => $gc->id, 'stage' => $stage], "Titular {$i}");
            if ($stage === CreditSide::STAGE_DOCS_IN_VALIDATION) {
                $this->pendingDocument($process);
            }
            if ($stage === 'Crédito Aprovado') {
                FineExtraction::create(['proposal_id' => $process->id, 'status' => FineExtraction::STATUS_COMPLETED, 'stored_path' => 'f.pdf', 'original_filename' => 'f.pdf', 'bank_name' => 'CGD']);
            }
        }
        $this->creditProcess(['credit_manager_id' => $gc->id, 'stage' => CreditSide::STAGE_BANK_SIMULATION, 'banks_responded_at' => now()], 'Relatório');
        // Documentos por validar num processo de outra etapa GC: só em #5.
        $this->pendingDocument($this->creditProcess(['credit_manager_id' => $gc->id, 'stage' => 'RGPD Submetido'], 'Docs em RGPD'));

        $result = $this->service()->for($gc, null, 50);

        $subjects = [];
        foreach ($result->groups as $group) {
            $this->assertSame(count($group->items), $group->count, "{$group->key}: com limite 50 as linhas são todas.");
            foreach ($group->items as $item) {
                $subjects[] = $item->subjectType . ':' . $item->subjectId;
                $this->assertStringNotContainsString('{titular}', $item->title, 'O titular foi resolvido.');
            }
        }

        $this->assertSame(count($subjects), count(array_unique($subjects)), 'Um registo apareceu duas vezes: ' . implode(', ', array_diff_assoc($subjects, array_unique($subjects))));
        $this->assertSame(array_sum(array_map(fn ($g) => $g->count, $result->groups)), $result->total());
        // A Gestora de Crédito também tem o compromisso mensal na página inicial
        // (MonthlyCommitmentAccess, preso ao fixture dos cartões): uma linha só,
        // com o seu próprio assunto (commitment_month), nunca um processo.
        $this->assertEqualsCanonicalizing(
            ['credit_docs_to_validate', 'credit_fine_to_check', 'credit_report_to_write', 'credit_send_to_banks', 'credit_pending_on_gc', 'monthly_commitment_unfilled'],
            $result->keys()
        );
    }
}
