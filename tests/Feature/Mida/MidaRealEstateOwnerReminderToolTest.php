<?php

namespace Tests\Feature\Mida;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\MidaConversation;
use App\Models\RealEstateProcess;
use App\Models\RealEstateReminderLog;
use App\Models\User;
use App\Notifications\RealEstateOwnerReminderNotification;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaToolRegistry;
use App\Services\Mida\MidaWriteGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

/**
 * LF-1836 (LF-1825, imobiliário) — remind_real_estate_owner: «Dispara o email
 * agora» do processo de Imobiliário, com o âmbito da página (visibleTo), a
 * regra da própria ação (sendReminderNow → canEdit 'reminders'), o email
 * válido do proprietário e haver alguma coisa do lado dele, tudo antes da
 * pré-visualização; a escrita é a ação real (mesmo email, mesmo registo).
 */
class MidaRealEstateOwnerReminderToolTest extends TestCase
{
    use MakesRealEstateProcesses;
    use RefreshDatabase;

    private User $consultant;

    private RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Notification::fake();
        $this->consultant = $this->userWithRole('Consultant', $this->userWithRole('TeamDirector'));
        // Um pedido RGPD enviado por assinar: é o que dá ao lembrete algo para pedir.
        $this->process = $this->makeProcess($this->consultant, ['stage' => 'Angariação do Imóvel']);
        $this->sendPendingRgpd($this->process);
    }

    /** @return array{0: bool, 1: array} */
    private function tool(User $user, array $args): array
    {
        $this->actingAs($user);
        $result = app(MidaToolRegistry::class)->execute('remind_real_estate_owner', $args, $user);

        return [$result['ok'], json_decode($result['content'], true) ?? []];
    }

    private function offered(User $user): bool
    {
        $names = array_map(fn ($d) => $d['function']['name'] ?? $d['name'] ?? null, app(MidaToolRegistry::class)->definitionsForUser($user));

        return in_array('remind_real_estate_owner', $names, true);
    }

    private function args(bool $dry, ?RealEstateProcess $process = null): array
    {
        $process ??= $this->process;

        return ['process' => (string) ($process->number ?? $process->id), 'dry_run' => $dry];
    }

    public function test_offered_only_to_whoever_opens_the_real_estate_processes(): void
    {
        $this->assertTrue($this->offered($this->consultant));
        $this->assertTrue($this->offered($this->userWithRole('RealEstateManager')));
        $this->assertFalse($this->offered($this->userWithRole('CreditManager')), 'CreditManager does not open /imobiliario/processos');
        $this->assertTrue(app(MidaToolRegistry::class)->isWriteTool('remind_real_estate_owner'));
    }

    public function test_dry_run_previews_what_the_email_will_ask_and_sends_nothing(): void
    {
        [$ok, $data] = $this->tool($this->consultant, $this->args(true));

        $this->assertTrue($ok, json_encode($data));
        $this->assertTrue($data['dry_run']);
        $preview = $data['preview'];
        $this->assertSame('maria.proprietaria@example.test', $preview['email']);
        $this->assertStringContainsString('Assinar o consentimento', $preview['o email lembra']);
        $this->assertSame('nenhum', $preview['último lembrete']);
        $this->assertSame(0, RealEstateReminderLog::count());
        Notification::assertNothingSent();
    }

    public function test_the_preview_shows_the_last_reminder_so_nobody_sends_two_by_accident(): void
    {
        RealEstateReminderLog::create([
            'real_estate_process_id' => $this->process->id,
            'kind' => RealEstateReminderLog::KIND_AUTO,
            'email_type_key' => 'real_estate_owner_reminder',
            'recipient_email' => $this->process->owner_email,
            'sent_at' => \Carbon\Carbon::parse('2026-11-17 12:00:00', 'UTC'),
        ]);

        [$ok, $data] = $this->tool($this->consultant, $this->args(true));

        $this->assertTrue($ok, json_encode($data));
        // 12:00 UTC in November is 12:00 in Lisbon (WET).
        $this->assertSame('17/11/2026 12:00 (automático)', $data['preview']['último lembrete']);
    }

    public function test_confirmed_write_sends_the_same_email_and_logs_it_as_manual(): void
    {
        [$ok, $data] = $this->tool($this->consultant, $this->args(false));

        $this->assertTrue($ok, json_encode($data));
        $this->assertSame('Lembrete enviado ao proprietário.', $data['message'] ?? null);
        Notification::assertSentOnDemandTimes(RealEstateOwnerReminderNotification::class, 1);
        Notification::assertSentOnDemand(RealEstateOwnerReminderNotification::class,
            fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'maria.proprietaria@example.test');
        $log = RealEstateReminderLog::sole();
        $this->assertSame(RealEstateReminderLog::KIND_MANUAL, $log->kind);
        $this->assertSame($this->consultant->id, (int) $log->sent_by);
        $this->assertNull($this->process->fresh()->last_reminder_sent_on, 'the manual send does not count as the daily one');
    }

    public function test_by_id_works_too(): void
    {
        [$ok, $data] = $this->tool($this->consultant, ['process' => (string) $this->process->id, 'dry_run' => false]);

        $this->assertTrue($ok, json_encode($data));
        $this->assertSame(1, RealEstateReminderLog::count());
    }

    public function test_a_process_the_person_does_not_see_is_not_found_and_not_named(): void
    {
        $other = $this->userWithRole('Consultant');

        foreach ([$this->process->number, (string) $this->process->id] as $ref) {
            foreach ([true, false] as $dry) {
                [$ok, $data] = $this->tool($other, ['process' => (string) $ref, 'dry_run' => $dry]);
                $this->assertFalse($ok);
                $this->assertSame('Processo de Imobiliário não encontrado ou sem acesso.', $data['error'] ?? null);
            }
        }
        $this->assertSame(0, RealEstateReminderLog::count());
        Notification::assertNothingSent();
    }

    public function test_a_role_that_sees_but_may_not_send_is_refused_like_the_screen(): void
    {
        // The Financial Director sees every process (SEE_ALL_ROLES) but canEdit refuses her.
        $director = $this->userWithRole('FinancialDirector');
        foreach ([true, false] as $dry) {
            [$ok, $data] = $this->tool($director, $this->args($dry));
            $this->assertFalse($ok);
            $this->assertSame('Não tem permissão para enviar lembretes ao proprietário neste processo de Imobiliário.', $data['error'] ?? null);
        }
        $this->actingAs($director)->post(route('real-estate.process.send-reminder', ['id' => $this->process->id]))->assertForbidden();
        $this->assertSame(0, RealEstateReminderLog::count());
        Notification::assertNothingSent();
    }

    public function test_nothing_on_the_owners_side_is_refused_with_the_screens_sentence(): void
    {
        $fresh = $this->makeProcess($this->consultant, ['stage' => 'Angariação do Imóvel', 'owner_email' => 'outro.dono@example.test']);

        foreach ([true, false] as $dry) {
            [$ok, $data] = $this->tool($this->consultant, $this->args($dry, $fresh));
            $this->assertFalse($ok);
            $this->assertSame('Não há nada do lado do proprietário para lembrar — o próximo passo é do consultor.', $data['error'] ?? null);
        }
        Notification::assertNothingSent();
    }

    public function test_without_a_valid_owner_email_the_screens_sentence_refuses_before_the_preview(): void
    {
        $this->process->forceFill(['owner_email' => 'nao-e-email'])->save();

        [$ok, $data] = $this->tool($this->consultant, $this->args(true));

        $this->assertFalse($ok);
        $this->assertSame('Indica um email válido do proprietário antes de disparar o lembrete.', $data['error'] ?? null);
        Notification::assertNothingSent();
    }

    public function test_the_admin_switch_off_means_nothing_sent_nothing_logged_and_mida_says_so(): void
    {
        $type = EmailNotificationType::where('key', 'real_estate_owner_reminder')->firstOrFail();
        EmailNotificationSetting::where('email_notification_type_id', $type->id)->update(['is_enabled' => false]);

        foreach ([true, false] as $dry) {
            [$ok, $data] = $this->tool($this->consultant, $this->args($dry));
            $this->assertFalse($ok, json_encode($data));
            $this->assertSame('O lembrete não foi enviado. Confirma que o tipo «Imobiliário — Lembrete Diário ao Proprietário» está ativo nas Definições de Email.', $data['error'] ?? null);
        }
        $this->assertSame(0, RealEstateReminderLog::count());
        Notification::assertNothingSent();
    }

    /**
     * The confirmation binds to what was previewed: the email and the items
     * the reminder lists are in the preview, so the gate's replay at
     * «confirmo» refuses when they changed since. Control first.
     *
     * @return array{0: MidaFakeProvider, 1: MidaConversation, 2: string}
     */
    private function previewInChat(): array
    {
        config(['services.mida.enabled' => true]);
        $provider = (new MidaFakeProvider)
            ->willCallTool('remind_real_estate_owner', $this->args(true))
            ->willAnswer('PREVIEW')
            ->willCallTool('remind_real_estate_owner', $this->args(false), 'call_2')
            ->willAnswer('AFTER_CONFIRM');
        $this->app->instance(MidaProvider::class, $provider);
        $this->actingAs($this->consultant);
        $chat = MidaConversation::create(['user_id' => $this->consultant->id, 'title' => 'Lembrete']);
        app(MidaChatService::class)->send($chat, $this->consultant, 'Manda já o lembrete ao proprietário.');
        $reference = (string) DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('reference');
        $this->assertNotSame('', $reference, 'a preview was issued');

        return [$provider, $chat, $reference];
    }

    public function test_confirming_in_the_chat_sends_the_reminder(): void
    {
        [, $chat, $reference] = $this->previewInChat();

        app(MidaChatService::class)->send($chat->fresh(), $this->consultant, 'confirmo '.$reference);

        Notification::assertSentOnDemandTimes(RealEstateOwnerReminderNotification::class, 1);
        $this->assertSame(RealEstateReminderLog::KIND_MANUAL, RealEstateReminderLog::sole()->kind);
    }

    public function test_a_reminder_sent_after_the_preview_makes_the_confirm_refuse(): void
    {
        [$provider, $chat, $reference] = $this->previewInChat();
        // The daily cron fires between the preview («último lembrete: nenhum») and «confirmo».
        RealEstateReminderLog::create([
            'real_estate_process_id' => $this->process->id,
            'kind' => RealEstateReminderLog::KIND_AUTO,
            'email_type_key' => 'real_estate_owner_reminder',
            'recipient_email' => $this->process->owner_email,
            'sent_at' => now(),
        ]);

        app(MidaChatService::class)->send($chat->fresh(), $this->consultant, 'confirmo '.$reference);

        Notification::assertNothingSent();
        $this->assertSame(0, RealEstateReminderLog::where('kind', RealEstateReminderLog::KIND_MANUAL)->count());
        $messages = $provider->requests[3]['messages'] ?? [];
        $last = end($messages);
        $this->assertSame('tool', $last['role'] ?? null);
        $this->assertSame(MidaWriteGate::SOURCE_CHANGED, json_decode($last['content'], true)['error'] ?? null);
    }
}
