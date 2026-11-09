<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\ReminderLog;
use App\Models\User;
use App\Notifications\ClientBirthdayUpcomingNotification;
use App\Services\Reminders\BirthdayReminderService;
use App\Support\MailCircuitBreaker;
use App\Support\MailGuardStore;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

/**
 * LF-1635 — o lembrete de aniversário corre com o disjuntor do email armado
 * (GlitchTip 835: às 07:15 a corrida falhou os três do dia, um ERROR por
 * lembrete, e nenhuma outra corrida os voltava a tentar). O sininho sai à hora
 * do costume; o email fica em dívida numa linha sem sent_at, e sai uma vez só
 * quando o servidor voltar.
 */
class BirthdayReminderMailBreakerTest extends TestCase
{
    use RefreshDatabase;

    private BirthdayBreakerTransport $transport;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $type = EmailNotificationType::updateOrCreate(['key' => 'client_birthday_upcoming'], [
            'name' => 'Aniversário de cliente', 'description' => 'teste', 'category' => 'policies', 'is_active' => true,
        ]);
        EmailNotificationSetting::updateOrCreate(['email_notification_type_id' => $type->id], [
            'is_enabled' => true, 'recipient_type' => 'user_related', 'recipient_roles' => [],
            'recipient_emails' => [], 'user_related_field' => 'email',
            'include_supervisor' => false, 'include_assigned' => false,
        ]);

        $this->transport = new BirthdayBreakerTransport();
        $transport = $this->transport;
        Mail::extend('lf_birthday_breaker', fn () => $transport);
        config([
            'mail.mailers.lf_birthday_breaker' => ['transport' => 'lf_birthday_breaker'],
            'mail.default' => 'lf_birthday_breaker',
        ]);
        Mail::forgetMailers();
        MailCircuitBreaker::recovered();
        MailCircuitBreaker::releaseProbe();

        $this->owner = User::factory()->create();
    }

    protected function tearDown(): void
    {
        MailCircuitBreaker::recovered();
        MailCircuitBreaker::releaseProbe();
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param list<string> $nifs one due client per NIF, all of $this->owner */
    private function due(array $nifs): void
    {
        $ownerId = $this->owner->id;
        $this->app->instance(BirthdayReminderService::class, new class($nifs, $ownerId) extends BirthdayReminderService {
            public function __construct(private array $nifs, private int $ownerId)
            {
            }

            public function dueOn(Carbon $date, ?array $offsets = null): Collection
            {
                return collect($this->nifs)->map(fn (string $nif) => [
                    'owner_user_id' => $this->ownerId,
                    'owner_name' => 'Consultor',
                    'name' => 'Cliente ' . $nif,
                    'nif' => $nif,
                    'client_key' => $nif,
                    'birth_date' => '1980-11-06',
                    'occurrence_date' => $date->toDateString(),
                    'offset_days' => 0,
                    'policies' => [],
                ]);
            }
        });
    }

    private function bells(): int
    {
        return $this->owner->notifications()->where('type', ClientBirthdayUpcomingNotification::class)->count();
    }

    private function armAuthBreaker(): void
    {
        MailCircuitBreaker::tripAuth(new TransportException('535 Incorrect authentication data', 535));
    }

    public function test_an_armed_breaker_keeps_the_bell_owes_the_email_and_logs_no_error(): void
    {
        $this->due(['111111111', '222222222']);
        $this->armAuthBreaker();
        Log::spy();

        Artisan::call('reminders:send-birthdays', ['--date' => '2026-11-06']);

        $this->assertSame(0, $this->transport->calls, 'com o disjuntor armado não se tenta ligar');
        $this->assertSame(2, $this->bells(), 'o sininho sai à hora do costume');
        $this->assertSame(2, ReminderLog::whereNull('sent_at')->count(), 'o email fica em dívida');
        $this->assertStringContainsString('2 email(s) adiado(s): ' . MailCircuitBreaker::REASON_AUTH, Artisan::output());
        Log::shouldNotHaveReceived('error');
    }

    public function test_the_next_run_sends_only_the_email_once_the_server_is_back(): void
    {
        $this->due(['111111111', '222222222']);
        $this->armAuthBreaker();
        Artisan::call('reminders:send-birthdays', ['--date' => '2026-11-06']);

        // Ainda armado: nenhum sininho repetido, nenhuma tentativa.
        Artisan::call('reminders:send-birthdays', ['--date' => '2026-11-06']);
        $this->assertSame(2, $this->bells());
        $this->assertSame(0, $this->transport->calls);

        MailCircuitBreaker::recovered();
        Artisan::call('reminders:send-birthdays', ['--date' => '2026-11-06']);

        $this->assertSame(2, $this->transport->delivered, 'os dois emails em dívida saem');
        $this->assertSame(2, $this->bells(), 'sem sininho repetido');
        $this->assertSame(0, ReminderLog::whereNull('sent_at')->count());

        // Já enviado: a corrida seguinte não repete.
        Artisan::call('reminders:send-birthdays', ['--date' => '2026-11-06']);
        $this->assertSame(2, $this->transport->delivered);
        $this->assertSame(2, $this->bells());
    }

    public function test_a_refused_login_during_the_run_stops_the_attempts_and_the_retry_repeats_no_bell(): void
    {
        $this->due(['111111111', '222222222', '333333333']);
        $this->transport->mode = 'auth_refused';
        Log::spy();

        Artisan::call('reminders:send-birthdays', ['--date' => '2026-11-06']);

        $this->assertSame(1, $this->transport->calls, 'só o primeiro tenta o login');
        $this->assertTrue(MailCircuitBreaker::isDown());
        $this->assertSame(3, $this->bells());
        Log::shouldHaveReceived('error')->once();

        $this->transport->mode = 'ok';
        MailCircuitBreaker::recovered();
        Artisan::call('reminders:send-birthdays', ['--date' => '2026-11-06']);

        $this->assertSame(3, $this->transport->delivered);
        $this->assertSame(3, $this->bells());
        $this->assertSame(3, ReminderLog::whereNotNull('sent_at')->count());
    }

    public function test_a_refused_message_is_not_retried_every_hour(): void
    {
        $this->due(['111111111']);
        $this->transport->mode = 'recipient_refused';
        Log::spy();

        Artisan::call('reminders:send-birthdays', ['--date' => '2026-11-06']);
        $this->transport->mode = 'ok';
        Artisan::call('reminders:send-birthdays', ['--date' => '2026-11-06']);

        $this->assertSame(1, $this->transport->calls, 'uma recusa da mensagem não se repete de hora a hora');
        $this->assertSame(1, $this->bells());
        $this->assertFalse(MailCircuitBreaker::isDown());
        Log::shouldHaveReceived('error')->once();
    }

    public function test_a_full_or_busy_login_guard_owes_the_email_instead_of_giving_up(): void
    {
        // MailLoginsExhausted: the guard filled up (or stayed busy) between
        // shouldPostpone() and the send. The server was never asked.
        $this->due(['111111111']);
        $this->transport->mode = 'logins_exhausted';
        Log::spy();

        Artisan::call('reminders:send-birthdays', ['--date' => '2026-11-06']);

        $this->assertSame(1, $this->bells());
        $this->assertSame(1, ReminderLog::whereNull('sent_at')->count(), 'o email fica em dívida, não é dado por enviado');
        Log::shouldNotHaveReceived('error');

        $this->transport->mode = 'ok';
        Artisan::call('reminders:send-birthdays', ['--date' => '2026-11-06']);

        $this->assertSame(1, $this->transport->delivered, 'o email sai na corrida seguinte');
        $this->assertSame(1, $this->bells(), 'sem sininho repetido');
    }

    public function test_an_unexpected_error_gives_up_once_instead_of_repeating_the_bell_every_hour(): void
    {
        $this->due(['111111111']);
        $this->transport->mode = 'unexpected';
        Log::spy();

        for ($run = 0; $run < 3; $run++) {
            Artisan::call('reminders:send-birthdays', ['--date' => '2026-11-06']);
        }

        $this->assertSame(1, $this->transport->calls, 'só a primeira corrida tenta');
        $this->assertSame(1, $this->bells(), 'um sininho, não um por hora');
        $this->assertSame(1, ReminderLog::whereNotNull('sent_at')->count());
        Log::shouldHaveReceived('error')->once();
    }

    public function test_a_healthy_run_sends_bell_and_email_once(): void
    {
        $this->due(['111111111']);

        Artisan::call('reminders:send-birthdays', ['--date' => '2026-11-06']);
        Artisan::call('reminders:send-birthdays', ['--date' => '2026-11-06']);

        $this->assertSame(1, $this->transport->delivered);
        $this->assertSame(1, $this->bells());
        $this->assertSame(1, ReminderLog::whereNotNull('sent_at')->count());
    }

    public function test_the_schedule_retries_during_the_day_and_not_at_night(): void
    {
        $event = collect($this->app->make(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'reminders:send-birthdays'));
        $this->assertNotNull($event);
        $this->assertSame('Europe/Lisbon', $event->timezone);

        $dueAt = function (string $time) use ($event): bool {
            Carbon::setTestNow(Carbon::parse("2026-11-06 {$time}", 'Europe/Lisbon'));

            return $event->isDue($this->app);
        };

        $this->assertTrue($dueAt('07:15'), '07:15, a corrida de sempre');
        $this->assertTrue($dueAt('12:15'), 'corrida de recuperação');
        $this->assertTrue($dueAt('20:15'), 'a última do dia');
        $this->assertFalse($dueAt('06:15'), 'não antes das 07:15');
        $this->assertFalse($dueAt('21:15'), 'não à noite');
        $this->assertFalse($dueAt('12:00'), 'só ao minuto 15');
    }
}

class BirthdayBreakerTransport extends AbstractTransport
{
    public string $mode = 'ok';

    public int $calls = 0;

    public int $delivered = 0;

    public function __construct()
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $this->calls++;

        if ($this->mode === 'auth_refused') {
            throw new TransportException('Failed to authenticate on SMTP server: 535 Incorrect authentication data', 535);
        }

        if ($this->mode === 'logins_exhausted') {
            throw new \App\Mail\Transport\MailLoginsExhausted(null, true);
        }

        if ($this->mode === 'unexpected') {
            throw new \RuntimeException('Unexpected failure while building the email');
        }

        if ($this->mode === 'recipient_refused') {
            throw new \Symfony\Component\Mailer\Exception\UnexpectedResponseException('Expected response code "250/251/252" but got code "550", with message "550 No such user".', 550);
        }

        $this->delivered++;
    }

    public function __toString(): string
    {
        return 'lf-birthday-breaker://';
    }
}
