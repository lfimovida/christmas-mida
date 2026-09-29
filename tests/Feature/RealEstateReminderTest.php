<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\RealEstateListingContractRequest;
use App\Models\RealEstateProcess;
use App\Models\RealEstateReminderLog;
use App\Models\User;
use App\Notifications\RealEstateOwnerReminderNotification;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-1166 F1 — lembretes SEMPRE diários ao proprietário (Margarida 09/09):
 * o cron envia uma vez por dia à hora do processo enquanto a pendência
 * estiver do lado do proprietário, pela EmailNotificationService (o tipo é
 * gerido nas Definições de Email); o detalhe mostra a data do próximo; o
 * botão «Dispara o email agora» envia o mesmo email e fica no histórico.
 */
class RealEstateReminderTest extends TestCase
{
    use RefreshDatabase;
    use MakesRealEstateProcesses;

    private User $consultant;
    private RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Notification::fake();

        $this->consultant = $this->userWithRole('Consultant', $this->userWithRole('TeamDirector'));
        // Em «Angariação do Imóvel» a bola é do proprietário — e há um pedido
        // RGPD enviado por assinar, que é o que dá ao lembrete algo para pedir.
        $this->process = $this->makeProcess($this->consultant, ['stage' => 'Angariação do Imóvel']);
        $this->sendPendingRgpd($this->process);
    }

    public function test_no_reminder_before_any_rgpd_request_went_out(): void
    {
        $this->lisbon('2026-09-09 15:00');
        $fresh = $this->makeProcess($this->consultant, ['stage' => 'Angariação do Imóvel', 'owner_email' => 'outro.dono@example.test']);

        Artisan::call('reminders:real-estate-owner', ['--process' => $fresh->id]);
        Notification::assertNothingSent();
        $this->assertFalse($fresh->fresh()->ownerRemindersDue());
        $this->assertNull($fresh->fresh()->nextReminderAt());
    }

    public function test_no_reminder_when_nothing_is_left_for_the_owner_to_do(): void
    {
        $this->lisbon('2026-09-09 15:00');
        $this->process->rgpdConsents()->update(['signed_at' => now()]);
        $this->registerContract($this->process);

        Artisan::call('reminders:real-estate-owner');
        Notification::assertNothingSent();
        $this->assertSame([], $this->process->fresh()->ownerPendingItems());
    }

    public function test_the_signing_link_always_travels_while_a_request_is_pending(): void
    {
        $this->lisbon('2026-09-09 15:00');
        Artisan::call('reminders:real-estate-owner');

        Notification::assertSentOnDemand(RealEstateOwnerReminderNotification::class, function ($n) {
            return is_string($n->logData()['signing_url']) && str_contains($n->logData()['signing_url'], '/publico/rgpd-imobiliario/');
        });
    }

    private function lisbon(string $when): void
    {
        Carbon::setTestNow(Carbon::parse($when, 'Europe/Lisbon')->utc());
    }

    public function test_the_daily_reminder_goes_out_once_a_day_at_the_process_time(): void
    {
        $this->lisbon('2026-09-09 09:00');
        Artisan::call('reminders:real-estate-owner');
        Notification::assertNothingSent();

        $this->lisbon('2026-09-09 12:00');
        Artisan::call('reminders:real-estate-owner');
        Notification::assertSentOnDemand(RealEstateOwnerReminderNotification::class, function ($notification, $channels, $notifiable) {
            return $notifiable->routes['mail'] === 'maria.proprietaria@example.test';
        });

        $log = RealEstateReminderLog::sole();
        $this->assertSame(RealEstateReminderLog::KIND_AUTO, $log->kind);
        $this->assertSame('real_estate_owner_reminder', $log->email_type_key);
        $this->assertSame(\App\Notifications\RealEstateOwnerReminderNotification::SUBJECT, $log->subject);
        $this->assertSame('2026-09-09', $this->process->fresh()->last_reminder_sent_on->toDateString());

        // Segunda corrida no mesmo dia: nada.
        $this->lisbon('2026-09-09 18:00');
        Artisan::call('reminders:real-estate-owner');
        $this->assertSame(1, RealEstateReminderLog::count());
        Notification::assertSentOnDemandTimes(RealEstateOwnerReminderNotification::class, 1);

        // Dia seguinte: outro.
        $this->lisbon('2026-09-10 12:30');
        Artisan::call('reminders:real-estate-owner');
        $this->assertSame(2, RealEstateReminderLog::count());
    }

    public function test_no_reminder_when_the_ball_is_not_with_the_owner_or_the_process_is_closed(): void
    {
        $this->lisbon('2026-09-09 15:00');

        $this->process->forceFill(['stage' => 'Marketing do Imóvel'])->save();
        $this->assertSame('LF', $this->process->fresh()->pending_side);
        Artisan::call('reminders:real-estate-owner');
        Notification::assertNothingSent();

        $this->process->forceFill(['stage' => 'Escriturado', 'closed_at' => now()])->save();
        Artisan::call('reminders:real-estate-owner');
        Notification::assertNothingSent();

        $this->process->forceFill(['stage' => 'Angariação do Imóvel', 'closed_at' => null, 'reminders_enabled' => false])->save();
        Artisan::call('reminders:real-estate-owner');
        Notification::assertNothingSent();

        $this->assertSame(0, RealEstateReminderLog::count());
    }

    public function test_a_manual_pin_on_the_owner_side_also_triggers_the_reminder(): void
    {
        $this->lisbon('2026-09-09 15:00');
        $this->process->forceFill(['stage' => 'Marketing do Imóvel', 'pending_side' => 'Proprietário', 'pending_side_manual' => true])->save();

        Artisan::call('reminders:real-estate-owner');
        Notification::assertSentOnDemandTimes(RealEstateOwnerReminderNotification::class, 1);
    }

    public function test_the_admin_switch_silences_the_reminder(): void
    {
        $this->lisbon('2026-09-09 15:00');
        $type = EmailNotificationType::where('key', 'real_estate_owner_reminder')->firstOrFail();
        EmailNotificationSetting::where('email_notification_type_id', $type->id)->update(['is_enabled' => false]);

        Artisan::call('reminders:real-estate-owner');
        Notification::assertNothingSent();
        $this->assertSame(0, RealEstateReminderLog::count(), 'nada sai, nada se regista');
        $this->assertNull($this->process->fresh()->last_reminder_sent_on);
    }

    public function test_the_detail_shows_the_next_reminder_and_the_time_can_be_changed(): void
    {
        $this->lisbon('2026-09-09 09:00');

        $this->actingAs($this->consultant)->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn ($page) => $page
                ->where('process.reminders.due', true)
                ->where('process.reminders.next_at_formatted', '09-09-2026')
                ->where('process.reminders.next_time_formatted', '12:00:00'));

        $this->actingAs($this->consultant)
            ->patch(route('real-estate.process.update-reminders', ['id' => $this->process->id]), ['reminders_enabled' => true, 'reminder_time' => '16:30'])
            ->assertSessionHasNoErrors();
        $this->assertSame('16:30', $this->process->fresh()->reminder_time);

        $this->lisbon('2026-09-09 17:00');
        $this->assertSame('10-09-2026 16:30', $this->process->fresh()->nextReminderAt()->format('d-m-Y H:i'), 'hora já passou → amanhã');

        $this->process->forceFill(['stage' => 'Marketing do Imóvel'])->save();
        $this->assertNull($this->process->fresh()->nextReminderAt(), 'sem pendência do proprietário não há próximo');
    }

    public function test_dispara_o_email_agora_sends_the_same_email_and_logs_it_as_manual(): void
    {
        $this->lisbon('2026-09-09 09:00');

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.send-reminder', ['id' => $this->process->id]))
            ->assertSessionHasNoErrors();

        Notification::assertSentOnDemandTimes(RealEstateOwnerReminderNotification::class, 1);
        $log = RealEstateReminderLog::sole();
        $this->assertSame(RealEstateReminderLog::KIND_MANUAL, $log->kind);
        $this->assertSame($this->consultant->id, $log->sent_by);
        $this->assertNull($this->process->fresh()->last_reminder_sent_on, 'o disparo manual não conta como o automático do dia');

        $this->actingAs($this->consultant)->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn ($page) => $page->where('process.reminders.history.0.kind', 'manual'));

        // Sem email do proprietário não há para onde enviar.
        $this->process->forceFill(['owner_email' => null])->save();
        $this->actingAs($this->consultant)
            ->from(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->post(route('real-estate.process.send-reminder', ['id' => $this->process->id]))
            ->assertSessionHasErrors('owner_email');
    }

    /**
     * While the RGPD waits for a signature, the reminder asks for the RGPD and
     * nothing else. This test used to assert TWO items here — RGPD and
     * contract — which pinned the very coupling it now guards against: the
     * contract is asked for after the consent, so before it the owner was
     * being reminded daily about a contract nobody had asked him for.
     */
    public function test_the_reminder_carries_what_the_owner_still_owes(): void
    {
        $this->lisbon('2026-09-09 15:00');
        Artisan::call('reminders:real-estate-owner');

        Notification::assertSentOnDemand(RealEstateOwnerReminderNotification::class, function ($notification) {
            $data = $notification->logData();

            return $data['stage'] === 'Angariação do Imóvel'
                && count($data['pending_items']) === 1
                && str_contains($data['pending_items'][0], 'RGPD')
                && $data['contract_url'] === null
                && $data['consultant_name'] === $this->consultant->name;
        });
    }

    public function test_once_signed_the_reminder_asks_for_the_contract_and_links_to_it(): void
    {
        $this->lisbon('2026-09-09 15:00');
        $this->process->rgpdConsents()->update(['signed_at' => now()]);

        // Signed, but no request yet: the consultant still has to prepare the
        // contract. Nothing is in the owner's hands, so nothing to remind.
        $this->assertSame([], $this->process->fresh()->ownerPendingItems());

        // Asked yesterday: a request sent today already is today's nudge.
        $request = RealEstateListingContractRequest::create([
            'real_estate_process_id' => $this->process->id,
            'sent_at' => now()->subDay(),
        ]);

        $this->assertSame(
            ['Assinar e devolver o contrato de angariação do imóvel.'],
            $this->process->fresh()->ownerPendingItems()
        );

        Artisan::call('reminders:real-estate-owner');

        // Without the link, «devolver o contrato» pointed nowhere.
        Notification::assertSentOnDemand(RealEstateOwnerReminderNotification::class, function ($notification) use ($request) {
            $data = $notification->logData();

            return $data['signing_url'] === null
                && $data['contract_url'] === $request->publicUrl();
        });
    }

    public function test_no_reminder_on_the_day_a_request_went_out(): void
    {
        // Seen on dev (24/09): the RGPD request left at 12:00 and the «daily»
        // reminder followed a minute later — two emails for the same ask.
        $this->lisbon('2026-09-09 12:00');
        $this->process->rgpdConsents()->update(['sent_at' => now()]);

        $this->lisbon('2026-09-09 12:01');
        Artisan::call('reminders:real-estate-owner');
        Notification::assertNothingSent();
        $this->assertSame(0, RealEstateReminderLog::count());
        $this->assertSame('10-09-2026 12:00', $this->process->fresh()->nextReminderAt()->format('d-m-Y H:i'), 'the detail announces tomorrow, not today');

        $this->lisbon('2026-09-10 12:00');
        Artisan::call('reminders:real-estate-owner');
        Notification::assertSentOnDemandTimes(RealEstateOwnerReminderNotification::class, 1);
    }

    public function test_a_resent_request_also_counts_as_that_days_email(): void
    {
        // The RGPD is signed and the contract was first asked for days ago; the
        // consultant resends it at 11:00, so the 12:00 reminder stays quiet.
        $this->lisbon('2026-09-09 11:00');
        $this->process->rgpdConsents()->update(['signed_at' => now()->subDays(3)]);
        RealEstateListingContractRequest::create([
            'real_estate_process_id' => $this->process->id,
            'sent_at' => now(),
            'created_at' => now()->subDays(3),
        ]);

        $this->lisbon('2026-09-09 12:00');
        Artisan::call('reminders:real-estate-owner');
        Notification::assertNothingSent();

        $this->lisbon('2026-09-10 12:00');
        Artisan::call('reminders:real-estate-owner');
        Notification::assertSentOnDemandTimes(RealEstateOwnerReminderNotification::class, 1);
    }

    public function test_no_contract_reminder_once_the_owner_has_sent_it(): void
    {
        $this->process->rgpdConsents()->update(['signed_at' => now()]);
        RealEstateListingContractRequest::create([
            'real_estate_process_id' => $this->process->id,
            'sent_at' => now(),
            'document_id' => \App\Models\Document::create([
                'name' => 'contrato.pdf', 'path' => 'x/contrato.pdf', 'size' => 1, 'url' => '',
                'is_public' => false, 'real_estate_process_id' => $this->process->id,
            ])->id,
            'uploaded_at' => now(),
        ]);

        // It waits for the consultant's validation now: asking the owner
        // daily to «assinar e devolver» would be asking for what he already did.
        $this->assertSame([], $this->process->fresh()->ownerPendingItems());
    }

    /**
     * «Dispara o email agora» on a process where the next move is the
     * consultant's used to send «precisa de ti para continuar:» followed by an
     * empty list (Ricardo, 23/09/2026) — the daily reminder already refused
     * this; the manual button did not.
     */
    public function test_dispara_o_email_agora_refuses_when_nothing_is_in_the_owners_hands(): void
    {
        $fresh = $this->makeProcess($this->consultant, ['stage' => 'Novo', 'owner_email' => 'dono.novo@example.test']);

        $this->actingAs($this->consultant)
            ->from(route('real-estate.process.detail', ['id' => $fresh->id]))
            ->post(route('real-estate.process.send-reminder', ['id' => $fresh->id]))
            ->assertSessionHasErrors('reminder');

        Notification::assertNothingSent();
        $this->assertSame(0, RealEstateReminderLog::count());

        $this->actingAs($this->consultant)->get(route('real-estate.process.detail', ['id' => $fresh->id]))
            ->assertInertia(fn ($page) => $page->where('process.reminders.owner_pending_items', []));
    }
}
