<?php

namespace Tests\Feature;

use App\Models\Proposal;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppUnmatchedMessage;
use App\Services\WhatsAppInboundAlertService;
use App\Services\WhatsAppService;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\MakesWhatsAppMediaProcesses;
use Tests\TestCase;

/**
 * LF-100656 — para que processo vai uma mensagem de WhatsApp recebida
 * (auditoria run 2, leads #22 e #50; decisão do André de 05/11):
 *
 *  1. vai para o processo que enviou a última mensagem a esse número;
 *  2. número em vários processos abertos sem envio recente → fila
 *     «WhatsApp por associar», a gestora escolhe o processo;
 *  3. processo «Recusado RGPD» → a mensagem não fica nele e a gestora é avisada.
 */
class WhatsAppInboundRoutingTest extends TestCase
{
    use RefreshDatabase;
    use MakesWhatsAppMediaProcesses;

    private const FROM = '351912345678';
    private const E164 = '+351912345678';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWhatsAppMedia();
        $this->seed(EmailNotificationTypesSeeder::class);
    }

    private function text(string $wamid, string $body = 'Boa tarde, já enviei'): void
    {
        $this->deliverWa(['id' => $wamid, 'from' => self::FROM, 'timestamp' => (string) now()->timestamp,
            'type' => 'text', 'text' => ['body' => $body]]);
    }

    /**
     * A message we sent to the number. By default a reply a person wrote from the
     * process (the only kind that binds, André 12/11 option B); pass a template
     * key for an automatic send.
     */
    private function sentTo(Proposal $proposal, int $holderId, string $status = 'delivered', string $typeKey = WhatsAppService::MANUAL_REPLY_TYPE): WhatsAppMessage
    {
        $manual = $typeKey === WhatsAppService::MANUAL_REPLY_TYPE;

        return WhatsAppMessage::create([
            'direction' => 'outbound', 'wa_message_id' => 'wamid.OUT' . uniqid(),
            'phone' => self::E164, 'type_key' => $typeKey,
            'template_name' => $manual ? null : $typeKey, 'body' => $manual ? 'Bom dia, falta o recibo' : 'Pedido de documentos',
            'status' => $status, 'proposal_id' => $proposal->id, 'account_holder_id' => $holderId,
        ]);
    }

    // ---------------------------------------------------------------
    // 1. A resposta vai para o processo que escreveu por último
    // ---------------------------------------------------------------

    public function test_a_reply_goes_to_the_process_that_last_wrote_to_that_number(): void
    {
        [$older, $olderHolder] = $this->makeWaProcess(number: '9001');
        [$newer] = $this->makeWaProcess(number: '9002');   // titular mais recente, mesmo número
        $this->sentTo($older, $olderHolder->id);

        $this->text('wamid.R1');

        $row = WhatsAppMessage::where('wa_message_id', 'wamid.R1')->firstOrFail();
        $this->assertSame($older->id, $row->proposal_id, 'vai para quem escreveu ao número, não para o titular mais recente');
        $this->assertSame($olderHolder->id, $row->account_holder_id);
        $this->assertSame(0, WhatsAppUnmatchedMessage::count());
    }

    public function test_a_failed_or_old_send_does_not_bind_the_reply(): void
    {
        [$a, $aHolder] = $this->makeWaProcess(number: '9001');
        [$b, $bHolder] = $this->makeWaProcess(number: '9002');
        $this->sentTo($a, $aHolder->id, 'failed');   // nunca chegou ao cliente
        $old = $this->sentTo($b, $bHolder->id);
        $old->forceFill(['created_at' => now()->subDays(config('services.whatsapp.reply_routing_days') + 1)])->save();

        $this->text('wamid.R2');

        $this->assertSame(0, WhatsAppMessage::where('direction', 'inbound')->count());
        $this->assertSame('ambiguous_phone', WhatsAppUnmatchedMessage::where('wa_message_id', 'wamid.R2')->value('reason'));
    }

    // ---------------------------------------------------------------
    // 2. Vários processos abertos e nenhum envio recente: fila
    // ---------------------------------------------------------------

    public function test_an_automatic_template_does_not_bind_the_reply(): void
    {
        // The number was typed on another process with the opt-in ticked, and the
        // platform sent the RGPD request there on its own: that must not pull the
        // owner's messages into that process (André 12/11, option B).
        $this->makeWaProcess(number: '9001');
        [$planted, $plantedHolder] = $this->makeWaProcess(number: '9002');
        $this->sentTo($planted, $plantedHolder->id, 'delivered', 'rgpd_consent_request');

        $this->text('wamid.T1');

        $this->assertSame(0, WhatsAppMessage::where('direction', 'inbound')->count());
        $this->assertSame('ambiguous_phone', WhatsAppUnmatchedMessage::where('wa_message_id', 'wamid.T1')->value('reason'));
    }

    public function test_a_manual_reply_wins_over_a_later_automatic_template(): void
    {
        [$own, $ownHolder] = $this->makeWaProcess(number: '9001');
        [$other, $otherHolder] = $this->makeWaProcess(number: '9002');
        $this->sentTo($own, $ownHolder->id, 'read')->forceFill(['created_at' => now()->subDays(3)])->save();
        $this->sentTo($other, $otherHolder->id, 'delivered', 'funding_documents_reminder');

        $this->text('wamid.T2', 'Segue o recibo');

        $this->assertSame($own->id, WhatsAppMessage::where('wa_message_id', 'wamid.T2')->value('proposal_id'),
            'the reminder the other process sent on its own does not take the reply from the gestora\'s conversation');
    }

    public function test_after_a_person_associates_a_message_the_next_ones_follow_it(): void
    {
        [$a, $aHolder] = $this->makeWaProcess(number: '9001');
        $this->makeWaProcess(number: '9002');
        $this->text('wamid.A1', 'Primeira');
        $held = WhatsAppUnmatchedMessage::where('wa_message_id', 'wamid.A1')->firstOrFail();
        $this->assertSame('ambiguous_phone', $held->reason);

        $this->actingAs($this->makeWaUser('CreditManager'))
            ->post(route('whatsapp-unmatched.associate', $held->id), ['account_holder_id' => $aHolder->id, 'update_phone' => true])
            ->assertSessionHasNoErrors();

        $this->text('wamid.A2', 'Segunda');

        $this->assertSame($a->id, WhatsAppMessage::where('wa_message_id', 'wamid.A2')->value('proposal_id'),
            '«as mensagens seguintes deste número entram sozinhas no processo»');
        $this->assertNull(WhatsAppUnmatchedMessage::where('wa_message_id', 'wamid.A2')->value('reason'));
    }

    public function test_two_open_processes_without_a_recent_send_go_to_the_queue_and_the_manager_picks(): void
    {
        [$older, $olderHolder] = $this->makeWaProcess(number: '9001');
        [$newer] = $this->makeWaProcess(number: '9002');

        $this->text('wamid.Q1', 'Qual dos dois?');

        $this->assertSame(0, WhatsAppMessage::where('direction', 'inbound')->count(), 'nenhum processo escolhido por adivinhação');
        $held = WhatsAppUnmatchedMessage::where('wa_message_id', 'wamid.Q1')->firstOrFail();
        $this->assertSame('ambiguous_phone', $held->reason);
        $this->assertSame('Qual dos dois?', $held->body);
        $this->assertSame(self::E164, $held->phone);

        // A gestora escolhe o processo na fila que já existe (LF-1132).
        $gc = $this->makeWaUser('CreditManager');
        $this->actingAs($gc)
            ->get(route('whatsapp-unmatched.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('messages.data.0.reason_label', 'Número em vários processos'));
        $this->actingAs($gc)
            ->post(route('whatsapp-unmatched.associate', $held->id), ['account_holder_id' => $olderHolder->id])
            ->assertSessionHasNoErrors();

        $this->assertSame($older->id, WhatsAppMessage::where('wa_message_id', 'wamid.Q1')->value('proposal_id'));
    }

    public function test_two_titulares_of_the_same_process_on_one_handset_are_not_ambiguous(): void
    {
        [$proposal, $first] = $this->makeWaProcess();
        $second = $first->replicate();
        $second->forceFill(['name' => 'Rui Martins', 'first_holder' => false])->save();

        $this->text('wamid.Q2');

        $this->assertSame($proposal->id, WhatsAppMessage::where('wa_message_id', 'wamid.Q2')->value('proposal_id'));
        $this->assertSame(0, WhatsAppUnmatchedMessage::count());
    }

    // ---------------------------------------------------------------
    // 3. Processo recusado por RGPD: não guarda, avisa a gestora
    // ---------------------------------------------------------------

    public function test_a_process_refused_for_rgpd_does_not_store_the_message_and_tells_the_manager(): void
    {
        [$proposal, , $creator] = $this->makeWaProcess(creator: $this->makeWaUser('Consultant'));
        $gc = $this->makeWaUser('CreditManager');
        $proposal->forceFill(['stage' => 'Recusado RGPD', 'credit_manager_id' => $gc->id])->save();

        Notification::fake();
        $this->text('wamid.G1', 'O meu NIF é 245678913');

        $this->assertSame(0, WhatsAppMessage::where('proposal_id', $proposal->id)->count(), 'nada novo num processo recusado');
        $held = WhatsAppUnmatchedMessage::where('wa_message_id', 'wamid.G1')->firstOrFail();
        $this->assertSame('rgpd_refused', $held->reason);

        // A gestora é avisada no sino, sem o texto do cliente; o email com o
        // texto não sai.
        $bells = DatabaseNotification::where('notifiable_id', $gc->id)->get();
        $this->assertCount(1, $bells);
        $this->assertSame(WhatsAppInboundAlertService::RGPD_REFUSED_KEY, $bells->first()->data['type']);
        $this->assertSame($proposal->id, $bells->first()->data['data']['proposal_id']);
        $this->assertStringNotContainsString('245678913', json_encode($bells->first()->data));
        // O consultor não abre a fila onde a mensagem ficou: não é avisado.
        $this->assertSame(0, DatabaseNotification::where('notifiable_id', $creator->id)->count());
        Notification::assertNothingSent();
    }

    public function test_the_last_sender_refused_for_rgpd_still_keeps_the_message_off_it(): void
    {
        [$refused, $refusedHolder] = $this->makeWaProcess(number: '9001');
        [$live] = $this->makeWaProcess(number: '9002');
        $this->sentTo($refused, $refusedHolder->id);   // the gestora wrote to the client before the refusal
        $refused->forceFill(['stage' => 'Recusado RGPD'])->save();

        $this->text('wamid.G2');

        $this->assertSame(0, WhatsAppMessage::where('direction', 'inbound')->count());
        $this->assertSame('rgpd_refused', WhatsAppUnmatchedMessage::where('wa_message_id', 'wamid.G2')->value('reason'));
    }

    public function test_the_rgpd_warning_follows_the_email_settings_switch(): void
    {
        [$proposal] = $this->makeWaProcess();
        $gc = $this->makeWaUser('CreditManager');
        $proposal->forceFill(['stage' => 'Recusado RGPD', 'credit_manager_id' => $gc->id])->save();
        \App\Models\EmailNotificationType::where('key', WhatsAppInboundAlertService::TYPE_KEY)->firstOrFail()
            ->setting->update(['is_enabled' => false]);

        $this->text('wamid.G3');

        $this->assertSame('rgpd_refused', WhatsAppUnmatchedMessage::where('wa_message_id', 'wamid.G3')->value('reason'));
        $this->assertSame(0, DatabaseNotification::count());
    }

    // ---------------------------------------------------------------
    // Revisão da PR #922
    // ---------------------------------------------------------------

    public function test_a_second_message_on_a_refused_process_bumps_the_same_bell_entry(): void
    {
        [$proposal] = $this->makeWaProcess(creator: $this->makeWaUser('Consultant'));
        $gestora = $this->makeWaUser('CreditTeamManager');
        $proposal->forceFill(['stage' => 'Recusado RGPD', 'credit_manager_id' => $gestora->id])->save();

        $this->text('wamid.B1');
        $first = DatabaseNotification::where('notifiable_id', $gestora->id)->firstOrFail();
        $this->travel(2)->minutes();
        $this->text('wamid.B2');

        $bells = DatabaseNotification::where('notifiable_id', $gestora->id)->get();
        $this->assertCount(1, $bells, 'one entry per process within the window');
        $this->assertSame(2, $bells->first()->data['data']['count'], '«(2 mensagens)»');
        $this->assertTrue($bells->first()->created_at->gt($first->created_at), 'the entry climbs back to the top');
    }

    public function test_the_assigned_credit_team_manager_is_told_without_a_link_to_the_queue(): void
    {
        [$proposal] = $this->makeWaProcess(creator: $this->makeWaUser('Consultant'));
        $gestora = $this->makeWaUser('CreditTeamManager');   // não abre a fila
        $proposal->forceFill(['stage' => 'Recusado RGPD', 'credit_manager_id' => $gestora->id])->save();

        Notification::fake();
        $this->text('wamid.V1', 'O meu NIF é 245678913');

        $bells = DatabaseNotification::where('notifiable_id', $gestora->id)->get();
        $this->assertCount(1, $bells, 'a gestora atribuída é avisada mesmo sem acesso à fila');
        $this->assertSame(WhatsAppInboundAlertService::RGPD_REFUSED_KEY, $bells->first()->data['type']);
        $this->assertFalse($bells->first()->data['data']['queue'], 'quem não abre a fila não recebe o caminho para ela');
        $this->assertStringNotContainsString('245678913', json_encode($bells->first()->data));
        Notification::assertNothingSent();
    }

    public function test_a_closed_last_sender_does_not_steal_the_reply_from_a_live_process(): void
    {
        // Telemóvel partilhado: o processo do marido já foi escriturado (e
        // escreveu-lhe ontem), o da mulher está aberto.
        [$deeded, $deededHolder] = $this->makeWaProcess(number: '9001');
        [$live] = $this->makeWaProcess(number: '9002');
        $this->sentTo($deeded, $deededHolder->id);
        $deeded->forceFill(['stage' => 'Escriturado'])->save();

        $this->text('wamid.V2');

        $this->assertSame($live->id, WhatsAppMessage::where('wa_message_id', 'wamid.V2')->value('proposal_id'));
    }

    public function test_a_send_still_queued_does_not_bind_the_reply(): void
    {
        [$a, $aHolder] = $this->makeWaProcess(number: '9001');
        $this->makeWaProcess(number: '9002');
        $this->sentTo($a, $aHolder->id, 'queued');   // nunca saiu

        $this->text('wamid.V3');

        $this->assertSame(0, WhatsAppMessage::where('direction', 'inbound')->count());
        $this->assertSame('ambiguous_phone', WhatsAppUnmatchedMessage::where('wa_message_id', 'wamid.V3')->value('reason'));
    }

    public function test_the_rgpd_warning_is_its_own_bell_entry_not_a_bump_of_the_reply_one(): void
    {
        [$proposal] = $this->makeWaProcess();
        $gc = $this->makeWaUser('CreditManager');
        $proposal->forceFill(['credit_manager_id' => $gc->id])->save();

        // Uma mensagem normal antes da recusa: entrada por ler, dentro da janela.
        $this->text('wamid.V4a');
        $proposal->forceFill(['stage' => 'Recusado RGPD'])->save();
        $this->text('wamid.V4b');

        $bells = DatabaseNotification::where('notifiable_id', $gc->id)->get()->keyBy(fn ($n) => $n->data['type']);
        $this->assertCount(2, $bells);
        $this->assertSame(1, $bells[WhatsAppInboundAlertService::TYPE_KEY]->data['data']['count']);
        $this->assertSame(1, $bells[WhatsAppInboundAlertService::RGPD_REFUSED_KEY]->data['data']['count']);
    }

    public function test_the_assigned_gestora_is_not_told_when_the_setting_leaves_her_out(): void
    {
        [$proposal] = $this->makeWaProcess(creator: $this->makeWaUser('Consultant'));
        $gestora = $this->makeWaUser('CreditTeamManager');
        $proposal->forceFill(['stage' => 'Recusado RGPD', 'credit_manager_id' => $gestora->id])->save();
        \App\Models\EmailNotificationType::where('key', WhatsAppInboundAlertService::TYPE_KEY)->firstOrFail()
            ->setting->update(['include_credit_manager' => false]);

        $this->text('wamid.V5');

        $this->assertSame('rgpd_refused', WhatsAppUnmatchedMessage::where('wa_message_id', 'wamid.V5')->value('reason'));
        $this->assertSame(0, DatabaseNotification::where('notifiable_id', $gestora->id)->count(), '«Gestora atribuída» desligado em Definições de Email');
    }
}
