<?php

namespace Tests\Unit;

use App\Support\QueueWorkerGuard;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * LF-100160 — QUEUE_CONNECTION=sync é uma dependência de produção não escrita
 * em lado nenhum. Estes testes fixam o comportamento do guarda: barulhento com
 * um driver de filas sem worker, calado com `sync` e calado com um worker
 * declarado de propósito.
 */
class QueueWorkerGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        QueueWorkerGuard::resetReported();
    }

    protected function tearDown(): void
    {
        QueueWorkerGuard::resetReported();
        parent::tearDown();
    }

    /** `sync` entrega o job inline — é a configuração correta aqui. */
    public function test_sync_is_silent(): void
    {
        $this->assertNull(QueueWorkerGuard::warningFor('sync'));
    }

    /** Coolify passa uma variável não definida como "" — config/queue.php já a força para `sync`. */
    public function test_empty_driver_is_silent(): void
    {
        $this->assertNull(QueueWorkerGuard::warningFor(''));
        $this->assertNull(QueueWorkerGuard::warningFor(null));
        $this->assertNull(QueueWorkerGuard::warningFor('  '));
    }

    /**
     * Qualquer driver de filas a sério, sem worker, significa zero emails
     * entregues. `null` conta: descarta os jobs em silêncio.
     */
    public function test_queued_drivers_warn_without_a_worker(): void
    {
        foreach (['database', 'redis', 'sqs', 'beanstalkd', 'null'] as $driver) {
            $warning = QueueWorkerGuard::warningFor($driver);

            $this->assertNotNull($warning, "O driver [{$driver}] devia gerar aviso.");
            $this->assertStringContainsString($driver, $warning);
            $this->assertStringContainsString('QUEUE_WORKER_RUNNING', $warning);
        }
    }

    /** Quem acrescenta mesmo um worker declara-o e o guarda sai da frente. */
    public function test_declared_worker_silences_the_warning(): void
    {
        $this->assertNull(QueueWorkerGuard::warningFor('database', workerPresent: true));
        $this->assertNull(QueueWorkerGuard::warningFor('redis', workerPresent: true));
    }

    /** O aviso sai como `error` — o nível que este deployment reencaminha para o Sentry. */
    public function test_check_logs_an_error_for_a_queued_driver(): void
    {
        config(['queue.default' => 'database', 'queue.worker_present' => false]);

        Log::spy();

        QueueWorkerGuard::check();

        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(function (string $message, array $context) {
                return str_contains($message, 'QUEUE_CONNECTION="database"')
                    && str_contains($message, 'ShouldQueue')
                    && $context['queue_connection'] === 'database'
                    && $context['task'] === 'LF-100160';
            });
    }

    /** Com `sync` — a configuração de produção — o guarda não diz nada. */
    public function test_check_is_silent_for_sync(): void
    {
        config(['queue.default' => 'sync', 'queue.worker_present' => false]);

        Log::spy();

        QueueWorkerGuard::check();

        Log::shouldNotHaveReceived('error');
    }

    /** Com um worker declarado o guarda também não diz nada. */
    public function test_check_is_silent_when_a_worker_is_declared(): void
    {
        config(['queue.default' => 'database', 'queue.worker_present' => true]);

        Log::spy();

        QueueWorkerGuard::check();

        Log::shouldNotHaveReceived('error');
    }

    /** Um processo mal configurado avisa uma vez, não uma vez por pedido/boot. */
    public function test_check_logs_only_once_per_process(): void
    {
        config(['queue.default' => 'redis', 'queue.worker_present' => false]);

        Log::spy();

        QueueWorkerGuard::check();
        QueueWorkerGuard::check();
        QueueWorkerGuard::check();

        Log::shouldHaveReceived('error')->once();
    }

    /** `php artisan about` mostra o estado antes de ele estar partido. */
    public function test_about_line_reports_both_states(): void
    {
        config(['queue.default' => 'sync', 'queue.worker_present' => false]);
        $this->assertStringContainsString('correto', QueueWorkerGuard::aboutLine());

        config(['queue.default' => 'database', 'queue.worker_present' => false]);
        $this->assertStringContainsString('SEM WORKER', QueueWorkerGuard::aboutLine());

        config(['queue.default' => 'database', 'queue.worker_present' => true]);
        $this->assertStringContainsString('worker declarado', QueueWorkerGuard::aboutLine());
    }

    /**
     * O contrato que originou a task: a config de produção é `sync`, e é `sync`
     * porque não há worker nenhum. Se alguém puser `database` no .env.example
     * outra vez, isto apanha.
     */
    public function test_env_example_ships_sync(): void
    {
        $envExample = file_get_contents(base_path('.env.example'));

        $this->assertStringContainsString("\nQUEUE_CONNECTION=sync\n", $envExample);
        $this->assertStringNotContainsString("\nQUEUE_CONNECTION=database\n", $envExample);
    }

    /** O fallback do config não pode voltar a ser o `database` do Laravel de origem. */
    public function test_config_falls_back_to_sync_without_env(): void
    {
        $configSource = file_get_contents(base_path('config/queue.php'));

        $this->assertStringContainsString("env('QUEUE_CONNECTION') ?: 'sync'", $configSource);
    }
}
