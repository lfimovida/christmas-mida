<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\GeneralSetting;
use App\Models\User;
use App\Notifications\PdeadsRenewalNotification;
use App\Support\PdeadsRenewal;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Testing\Fakes\NotificationFake;
use App\Support\MailCircuitBreaker;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1654 — validade do curso PDEADS (data do curso + N meses), a lista
 * «Renovação PDEADS» na página dos elegíveis e o aviso diário à Diretora
 * Financeira, uma vez por pessoa e por data de validade.
 */
class PdeadsRenewalTest extends TestCase
{
    use RefreshDatabase;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CEO', 'SuperAdmin', 'FinancialDirector', 'OperationsDirector', 'Consultant', 'TeamDirector', 'CreditManager', 'Inactive'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->director = $this->person('FinancialDirector');
        Carbon::setTestNow(Carbon::parse('2026-11-08 09:00', 'Europe/Lisbon'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $role, array $attributes = []): User
    {
        $user = User::factory()->create();
        if ($attributes !== []) {
            $user->forceFill($attributes)->save();
        }
        $user->assignRole($role);

        return $user->fresh();
    }

    private function withCourse(?string $on, string $role = 'Consultant'): User
    {
        return $this->person($role, ['pdeads_course_done' => true, 'pdeads_course_on' => $on]);
    }

    private function ids(array $rows): array
    {
        return array_map(fn (array $row) => $row['id'], $rows);
    }

    // ---------------------------------------------------------------- validade

    public function test_defaults_come_from_the_migration_settings(): void
    {
        $this->assertSame('12', GeneralSetting::where('key', PdeadsRenewal::VALIDITY_SETTING)->value('value'));
        $this->assertSame('60', GeneralSetting::where('key', PdeadsRenewal::WARNING_SETTING)->value('value'));
        $this->assertSame(12, PdeadsRenewal::validityMonths());
        $this->assertSame(60, PdeadsRenewal::warningDays());
    }

    public function test_expiry_adds_months_without_overflowing_month_ends_and_leap_days(): void
    {
        $this->assertSame('2026-03-10', PdeadsRenewal::expiresOn(Carbon::parse('2025-03-10'), 12)->toDateString());
        // 29/02 de um ano bissexto + 12 meses = 28/02, não 01/03.
        $this->assertSame('2025-02-28', PdeadsRenewal::expiresOn(Carbon::parse('2024-02-29'), 12)->toDateString());
        // + 48 meses volta a cair num 29/02.
        $this->assertSame('2028-02-29', PdeadsRenewal::expiresOn(Carbon::parse('2024-02-29'), 48)->toDateString());
        // Fim de mês: 31/08 + 6 meses = último dia de fevereiro.
        $this->assertSame('2026-02-28', PdeadsRenewal::expiresOn(Carbon::parse('2025-08-31'), 6)->toDateString());
        $this->assertSame('2024-02-29', PdeadsRenewal::expiresOn(Carbon::parse('2023-08-31'), 6)->toDateString());
        $this->assertSame('2025-04-30', PdeadsRenewal::expiresOn(Carbon::parse('2025-03-31'), 1)->toDateString());
    }

    public function test_validity_follows_the_setting_and_ignores_absurd_values(): void
    {
        GeneralSetting::setValue(PdeadsRenewal::VALIDITY_SETTING, '24');
        $this->assertSame('2027-03-10', PdeadsRenewal::expiresOn(Carbon::parse('2025-03-10'))->toDateString());

        GeneralSetting::setValue(PdeadsRenewal::VALIDITY_SETTING, '0');
        $this->assertSame(12, PdeadsRenewal::validityMonths());
        GeneralSetting::setValue(PdeadsRenewal::WARNING_SETTING, 'abc');
        $this->assertSame(60, PdeadsRenewal::warningDays());
    }

    // ---------------------------------------------------------------- listas

    public function test_the_three_lists_sorted_by_expiry_and_only_active_people(): void
    {
        // Hoje = 08/11/2026; validade 12 meses; janela 60 dias.
        $expiredLong = $this->withCourse('2024-01-15');          // expirou 15/01/2025
        $expiredToday = $this->withCourse('2025-11-08');         // expira hoje: já não vale
        $soon = $this->withCourse('2025-11-20');                 // 12 dias
        $edge = $this->withCourse('2026-01-07');                 // 60 dias: ainda na janela
        $outside = $this->withCourse('2026-01-08');              // 61 dias: fora
        $undated = $this->withCourse(null);
        $archived = $this->withCourse('2024-01-15', 'Inactive'); // arquivado: nunca aparece
        $notDone = $this->person('Consultant', ['pdeads_course_done' => false]);

        $buckets = PdeadsRenewal::buckets();

        $this->assertSame([$expiredLong->id, $expiredToday->id], $this->ids($buckets['expired']));
        $this->assertSame([$soon->id, $edge->id], $this->ids($buckets['expiring']));
        $this->assertSame([$undated->id], $this->ids($buckets['undated']));

        $all = array_merge(...array_values(array_map(fn ($rows) => $this->ids($rows), $buckets)));
        $this->assertNotContains($outside->id, $all);
        $this->assertNotContains($archived->id, $all);
        $this->assertNotContains($notDone->id, $all);

        $this->assertSame(12, $buckets['expiring'][0]['days_left']);
        $this->assertSame(0, $buckets['expired'][1]['days_left']);
        $this->assertSame('2026-11-20', $buckets['expiring'][0]['expires_on']);
        $this->assertNull($buckets['undated'][0]['expires_on']);
    }

    public function test_days_left_is_whole_days_across_the_dst_change(): void
    {
        // A hora muda a 29/03/2026 em Lisboa; a conta continua em dias inteiros.
        Carbon::setTestNow(Carbon::parse('2026-03-20 09:00', 'Europe/Lisbon'));
        $user = $this->withCourse('2025-04-05');

        $row = PdeadsRenewal::buckets()['expiring'][0];
        $this->assertSame($user->id, $row['id']);
        $this->assertSame(16, $row['days_left']);
    }

    public function test_page_shows_the_renewal_lists_to_the_allowed_roles(): void
    {
        $soon = $this->withCourse('2025-11-20');

        foreach (['FinancialDirector', 'CEO', 'OperationsDirector'] as $role) {
            $viewer = $role === 'FinancialDirector' ? $this->director : $this->person($role);
            $this->actingAs($viewer)->get(route('pdeads.eligible'))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Admin/PdeadsEligible')
                    ->where('renewals.validity_months', 12)
                    ->where('renewals.warning_days', 60)
                    ->has('renewals.expiring', 1)
                    ->where('renewals.expiring.0.id', $soon->id)
                    ->where('renewals.expiring.0.expires_on', '2026-11-20')
                    ->where('renewals.expiring.0.days_left', 12)
                    // O registo dos avisos não sai para a página.
                    ->missing('renewals.expiring.0.warned_expiry')
                    ->has('renewals.expired', 0)
                    ->has('renewals.undated', 0));
        }
    }

    public function test_other_roles_cannot_open_the_page(): void
    {
        foreach (['Consultant', 'TeamDirector', 'CreditManager'] as $role) {
            // A recusa de papel desta aplicação devolve à página inicial.
            $this->actingAs($this->person($role))->get(route('pdeads.eligible'))
                ->assertRedirect(route('homepage'));
        }
    }

    // ---------------------------------------------------------------- definições

    public function test_ceo_edits_validity_and_warning_window_in_general_settings(): void
    {
        $ceo = $this->person('CEO');
        $payload = [
            'cc_upload_mandatory' => true,
            'cc_upload_mandatory_funding' => false,
            'life_quote_itp60' => true,
            'life_quote_doencas_graves' => true,
            'life_quote_update_capital' => true,
            'pdeads_course_validity_months' => 24,
            'pdeads_renewal_warning_days' => 30,
        ];

        $this->actingAs($ceo)->post(route('admin.general-settings.update'), $payload)->assertSessionHasNoErrors();
        $this->assertSame(24, PdeadsRenewal::validityMonths());
        $this->assertSame(30, PdeadsRenewal::warningDays());

        $this->actingAs($ceo)->post(route('admin.general-settings.update'), ['pdeads_course_validity_months' => 0] + $payload)
            ->assertSessionHasErrors('pdeads_course_validity_months');
        $this->assertSame(24, PdeadsRenewal::validityMonths());

        // Um formulário sem os campos (aberto antes do deploy) não os apaga.
        unset($payload['pdeads_course_validity_months'], $payload['pdeads_renewal_warning_days']);
        $this->actingAs($ceo)->post(route('admin.general-settings.update'), $payload)->assertSessionHasNoErrors();
        $this->assertSame(24, PdeadsRenewal::validityMonths());
    }

    // ---------------------------------------------------------------- aviso

    public function test_notification_type_is_wired_to_the_financial_director_by_default(): void
    {
        $type = EmailNotificationType::where('key', 'pdeads_renewal')->firstOrFail();
        $this->assertTrue($type->is_active);
        $this->assertTrue($type->setting->is_enabled);
        $this->assertSame('roles', $type->setting->recipient_type);
        $this->assertSame(['FinancialDirector'], $type->setting->recipient_roles);
    }

    public function test_command_alerts_once_per_person_and_course_date(): void
    {
        Notification::fake();
        $expired = $this->withCourse('2025-09-01');
        $soon = $this->withCourse('2025-11-20');
        $this->withCourse('2026-06-01'); // válido e fora da janela
        $this->withCourse(null);         // sem data: só na lista, nunca no aviso

        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();

        Notification::assertSentToTimes($this->director, PdeadsRenewalNotification::class, 1);
        Notification::assertSentTo($this->director, PdeadsRenewalNotification::class, function ($notification) use ($expired, $soon) {
            $data = $notification->logData();

            return array_column($data['expired'], 'user_id') === [$expired->id]
                && array_column($data['entering'], 'user_id') === [$soon->id]
                && $data['entering'][0]['expires_on'] === '20/11/2026'
                && $notification->logSubject() === 'Curso PDEADS: 1 curso expirado e 1 renovação a aproximar-se';
        });
        $this->assertSame('2026-09-01', $expired->fresh()->pdeads_expiry_notified_on->toDateString());
        $this->assertSame('2026-11-20', $soon->fresh()->pdeads_renewal_warned_expiry->toDateString());
        $this->assertNull($soon->fresh()->pdeads_expiry_notified_on);

        // Segunda corrida no mesmo dia e no dia seguinte: nada de novo.
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        Carbon::setTestNow(Carbon::parse('2026-11-09 09:00', 'Europe/Lisbon'));
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        Notification::assertSentToTimes($this->director, PdeadsRenewalNotification::class, 1);

        // O que estava a aproximar-se expira: segundo aviso, só com ele.
        Carbon::setTestNow(Carbon::parse('2026-11-20 09:00', 'Europe/Lisbon'));
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        Notification::assertSentToTimes($this->director, PdeadsRenewalNotification::class, 2);
        $this->assertSame('2026-11-20', $soon->fresh()->pdeads_expiry_notified_on->toDateString());
    }

    public function test_a_new_course_date_rearms_the_alerts(): void
    {
        Notification::fake();
        $person = $this->withCourse('2025-09-01');
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        Notification::assertSentToTimes($this->director, PdeadsRenewalNotification::class, 1);

        // Renovou a 01/11/2026: válido até 01/11/2027, fora de qualquer lista.
        $person->forceFill(['pdeads_course_on' => '2026-11-01'])->save();
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        Notification::assertSentToTimes($this->director, PdeadsRenewalNotification::class, 1);

        // Um ano depois entra na janela outra vez: o aviso volta a sair.
        Carbon::setTestNow(Carbon::parse('2027-10-01 09:00', 'Europe/Lisbon'));
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        Notification::assertSentToTimes($this->director, PdeadsRenewalNotification::class, 2);
        Notification::assertSentTo($this->director, PdeadsRenewalNotification::class, fn ($n) => array_column($n->logData()['entering'], 'user_id') === [$person->id]);
        $this->assertSame('2027-11-01', $person->fresh()->pdeads_renewal_warned_expiry->toDateString());
    }

    public function test_a_validity_change_rearms_the_alerts(): void
    {
        Notification::fake();
        // Curso a 01/12/2025: com 12 meses expira a 01/12/2026, dentro da janela.
        $person = $this->withCourse('2025-12-01');
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        Notification::assertSentToTimes($this->director, PdeadsRenewalNotification::class, 1);
        $this->assertSame('2026-12-01', $person->fresh()->pdeads_renewal_warned_expiry->toDateString());

        // Passa a 24 meses: a validade é agora 01/12/2027, fora da janela.
        GeneralSetting::setValue(PdeadsRenewal::VALIDITY_SETTING, '24');
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        Notification::assertSentToTimes($this->director, PdeadsRenewalNotification::class, 1);

        // Na janela da validade NOVA o aviso volta a sair.
        Carbon::setTestNow(Carbon::parse('2027-10-15 09:00', 'Europe/Lisbon'));
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        Notification::assertSentToTimes($this->director, PdeadsRenewalNotification::class, 2);
        $this->assertSame('2027-12-01', $person->fresh()->pdeads_renewal_warned_expiry->toDateString());
    }

    public function test_without_a_financial_director_nobody_is_marked_as_alerted(): void
    {
        Notification::fake();
        $this->director->removeRole('FinancialDirector');
        $person = $this->withCourse('2025-09-01');

        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();

        Notification::assertNothingSent();
        $this->assertNull($person->fresh()->pdeads_expiry_notified_on);
        $this->assertNull($person->fresh()->pdeads_renewal_warned_expiry);
    }

    public function test_mail_server_down_postpones_and_marks_nothing(): void
    {
        Notification::fake();
        $person = $this->withCourse('2025-09-01');
        MailCircuitBreaker::trip(new \RuntimeException('ligação recusada'));

        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();

        Notification::assertNothingSent();
        $this->assertNull($person->fresh()->pdeads_expiry_notified_on);
    }

    public function test_a_course_date_saved_during_the_run_is_not_marked_as_alerted(): void
    {
        $person = $this->withCourse('2025-09-01');

        // A data nova é gravada na ficha enquanto o aviso está a sair.
        $fake = new class extends NotificationFake {
            public ?\Closure $onSend = null;

            public function send($notifiables, $notification)
            {
                if ($this->onSend) {
                    ($this->onSend)();
                }
                parent::send($notifiables, $notification);
            }
        };
        $fake->onSend = fn () => User::whereKey($person->id)->update(['pdeads_course_on' => '2026-11-01']);
        Notification::swap($fake);

        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();

        Notification::assertSentToTimes($this->director, PdeadsRenewalNotification::class, 1);
        $fresh = $person->fresh();
        $this->assertSame('2026-11-01', $fresh->pdeads_course_on->toDateString());
        // A validade nova (01/11/2027) não ficou «já avisada».
        $this->assertNull($fresh->pdeads_expiry_notified_on);
        $this->assertNull($fresh->pdeads_renewal_warned_expiry);
    }

    public function test_disabled_in_email_settings_sends_nothing_and_keeps_the_alert_owed(): void
    {
        Notification::fake();
        $person = $this->withCourse('2025-09-01');
        $setting = EmailNotificationSetting::whereHas('notificationType', fn ($q) => $q->where('key', 'pdeads_renewal'))->firstOrFail();
        $setting->update(['is_enabled' => false]);

        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        Notification::assertNothingSent();
        $this->assertNull($person->fresh()->pdeads_expiry_notified_on);

        // Religado: o aviso em dívida sai.
        $setting->update(['is_enabled' => true]);
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        Notification::assertSentToTimes($this->director, PdeadsRenewalNotification::class, 1);
    }

    public function test_archived_people_are_never_alerted_and_nothing_is_sent_without_news(): void
    {
        Notification::fake();
        $archived = $this->withCourse('2025-09-01', 'Inactive');

        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();

        Notification::assertNothingSent();
        $this->assertNull($archived->fresh()->pdeads_expiry_notified_on);
    }

    public function test_the_command_runs_daily_at_eight_lisbon_time(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'pdeads:renewal-alerts'));

        $this->assertCount(1, $events);
        $this->assertSame('0 8 * * *', $events->first()->expression);
        $this->assertSame('Europe/Lisbon', $events->first()->timezone);
    }

    public function test_the_email_renders_both_lists(): void
    {
        $html = view('emails.notifications.pdeads-renewal', ['data' => [
            'expired' => [['name' => 'Ana Expirada', 'role' => 'Consultor', 'course_on' => '01/09/2025', 'expires_on' => '01/09/2026']],
            'entering' => [['name' => 'Rui Próximo', 'role' => null, 'course_on' => '20/11/2025', 'expires_on' => '20/11/2026']],
            'validity_months' => 12,
            'warning_days' => 60,
            'url' => 'https://example.test/financeira/pdeads-elegiveis#renovacao',
        ]])->render();

        $this->assertStringContainsString('Ana Expirada', $html);
        $this->assertStringContainsString('expirou a 01/09/2026', $html);
        $this->assertStringContainsString('Rui Próximo', $html);
        $this->assertStringContainsString('Expira nos próximos 60 dias', $html);
        $this->assertStringContainsString('#renovacao', $html);
    }

    // ------------------------------------------- LF-100704: envios parciais --

    /** Um fake cujo envio rebenta para as pessoas de $failing (o transporte do email). */
    private function failingFor(array &$failing): NotificationFake
    {
        $fake = new class extends NotificationFake {
            public array $failing = [];

            public function send($notifiables, $notification)
            {
                foreach (collect($notifiables instanceof \Illuminate\Support\Collection ? $notifiables : [$notifiables]) as $n) {
                    if ($n instanceof User && in_array($n->id, $this->failing, true)) {
                        throw new \RuntimeException('550 caixa cheia');
                    }
                    // Destinatária por endereço (Definições de Email → emails).
                    if ($n instanceof \Illuminate\Notifications\AnonymousNotifiable
                        && in_array(mb_strtolower((string) ($n->routes['mail'] ?? '')), $this->failing, true)) {
                        throw new \RuntimeException('550 caixa cheia');
                    }
                }
                parent::send($notifiables, $notification);
            }
        };
        $fake->failing = &$failing;
        Notification::swap($fake);

        return $fake;
    }

    public function test_a_partial_send_retries_only_the_recipient_that_failed(): void
    {
        $second = $this->person('FinancialDirector');
        $failing = [$second->id];
        $fake = $this->failingFor($failing);
        $person = $this->withCourse('2025-09-01');

        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();

        // A primeira recebeu; o registo avança; a segunda fica a dever.
        $fake->assertSentToTimes($this->director, PdeadsRenewalNotification::class, 1);
        $fake->assertNotSentTo($second, PdeadsRenewalNotification::class);
        $this->assertSame('2026-09-01', $person->fresh()->pdeads_expiry_notified_on->toDateString());

        // Dia seguinte, a caixa ainda cheia: só a segunda é tentada, a primeira nunca repete.
        Carbon::setTestNow(Carbon::parse('2026-11-09 09:00', 'Europe/Lisbon'));
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        $fake->assertSentToTimes($this->director, PdeadsRenewalNotification::class, 1);

        // Caixa arranjada: a segunda recebe o aviso que lhe faltava, com a mesma pessoa.
        $failing = [];
        Carbon::setTestNow(Carbon::parse('2026-11-10 09:00', 'Europe/Lisbon'));
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        $fake->assertSentToTimes($second, PdeadsRenewalNotification::class, 1);
        $fake->assertSentTo($second, PdeadsRenewalNotification::class, fn ($n) => array_column($n->logData()['expired'], 'user_id') === [$person->id]);
        $fake->assertSentToTimes($this->director, PdeadsRenewalNotification::class, 1);

        // Entregue: nada fica pendente e nada volta a sair.
        $this->assertSame([], GeneralSetting::getValue('pdeads_renewal_retry', []));
        Carbon::setTestNow(Carbon::parse('2026-11-11 09:00', 'Europe/Lisbon'));
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        $fake->assertSentToTimes($second, PdeadsRenewalNotification::class, 1);
    }

    public function test_when_nobody_gets_it_everyone_is_retried_as_before(): void
    {
        $second = $this->person('FinancialDirector');
        $failing = [$this->director->id, $second->id];
        $fake = $this->failingFor($failing);
        $person = $this->withCourse('2025-09-01');

        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        $this->assertNull($person->fresh()->pdeads_expiry_notified_on);
        $this->assertSame([], GeneralSetting::getValue('pdeads_renewal_retry', []));

        $failing = [];
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        $fake->assertSentToTimes($this->director, PdeadsRenewalNotification::class, 1);
        $fake->assertSentToTimes($second, PdeadsRenewalNotification::class, 1);
        $this->assertSame('2026-09-01', $person->fresh()->pdeads_expiry_notified_on->toDateString());
    }

    public function test_the_retry_is_dropped_after_seven_days(): void
    {
        $second = $this->person('FinancialDirector');
        $failing = [$second->id];
        $fake = $this->failingFor($failing);
        $this->withCourse('2025-09-01');

        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        $this->assertNotSame([], GeneralSetting::getValue('pdeads_renewal_retry', []));

        $failing = [];
        Carbon::setTestNow(Carbon::parse('2026-11-16 09:00', 'Europe/Lisbon'));
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();

        $fake->assertNotSentTo($second, PdeadsRenewalNotification::class);
        $this->assertSame([], GeneralSetting::getValue('pdeads_renewal_retry', []));
    }

    public function test_a_recipient_removed_from_email_settings_is_not_retried(): void
    {
        $second = $this->person('FinancialDirector');
        $failing = [$second->id];
        $fake = $this->failingFor($failing);
        $this->withCourse('2025-09-01');
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();

        $failing = [];
        $second->removeRole('FinancialDirector');
        Carbon::setTestNow(Carbon::parse('2026-11-09 09:00', 'Europe/Lisbon'));
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();

        $fake->assertNotSentTo($second, PdeadsRenewalNotification::class);
        $fake->assertSentToTimes($this->director, PdeadsRenewalNotification::class, 1);
        $this->assertSame([], GeneralSetting::getValue('pdeads_renewal_retry', []));
    }

    public function test_a_renewed_course_drops_the_person_from_the_retry(): void
    {
        $second = $this->person('FinancialDirector');
        $failing = [$second->id];
        $fake = $this->failingFor($failing);
        $person = $this->withCourse('2025-09-01');
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();

        // Renovou entretanto: a validade avisada já não é a dele; nada a repetir.
        $failing = [];
        $person->forceFill(['pdeads_course_on' => '2026-11-01'])->save();
        Carbon::setTestNow(Carbon::parse('2026-11-09 09:00', 'Europe/Lisbon'));
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();

        $fake->assertNotSentTo($second, PdeadsRenewalNotification::class);
        $this->assertSame([], GeneralSetting::getValue('pdeads_renewal_retry', []));
    }

    // ------------------------- LF-100704: revisões t3y/t3z do #1139 (LOWs) --

    private function at(string $day): void
    {
        Carbon::setTestNow(Carbon::parse("{$day} 09:00", 'Europe/Lisbon'));
    }

    public function test_the_retry_still_runs_on_day_six_and_stops_on_day_seven(): void
    {
        $second = $this->person('FinancialDirector');
        $failing = [$second->id];
        $fake = $this->failingFor($failing);
        $this->withCourse('2025-09-01');
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful(); // dia 0: 08/11

        // Dia 6 (14/11): caixa arranjada, ainda dentro da janela — recebe.
        $failing = [];
        $this->at('2026-11-14');
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        $fake->assertSentToTimes($second, PdeadsRenewalNotification::class, 1);
    }

    public function test_the_retry_is_dropped_on_day_seven_exactly(): void
    {
        $second = $this->person('FinancialDirector');
        $failing = [$second->id];
        $fake = $this->failingFor($failing);
        $this->withCourse('2025-09-01');
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful(); // dia 0: 08/11

        // Dia 7 (15/11): a repetição já caiu, mesmo com a caixa arranjada.
        $failing = [];
        $this->at('2026-11-15');
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        $fake->assertNotSentTo($second, PdeadsRenewalNotification::class);
        $this->assertSame([], GeneralSetting::getValue('pdeads_renewal_retry', []));
    }

    public function test_a_corrected_validity_still_in_the_window_is_not_sent_twice(): void
    {
        $second = $this->person('FinancialDirector');
        $failing = [$second->id];
        $fake = $this->failingFor($failing);
        $person = $this->withCourse('2025-09-01');
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();

        // Data do curso corrigida (01/09 → 03/09): continua expirado, com outra validade.
        // O aviso normal volta a armar-se e chega às duas; a repetição antiga não junta outro.
        $failing = [];
        $person->forceFill(['pdeads_course_on' => '2025-09-03'])->save();
        $this->at('2026-11-09');
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();

        $fake->assertSentToTimes($second, PdeadsRenewalNotification::class, 1);
        $fake->assertSentTo($second, PdeadsRenewalNotification::class, fn ($n) => array_column($n->logData()['expired'], 'expires_on') === ['03/09/2026']);
        $fake->assertSentToTimes($this->director, PdeadsRenewalNotification::class, 2);
        $this->assertSame([], GeneralSetting::getValue('pdeads_renewal_retry', []));
    }

    public function test_a_partial_retry_never_resends_to_who_already_got_it(): void
    {
        $b = $this->person('FinancialDirector');
        $c = $this->person('FinancialDirector');
        $failing = [$b->id, $c->id];
        $fake = $this->failingFor($failing);
        $this->withCourse('2025-09-01');
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful(); // A recebe; B e C falham

        $failing = [$c->id];
        $this->at('2026-11-09');
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful(); // B recebe; C falha
        $this->at('2026-11-10');
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful(); // só C é tentada
        $fake->assertSentToTimes($b, PdeadsRenewalNotification::class, 1);

        $failing = [];
        $this->at('2026-11-11');
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        $fake->assertSentToTimes($c, PdeadsRenewalNotification::class, 1);
        $fake->assertSentToTimes($b, PdeadsRenewalNotification::class, 1);
        $fake->assertSentToTimes($this->director, PdeadsRenewalNotification::class, 1);
        $this->assertSame([], GeneralSetting::getValue('pdeads_renewal_retry', []));
    }

    public function test_a_dry_run_with_an_expired_retry_changes_nothing(): void
    {
        $second = $this->person('FinancialDirector');
        $failing = [$second->id];
        $this->failingFor($failing);
        $this->withCourse('2025-09-01');
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        $before = GeneralSetting::where('key', 'pdeads_renewal_retry')->value('value');
        $this->assertNotSame('[]', $before);

        $this->at('2026-11-20');
        $this->artisan('pdeads:renewal-alerts', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame($before, GeneralSetting::where('key', 'pdeads_renewal_retry')->value('value'));
    }

    public function test_an_address_recipient_is_stored_as_a_hash_not_the_email(): void
    {
        $setting = EmailNotificationSetting::whereHas('notificationType', fn ($q) => $q->where('key', 'pdeads_renewal'))->firstOrFail();
        $setting->forceFill(['recipient_type' => 'emails', 'recipient_emails' => ['ok@example.test', 'Falha.Caixa@Example.test']])->save();
        $failing = ['falha.caixa@example.test'];
        $fake = $this->failingFor($failing);
        $this->withCourse('2025-09-01');

        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();

        $raw = (string) GeneralSetting::where('key', 'pdeads_renewal_retry')->value('value');
        $this->assertStringContainsString('mailh:', $raw);
        $this->assertStringNotContainsString('@', $raw);
        $this->assertStringNotContainsStringIgnoringCase('falha.caixa', $raw);

        // A repetição continua a encontrar a destinatária pelo hash.
        $failing = [];
        $this->at('2026-11-09');
        $this->artisan('pdeads:renewal-alerts')->assertSuccessful();
        $fake->assertSentOnDemand(PdeadsRenewalNotification::class, fn ($n, $channels, $notifiable) => ($notifiable->routes['mail'] ?? null) === 'Falha.Caixa@Example.test');
        $this->assertSame([], GeneralSetting::getValue('pdeads_renewal_retry', []));
    }
}
