<?php

namespace Tests\Feature;

use App\Models\ClientContactConsent;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\Policyholder;
use App\Models\PolicyStatus;
use App\Models\Proposal;
use App\Models\TeamMeeting;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\Insurance\ProposalReceivedMessage;
use App\Services\TeamWhatsApp\Conversation;
use App\Services\TeamWhatsApp\TeamWhatsApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-100389 phase 2, PR 1 (Ricardo, 23/11/2026) — one conversation per
 * insurance proposal, in `whatsapp_messages`:
 *
 *  - it shows on the proposal detail, and after issue whole on the policy
 *    detail (proposal phase included); a policy without a proposal keeps its
 *    own conversation;
 *  - the template sends of the proposal («proposta recebida», «apólice
 *    emitida») show in it with their status in pt-PT;
 *  - on the proposal, who sees and who writes = the «Autorização de contacto»
 *    rule of that page, enforced on the routes too;
 *  - deleting the proposal deletes all of it (templates included); deleting
 *    only the policy keeps it with the proposal.
 */
class TeamWhatsAppProposalConversationTest extends TestCase
{
    use MakesRealEstateProcesses;
    use RefreshDatabase;

    private InsuranceType $type;

    private PolicyStatus $active;

    protected function setUp(): void
    {
        parent::setUp();
        // The app reads insurance as sector id 1 (InsuranceProposalViewAccess,
        // reviewInsuranceProposal); the seeder then finds it by name.
        DB::table('business_sectors')->insertOrIgnore(['id' => 1, 'name' => 'Seguros', 'slug' => 'insurances']);
        $this->seedRealEstateWorld();

        $this->type = InsuranceType::forceCreate([
            'business_sector_id' => 1, 'name' => 'Vida Conversa', 'slug' => 'vida-conversa', 'rv_code' => 'VC',
        ]);
        $this->active = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);

        config(['features.whatsapp_teams' => true, 'services.insurance_contact_consent.enabled' => true]);
        Http::fake();
        Notification::fake();
    }

    // ------------------------------------------------------------ access

    public function test_on_the_proposal_the_contact_authorisation_rule_decides_who_sees_and_who_writes(): void
    {
        $coordinator = $this->insuranceUser('Coordinator');
        $creator = $this->insuranceUser('Consultant', $coordinator);
        [$proposal] = $this->proposalWithHolder($creator);
        TeamWhatsApp::recordSimulatedInbound(Conversation::forProposal($proposal), null, 'Olá, tenho uma dúvida.');
        $send = fn (User $u) => $this->actingAs($u)->post($this->route('send', $proposal), ['body' => 'Bom dia!']);

        // Writers: the creator (owner before issue), the CEO, the Administrative Coordinator.
        foreach ([$creator, $this->insuranceUser('CEO'), $this->insuranceUser('AdministrativeCoordinator')] as $writer) {
            $panel = $this->proposalPanel($writer, $proposal);
            $this->assertNotNull($panel, $writer->getRoleNames()->first());
            $this->assertTrue($panel['can_write'], $writer->getRoleNames()->first());
            $send($writer)->assertRedirect()->assertSessionHasNoErrors();
        }

        // The Credit Manager opens the page and reads the conversation, never writes.
        $credit = $this->insuranceUser('CreditManager');
        $panel = $this->proposalPanel($credit, $proposal);
        $this->assertNotNull($panel);
        $this->assertFalse($panel['can_write']);
        $this->assertFalse($panel['can_simulate_inbound']);
        $this->assertSame('Olá, tenho uma dúvida.', $panel['messages'][0]['body']);
        $send($credit)->assertForbidden();
        $this->actingAs($credit)->post($this->route('simulate-inbound', $proposal), ['body' => 'x'])->assertForbidden();

        // A coordinator opens the proposal but never sees its conversation (as the consent section).
        $this->assertNull($this->proposalPanel($coordinator, $proposal));
        $send($coordinator)->assertNotFound();

        // Another consultant may not open the proposal: the route answers as if it did not exist.
        $send($this->insuranceUser('Consultant'))->assertNotFound();

        $this->assertSame(3, WhatsAppMessage::allSectors()->where('proposal_id', $proposal->id)->where('direction', 'outbound')->count());
        $this->assertSame(0, WhatsAppMessage::ofSector(WhatsAppMessage::SECTOR_CREDIT)->count());
        Http::assertNothingSent();
    }

    public function test_the_proposal_panel_and_routes_follow_the_flag(): void
    {
        $creator = $this->insuranceUser('Consultant');
        [$proposal] = $this->proposalWithHolder($creator);
        config(['features.whatsapp_teams' => false]);

        $this->assertNull($this->proposalPanel($creator, $proposal));
        $this->actingAs($creator)->post($this->route('send', $proposal), ['body' => 'Olá'])->assertNotFound();
        $this->actingAs($creator)->post($this->route('simulate-inbound', $proposal), ['body' => 'Olá'])->assertNotFound();
        $this->assertSame(0, WhatsAppMessage::allSectors()->count());
    }

    public function test_a_client_who_said_no_to_whatsapp_closes_the_proposal_composer_on_the_server_too(): void
    {
        $creator = $this->insuranceUser('Consultant');
        [$proposal, $holder] = $this->proposalWithHolder($creator);
        ClientContactConsent::record($holder, ['email' => true, 'whatsapp' => false], ClientContactConsent::SOURCE_CONSULTANT_DECLARED, ClientContactConsent::CONSULTANT_QUESTIONS, $creator);

        $panel = $this->proposalPanel($creator, $proposal);
        $this->assertFalse($panel['can_write']);
        $this->assertSame(TeamWhatsApp::NO_WHATSAPP_LABEL . TeamWhatsApp::ALTERAR_HINT, $panel['write_blocked_label']);
        $this->actingAs($creator)->post($this->route('send', $proposal), ['body' => 'Olá'])->assertForbidden();
        $this->assertSame(0, WhatsAppMessage::allSectors()->count());
    }

    public function test_while_the_rgpd_erasure_waits_nobody_writes_on_the_proposal(): void
    {
        config(['services.insurance_rgpd.consent_enabled' => true]);
        $creator = $this->insuranceUser('Consultant');
        [$proposal] = $this->proposalWithHolder($creator);
        DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->update(['rgpd_erasure_requested_at' => now()]);

        $panel = $this->proposalPanel($this->insuranceUser('CEO'), $proposal);
        $this->assertFalse($panel['can_write']);
        $this->assertStringContainsString('apagados (RGPD)', $panel['write_blocked_label']);
        $this->actingAs($creator)->post($this->route('send', $proposal), ['template' => 'apolice_emitida'])->assertForbidden();
        $this->assertSame(0, WhatsAppMessage::allSectors()->count());
    }

    /**
     * Review fix 2: the policy page of a proposal whose RGPD erasure waits (or
     * is done) is the same door: a message there would land in the proposal's
     * conversation with the client's number after the erasure.
     */
    public function test_while_the_rgpd_erasure_waits_nobody_writes_on_the_policy_of_that_proposal_either(): void
    {
        config(['services.insurance_rgpd.consent_enabled' => true]);
        \Illuminate\Support\Carbon::setTestNow('2026-07-01 09:00:00');
        $creator = $this->insuranceUser('Consultant');
        [$proposal] = $this->proposalWithHolder($creator);
        $policy = $this->issue($proposal, $creator);
        TeamWhatsApp::recordSimulatedInbound(Conversation::forProposal($proposal), null, 'Olá');
        DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->update(['rgpd_erasure_requested_at' => now()]);
        $before = WhatsAppMessage::allSectors()->count();

        $panel = $this->policyPanel($creator, $policy);
        $this->assertFalse($panel['can_write']);
        $this->assertFalse($panel['can_simulate_inbound']);
        $this->assertStringContainsString('apagados (RGPD)', (string) $panel['write_blocked_label']);
        $door = fn (string $route, array $body) => $this->actingAs($creator)->post(route('team-whatsapp.' . $route, ['subject' => 'apolice', 'id' => $policy->id]), $body);
        $door('send', ['body' => 'Ainda aqui?'])->assertForbidden();
        $door('simulate-inbound', ['body' => 'x'])->assertForbidden();
        $door('meeting', ['platform' => 'meet', 'join_url' => 'https://meet.google.com/abc-defg-hij', 'starts_at' => '2026-07-03T15:30'])->assertForbidden();
        $this->assertSame($before, WhatsAppMessage::allSectors()->count());
        $this->assertSame(0, TeamMeeting::count());
        \Illuminate\Support\Carbon::setTestNow();
    }

    // ------------------------------------------------------------ one conversation

    public function test_the_template_sends_show_in_the_conversation_with_their_status_in_portuguese(): void
    {
        $creator = $this->insuranceUser('Consultant');
        [$proposal] = $this->proposalWithHolder($creator);
        // As ProposalReceivedMessage::sendWhatsApp records them (no sector given:
        // the ledger takes it from the proposal).
        $received = $this->templateRow($proposal, ProposalReceivedMessage::TYPE, 'delivered', 'Olá Tomador, a sua proposta foi submetida. https://exemplo.test/publico/rgpd-seguro/SEGREDO', now()->subDays(3));
        $this->assertSame(WhatsAppMessage::SECTOR_INSURANCE, $received->sector);

        $panel = $this->proposalPanel($creator, $proposal);
        $item = $panel['messages'][0];
        $this->assertSame(['Modelo «Proposta recebida»', 'Entregue', 'ok', 'Envio automático', 'outbound'],
            [$item['template'], $item['status_label'], $item['status_tone'], $item['author'], $item['direction']]);
        $this->assertStringNotContainsString('SEGREDO', json_encode($panel), 'a link in a template text never reaches the staff page');
        $wa = collect($panel['timeline'])->firstWhere('channel', 'whatsapp');
        $this->assertSame(['Modelo «Proposta recebida»', 'Entregue'], [$wa['template'], $wa['status_label']]);

        // Issued: the policy shows the same conversation, plus the reminder sent after issue.
        $policy = $this->issue($proposal, $creator);
        $this->templateRow($proposal, ProposalReceivedMessage::POLICY_TYPE, 'not_sent_test', 'Olá Tomador, a sua apólice já está emitida.', now()->subDay());
        $this->templateRow($proposal, ProposalReceivedMessage::POLICY_TYPE, 'failed', 'Olá Tomador, a sua apólice já está emitida.', now());
        $labels = array_column($this->policyPanel($creator, $policy)['messages'], 'status_label');
        $this->assertSame(['Entregue', 'Não enviado (ambiente de testes)', 'Falhou'], $labels);
        $this->assertSame($labels, array_column($this->proposalPanel($creator, $proposal)['messages'], 'status_label'));
    }

    public function test_the_policy_shows_the_proposal_phase_and_both_pages_write_to_one_conversation(): void
    {
        $creator = $this->insuranceUser('Consultant');
        [$proposal] = $this->proposalWithHolder($creator);
        $this->actingAs($creator)->post($this->route('simulate-inbound', $proposal), ['body' => 'Tenho uma dúvida sobre a proposta.'])->assertSessionHasNoErrors();
        $this->actingAs($creator)->post($this->route('send', $proposal), ['body' => 'Respondo já.'])->assertSessionHasNoErrors();
        $row = WhatsAppMessage::allSectors()->where('direction', 'outbound')->sole();
        $this->assertSame(['seguros', $proposal->id, null, null, '+351912345678', 'simulated'],
            [$row->sector, $row->proposal_id, $row->subject_type, $row->subject_id, $row->phone, $row->status]);

        $policy = $this->issue($proposal, $creator);
        $panel = $this->policyPanel($creator, $policy);
        $this->assertSame(['Tenho uma dúvida sobre a proposta.', 'Respondo já.'], array_column($panel['messages'], 'body'));
        $this->assertTrue($panel['window']['open'], 'the client message of the proposal phase opens the window on the policy');

        $this->actingAs($creator)->post(route('team-whatsapp.send', ['subject' => 'apolice', 'id' => $policy->id]), ['body' => 'Já está emitida.'])->assertSessionHasNoErrors();
        $this->assertSame($proposal->id, WhatsAppMessage::allSectors()->latest('id')->first()->proposal_id, 'written on the policy, kept with the proposal');
        $this->assertSame(['Tenho uma dúvida sobre a proposta.', 'Respondo já.', 'Já está emitida.'],
            array_column($this->proposalPanel($creator, $proposal)['messages'], 'body'));
    }

    public function test_a_policy_without_a_proposal_keeps_its_own_conversation(): void
    {
        $owner = $this->insuranceUser('Consultant');
        $legacy = $this->policy($owner, null);
        [$proposal] = $this->proposalWithHolder($owner);
        TeamWhatsApp::recordSimulatedInbound(Conversation::forPolicy($legacy), null, 'Olá');

        $this->actingAs($owner)->post(route('team-whatsapp.send', ['subject' => 'apolice', 'id' => $legacy->id]), ['body' => 'Bom dia'])->assertSessionHasNoErrors();

        $row = WhatsAppMessage::allSectors()->where('direction', 'outbound')->sole();
        $this->assertSame(['seguros', null, 'policy', $legacy->id], [$row->sector, $row->proposal_id, $row->subject_type, $row->subject_id]);
        $this->assertSame(['Olá', 'Bom dia'], array_column($this->policyPanel($owner, $legacy)['messages'], 'body'));
        $this->assertSame([], $this->proposalPanel($owner, $proposal)['messages']);
    }

    public function test_a_meeting_on_the_proposal_links_its_invite_and_follows_the_conversation_to_the_policy(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-07-01 09:00:00');
        $creator = $this->insuranceUser('Consultant');
        [$proposal] = $this->proposalWithHolder($creator);

        $this->actingAs($creator)->post($this->route('meeting', $proposal), [
            'platform' => 'meet', 'join_url' => 'https://meet.google.com/abc-defg-hij', 'starts_at' => '2026-07-03T15:30',
        ])->assertSessionHasNoErrors();

        $meeting = TeamMeeting::sole();
        $invite = WhatsAppMessage::allSectors()->sole();
        $this->assertSame(['seguros', Conversation::SUBJECT_PROPOSAL, $proposal->id, $invite->id],
            [$meeting->team, $meeting->subject_type, $meeting->subject_id, $meeting->invite_whatsapp_message_id]);
        $this->assertSame($proposal->id, $invite->proposal_id);

        $policy = $this->issue($proposal, $creator);
        $this->assertEqualsCanonicalizing(['meeting', 'whatsapp'], array_column($this->policyPanel($creator, $policy)['timeline'], 'channel'));
        \Illuminate\Support\Carbon::setTestNow();
    }

    /**
     * C1 (deploy window): a template send written by the old container gets the
     * column default `credito`; the proposal's conversation still shows it.
     */
    public function test_a_template_row_stored_as_credit_during_the_deploy_still_shows_on_the_proposal_and_its_policy(): void
    {
        $creator = $this->insuranceUser('Consultant');
        [$proposal] = $this->proposalWithHolder($creator);
        $row = $this->templateRow($proposal, ProposalReceivedMessage::TYPE, 'sent', 'Olá Tomador.', now()->subHour());
        DB::table('whatsapp_messages')->where('id', $row->id)->update(['sector' => 'credito']);

        $this->assertSame(['Modelo «Proposta recebida»'], array_column($this->proposalPanel($creator, $proposal)['messages'], 'template'));
        $policy = $this->issue($proposal, $creator);
        $this->assertSame(['Modelo «Proposta recebida»'], array_column($this->policyPanel($creator, $policy)['messages'], 'template'));
    }

    /** U1: «Apólice emitida» only once the proposal has a policy — offered and accepted. */
    public function test_the_policy_issued_template_waits_for_the_policy(): void
    {
        $creator = $this->insuranceUser('Consultant');
        [$proposal] = $this->proposalWithHolder($creator);

        $panel = $this->proposalPanel($creator, $proposal);
        $this->assertSame([], array_column($panel['templates'], 'key'), 'no policy yet: nothing would be true');
        $this->actingAs($creator)->post($this->route('send', $proposal), ['template' => 'apolice_emitida'])->assertStatus(422);
        $this->assertSame(0, WhatsAppMessage::allSectors()->count());

        $this->issue($proposal, $creator);
        $this->assertSame(['apolice_emitida'], array_column($this->proposalPanel($creator, $proposal)['templates'], 'key'));
        $this->actingAs($creator)->post($this->route('send', $proposal), ['template' => 'apolice_emitida'])->assertSessionHasNoErrors();
        $this->assertSame(1, WhatsAppMessage::allSectors()->count());
    }

    /** U2: one final blocker (RGPD over «Não»), no «abaixo» without messages, no «Alterar» that is not on screen. */
    public function test_only_the_final_blocker_shows_and_it_never_points_at_what_is_not_there(): void
    {
        config(['services.insurance_rgpd.consent_enabled' => true]);
        $creator = $this->insuranceUser('Consultant');
        [$proposal, $holder] = $this->proposalWithHolder($creator);
        ClientContactConsent::record($holder, ['email' => true, 'whatsapp' => false], ClientContactConsent::SOURCE_CONSULTANT_DECLARED, ClientContactConsent::CONSULTANT_QUESTIONS, $creator);

        // «Não» only: the writer gets one line, with the «Alterar» that is on the page.
        $panel = $this->proposalPanel($creator, $proposal);
        $this->assertNull($panel['consent'], 'the blocker says it; no second line');
        $this->assertSame('Sem mensagens nem convites por WhatsApp: o cliente não autorizou este canal. Se o cliente mudar de ideias, usa «Alterar» na autorização de contacto.', $panel['write_blocked_label']);
        $this->assertStringNotContainsString('abaixo', json_encode($panel, JSON_UNESCAPED_UNICODE));

        // RGPD erasure pending as well: only the RGPD blocker, no «Alterar» (it is hidden then).
        DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->update(['rgpd_erasure_requested_at' => now()]);
        $panel = $this->proposalPanel($creator, $proposal);
        $this->assertNull($panel['consent']);
        $this->assertSame(TeamWhatsApp::ERASURE_BLOCKED_LABEL, $panel['write_blocked_label']);
        $this->assertStringNotContainsString('Alterar', json_encode($panel, JSON_UNESCAPED_UNICODE));
    }

    /** U3: a read-only viewer gets a clear read-only line and no writer hints. */
    public function test_a_read_only_viewer_gets_a_read_only_line_and_no_writer_hints(): void
    {
        $creator = $this->insuranceUser('Consultant');
        [$proposal] = $this->proposalWithHolder($creator);

        $panel = $this->proposalPanel($this->insuranceUser('CreditManager'), $proposal);
        $this->assertFalse($panel['can_write']);
        $this->assertSame('Só leitura: pode ler a conversa, mas não escrever ao cliente.', $panel['write_blocked_label']);
        $json = json_encode($panel, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Alterar', $json);
        $this->assertStringNotContainsString('pergunta ao cliente', $json);
        $this->assertSame('Autorização de WhatsApp por perguntar.', $panel['consent']['label']);
    }

    /** U4 + U7 + U5: a template card says to whom (masked) and why it failed; a simulation keeps its own tone. */
    public function test_a_template_card_says_to_whom_and_why_it_failed(): void
    {
        $creator = $this->insuranceUser('Consultant');
        [$proposal] = $this->proposalWithHolder($creator);
        $row = $this->templateRow($proposal, ProposalReceivedMessage::TYPE, 'failed', 'Olá Tomador.', now()->subHour());
        $row->forceFill(['error' => '{"error":{"message":"(#131030) Recipient phone number not in allowed list","code":131030,"error_data":{"details":"Recipient +351912345678 (Tomador Teste) not in allowed list"}}}'])->save();
        TeamWhatsApp::recordSimulatedInbound(Conversation::forProposal($proposal), null, 'Olá');

        [$template, $simulated] = $this->proposalPanel($creator, $proposal)['messages'];
        $this->assertSame('Não foi enviado: (#131030) Recipient phone number not in allowed list', $template['failure']);
        $this->assertSame('para Tomador Teste · •••678', $template['recipient']);
        $this->assertSame([null, null, 'simulated'], [$simulated['failure'], $simulated['recipient'], $simulated['status_tone']]);
        $wa = collect($this->proposalPanel($creator, $proposal)['timeline'])->firstWhere('template', 'Modelo «Proposta recebida»');
        $this->assertSame(['Não foi enviado: (#131030) Recipient phone number not in allowed list', 'para Tomador Teste · •••678'], [$wa['failure'], $wa['recipient']]);
    }

    /** Tabs: «Comunicações» counts the client's messages since the team's last one. */
    public function test_the_communications_tab_counts_the_client_messages_awaiting_a_reply(): void
    {
        $creator = $this->insuranceUser('Consultant');
        [$proposal] = $this->proposalWithHolder($creator);
        $conversation = Conversation::forProposal($proposal);
        $this->assertSame(0, $this->proposalPanel($creator, $proposal)['awaiting_reply']);

        TeamWhatsApp::recordSimulatedInbound($conversation, null, 'Olá');
        TeamWhatsApp::recordSimulatedInbound($conversation, null, 'Está aí?');
        $this->assertSame(2, $this->proposalPanel($creator, $proposal)['awaiting_reply']);

        TeamWhatsApp::recordOutbound($creator, $conversation, null, 'Bom dia!');
        $this->assertSame(0, $this->proposalPanel($creator, $proposal)['awaiting_reply']);

        TeamWhatsApp::recordSimulatedInbound($conversation, null, 'Obrigado');
        $policy = $this->issue($proposal, $creator);
        $this->assertSame(1, $this->policyPanel($creator, $policy)['awaiting_reply'], 'the policy shows the same count');
    }

    /** D2: only a reply a person wrote resets the count — not an automatic send, not a failed one. */
    public function test_only_a_team_written_reply_that_did_not_fail_resets_the_count(): void
    {
        $creator = $this->insuranceUser('Consultant');
        [$proposal] = $this->proposalWithHolder($creator);
        $conversation = Conversation::forProposal($proposal);
        TeamWhatsApp::recordSimulatedInbound($conversation, null, 'Olá');

        // An automatic template (sent with the submitter's id, as ProposalReceivedMessage does).
        $this->templateRow($proposal, ProposalReceivedMessage::POLICY_TYPE, 'delivered', 'Olá Tomador.', now()->addMinute())
            ->forceFill(['user_id' => $creator->id])->save();
        $this->assertSame(1, $this->proposalPanel($creator, $proposal)['awaiting_reply'], 'an automatic send is not an answer');

        // A reply a person wrote that failed.
        WhatsAppMessage::create(['sector' => 'seguros', 'proposal_id' => $proposal->id, 'direction' => 'outbound', 'phone' => '+351912345678',
            'type_key' => 'manual_reply', 'body' => 'Já vejo.', 'status' => 'failed', 'user_id' => $creator->id]);
        $this->assertSame(1, $this->proposalPanel($creator, $proposal)['awaiting_reply'], 'a failed reply never reached the client');

        TeamWhatsApp::recordOutbound($creator, $conversation, null, 'Bom dia!');
        $this->assertSame(0, $this->proposalPanel($creator, $proposal)['awaiting_reply'], 'a written (simulated) reply counts');
    }

    /** U18: a click path between the proposal and its policy, only to whom may open the other page. */
    public function test_the_proposal_and_its_policy_link_to_each_other_for_who_may_open_them(): void
    {
        $creator = $this->insuranceUser('Consultant');
        [$proposal] = $this->proposalWithHolder($creator);
        $page = fn (User $u) => $this->actingAs($u)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))->assertOk()->viewData('page')['props'];
        $this->assertNull($page($creator)['policyUrl'], 'no policy yet');

        $policy = $this->issue($proposal, $creator);
        $this->assertSame(route('proposal.review-policy', ['id' => $policy->id]), $page($creator)['policyUrl']);
        $back = $this->actingAs($creator)->get(route('proposal.review-policy', ['id' => $policy->id]))->assertOk()->viewData('page')['props']['proposalLink'];
        $this->assertSame(['url' => route('proposal.review-insurance-specific', ['id' => $proposal->id]), 'label' => 'Ver proposta Nº ' . $proposal->id], $back);

        // The policy handed to another consultant: he opens the policy, not the proposal he neither created nor was assigned.
        $owner = $this->insuranceUser('Consultant');
        $policy->forceFill(['user_id' => $owner->id])->save();
        $this->assertNull($this->actingAs($owner)->get(route('proposal.review-policy', ['id' => $policy->id]))->assertOk()->viewData('page')['props']['proposalLink']);
        $this->assertNull($page($creator)['policyUrl'], 'the creator no longer opens the policy');
    }

    /** R3: the payment status label comes from the server (the values are the model's). */
    public function test_the_policy_payment_status_is_labelled_by_the_server(): void
    {
        $owner = $this->insuranceUser('Consultant');
        $policy = $this->policy($owner, null);
        $policy->forceFill(['current_payment_status' => 'all_paid'])->save();

        $props = $this->actingAs($owner)->get(route('proposal.review-policy', ['id' => $policy->id]))->assertOk()->viewData('page')['props'];
        $this->assertSame('Tudo pago', $props['policy']['current_payment_status_label']);
        $this->assertSame(array_keys(Policy::PAYMENT_STATUS_LABELS), ['all_paid', 'in_collection', 'some_overdue', 'cancelled']);
    }

    // ------------------------------------------------------------ deletes

    public function test_deleting_the_proposal_deletes_its_whole_conversation_templates_included(): void
    {
        $ceo = $this->insuranceUser('CEO');
        $creator = $this->insuranceUser('Consultant');
        [$proposal] = $this->proposalWithHolder($creator);
        [$other] = $this->proposalWithHolder($creator);
        $this->templateRow($proposal, ProposalReceivedMessage::TYPE, 'delivered', 'Olá Tomador.', now()->subDay());
        TeamWhatsApp::recordSimulatedInbound(Conversation::forProposal($proposal), '+351912345678', 'Olá');
        $policy = $this->issue($proposal, $creator);
        TeamWhatsApp::recordOutbound($creator, Conversation::forPolicy($policy), '+351912345678', 'Emitida.');
        $kept = $this->templateRow($other, ProposalReceivedMessage::TYPE, 'delivered', 'Olá outro.', now());

        $this->actingAs($ceo)->delete(route('proposal.delete-insurance', ['id' => $proposal->id]))->assertSessionHasNoErrors();

        $this->assertNull(Proposal::find($proposal->id));
        $this->assertSame([$kept->id], WhatsAppMessage::allSectors()->pluck('id')->all(), 'only the other proposal\'s message is left');
    }

    public function test_deleting_only_the_policy_keeps_the_conversation_with_its_proposal(): void
    {
        $ceo = $this->insuranceUser('CEO');
        $creator = $this->insuranceUser('Consultant');
        [$proposal] = $this->proposalWithHolder($creator);
        $policy = $this->issue($proposal, $creator);
        TeamWhatsApp::recordOutbound($creator, Conversation::forPolicy($policy), null, 'Emitida.');
        $legacy = $this->policy($creator, null);
        TeamWhatsApp::recordOutbound($creator, Conversation::forPolicy($legacy), null, 'Antiga.');

        $this->actingAs($ceo)->delete(route('policy.delete', ['id' => $policy->id]))->assertSessionHasNoErrors();
        $this->assertSame(['Emitida.'], array_column($this->proposalPanel($creator, $proposal)['messages'], 'body'));

        $this->actingAs($ceo)->delete(route('policy.delete', ['id' => $legacy->id]))->assertSessionHasNoErrors();
        $this->assertSame(['Emitida.'], WhatsAppMessage::allSectors()->pluck('body')->all(), 'a policy without a proposal takes its conversation with it');
    }

    /**
     * Review fix 3: phase-1 meetings and the recording consent keyed on the
     * policy show on the proposal; deleting only the policy moves them to the
     * proposal instead of deleting them.
     */
    public function test_deleting_only_the_policy_keeps_its_meetings_and_recording_consent_with_the_proposal(): void
    {
        $ceo = $this->insuranceUser('CEO');
        $creator = $this->insuranceUser('Consultant');
        [$proposal] = $this->proposalWithHolder($creator);
        $policy = $this->issue($proposal, $creator);
        // As phase 1 wrote them: keyed on the policy.
        $meeting = TeamMeeting::create(['team' => 'seguros', 'subject_type' => 'policy', 'subject_id' => $policy->id, 'platform' => 'meet',
            'join_url' => 'https://meet.google.com/abc-defg-hij', 'starts_at' => now()->addDay(), 'with_mida' => true, 'created_by' => $creator->id]);
        \App\Models\TeamRecordingConsent::create(['subject_type' => 'policy', 'subject_id' => $policy->id, 'token' => str_repeat('a', 64)])
            ->forceFill(['requested_at' => now(), 'accepted_at' => now()])->save();
        WhatsAppMessage::create(['sector' => 'seguros', 'subject_type' => 'policy', 'subject_id' => $policy->id, 'direction' => 'outbound', 'body' => 'Antes da ligação.', 'status' => 'simulated']);
        $this->assertSame('given', $this->proposalPanel($creator, $proposal)['meeting']['consent']['state'], 'premise: the proposal shows the policy-keyed consent');

        $this->actingAs($ceo)->delete(route('policy.delete', ['id' => $policy->id]))->assertSessionHasNoErrors();

        $panel = $this->proposalPanel($creator, $proposal);
        $this->assertSame('given', $panel['meeting']['consent']['state'], 'the client is not asked again');
        $this->assertSame(['meeting', 'whatsapp'], collect($panel['timeline'])->pluck('channel')->sort()->values()->all());
        $this->assertSame(['proposal', $proposal->id], [$meeting->fresh()->subject_type, $meeting->fresh()->subject_id]);
        $this->assertSame([$proposal->id, null], [WhatsAppMessage::allSectors()->sole()->proposal_id, WhatsAppMessage::allSectors()->sole()->subject_type]);
    }

    /** A message belongs to a proposal OR to a subject, never both nor half a subject. */
    public function test_a_message_tied_to_both_a_proposal_and_a_subject_or_half_a_subject_is_refused(): void
    {
        $creator = $this->insuranceUser('Consultant');
        [$proposal] = $this->proposalWithHolder($creator);
        $legacy = $this->policy($creator, null);
        $base = ['sector' => 'seguros', 'direction' => 'outbound', 'body' => 'x', 'status' => 'simulated'];

        foreach ([
            'proposal and subject' => ['proposal_id' => $proposal->id, 'subject_type' => 'policy', 'subject_id' => $legacy->id],
            'type without id' => ['subject_type' => 'policy'],
            'id without type' => ['subject_id' => $legacy->id],
        ] as $case => $attributes) {
            try {
                WhatsAppMessage::create($base + $attributes);
                $this->fail("{$case}: stored");
            } catch (\LogicException $e) {
                $this->assertStringContainsString('LF-100389', $e->getMessage(), $case);
            }
        }
        // An update that breaks the rule is refused too.
        $row = WhatsAppMessage::create($base + ['proposal_id' => $proposal->id]);
        $this->expectException(\LogicException::class);
        $row->forceFill(['subject_type' => 'policy', 'subject_id' => $legacy->id])->save();
    }

    /** One «is it insurance?» rule: the model, the ledger, the delete and the migration agree. */
    public function test_insurance_is_decided_by_one_rule(): void
    {
        $creator = $this->insuranceUser('Consultant');
        [$proposal] = $this->proposalWithHolder($creator);
        $fundings = DB::table('business_sectors')->where('slug', 'fundings')->value('id')
            ?? DB::table('business_sectors')->insertGetId(['name' => 'Crédito', 'slug' => 'fundings']);
        $credit = Proposal::create(['business_sector_id' => $fundings, 'proposal_status_id' => $proposal->proposal_status_id, 'creator_id' => $creator->id, 'stage' => 'Novo', 'priority' => 'media']);

        $this->assertTrue($proposal->isInsurance());
        $this->assertFalse($credit->isInsurance());
        $this->assertSame([$proposal->id], Proposal::query()->insurance()->whereKey([$proposal->id, $credit->id])->pluck('id')->all());
        $this->assertSame(WhatsAppMessage::SECTOR_INSURANCE, WhatsAppMessage::sectorFor($proposal->id));
        $this->assertSame(WhatsAppMessage::SECTOR_CREDIT, WhatsAppMessage::sectorFor($credit->id));
        $this->assertStringContainsString("->where('business_sectors.slug', '" . Proposal::INSURANCE_SECTOR_SLUG . "')",
            file_get_contents(base_path('database/migrations/2026_11_24_100000_merge_team_whatsapp_into_whatsapp_messages.php')));

        // The insurance delete refuses a credit proposal.
        $this->actingAs($this->insuranceUser('CEO'))->delete(route('proposal.delete-insurance', ['id' => $credit->id]));
        $this->assertNotNull(Proposal::find($credit->id));
    }

    // ------------------------------------------------------------ migration

    /**
     * Review fix 1: during a deploy the old container still writes rows without
     * a sector (no model hook there); they must be stored as credit, not refused.
     */
    public function test_a_row_written_without_a_sector_is_stored_as_credit(): void
    {
        DB::table('whatsapp_messages')->insert([
            'direction' => 'inbound', 'wa_message_id' => 'wamid.OLD-CONTAINER', 'phone' => '+351912345678',
            'body' => 'Olá', 'status' => 'received', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame('credito', DB::table('whatsapp_messages')->where('wa_message_id', 'wamid.OLD-CONTAINER')->value('sector'));
    }

    public function test_the_migration_gives_insurance_template_rows_the_insurance_sector_and_the_rest_credit(): void
    {
        $creator = $this->insuranceUser('Consultant');
        [$proposal] = $this->proposalWithHolder($creator);
        $fundings = DB::table('business_sectors')->where('slug', 'fundings')->value('id')
            ?? DB::table('business_sectors')->insertGetId(['name' => 'Crédito', 'slug' => 'fundings']);
        $credit = Proposal::create(['business_sector_id' => $fundings, 'proposal_status_id' => $proposal->proposal_status_id, 'creator_id' => $creator->id, 'stage' => 'Novo', 'priority' => 'media']);
        $insuranceRow = $this->templateRow($proposal, ProposalReceivedMessage::TYPE, 'sent', 'Olá', now());
        $creditRow = WhatsAppMessage::create(['direction' => 'outbound', 'phone' => '+351912345678', 'type_key' => 'docs_request', 'status' => 'sent', 'proposal_id' => $credit->id]);
        // As every row read before the migration's backfill: no sector told apart.
        DB::table('whatsapp_messages')->update(['sector' => 'credito']);

        (require base_path('database/migrations/2026_11_24_100000_merge_team_whatsapp_into_whatsapp_messages.php'))->backfillSectors();

        $this->assertSame('seguros', DB::table('whatsapp_messages')->where('id', $insuranceRow->id)->value('sector'));
        $this->assertSame('credito', DB::table('whatsapp_messages')->where('id', $creditRow->id)->value('sector'));
    }

    // ------------------------------------------------------------ helpers

    private function route(string $name, Proposal $proposal): string
    {
        return route('team-whatsapp.' . $name, ['subject' => 'proposta', 'id' => $proposal->id]);
    }

    private function insuranceUser(string $role, ?User $supervisor = null): User
    {
        return $this->userWithRole($role, $supervisor, ['can_access_insurance' => true]);
    }

    private function proposalPanel(User $user, Proposal $proposal): ?array
    {
        return $this->actingAs($user)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertOk()->viewData('page')['props']['teamWhatsApp'];
    }

    private function policyPanel(User $user, Policy $policy): ?array
    {
        return $this->actingAs($user)->get(route('proposal.review-policy', ['id' => $policy->id]))
            ->assertOk()->viewData('page')['props']['teamWhatsApp'];
    }

    private function templateRow(Proposal $proposal, string $typeKey, string $status, string $body, $at): WhatsAppMessage
    {
        $row = WhatsAppMessage::create([
            'direction' => 'outbound', 'phone' => '+351912345678', 'type_key' => $typeKey, 'template_name' => $typeKey,
            'body' => $body, 'status' => $status, 'proposal_id' => $proposal->id,
        ]);
        $row->forceFill(['created_at' => $at])->save();

        return $row;
    }

    private function issue(Proposal $proposal, User $owner): Policy
    {
        return $this->policy($owner, $proposal->id);
    }

    private function policy(User $owner, ?int $proposalId): Policy
    {
        static $n = 0;

        return Policy::create([
            'number' => '89/' . str_pad((string) ++$n, 6, '0', STR_PAD_LEFT),
            'start_date' => now()->subMonth()->toDateString(),
            'is_reactivated' => false,
            'base_api' => 100,
            'complementary_api' => 0,
            'holder_name' => 'Tomador Teste',
            'taxpayer_number' => '249876543',
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => $this->active->id,
            'user_id' => $owner->id,
            'proposal_id' => $proposalId,
        ]);
    }

    /** @return array{0: Proposal, 1: Policyholder} */
    private function proposalWithHolder(User $creator): array
    {
        $proposal = Proposal::create([
            'business_sector_id' => 1,
            'proposal_status_id' => DB::table('proposal_statuses')->insertGetId(['name' => 'Submetida ' . uniqid(), 'slug' => 'submetida-' . uniqid(), 'business_sector_id' => 1]),
            'creator_id' => $creator->id,
            'stage' => 'Novo',
            'priority' => 'media',
        ]);
        $detailsId = DB::table('insurance_proposals')->insertGetId([
            'proposal_id' => $proposal->id,
            'insurance_type_id' => $this->type->id,
            'policyholder_first_insured' => true,
            'iban' => 'PT50000000000000000000000',
            'payment_splitting_id' => DB::table('payment_splittings')->value('id')
                ?? DB::table('payment_splittings')->insertGetId(['name' => 'Mensal', 'order' => 0, 'rv_code' => 77]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $holderId = DB::table('policyholders')->insertGetId([
            'name' => 'Tomador Teste',
            'taxpayer_number' => '249876543',
            'email' => 'tomador@example.invalid',
            'phone_number' => '912345678',
            'address' => 'Rua Teste 1',
            'zip_code' => '1000-001',
            'insurance_proposal_id' => $detailsId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$proposal->fresh(), Policyholder::findOrFail($holderId)];
    }
}
