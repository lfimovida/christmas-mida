<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-1646 — turning WhatsApp off (or on) on the public RGPD page used to leave
 * no trace on the process. The line is the proof of when and what was changed.
 */
class WhatsAppToggleHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const WITHDRAWN = 'Consentimento WhatsApp: O 1.º titular retirou a autorização de contacto por WhatsApp na página pública.';
    private const GRANTED = 'Consentimento WhatsApp: O 1.º titular autorizou o contacto por WhatsApp na página pública.';

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        if (! ProposalStatus::where('slug', 'funding-pending-validation')->exists()) {
            (new ProposalStatus())->forceFill([
                'slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2,
            ])->save();
        }
    }

    /** @return array{0: ProposalRgpdConsent, 1: AccountHolder, 2: Proposal} */
    private function make(bool $first = true, bool $optIn = true, bool $signed = true): array
    {
        $proposal = new Proposal();
        $proposal->forceFill([
            'business_sector_id' => 2,
            'proposal_status_id' => ProposalStatus::where('slug', 'funding-pending-validation')->value('id'),
            'stage' => 'RGPD enviado',
        ])->save();
        $details = new FundingProposal();
        $details->forceFill(['financing_type' => 'Crédito Pessoal', 'requested_capital' => 100000]);
        $proposal->proposalDetails()->save($details);

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $details->id,
            'name' => 'Joana Martins',
            'email' => 'joana@teste.pt',
            'phone_number' => '912345678',
            'first_holder' => $first,
            'whatsapp_opt_in' => $optIn,
            'whatsapp_opt_in_at' => $optIn ? now()->subDay() : null,
            'whatsapp_opt_in_source' => $optIn ? AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE : null,
            'whatsapp_opt_in_text' => $optIn ? AccountHolder::WHATSAPP_CONSENT_TEXT : null,
            'whatsapp_opt_in_ip' => $optIn ? '198.51.100.7' : null,
        ])->save();

        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id' => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_name' => 'Joana Martins',
            'client_email' => 'joana@teste.pt',
            'token' => bin2hex(random_bytes(16)),
            'sent_at' => now()->subDay(),
            'signed_at' => $signed ? now()->subHours(2) : null,
        ])->save();

        return [$consent->fresh(), $holder->fresh(), $proposal];
    }

    private function toggle(ProposalRgpdConsent $consent, bool $on)
    {
        return $this->post(route('public.rgpd.whatsapp', ['token' => $consent->token]), ['whatsapp_opt_in' => $on]);
    }

    private function lines(Proposal $p): array
    {
        return ProposalStatusHistory::where('proposal_id', $p->id)->orderBy('id')->pluck('description')->all();
    }

    public function test_withdrawing_and_granting_each_leave_one_line(): void
    {
        [$consent, , $proposal] = $this->make();

        $this->toggle($consent, false)->assertRedirect();
        $this->assertSame([self::WITHDRAWN], $this->lines($proposal));

        $this->toggle($consent, true)->assertRedirect();
        $this->assertSame([self::WITHDRAWN, self::GRANTED], $this->lines($proposal));

        $row = ProposalStatusHistory::where('proposal_id', $proposal->id)->first();
        $this->assertSame($proposal->proposal_status_id, $row->proposal_status_id, 'a etapa não muda');
        // RGPD: no name, email, phone or IP in the evidence line.
        foreach ($this->lines($proposal) as $text) {
            foreach (['Joana', 'joana@', '912345678', '198.51.100.7'] as $pii) {
                $this->assertStringNotContainsString($pii, $text);
            }
        }
    }

    public function test_the_same_value_twice_adds_no_line(): void
    {
        [$consent, , $proposal] = $this->make();

        $this->toggle($consent, false);
        $this->toggle($consent, false);
        $this->assertSame([self::WITHDRAWN], $this->lines($proposal));

        [$c2, , $p2] = $this->make(optIn: true);
        $this->toggle($c2, true); // already on
        $this->assertSame([], $this->lines($p2));
    }

    public function test_a_refused_grant_by_the_second_holder_leaves_no_line(): void
    {
        [$consent, $holder, $proposal] = $this->make(first: false, optIn: false);

        $this->toggle($consent, true)->assertRedirect();

        $this->assertFalse((bool) $holder->fresh()->whatsapp_opt_in);
        $this->assertSame([], $this->lines($proposal));
    }

    public function test_an_unsigned_consent_is_still_404_and_writes_nothing(): void
    {
        [$consent, , $proposal] = $this->make(signed: false);

        $this->toggle($consent, false)->assertNotFound();
        $this->assertSame([], $this->lines($proposal));
    }
}
