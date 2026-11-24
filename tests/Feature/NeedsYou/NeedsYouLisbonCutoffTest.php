<?php

namespace Tests\Feature\NeedsYou;

use App\Models\FineExtraction;
use App\Models\Lead;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use Carbon\Carbon;
use Database\Seeders\ProposalStatusSeeder;

/**
 * Vitor (revisão do #1438, 20/11): as datas da BD estão no fuso da app (Lisboa,
 * APP_TIMEZONE=""), e os cortes de #3 leads_unowned_24h, #17
 * insurer_proposals_stalled e #6 credit_fine_to_check eram convertidos para
 * UTC. No verão (UTC+1) isso atrasava os dois avisos 1 h e alargava 1 h a
 * janela da FINE. Aqui o relógio está a 15/07 às 12:00 de Lisboa e cada caso
 * fica a 30 min do corte, de um lado e do outro.
 */
class NeedsYouLisbonCutoffTest extends NeedsYouTestCase
{
    private string $previousTz;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ProposalStatusSeeder::class);

        $this->previousTz = date_default_timezone_get();
        config(['app.timezone' => 'Europe/Lisbon']);
        date_default_timezone_set('Europe/Lisbon');
        Carbon::setTestNow(Carbon::parse('2026-07-15 12:00:00', 'Europe/Lisbon'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        date_default_timezone_set($this->previousTz);
        parent::tearDown();
    }

    /** A hora de parede de Lisboa, como o Laravel a escreve na BD. */
    private function lisbonAgo(int $minutes): string
    {
        return Carbon::now('Europe/Lisbon')->subMinutes($minutes)->format('Y-m-d H:i:s');
    }

    public function test_anchor_it_is_summer_time(): void
    {
        $this->assertSame(3600, Carbon::now('Europe/Lisbon')->getOffset(), 'âncora: 15/07 é UTC+1');
    }

    public function test_an_unowned_lead_counts_after_24h_in_summer_not_25h(): void
    {
        $coordinator = $this->user('Coordinator');

        $late = Lead::create(['name' => 'Lead', 'status' => 'novo', 'interest' => 'seguro', 'source' => 'centro_lf', 'pool_state' => 'pool']);
        $this->rawUpdate('leads', $late->id, ['created_at' => $this->lisbonAgo(24 * 60 + 30), 'updated_at' => $this->lisbonAgo(0)]);
        $fresh = Lead::create(['name' => 'Lead', 'status' => 'novo', 'interest' => 'seguro', 'source' => 'centro_lf', 'pool_state' => 'pool']);
        $this->rawUpdate('leads', $fresh->id, ['created_at' => $this->lisbonAgo(23 * 60 + 30), 'updated_at' => $this->lisbonAgo(0)]);

        $group = $this->group($coordinator, 'leads_unowned_24h');
        $this->assertNotNull($group, 'a lead com 24 h 30 já conta (com o corte em UTC só contava às 25 h)');
        $this->assertSame(1, $group->count, 'a de 23 h 30 ainda não');
    }

    public function test_a_stalled_insurer_proposal_counts_after_7_days_in_summer(): void
    {
        $status = ProposalStatus::where('slug', 'insurance-pending-elements')->firstOrFail();
        $late = Proposal::factory()->insurance()->create(['proposal_status_id' => $status->id]);
        $this->rawUpdate('proposals', $late->id, ['updated_at' => $this->lisbonAgo(7 * 24 * 60 + 30)]);
        $fresh = Proposal::factory()->insurance()->create(['proposal_status_id' => $status->id]);
        $this->rawUpdate('proposals', $fresh->id, ['updated_at' => $this->lisbonAgo(7 * 24 * 60 - 30)]);

        $group = $this->group($this->user('CEO'), 'insurer_proposals_stalled');
        $this->assertNotNull($group, '7 dias e 30 min já é «parada»');
        $this->assertSame(1, $group->count, '6 dias e 23 h 30 ainda não');
    }

    public function test_the_fine_window_is_24h_in_summer_not_25h(): void
    {
        $gc = $this->user('CreditTeamManager');

        $old = $this->creditProcess(['credit_manager_id' => $gc->id, 'stage' => 'Simulação banco'], 'Rui Tavares');
        $row = FineExtraction::create(['proposal_id' => $old->id, 'status' => FineExtraction::STATUS_COMPLETED, 'stored_path' => 'fines/a.pdf', 'original_filename' => 'a.pdf', 'bank_name' => 'BPI']);
        $this->rawUpdate('fine_extractions', $row->id, ['created_at' => $this->lisbonAgo(24 * 60 + 30)]);

        $this->assertNull(
            $this->group($gc, 'credit_fine_to_check'),
            'uma análise de há 24 h 30 já não é «por conferir» (com o corte em UTC a janela ia até às 25 h)'
        );

        $recent = $this->creditProcess(['credit_manager_id' => $gc->id, 'stage' => 'Simulação banco'], 'Ana Lopes');
        $row2 = FineExtraction::create(['proposal_id' => $recent->id, 'status' => FineExtraction::STATUS_COMPLETED, 'stored_path' => 'fines/b.pdf', 'original_filename' => 'b.pdf', 'bank_name' => 'BPI']);
        $this->rawUpdate('fine_extractions', $row2->id, ['created_at' => $this->lisbonAgo(23 * 60 + 30)]);

        $group = $this->group($gc, 'credit_fine_to_check');
        $this->assertNotNull($group);
        $this->assertSame(1, $group->count, 'a de 23 h 30 conta');
    }
}
