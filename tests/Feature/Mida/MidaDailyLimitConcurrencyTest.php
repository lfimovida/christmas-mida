<?php

namespace Tests\Feature\Mida;

use App\Models\GeneralSetting;
use App\Models\User;
use App\Support\MidaDailyLimit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\MidaTestDatabase;
use Tests\TestCase;

/**
 * LF-100651 — pedidos em paralelo nunca dão mais mensagens do que o limite.
 *
 * Processos PHP reais, cada um com a sua ligação, gastam o contador da mesma
 * pessoa ao mesmo tempo. Em InnoDB (mariadb:11.8 com snapshot isolation) e em
 * MyISAM (o DEV, dump de produção, tem as tabelas mida_* em MyISAM): um
 * «ler, comparar, gravar» sem trinco daria mais do que o limite aqui.
 *
 * Fica na suite normal (não no grupo `migrations`): em vez de obrigar o teste
 * seguinte a migrar tudo de novo, apaga o que gravou e repõe a tabela.
 */
class MidaDailyLimitConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    public static function engines(): array
    {
        return [['InnoDB'], ['MyISAM']];
    }

    #[DataProvider('engines')]
    public function test_parallel_workers_never_exceed_the_daily_limit(string $engine): void
    {
        MidaTestDatabase::confirm(app());
        // Os processos filhos só veem dados gravados: sair da transação do RefreshDatabase.
        while (DB::connection()->transactionLevel() > 0) {
            DB::rollBack();
        }
        $previousLimit = GeneralSetting::where('key', MidaDailyLimit::SETTING_KEY)->value('value');
        $user = null;
        $gate = tempnam(sys_get_temp_dir(), 'lf100651-gate-');
        unlink($gate);
        $workers = [];
        try {
            if ($engine === 'MyISAM') {
                DB::statement('ALTER TABLE mida_daily_usage DROP FOREIGN KEY mida_daily_usage_user_id_foreign');
                DB::statement('ALTER TABLE mida_daily_usage ENGINE=MyISAM');
            }
            $this->assertSame(strtolower($engine), strtolower((string) DB::table('information_schema.TABLES')
                ->where('TABLE_SCHEMA', DB::getDatabaseName())->where('TABLE_NAME', 'mida_daily_usage')->value('ENGINE')));

            $limit = 25;
            GeneralSetting::updateOrCreate(['key' => MidaDailyLimit::SETTING_KEY], ['value' => (string) $limit, 'type' => 'integer']);
            $user = User::factory()->create();
            for ($i = 0; $i < 6; $i++) {
                $process = new Process([PHP_BINARY, base_path('tests/Fixtures/MidaDailyLimitWorker.php'), (string) $user->id, '10', $gate],
                    base_path(), MidaTestDatabase::workerEnvironment(app()), timeout: 60);
                $process->start();
                $workers[] = $process;
            }
            $deadline = microtime(true) + 50;
            while (count(glob($gate.'.ready.*')) < count($workers) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertCount(count($workers), glob($gate.'.ready.*'), 'Os processos não chegaram à partida.');
            file_put_contents($gate, 'go');

            $granted = 0;
            foreach ($workers as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
                $granted += json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR)['granted'];
            }

            // 60 tentativas em paralelo, limite 25: exatamente 25 passam.
            $this->assertSame($limit, $granted);
            $this->assertSame($limit, MidaDailyLimit::usedToday($user));
            $this->assertSame(1, DB::table('mida_daily_usage')->where('user_id', $user->id)->count());
        } finally {
            @unlink($gate);
            foreach (glob($gate.'.ready.*') ?: [] as $ready) {
                @unlink($ready);
            }
            foreach ($workers as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
            // Repor o que foi gravado fora da transação.
            DB::table('mida_daily_usage')->delete();
            if ($user) {
                DB::table('model_has_roles')->where('model_id', $user->id)->delete();
                DB::table('users')->where('id', $user->id)->delete();
            }
            GeneralSetting::where('key', MidaDailyLimit::SETTING_KEY)->update(['value' => $previousLimit]);
            if ($engine === 'MyISAM') {
                DB::statement('ALTER TABLE mida_daily_usage ENGINE=InnoDB');
                DB::statement('ALTER TABLE mida_daily_usage ADD CONSTRAINT mida_daily_usage_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
            }
            // Estado reposto: devolver ao RefreshDatabase a transação que ele espera
            // fechar. Sem ela, o Laravel marca a BD como «por migrar» e o teste
            // seguinte refaz todas as migrações (~3 min).
            DB::beginTransaction();
        }
    }
}
