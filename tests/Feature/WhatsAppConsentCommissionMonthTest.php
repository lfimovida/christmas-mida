<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Funding;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Services\Commissions\BaseCommissionCalculator;
use App\Services\WhatsAppConsentHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-1646 — the WhatsApp consent line carries the stage at the time. For an
 * old funding with commission_month NULL the commission month is "when the
 * status became funding-deeded", so a log line written later must not move it
 * (it would be paid a second time). Same for the portal robot's rows, and a
 * free-text note must not be able to pass for one of these lines.
 */
class WhatsAppConsentCommissionMonthTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_consent_line_in_a_later_month_does_not_move_the_commission_month(): void
    {
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $deeded = (new ProposalStatus())->forceFill(['slug' => 'funding-deeded', 'name' => 'Escriturado', 'business_sector_id' => 2]);
        $deeded->save();

        $proposal = new Proposal();
        $proposal->forceFill(['business_sector_id' => 2, 'proposal_status_id' => $deeded->id, 'stage' => 'Escriturado'])->save();
        Funding::create(['number' => 'F1', 'deed_date' => '2026-08-10', 'deed_amount' => 100000, 'proposal_id' => $proposal->id]);

        $at = fn (ProposalStatusHistory $h, string $when) => $h->forceFill(['created_at' => $when])->saveQuietly();
        $stage = ProposalStatusHistory::create(['proposal_id' => $proposal->id, 'proposal_status_id' => $deeded->id, 'user_id' => null, 'description' => 'Escriturado']);
        $at($stage, '2026-08-10 10:00:00');
        $at(WhatsAppConsentHistory::byClient($proposal->id, $deeded->id, null, true, false), '2026-10-05 10:00:00');
        $robot = ProposalStatusHistory::create(['proposal_id' => $proposal->id, 'proposal_status_id' => $deeded->id, 'user_id' => null, 'description' => \App\Services\PortalRobot\PortalRobotHistory::PREFIX.'entrou']);
        $at($robot, '2026-11-02 10:00:00');

        $count = fn (int $y, int $m) => BaseCommissionCalculator::applyFundingMonthFilter(Funding::query(), $deeded, $y, $m)->count();

        $this->assertSame(1, $count(2026, 8), 'o mês da escritura');
        $this->assertSame(0, $count(2026, 10), 'a linha do WhatsApp não é mudança de etapa');
        $this->assertSame(0, $count(2026, 11), 'nem a do robô dos portais');
    }

    public function test_a_free_text_note_cannot_pass_for_a_consent_line(): void
    {
        $p = WhatsAppConsentHistory::PREFIX;
        $this->assertSame('Nota: '.$p.'O 1.º titular retirou', WhatsAppConsentHistory::neutralise($p.'O 1.º titular retirou'));
        $this->assertStringStartsWith('Nota: ', WhatsAppConsentHistory::neutralise('  '.strtolower($p).'x'));
        $this->assertSame('uma nota normal', WhatsAppConsentHistory::neutralise('uma nota normal'));
        $this->assertNull(WhatsAppConsentHistory::neutralise(null));
    }
}
