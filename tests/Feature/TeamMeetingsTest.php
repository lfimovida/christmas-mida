<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\TeamMeeting;
use App\Models\TeamRecordingConsent;
use App\Models\WhatsAppMessage;
use App\Services\TeamWhatsApp\Conversation;
use App\Models\User;
use App\Notifications\TeamMeetingInviteNotification;
use App\Services\MidaMeet\MeetingAuthority;
use App\Services\TeamWhatsApp\TeamWhatsApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-1772 (fatia 2) — separador «Reunião» das Comunicações.
 *
 *  - marcar = a reunião no registo + convite por email (tipo team_meeting_invite,
 *    Definições de Email) e por WhatsApp (simulação), ambos com a ligação;
 *  - a ligação tem de ser da plataforma escolhida; a hora é a de Lisboa, no futuro;
 *  - «A Mida faz a ata» pede a declaração do organizador e o consentimento do
 *    cliente para gravar, pedido UMA vez por registo, numa página pública
 *    onde se dá, recusa ou retira;
 *  - acesso: o de escrever ao cliente (404 a quem não vê, 403 a quem só lê);
 *  - as reuniões saem com o registo.
 */
class TeamMeetingsTest extends TestCase
{
    use MakesRealEstateProcesses;
    use RefreshDatabase;

    private const ZOOM = 'https://us02web.zoom.us/j/81234567890?pwd=abc';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        config(['features.whatsapp_teams' => true]);
        Http::fake();
        Notification::fake();
        // 09:00 em Lisboa (verão) = 08:00 UTC. O relógio de teste dá o seu fuso às
        // datas lidas da base: fica no fuso da APP (o mesmo instante), senão com
        // APP_TIMEZONE=UTC uma reunião gravada às 14:30 UTC lia-se 13:30 (#1247, t3z).
        Carbon::setTestNow(Carbon::parse('2026-07-01 09:00:00', 'Europe/Lisbon')->setTimezone(config('app.timezone') ?: 'Europe/Lisbon'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function schedule(User $u, int $processId, array $over = [])
    {
        return $this->actingAs($u)->post(route('team-whatsapp.meeting', ['subject' => 'imobiliario', 'id' => $processId]), $over + [
            'platform' => 'zoom',
            'join_url' => self::ZOOM,
            'starts_at' => '2026-07-03T15:30',
        ]);
    }

    private function panel(User $u, int $processId): array
    {
        return $this->actingAs($u)->get(route('real-estate.process.detail', ['id' => $processId]))
            ->assertOk()->viewData('page')['props']['teamWhatsApp'];
    }

    /** The invite emails that went to an address, with their payloads. */
    private function inviteEmails(): array
    {
        $out = [];
        Notification::assertSentOnDemand(TeamMeetingInviteNotification::class, function ($n, $channels, $notifiable) use (&$out) {
            $data = (fn () => $this->data)->call($n);
            $out[] = ['to' => $notifiable->routes['mail'] ?? null, 'data' => $data];

            return true;
        });

        return $out;
    }

    public function test_a_meeting_is_scheduled_and_the_invite_goes_by_email_and_whatsapp_with_the_link(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);

        $this->schedule($consultant, $process->id)->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Reunião marcada: convite enviado por email; WhatsApp registado como simulação.');

        $m = TeamMeeting::sole();
        $this->assertSame(['imobiliario', 'real_estate_process', $process->id, 'zoom', self::ZOOM, false, null, $consultant->id],
            [$m->team, $m->subject_type, $m->subject_id, $m->platform, $m->join_url, $m->with_mida, $m->authority_version, $m->created_by]);
        // 15:30 em Lisboa (verão, UTC+1) = 14:30 UTC.
        $this->assertSame('2026-07-03 14:30:00', $m->starts_at->copy()->utc()->format('Y-m-d H:i:s'));
        $this->assertSame([TeamMeeting::EMAIL_SENT, 'maria.proprietaria@example.test'], [$m->invite_email_status, $m->invite_email]);
        // The link is stored encrypted.
        $this->assertStringNotContainsString('zoom.us', (string) \DB::table('team_meetings')->value('join_url'));

        $wa = WhatsAppMessage::allSectors()->sole();
        $this->assertSame([$m->invite_whatsapp_message_id, 'outbound', 'simulated', '+351912345678'], [$wa->id, $wa->direction, $wa->status, $wa->phone]);
        $this->assertSame('Olá Maria! Marcámos uma reunião consigo por Zoom para 03/07/2026 às 15:30 (hora de Portugal continental). Ligação: ' . self::ZOOM . ' ' . $consultant->name . ', Grupo L&F', $wa->body);

        $emails = $this->inviteEmails();
        $this->assertCount(1, $emails);
        $this->assertSame('maria.proprietaria@example.test', $emails[0]['to']);
        $this->assertSame(['imobiliario', 'Maria', $consultant->name, 'Zoom', '03/07/2026 às 15:30', self::ZOOM, null],
            [$emails[0]['data']['team'], $emails[0]['data']['client_name'], $emails[0]['data']['consultant_name'], $emails[0]['data']['platform_label'], $emails[0]['data']['when'], $emails[0]['data']['join_url'], $emails[0]['data']['consent_url']]);

        // The timeline shows it, newest first, with the link for the team.
        $item = collect($this->panel($consultant, $process->id)['timeline'])->firstWhere('channel', 'meeting');
        $this->assertSame('meet-' . $m->id, $item['key']);
        $this->assertSame('Reunião Zoom marcada para 03/07/2026 15:30 · convite por email e WhatsApp (simulação)', $item['body']);
        $this->assertSame(['Sem a Mida', self::ZOOM], [$item['status_label'], $item['join_url']]);
        Http::assertNothingSent();
    }

    public function test_the_link_must_be_of_the_chosen_platform_and_the_time_in_the_future(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);

        $this->schedule($consultant, $process->id, ['platform' => 'teams'])->assertSessionHasErrors('join_url');
        $this->schedule($consultant, $process->id, ['join_url' => 'http://zoom.us/j/1'])->assertSessionHasErrors('join_url');
        $this->schedule($consultant, $process->id, ['join_url' => 'https://zoom.us.evil.example/j/1'])->assertSessionHasErrors('join_url');
        $this->schedule($consultant, $process->id, ['platform' => 'skype'])->assertSessionHasErrors('platform');
        // 08:59 Lisboa = 07:59 UTC, before "now" (08:00 UTC).
        $this->schedule($consultant, $process->id, ['starts_at' => '2026-07-01T08:59'])->assertSessionHasErrors('starts_at');
        $this->schedule($consultant, $process->id, ['starts_at' => '2027-07-02T10:00'])->assertSessionHasErrors('starts_at');
        $this->schedule($consultant, $process->id, ['starts_at' => '03/07/2026 15:30'])->assertSessionHasErrors('starts_at');
        // 09:01 Lisboa = 08:01 UTC: in the future, accepted.
        $this->schedule($consultant, $process->id, ['starts_at' => '2026-07-01T09:01'])->assertSessionHasNoErrors();

        $this->assertSame(1, TeamMeeting::count());
        $this->assertSame(1, WhatsAppMessage::allSectors()->count());
    }

    public function test_access_is_that_of_writing_to_the_client(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);

        $this->schedule($this->userWithRole('Consultant'), $process->id)->assertNotFound();
        $this->schedule($this->userWithRole('CreditManager'), $process->id)->assertNotFound();
        $this->schedule($this->userWithRole('FinancialDirector'), $process->id)->assertForbidden();
        $this->actingAs($consultant)->post(route('team-whatsapp.meeting', ['subject' => 'imobiliario', 'id' => 999999]), [
            'platform' => 'zoom', 'join_url' => self::ZOOM, 'starts_at' => '2026-07-03T15:30',
        ])->assertNotFound();

        config(['features.whatsapp_teams' => false]);
        $this->schedule($consultant, $process->id)->assertNotFound();

        $this->assertSame(0, TeamMeeting::count());
        $this->assertSame(0, WhatsAppMessage::allSectors()->count());
        Notification::assertNothingSent();
    }

    public function test_with_the_mida_the_organiser_declaration_is_required_and_consent_is_asked_once(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);

        $this->schedule($consultant, $process->id, ['with_mida' => true])->assertSessionHasErrors('authority_confirmed');
        $this->assertSame(0, TeamMeeting::count());
        $this->assertSame(0, TeamRecordingConsent::count());

        $this->schedule($consultant, $process->id, ['with_mida' => true, 'authority_confirmed' => true])->assertSessionHasNoErrors();
        $m = TeamMeeting::sole();
        $this->assertSame([true, MeetingAuthority::VERSION], [$m->with_mida, $m->authority_version]);
        $consent = TeamRecordingConsent::sole();
        $this->assertSame(64, strlen($consent->token));
        $this->assertNotNull($consent->requested_at);
        $this->assertNull($consent->accepted_at);
        $url = route('public.team-recording-consent.show', ['token' => $consent->token]);

        $wa = WhatsAppMessage::allSectors()->sole();
        // #1247 review (t3y MED-1): the stored text, which the panel shows to
        // every colleague on the record, has a placeholder, never the token.
        $this->assertStringContainsString('só o fará com a sua autorização, que pode dar ou recusar aqui: [ligação pessoal do cliente] ' . $consultant->name . ', Grupo L&F', $wa->body);
        $this->assertStringNotContainsString('/publico/gravacao/', $wa->body);
        $this->assertSame($url, $this->inviteEmails()[0]['data']['consent_url']);

        $panel = $this->panel($consultant, $process->id);
        $this->assertSame('pending', $panel['meeting']['consent']['state']);
        $this->assertSame('Mida: à espera do consentimento', collect($panel['timeline'])->firstWhere('channel', 'meeting')['status_label']);

        // The client says yes on the public page.
        $this->post(route('public.team-recording-consent.accept', ['token' => $consent->token]), ['confirmed' => true])->assertRedirect($url);
        $this->assertNotNull($consent->fresh()->accepted_at);

        // A second meeting with the Mida: no new ask, same single consent row.
        $this->schedule($consultant, $process->id, ['with_mida' => true, 'authority_confirmed' => true, 'starts_at' => '2026-07-10T10:00'])->assertSessionHasNoErrors();
        $this->assertSame(1, TeamRecordingConsent::count());
        $second = WhatsAppMessage::allSectors()->latest('id')->first();
        $this->assertStringNotContainsString('/publico/gravacao/', $second->body);
        $this->assertNull($this->inviteEmails()[1]['data']['consent_url']);
        $panel = $this->panel($consultant, $process->id);
        $this->assertSame('given', $panel['meeting']['consent']['state']);
        $this->assertSame(['A Mida faz a ata', 'A Mida faz a ata'], collect($panel['timeline'])->where('channel', 'meeting')->pluck('status_label')->values()->all());
    }

    /**
     * #1247 validation: «Não autorizo» before ever saying yes is a refusal, and
     * the team reads it as one, never as «retirou». Either way it is never
     * asked again.
     */
    public function test_a_refused_consent_is_never_asked_again_and_shows_as_refused(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);
        $this->schedule($consultant, $process->id, ['with_mida' => true, 'authority_confirmed' => true])->assertSessionHasNoErrors();
        $consent = TeamRecordingConsent::sole();

        $this->post(route('public.team-recording-consent.withdraw', ['token' => $consent->token]))->assertRedirect();
        $this->assertNotNull($consent->fresh()->withdrawn_at);

        $this->schedule($consultant, $process->id, ['with_mida' => true, 'authority_confirmed' => true, 'starts_at' => '2026-07-10T10:00'])->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('/publico/gravacao/', WhatsAppMessage::allSectors()->latest('id')->first()->body);
        $panel = $this->panel($consultant, $process->id);
        $this->assertSame(['refused', 'O cliente recusou a gravação: a Mida não entra.'], [$panel['meeting']['consent']['state'], $panel['meeting']['consent']['label']]);
        $this->assertSame(['Mida: o cliente recusou', 'Mida: o cliente recusou'], collect($panel['timeline'])->where('channel', 'meeting')->pluck('status_label')->values()->all());
    }

    public function test_a_consent_given_then_withdrawn_shows_as_withdrawn(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);
        $this->schedule($consultant, $process->id, ['with_mida' => true, 'authority_confirmed' => true])->assertSessionHasNoErrors();
        $token = TeamRecordingConsent::sole()->token;

        $this->post(route('public.team-recording-consent.accept', ['token' => $token]), ['confirmed' => true])->assertRedirect();
        $this->post(route('public.team-recording-consent.withdraw', ['token' => $token]))->assertRedirect();

        $panel = $this->panel($consultant, $process->id);
        $this->assertSame(['withdrawn', 'O cliente retirou o consentimento para gravar: a Mida não entra.'], [$panel['meeting']['consent']['state'], $panel['meeting']['consent']['label']]);
        $this->assertSame('Mida: consentimento retirado', collect($panel['timeline'])->firstWhere('channel', 'meeting')['status_label']);
    }

    public function test_the_public_consent_page_gives_refuses_and_withdraws(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);
        $this->schedule($consultant, $process->id, ['with_mida' => true, 'authority_confirmed' => true])->assertSessionHasNoErrors();
        $token = TeamRecordingConsent::sole()->token;
        $show = fn () => $this->get(route('public.team-recording-consent.show', ['token' => $token]))->assertOk()->viewData('page');

        auth()->logout();
        $page = $show();
        $this->assertSame('Public/TeamRecordingConsent', $page['component']);
        $this->assertSame('pending', $page['props']['state']);
        // The text names the scope (this record), never the record itself.
        $this->assertSame('este processo', $page['props']['subjectLabel']);
        // Only the decision travels: no name, no record, no meeting.
        $this->assertSame(['acceptedAt', 'state', 'token', 'withdrawnAt'], collect(array_keys($page['props']))->intersect(['token', 'state', 'acceptedAt', 'withdrawnAt', 'clientName', 'process', 'meetings'])->sort()->values()->all());
        $this->assertStringNotContainsString('Maria', json_encode($page['props']));

        // Without the tick: refused.
        $this->post(route('public.team-recording-consent.accept', ['token' => $token]), [])->assertSessionHasErrors('confirmed');
        $this->assertNull(TeamRecordingConsent::sole()->accepted_at);

        $this->post(route('public.team-recording-consent.accept', ['token' => $token]), ['confirmed' => true])->assertRedirect();
        $c = TeamRecordingConsent::sole();
        $this->assertNotNull($c->accepted_at);
        $this->assertSame('127.0.0.1', $c->accepted_ip);
        $this->assertSame(TeamRecordingConsent::TEXT_VERSION, $c->accepted_text_version);
        $this->assertSame('given', $show()['props']['state']);

        // Withdraw, then give again: a new decision counts. Having said yes
        // first, this is a withdrawal, not a refusal (#1247 validation).
        $this->post(route('public.team-recording-consent.withdraw', ['token' => $token]))->assertRedirect();
        $this->assertSame('withdrawn', $show()['props']['state']);
        $this->post(route('public.team-recording-consent.accept', ['token' => $token]), ['confirmed' => true])->assertRedirect();
        $this->assertSame('given', $show()['props']['state']);
        $this->assertTrue(TeamRecordingConsent::sole()->isGiven());

        // Unknown token and flag off: 404.
        $this->get(route('public.team-recording-consent.show', ['token' => str_repeat('a', 64)]))->assertNotFound();
        $this->get(route('public.team-recording-consent.show', ['token' => 'curto']))->assertNotFound();
        config(['features.whatsapp_teams' => false]);
        $this->get(route('public.team-recording-consent.show', ['token' => $token]))->assertNotFound();
        $this->post(route('public.team-recording-consent.withdraw', ['token' => $token]))->assertNotFound();
        $this->assertTrue(TeamRecordingConsent::sole()->isGiven());
    }

    public function test_the_email_obeys_email_settings_and_a_missing_address(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);
        $typeId = EmailNotificationType::where('key', 'team_meeting_invite')->value('id');
        $this->assertNotNull($typeId, 'the migration seeds the type');
        EmailNotificationSetting::where('email_notification_type_id', $typeId)->update(['is_enabled' => false]);

        $this->schedule($consultant, $process->id)->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Reunião marcada: o email de convite está desligado nas Definições de Email; WhatsApp registado como simulação.');
        $this->assertSame(TeamMeeting::EMAIL_DISABLED, TeamMeeting::sole()->invite_email_status);
        Notification::assertNothingSent();
        $this->assertSame(1, WhatsAppMessage::allSectors()->count());

        // #1247 validation: with the email off, a Mida invite asked nobody, so
        // the team must not read «pedido, à espera do cliente».
        $this->schedule($consultant, $process->id, ['with_mida' => true, 'authority_confirmed' => true, 'starts_at' => '2026-07-10T10:00'])->assertSessionHasNoErrors();
        $this->assertNull(TeamRecordingConsent::sole()->requested_at);
        $panel = $this->panel($consultant, $process->id);
        $this->assertSame('none', $panel['meeting']['consent']['state']);
        $this->assertSame('Mida: consentimento por pedir', collect($panel['timeline'])->firstWhere('channel', 'meeting')['status_label']);

        EmailNotificationSetting::where('email_notification_type_id', $typeId)->update(['is_enabled' => true]);
        $noMail = $this->makeProcess($consultant, ['owner_email' => 'sem email']);
        $this->schedule($consultant, $noMail->id)->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Reunião marcada: sem email do cliente; WhatsApp registado como simulação.');
        $this->assertSame(TeamMeeting::EMAIL_NO_ADDRESS, TeamMeeting::latest('id')->first()->invite_email_status);
        Notification::assertNothingSent();
        $this->assertFalse($this->panel($consultant, $noMail->id)['meeting']['has_email']);
        $this->assertTrue($this->panel($consultant, $process->id)['meeting']['has_email']);
    }

    /**
     * #1247 review MED-1: the consent link is the client's alone. A copy
     * recipient added in Email Settings (an address or a staff user) gets the
     * invite with the meeting link, never the /publico/gravacao/ token, or a
     * copy recipient could consent on the client's behalf.
     */
    public function test_copy_recipients_never_get_the_client_consent_link(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $ceo = $this->userWithRole('CEO');
        $process = $this->makeProcess($consultant);
        $typeId = EmailNotificationType::where('key', 'team_meeting_invite')->value('id');
        EmailNotificationSetting::where('email_notification_type_id', $typeId)->update([
            'recipient_type' => 'mixed',
            'recipient_roles' => json_encode(['CEO']),
            'recipient_emails' => json_encode(['copia@example.test']),
            'user_related_field' => 'form_email',
        ]);

        $this->schedule($consultant, $process->id, ['with_mida' => true, 'authority_confirmed' => true])->assertSessionHasNoErrors();
        $url = route('public.team-recording-consent.show', ['token' => TeamRecordingConsent::sole()->token]);

        $byAddress = collect($this->inviteEmails())->keyBy('to');
        $this->assertSame(['copia@example.test', 'maria.proprietaria@example.test'], $byAddress->keys()->sort()->values()->all());
        $this->assertSame($url, $byAddress['maria.proprietaria@example.test']['data']['consent_url']);
        // Removed or nulled (#1251 nulls the client-only keys): either way, no link.
        $this->assertEmpty($byAddress['copia@example.test']['data']['consent_url'] ?? null);
        $this->assertSame(self::ZOOM, $byAddress['copia@example.test']['data']['join_url']);

        $render = fn ($n, $to) => (string) $n->toMail($to)->render();
        Notification::assertSentOnDemand(TeamMeetingInviteNotification::class, function ($n, $channels, $notifiable) use ($render, $url) {
            $html = $render($n, $notifiable);
            $isClient = ($notifiable->routes['mail'] ?? null) === 'maria.proprietaria@example.test';
            $this->assertSame($isClient, str_contains($html, '/publico/gravacao/'), 'consent link only in the client copy');
            $this->assertSame($isClient, str_contains($html, e($url)));

            return true;
        });
        Notification::assertSentTo($ceo, TeamMeetingInviteNotification::class, function ($n) use ($ceo, $render) {
            $data = (fn () => $this->data)->call($n);
            $this->assertEmpty($data['consent_url'] ?? null);
            $this->assertStringNotContainsString('/publico/gravacao/', $render($n, $ceo));

            return true;
        });
    }

    /**
     * #1247 review (t3y MED-1): a colleague who opens the record must never read
     * the client's consent token, or they could press «Autorizo» in the
     * client's name. Not the scheduler, not the CEO, nowhere in the page props.
     */
    public function test_the_consent_link_never_reaches_staff_through_the_record_page(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $ceo = $this->userWithRole('CEO');
        $process = $this->makeProcess($consultant);
        $this->schedule($consultant, $process->id, ['with_mida' => true, 'authority_confirmed' => true])->assertSessionHasNoErrors();
        $token = TeamRecordingConsent::sole()->token;

        foreach ([$consultant, $ceo] as $viewer) {
            $props = $this->actingAs($viewer)->get(route('real-estate.process.detail', ['id' => $process->id]))
                ->assertOk()->viewData('page')['props'];
            $json = json_encode($props, JSON_UNESCAPED_SLASHES);
            $this->assertNotEmpty(collect($props['teamWhatsApp']['timeline'])->where('channel', 'whatsapp')->all(), 'the invite is on the timeline');
            $this->assertStringNotContainsString('/publico/gravacao/', $json);
            $this->assertStringNotContainsString($token, $json);
        }
    }

    public function test_on_a_policy_the_invite_goes_only_by_whatsapp(): void
    {
        $type = InsuranceType::forceCreate([
            'business_sector_id' => \App\Models\BusinessSector::where('slug', 'insurances')->value('id'), 'name' => 'Vida Teste', 'slug' => 'vida-teste', 'rv_code' => 'VT',
        ]);
        $active = PolicyStatus::firstWhere('slug', 'active') ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);
        $owner = $this->userWithRole('Consultant', null, ['can_access_insurance' => true]);
        $policy = Policy::create([
            'number' => '41/000777', 'start_date' => now()->subMonth()->toDateString(), 'is_reactivated' => false,
            'base_api' => 100, 'complementary_api' => 0, 'holder_name' => 'JOANA SILVA', 'taxpayer_number' => '249876543',
            'insurance_type_id' => $type->id, 'policy_status_id' => $active->id, 'user_id' => $owner->id,
        ]);

        $this->actingAs($owner)->post(route('team-whatsapp.meeting', ['subject' => 'apolice', 'id' => $policy->id]), [
            'platform' => 'meet', 'join_url' => 'https://meet.google.com/abc-defg-hij', 'starts_at' => '2026-07-03T15:30',
        ])->assertSessionHasNoErrors();

        $m = TeamMeeting::sole();
        $this->assertSame(['seguros', 'policy', $policy->id, TeamMeeting::EMAIL_NO_ADDRESS], [$m->team, $m->subject_type, $m->subject_id, $m->invite_email_status]);
        $this->assertStringStartsWith('Olá Joana! Marcámos uma reunião consigo por Google Meet', WhatsAppMessage::allSectors()->sole()->body);
        Notification::assertNothingSent();

        // #1247 validation: with the Mida, nothing reaches the client of a
        // policy yet (no email, WhatsApp simulated): consent is not «pedido».
        $this->actingAs($owner)->post(route('team-whatsapp.meeting', ['subject' => 'apolice', 'id' => $policy->id]), [
            'platform' => 'meet', 'join_url' => 'https://meet.google.com/abc-defg-hij', 'starts_at' => '2026-07-10T10:00',
            'with_mida' => true, 'authority_confirmed' => true,
        ])->assertSessionHasNoErrors();
        $this->assertNull(TeamRecordingConsent::sole()->requested_at);
        $panel = \App\Services\TeamWhatsApp\TeamWhatsApp::panelForPolicy($owner, $policy);
        $this->assertSame('none', $panel['meeting']['consent']['state']);
        $this->assertStringContainsString('sem email do cliente', $panel['meeting']['consent']['label']);
        $this->assertSame('Mida: consentimento por pedir', collect($panel['timeline'])->firstWhere('channel', 'meeting')['status_label']);
        $this->get(route('public.team-recording-consent.show', ['token' => TeamRecordingConsent::sole()->token]))
            ->assertOk()->assertInertia(fn ($p) => $p->where('subjectLabel', 'esta apólice'));
    }

    public function test_meetings_and_consent_go_with_their_record(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $keep = $this->makeProcess($consultant);
        $gone = $this->makeProcess($consultant);
        $this->schedule($consultant, $keep->id, ['with_mida' => true, 'authority_confirmed' => true])->assertSessionHasNoErrors();
        $this->schedule($consultant, $gone->id, ['with_mida' => true, 'authority_confirmed' => true])->assertSessionHasNoErrors();
        $this->assertSame(2, TeamRecordingConsent::count());
        // Each record's timeline shows only its own meeting.
        foreach ([$keep, $gone] as $p) {
            $items = collect($this->panel($consultant, $p->id)['timeline'])->where('channel', 'meeting')->values();
            $this->assertSame(['meet-' . TeamMeeting::where('subject_id', $p->id)->value('id')], $items->pluck('key')->all());
        }

        $gone->delete();

        $this->assertSame([$keep->id], TeamMeeting::pluck('subject_id')->all());
        $this->assertSame([$keep->id], TeamRecordingConsent::pluck('subject_id')->all());
        // The timeline of one record never shows another's meetings.
        $this->assertCount(1, collect($this->panel($consultant, $keep->id)['timeline'])->where('channel', 'meeting'));
    }
}
