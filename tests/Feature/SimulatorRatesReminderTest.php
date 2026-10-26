<?php

namespace Tests\Feature;

use App\Console\Commands\SendSimulatorRatesReminder;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\GeneralSetting;
use App\Models\ReminderLog;
use App\Models\User;
use App\Notifications\SimulatorRatesMonthlyReminderNotification;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * LF-1409 — lembrete mensal para atualizar a Euribor, a TAEG e o Imposto do
 * Selo. Fixa: a entrada no agendador (dia 1, 08:30 de Lisboa), o tipo nas
 * Definições de Email (CEO + Direção Financeira por defeito, migração e seeder
 * iguais), que o envio obedece ao interruptor e aos destinatários da página, e
 * que o email compila com os valores atuais — com os links só para quem abre
 * as páginas (CEO/SuperAdmin).
 */
class SimulatorRatesReminderTest extends TestCase
{
    use RefreshDatabase;

    private const TYPE = 'simulator_rates_monthly_reminder';

    private User $ceo;

    private User $financial;

    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);

        $this->ceo = User::factory()->create()->assignRole('CEO');
        $this->financial = User::factory()->create()->assignRole('FinancialDirector');
        $this->consultant = User::factory()->create()->assignRole('Consultant');
    }

    public function test_it_is_scheduled_on_the_first_of_the_month_at_0830_lisbon(): void
    {
        $event = $this->scheduledEvent('reminders:simulator-rates');

        $this->assertSame('30 8 1 * *', $event->expression);
        $this->assertSame('Europe/Lisbon', $event->timezone);
        $this->assertTrue($event->onOneServer);
        $this->assertTrue($event->withoutOverlapping);

        // 1 de novembro, 08:30 em Lisboa (= 08:30 UTC, já sem hora de verão).
        Carbon::setTestNow(Carbon::parse('2026-11-01 08:30:00', 'Europe/Lisbon'));
        $this->assertTrue($event->isDue($this->app));

        Carbon::setTestNow(Carbon::parse('2026-11-02 08:30:00', 'Europe/Lisbon'));
        $this->assertFalse($event->isDue($this->app));

        Carbon::setTestNow();
    }

    public function test_the_slot_does_not_collide_with_another_scheduled_entry(): void
    {
        $same = array_filter(
            $this->scheduledEvents(),
            fn (Event $event) => $event->expression === '30 8 1 * *' || $event->expression === '30 8 * * *',
        );

        $this->assertCount(1, $same);
    }

    public function test_the_type_ships_enabled_for_ceo_and_financial_director(): void
    {
        $setting = $this->setting();

        $this->assertSame('reminders', $setting->notificationType->category);
        $this->assertTrue($setting->is_enabled);
        $this->assertSame('roles', $setting->recipient_type);
        $this->assertSame(['CEO', 'FinancialDirector'], $setting->recipient_roles);
    }

    public function test_the_seeder_ships_the_same_default_as_the_migration(): void
    {
        $type = EmailNotificationType::where('key', self::TYPE)->firstOrFail();
        EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
        $type->delete();

        $this->seed(EmailNotificationTypesSeeder::class);

        $setting = $this->setting();
        $this->assertTrue($setting->is_enabled);
        $this->assertSame('roles', $setting->recipient_type);
        $this->assertSame(['CEO', 'FinancialDirector'], $setting->recipient_roles);
    }

    public function test_the_command_reminds_the_ceo_and_the_financial_director_with_the_current_values(): void
    {
        Notification::fake();
        GeneralSetting::setValue('vh_default_euribor', '2.05');

        $this->artisan('reminders:simulator-rates')->assertSuccessful();

        Notification::assertSentTo(
            [$this->ceo, $this->financial],
            SimulatorRatesMonthlyReminderNotification::class,
            function (SimulatorRatesMonthlyReminderNotification $notification, array $channels) {
                $data = $notification->logData();

                return in_array('mail', $channels, true)
                    && in_array('database', $channels, true)
                    && $data['euribor'] === "2,05\u{00A0}%"
                    && $data['selo_aquisicao'] === "0,8\u{00A0}%"
                    && $data['selo_credito_ate_5_anos'] === "0,5\u{00A0}%"
                    && $data['selo_credito_5_ou_mais_anos'] === "0,6\u{00A0}%";
            }
        );
        Notification::assertNotSentTo($this->consultant, SimulatorRatesMonthlyReminderNotification::class);
    }

    public function test_switched_off_in_the_page_nothing_is_sent(): void
    {
        Notification::fake();
        $this->setting()->update(['is_enabled' => false]);

        $this->artisan('reminders:simulator-rates')->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_the_recipients_chosen_in_the_page_are_the_ones_reminded(): void
    {
        Notification::fake();
        $this->setting()->update([
            'recipient_type' => 'mixed',
            'recipient_roles' => ['FinancialDirector'],
            'recipient_emails' => ['taxas@example.test'],
        ]);

        $this->artisan('reminders:simulator-rates')->assertSuccessful();

        Notification::assertSentTo($this->financial, SimulatorRatesMonthlyReminderNotification::class);
        Notification::assertNotSentTo($this->ceo, SimulatorRatesMonthlyReminderNotification::class);
        Notification::assertSentOnDemand(
            SimulatorRatesMonthlyReminderNotification::class,
            fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'taxas@example.test',
        );
    }

    public function test_without_any_recipient_the_command_fails_loudly(): void
    {
        Notification::fake();
        $this->setting()->update(['recipient_roles' => ['MarketingDirector']]);

        $this->artisan('reminders:simulator-rates')->assertFailed();

        Notification::assertNothingSent();
    }

    public function test_the_email_renders_with_links_only_for_who_can_open_the_pages(): void
    {
        $data = SendSimulatorRatesReminder::currentValues();

        $forCeo = (string) (new SimulatorRatesMonthlyReminderNotification($data))->toMail($this->ceo)->render();
        $this->assertStringContainsString(route('admin.general-settings.index'), $forCeo);
        $this->assertStringContainsString(route('admin.credit-simulator-settings.index'), $forCeo);
        $this->assertStringContainsString("2,217\u{00A0}%", $forCeo);
        $this->assertStringContainsString("0,8\u{00A0}%", $forCeo);

        $forFinancial = (string) (new SimulatorRatesMonthlyReminderNotification($data))->toMail($this->financial)->render();
        $this->assertStringNotContainsString(route('admin.general-settings.index'), $forFinancial);
        $this->assertStringNotContainsString(route('admin.credit-simulator-settings.index'), $forFinancial);
        $this->assertStringContainsString('comunique-o ao CEO', $forFinancial);
        $this->assertStringContainsString("0,6\u{00A0}%", $forFinancial);
    }

    public function test_the_email_names_the_pages_as_the_menu_does_and_whose_euribor_it_is(): void
    {
        $data = SendSimulatorRatesReminder::currentValues();

        foreach ([$this->ceo, $this->financial] as $user) {
            $html = (string) (new SimulatorRatesMonthlyReminderNotification($data))->toMail($user)->render();

            $this->assertStringContainsString('Configurações Gerais — simulador Vida Habitação', $html);
            $this->assertStringContainsString('Simulador de Crédito — Valores', $html);
            $this->assertStringNotContainsString('Definições Gerais', $html);
            $this->assertStringNotContainsString('Definições do Simulador', $html);
        }

        $description = EmailNotificationType::where('key', self::TYPE)->value('description');
        $this->assertStringContainsString('Vida Habitação (Configurações Gerais)', $description);
        $this->assertStringContainsString('(Simulador de Crédito — Valores)', $description);
    }

    public function test_the_settings_test_email_shows_the_values_in_force(): void
    {
        GeneralSetting::setValue('vh_default_euribor', '2.05');

        // The exact data EmailSettingsController::sendTest() hands the view.
        $html = view('emails.notifications.simulator-rates-monthly-reminder', [
            'data' => [
                'test' => true,
                'message' => 'Este é um email de teste para verificar a configuração.',
                'notification_type' => 'Lembrete Mensal — Euribor, TAEG e Imposto do Selo',
            ],
            'relatedModel' => null,
            'notifiable' => $this->ceo->email,
        ])->render();

        $this->assertStringNotContainsString('não definido', $html);
        $this->assertStringContainsString("Euribor padrão:</strong> 2,05\u{00A0}%", $html);
        $this->assertStringContainsString("verba 1.1):</strong> 0,8\u{00A0}%", $html);
    }

    public function test_the_email_shows_the_credit_simulator_rates_from_config_and_who_changes_them(): void
    {
        config(['credit_simulator.rates' => [
            'euribor_6m' => 2.123,
            'euribor_12m' => 2.456,
            'spread' => 0.85,
            'mista_tan_fixa' => 3.05,
            'mista_anos_fixos' => 3,
            'fixa_tan' => 3.4,
        ]]);
        $data = SendSimulatorRatesReminder::currentValues();

        foreach ([$this->ceo, $this->financial] as $user) {
            $html = (string) (new SimulatorRatesMonthlyReminderNotification($data))->toMail($user)->render();

            $this->assertStringContainsString("Euribor 6 meses:</strong> 2,123\u{00A0}%", $html);
            $this->assertStringContainsString("Euribor 12 meses:</strong> 2,456\u{00A0}%", $html);
            $this->assertStringContainsString("Spread:</strong> 0,85\u{00A0}%", $html);
            $this->assertStringContainsString("TAN fixa:</strong> 3,4\u{00A0}%", $html);
            $this->assertStringContainsString("período fixo de 3 anos):</strong> 3,05\u{00A0}%", $html);
            $this->assertStringContainsString('são alterados pela equipa técnica no servidor', $html);
            // Nada da configuração do servidor além das próprias taxas.
            $this->assertStringNotContainsString('CREDIT_SIM', $html);
        }
    }

    public function test_running_twice_in_the_same_month_sends_one_reminder(): void
    {
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2026-11-01 08:30:00', 'Europe/Lisbon'));

        $this->artisan('reminders:simulator-rates')->assertSuccessful();
        $this->artisan('reminders:simulator-rates')->assertSuccessful();

        Notification::assertSentToTimes($this->ceo, SimulatorRatesMonthlyReminderNotification::class, 1);
        Notification::assertSentToTimes($this->financial, SimulatorRatesMonthlyReminderNotification::class, 1);
        $this->assertSame(1, ReminderLog::where('reminder_type', SendSimulatorRatesReminder::LEDGER_TYPE)->count());

        // O mês seguinte volta a lembrar.
        Carbon::setTestNow(Carbon::parse('2026-12-01 08:30:00', 'Europe/Lisbon'));
        $this->artisan('reminders:simulator-rates')->assertSuccessful();
        Notification::assertSentToTimes($this->ceo, SimulatorRatesMonthlyReminderNotification::class, 2);

        Carbon::setTestNow();
    }

    public function test_a_failed_send_does_not_use_up_the_month(): void
    {
        Notification::fake();
        $this->setting()->update(['recipient_roles' => ['MarketingDirector']]);
        $this->artisan('reminders:simulator-rates')->assertFailed();
        $this->assertSame(0, ReminderLog::where('reminder_type', SendSimulatorRatesReminder::LEDGER_TYPE)->count());

        $this->setting()->update(['recipient_roles' => ['CEO']]);
        $this->artisan('reminders:simulator-rates')->assertSuccessful();

        Notification::assertSentToTimes($this->ceo, SimulatorRatesMonthlyReminderNotification::class, 1);
    }

    public function test_switched_off_does_not_use_up_the_month(): void
    {
        Notification::fake();
        $this->setting()->update(['is_enabled' => false]);
        $this->artisan('reminders:simulator-rates')->assertSuccessful();

        $this->setting()->update(['is_enabled' => true]);
        $this->artisan('reminders:simulator-rates')->assertSuccessful();

        Notification::assertSentToTimes($this->ceo, SimulatorRatesMonthlyReminderNotification::class, 1);
    }

    private function setting(): EmailNotificationSetting
    {
        return EmailNotificationType::where('key', self::TYPE)->firstOrFail()->setting()->firstOrFail();
    }

    private function scheduledEvent(string $command): Event
    {
        $matches = array_values(array_filter(
            $this->scheduledEvents(),
            fn (Event $event) => str_contains((string) $event->command, $command),
        ));
        $this->assertCount(1, $matches, "Esperava exatamente uma entrada {$command} no agendador.");

        return $matches[0];
    }

    /** @return list<Event> */
    private function scheduledEvents(): array
    {
        // Carrega routes/console.php, onde vivem as entradas do agendador.
        $this->app->make(Kernel::class)->bootstrap();

        return $this->app->make(Schedule::class)->events();
    }
}
