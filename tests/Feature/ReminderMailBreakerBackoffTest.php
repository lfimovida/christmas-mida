<?php

namespace Tests\Feature;

use App\Models\RealEstateReminderLog;
use App\Support\MailCircuitBreaker;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-100506 — o lembrete ao proprietário (cron a cada minuto) com o servidor
 * de email em baixo: uma tentativa arma o disjuntor, os restantes processos
 * ficam para a próxima corrida sem tentar, e nada fica registado como enviado
 * (a corrida seguinte, já com o servidor de volta, envia-os).
 */
class ReminderMailBreakerBackoffTest extends TestCase
{
    use RefreshDatabase;
    use MakesRealEstateProcesses;

    private BreakerTestTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();

        $this->transport = new BreakerTestTransport();
        $transport = $this->transport;
        Mail::extend('lf_breaker_test', fn () => $transport);
        config([
            'mail.mailers.lf_breaker_test' => ['transport' => 'lf_breaker_test'],
            'mail.default' => 'lf_breaker_test',
        ]);
        Mail::forgetMailers();
        \App\Support\MailGuardStore::cache()->forget(MailCircuitBreaker::DOWN_KEY);
    }

    public function test_mail_down_postpones_the_remaining_reminders_to_the_next_run(): void
    {
        $consultant = $this->userWithRole('Consultant', $this->userWithRole('TeamDirector'));
        $a = $this->makeProcess($consultant, ['stage' => 'Angariação do Imóvel']);
        $this->sendPendingRgpd($a);
        $b = $this->makeProcess($consultant, ['stage' => 'Angariação do Imóvel', 'owner_email' => 'outro.dono@example.test']);
        $this->sendPendingRgpd($b);

        Carbon::setTestNow(Carbon::parse('2026-09-09 15:00', 'Europe/Lisbon')->utc());

        $this->transport->mode = 'connect_fail';
        Artisan::call('reminders:real-estate-owner');

        $this->assertSame(1, $this->transport->calls, 'só o primeiro lembrete tentou ligar');
        // O segundo nem chegou ao envio: adiado pelo comando (uma linha), sem
        // registo criado e apagado nem uma falha por processo.
        $this->assertStringContainsString('1 lembrete(s) adiado(s): ' . MailCircuitBreaker::REASON, Artisan::output());
        $this->assertTrue(MailCircuitBreaker::isDown());
        $this->assertSame(0, RealEstateReminderLog::count());
        $this->assertNull($a->fresh()->last_reminder_sent_on);
        $this->assertNull($b->fresh()->last_reminder_sent_on);

        // Corrida do minuto seguinte, ainda dentro dos 60 s: nenhuma tentativa.
        Carbon::setTestNow(now()->addSeconds(50));
        Artisan::call('reminders:real-estate-owner');
        $this->assertSame(1, $this->transport->calls);
        $this->assertStringContainsString('2 lembrete(s) adiado(s)', Artisan::output());

        // O servidor voltou e o disjuntor expirou: os dois saem.
        $this->transport->mode = 'ok';
        Carbon::setTestNow(now()->addSeconds(20));
        Artisan::call('reminders:real-estate-owner');
        $this->assertSame(2, RealEstateReminderLog::count());
        $this->assertNotNull($a->fresh()->last_reminder_sent_on);
        $this->assertNotNull($b->fresh()->last_reminder_sent_on);
    }

    public function test_probe_held_elsewhere_postpones_the_owner_reminder(): void
    {
        $consultant = $this->userWithRole('Consultant', $this->userWithRole('TeamDirector'));
        $a = $this->makeProcess($consultant, ['stage' => 'Angariação do Imóvel']);
        $this->sendPendingRgpd($a);
        Carbon::setTestNow(Carbon::parse('2026-09-09 15:00', 'Europe/Lisbon')->utc());

        \App\Support\MailGuardStore::cache()->put(MailCircuitBreaker::RECOVERING_KEY, true, now()->addDay());
        \App\Support\MailGuardStore::cache()->put(MailCircuitBreaker::PROBE_KEY, true, 60);

        $this->assertSame(0, Artisan::call('reminders:real-estate-owner'));
        $this->assertSame(0, $this->transport->calls);
        $this->assertStringContainsString('1 lembrete(s) adiado(s)', Artisan::output());
        $this->assertSame(0, RealEstateReminderLog::count());
        $this->assertNull($a->fresh()->last_reminder_sent_on);
    }
}
