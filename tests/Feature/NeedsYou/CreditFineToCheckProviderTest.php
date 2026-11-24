<?php

namespace Tests\Feature\NeedsYou;

use App\Models\BankFine;
use App\Models\FineExtraction;

/** #6 credit_fine_to_check. */
class CreditFineToCheckProviderTest extends NeedsYouTestCase
{
    private function extraction(int $proposalId, array $attributes = []): FineExtraction
    {
        $row = FineExtraction::create(array_merge([
            'proposal_id' => $proposalId,
            'status' => FineExtraction::STATUS_COMPLETED,
            'stored_path' => 'fines/' . $proposalId . '.pdf',
            'original_filename' => 'fine.pdf',
            'bank_name' => 'BPI',
        ], $attributes));
        if (isset($attributes['created_at'])) {
            $this->rawUpdate('fine_extractions', $row->id, ['created_at' => $attributes['created_at']]);
        }

        return $row;
    }

    public function test_an_unconfirmed_recent_analysis_shows_for_its_gc_only(): void
    {
        $gcA = $this->user('CreditTeamManager');
        $gcB = $this->user('CreditTeamManager');

        $process = $this->creditProcess(['credit_manager_id' => $gcA->id, 'stage' => 'Simulação banco'], 'Rui Tavares');
        $this->extraction($process->id);

        $group = $this->group($gcA, 'credit_fine_to_check');
        $this->assertNotNull($group);
        $this->assertSame(1, $group->count);
        $this->assertSame('Conferir FINE do BPI · Rui Tavares', $group->items[0]->title);
        $this->assertSame('A Mida já leu a ficha. Falta o teu ok.', $group->items[0]->subtitle);
        $this->assertSame('Conferir', $group->items[0]->actionLabel);

        $this->assertNoItem($gcB, 'credit_fine_to_check');
    }

    public function test_applied_old_purged_or_pending_analyses_do_not_count(): void
    {
        $gc = $this->user('CreditTeamManager');

        $applied = $this->creditProcess(['credit_manager_id' => $gc->id, 'stage' => 'Simulação banco']);
        $this->extraction($applied->id);
        BankFine::create(['proposal_id' => $applied->id, 'path' => 'fines/' . $applied->id . '.pdf', 'bank_name' => 'BPI']);

        $old = $this->creditProcess(['credit_manager_id' => $gc->id, 'stage' => 'Simulação banco']);
        $this->extraction($old->id, ['created_at' => now()->subHours(30)]);

        $purged = $this->creditProcess(['credit_manager_id' => $gc->id, 'stage' => 'Simulação banco']);
        $this->extraction($purged->id, ['purged_at' => now()]);

        $pending = $this->creditProcess(['credit_manager_id' => $gc->id, 'stage' => 'Simulação banco']);
        $this->extraction($pending->id, ['status' => 'pending', 'stored_path' => null]);

        $this->assertNoItem($gc, 'credit_fine_to_check');
    }
}
