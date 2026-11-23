<?php

namespace Tests\Feature;

use App\Models\RealEstateReminderLog;
use App\Models\WhatsAppMessage;
use App\Services\TeamWhatsApp\Conversation;
use App\Models\User;
use App\Services\TeamWhatsApp\TeamWhatsApp;
use App\Services\TeamWhatsApp\TeamWhatsAppTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-1772 (fatia 1) — Comunicações por registo, por cima do LF-100389.
 *
 *  - the 24 h window: free text only within 24 h of the client's last message,
 *    otherwise only a template (Meta's rule, enforced on the server already in
 *    phase 1 even though nothing is sent);
 *  - a template's text is the server's, filled with the client's first name and
 *    the sender; whatever the browser sends as `body` is ignored; a template of
 *    another team is refused;
 *  - one timeline per record: team WhatsApp + the emails the platform logs for
 *    that record (real estate: the owner reminders), newest first, never
 *    another record's.
 */
class TeamCommunicationsTest extends TestCase
{
    use MakesRealEstateProcesses;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        config(['features.whatsapp_teams' => true]);
        Http::fake();
    }

    private function panel(User $u, int $processId): array
    {
        return $this->actingAs($u)->get(route('real-estate.process.detail', ['id' => $processId]))
            ->assertOk()->viewData('page')['props']['teamWhatsApp'];
    }

    private function inbound(int $processId, string $body = 'Olá!'): WhatsAppMessage
    {
        return TeamWhatsApp::recordSimulatedInbound(Conversation::of(TeamWhatsApp::SUBJECT_REAL_ESTATE, $processId), null, $body);
    }

    public function test_with_no_client_message_the_window_is_closed_and_free_text_is_refused(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);
        $url = route('team-whatsapp.send', ['subject' => 'imobiliario', 'id' => $process->id]);

        $this->assertSame(['open' => false, 'until' => null, 'until_formatted' => null], $this->panel($consultant, $process->id)['window']);

        $this->actingAs($consultant)->post($url, ['body' => 'Olá, tudo bem?'])->assertSessionHasErrors('body');
        $this->assertSame(0, WhatsAppMessage::allSectors()->count());
    }

    public function test_a_template_goes_out_with_the_window_closed_and_its_text_is_the_servers(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);

        $this->actingAs($consultant)->post(route('team-whatsapp.send', ['subject' => 'imobiliario', 'id' => $process->id]), [
            'template' => 'cpcv_assinado',
            'body' => 'texto inventado no browser',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $row = WhatsAppMessage::allSectors()->sole();
        $this->assertSame(['outbound', 'simulated', $consultant->id], [$row->direction, $row->status, $row->user_id]);
        $this->assertStringStartsWith('Olá Maria! Para avançarmos com o negócio falta-nos o contrato-promessa (CPCV) assinado.', $row->body);
        $this->assertStringEndsWith($consultant->name . ', Grupo L&F', $row->body);
        $this->assertStringNotContainsString('inventado', $row->body);
        $this->assertStringNotContainsString('{', $row->body);
        Http::assertNothingSent();
    }

    public function test_a_template_of_another_team_or_an_unknown_one_is_refused(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);
        $url = route('team-whatsapp.send', ['subject' => 'imobiliario', 'id' => $process->id]);

        $this->assertArrayHasKey('apolice_emitida', TeamWhatsAppTemplates::TEMPLATES['seguros'], 'fixture: a seguros-only key');
        $this->actingAs($consultant)->post($url, ['template' => 'apolice_emitida'])->assertSessionHasErrors('template');
        $this->actingAs($consultant)->post($url, ['template' => 'nao_existe'])->assertSessionHasErrors('template');
        $this->assertSame(0, WhatsAppMessage::allSectors()->count());
    }

    public function test_the_window_opens_for_24_hours_after_the_clients_last_message(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);
        $url = route('team-whatsapp.send', ['subject' => 'imobiliario', 'id' => $process->id]);

        $this->travelTo(now()->startOfMinute());
        $this->inbound($process->id);
        // The team's own messages never open (or extend) the window: a template
        // 2 h later must not push the end to 26 h.
        $this->travel(2)->hours();
        $this->actingAs($consultant)->post($url, ['template' => 'lembrete_acao'])->assertSessionHasNoErrors();

        $this->travel(21)->hours();
        $window = $this->panel($consultant, $process->id)['window'];
        $this->assertTrue($window['open']);
        $this->actingAs($consultant)->post($url, ['body' => 'Ainda a tempo.'])->assertSessionHasNoErrors();

        $this->travel(61)->minutes(); // 24 h 1 min after the client's message
        $this->assertFalse($this->panel($consultant, $process->id)['window']['open']);
        $this->actingAs($consultant)->post($url, ['body' => 'Tarde demais.'])->assertSessionHasErrors('body');

        $this->assertSame(['Ainda a tempo.'], WhatsAppMessage::allSectors()->where('body', 'like', '%tempo%')->orWhere('body', 'like', '%Tarde%')->pluck('body')->all());

        // A new client message re-opens it.
        $this->inbound($process->id, 'Voltei.');
        $this->actingAs($consultant)->post($url, ['body' => 'Bem-vinda de volta.'])->assertSessionHasNoErrors();
    }

    public function test_the_window_of_one_process_does_not_open_another(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $a = $this->makeProcess($consultant);
        $b = $this->makeProcess($consultant);
        $this->inbound($a->id);

        $this->assertTrue($this->panel($consultant, $a->id)['window']['open']);
        $this->assertFalse($this->panel($consultant, $b->id)['window']['open']);
        $this->actingAs($consultant)->post(route('team-whatsapp.send', ['subject' => 'imobiliario', 'id' => $b->id]), ['body' => 'x'])
            ->assertSessionHasErrors('body');
    }

    public function test_the_panel_offers_the_teams_templates_filled_and_not_yet_approved_by_meta(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);

        $templates = $this->panel($consultant, $process->id)['templates'];
        $this->assertSame(['documentos_imovel', 'lembrete_acao', 'cpcv_assinado'], array_column($templates, 'key'));
        foreach ($templates as $t) {
            $this->assertFalse($t['meta_approved']);
            $this->assertStringStartsWith('Olá Maria!', $t['text']);
            $this->assertStringContainsString($consultant->name, $t['text']);
        }
    }

    public function test_the_timeline_merges_whatsapp_and_the_processes_own_emails_newest_first(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);
        $other = $this->makeProcess($consultant);

        $this->travelTo(now()->setTime(10, 0));
        $log = fn ($p, string $kind, $at, ?User $by = null) => RealEstateReminderLog::create([
            'real_estate_process_id' => $p->id, 'kind' => $kind, 'sent_by' => $by?->id,
            'email_type_key' => 'real_estate_owner_reminder', 'recipient_email' => $p->owner_email,
            'subject' => 'Lembrete ' . $kind, 'sent_at' => $at,
        ]);
        $log($process, 'auto', now()->subDays(2));
        $this->inbound($process->id, 'Recebi o email.');                     // now
        $log($process, 'manual', now()->subDay(), $consultant);
        $log($other, 'auto', now()->subHour());                               // another process: never here

        $timeline = $this->panel($consultant, $process->id)['timeline'];

        $this->assertSame(['whatsapp', 'email', 'email'], array_column($timeline, 'channel'));
        $this->assertSame('Recebi o email.', $timeline[0]['body']);
        $this->assertSame(['Assunto: Lembrete manual', $consultant->name, 'Lembrete enviado'],
            [$timeline[1]['body'], $timeline[1]['author'], $timeline[1]['status_label']]);
        $this->assertSame(['Assunto: Lembrete auto', 'Envio automático'], [$timeline[2]['body'], $timeline[2]['author']]);
        $this->assertSame(count($timeline), count(array_unique(array_column($timeline, 'key'))));
    }

    public function test_the_policy_timeline_has_only_whatsapp_and_the_seguros_templates(): void
    {
        $owner = $this->userWithRole('Consultant', null, ['can_access_insurance' => true]);
        $typeId = \App\Models\InsuranceType::forceCreate([
            'business_sector_id' => \App\Models\BusinessSector::where('slug', 'insurances')->value('id'),
            'name' => 'Vida 1772', 'slug' => 'vida-1772', 'rv_code' => 'V7',
        ])->id;
        $statusId = (\App\Models\PolicyStatus::firstWhere('slug', 'active')
            ?? \App\Models\PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']))->id;
        $policy = \App\Models\Policy::create([
            'number' => '41/177201', 'start_date' => now()->subMonth()->toDateString(), 'is_reactivated' => false,
            'base_api' => 100, 'complementary_api' => 0, 'holder_name' => 'Joana Tomadora Silva', 'taxpayer_number' => '249876543',
            'insurance_type_id' => $typeId, 'policy_status_id' => $statusId, 'user_id' => $owner->id,
        ]);
        TeamWhatsApp::recordSimulatedInbound(Conversation::of(TeamWhatsApp::SUBJECT_POLICY, $policy->id), null, 'Bom dia');

        $panel = $this->actingAs($owner)->get(route('proposal.review-policy', ['id' => $policy->id]))
            ->assertOk()->viewData('page')['props']['teamWhatsApp'];

        $this->assertSame(['whatsapp'], array_column($panel['timeline'], 'channel'));
        $this->assertTrue($panel['window']['open']);
        $this->assertSame(['apolice_emitida'], array_column($panel['templates'], 'key'));
        $this->assertStringStartsWith('Olá Joana!', $panel['templates'][0]['text']);

        $this->actingAs($owner)->post(route('team-whatsapp.send', ['subject' => 'apolice', 'id' => $policy->id]), ['template' => 'apolice_emitida'])
            ->assertSessionHasNoErrors();
        $this->assertStringStartsWith('Olá Joana! A sua apólice foi emitida.', WhatsAppMessage::allSectors()->where('direction', 'outbound')->sole()->body);
        $this->assertSame(0, WhatsAppMessage::ofSector(WhatsAppMessage::SECTOR_CREDIT)->count(), 'nothing reaches the credit conversation');
    }

    public function test_an_all_caps_holder_name_is_greeted_in_normal_case(): void
    {
        // t41 LOW-3 on #1240: when the RVS holder name wins it comes in capitals.
        $text = fn (?string $name) => TeamWhatsAppTemplates::render('seguros', 'apolice_emitida', $name, 'Rui');

        $this->assertStringStartsWith('Olá Maria! ', $text('MARIA DO CARMO SILVA'));
        $this->assertStringStartsWith('Olá Ângela! ', $text('ÂNGELA COSTA'));
        $this->assertStringStartsWith('Olá Ana-Rita! ', $text('ANA-RITA SOUSA'));
        // a name already in mixed case is left exactly as written
        $this->assertStringStartsWith('Olá McKenzie! ', $text('McKenzie Dias'));
        $this->assertStringStartsWith('Olá joão! ', $text('joão pires'));
        // no known name: greet without one, never with a role or «cliente»
        $this->assertStringStartsWith('Olá! A sua apólice', $text('   '));
        $this->assertStringStartsWith('Olá! A sua apólice', $text(null));
    }

    public function test_a_policy_with_no_known_name_previews_and_records_the_same_greeting(): void
    {
        // #1240 validation: the panel previewed «Olá Tomador!» while «Olá cliente!» was recorded.
        $owner = $this->userWithRole('Consultant', null, ['can_access_insurance' => true]);
        $typeId = \App\Models\InsuranceType::forceCreate([
            'business_sector_id' => \App\Models\BusinessSector::where('slug', 'insurances')->value('id'),
            'name' => 'Vida 1772b', 'slug' => 'vida-1772b', 'rv_code' => 'V8',
        ])->id;
        $statusId = (\App\Models\PolicyStatus::firstWhere('slug', 'active')
            ?? \App\Models\PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']))->id;
        $policy = \App\Models\Policy::create([
            'number' => '41/177202', 'start_date' => now()->subMonth()->toDateString(), 'is_reactivated' => false,
            'base_api' => 100, 'complementary_api' => 0, 'holder_name' => null, 'taxpayer_number' => '249876551',
            'insurance_type_id' => $typeId, 'policy_status_id' => $statusId, 'user_id' => $owner->id,
        ]);

        $panel = $this->actingAs($owner)->get(route('proposal.review-policy', ['id' => $policy->id]))
            ->assertOk()->viewData('page')['props']['teamWhatsApp'];
        $this->assertSame('Tomador', $panel['client_name'], 'the role stays as the display fallback');
        $preview = $panel['templates'][0]['text'];
        $this->assertStringStartsWith('Olá! A sua apólice foi emitida.', $preview);

        $this->actingAs($owner)->post(route('team-whatsapp.send', ['subject' => 'apolice', 'id' => $policy->id]), ['template' => 'apolice_emitida'])
            ->assertSessionHasNoErrors();
        $this->assertSame($preview, WhatsAppMessage::allSectors()->where('direction', 'outbound')->sole()->body);
    }
}
