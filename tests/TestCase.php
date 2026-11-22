<?php

namespace Tests;

use App\Models\ProposalEmailLog;
use App\Services\Commissions\BaseCommissionCalculator;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();

        $this->guardTestingDatabase($app);

        if (getenv('LF_LOCAL_SYNTHETIC_ONLY') === '1') {
            // The isolated LF-100512 runner permits synthetic providers only.
            $app['config']->set('mail.default', 'array');
            \Illuminate\Support\Facades\Http::preventStrayRequests();
        }

        // LF-100406: sem credenciais o simulador já não chama a Real Vida. Os
        // testes que fingem a seguradora (Http::fake) precisam de credenciais
        // quaisquer; estas nunca saem daqui, porque nenhum teste fala com a
        // Real Vida a sério. Quem testa a falta delas põe-nas vazias.
        foreach (['vh', 'vp'] as $set) {
            $app['config']->set([
                "services.real_vida.{$set}.username" => 'rv-teste',
                "services.real_vida.{$set}.password" => 'rv-teste-pass',
            ]);
        }

        // LF-1473: a suite corre como APP_ENV=testing, onde a guarda do WhatsApp
        // não deixaria sair nada. Desliga-se aqui; WhatsAppSandboxGuardTest liga-a.
        $app['config']->set('services.whatsapp.dev_guard', false);

        // LF-100521: the mail guard's own store (MailGuardStore) is a database
        // store in the app; in the suite it lives in memory, fresh for every
        // test, like the default array cache. MailGuardStoreTest puts it back
        // on its tables.
        $app['config']->set('cache.stores.mail_guard', ['driver' => 'array', 'serialize' => false]);

        return $app;
    }

    /**
     * Refuse to run when the tests would touch the application's own database.
     *
     * RefreshDatabase runs `migrate:fresh`, so a suite pointed at the real database
     * destroys it. The guard runs in createApplication() and again in setUpTraits()
     * so it fires *before* RefreshDatabase gets the chance.
     *
     * The rule is a relationship, not a name: the test connection must not be the
     * database the application itself is configured to use. A literal database name
     * here would only be true on the machine it was written on, and would force every
     * concurrent run onto one database — and since RefreshDatabase drops the schema,
     * two runs sharing a database destroy each other, surfacing as "Base table or
     * view not found" in classes the branch never touched.
     */
    private function guardTestingDatabase($app): void
    {
        if (! $app->environment('testing')) {
            throw new RuntimeException(
                "Tests must run with APP_ENV=testing, got [{$app->environment()}]."
            );
        }

        $connection = $app['config']->get('database.default');
        // Resolve URL overrides too, without opening the PDO connection.
        $config = $app['db']->connection($connection)->getConfig();
        $database = $config['database'] ?? null;
        $driver = $config['driver'] ?? null;

        if ($driver === 'sqlite' && $database === ':memory:') {
            return;
        }

        $application = $this->applicationDatabaseName($app);

        if ($application !== null && strcasecmp((string) $database, $application) === 0) {
            throw new RuntimeException(
                "Tests must not run against the application database, got [{$connection}/{$database}]. "
                // Not .env.testing: phpunit.xml's <env> is set before Dotenv runs, and
                // Dotenv does not overwrite an existing value, so a DB_DATABASE there
                // never reaches the connection. An exported variable does.
                .'Run with DB_DATABASE=<your_test_db> php artisan test, or change the default in phpunit.xml.'
            );
        }
    }

    /**
     * The database the application itself is configured to use, or null if none is.
     *
     * Read from the .env file rather than from config(): by the time a test runs,
     * phpunit.xml has already overridden DB_DATABASE, so comparing the test connection
     * against config() would compare it against itself and never fire.
     *
     * DB_URL is honoured too — Laravel lets a URL carry the database name, and reading
     * only DB_DATABASE would leave a .env that uses a URL silently unprotected, which
     * is the worst kind of guard: one that looks present and is not.
     *
     * Returns null when there is no .env or it names no database — a CI container, for
     * instance — in which case there is no application database to protect, and the
     * APP_ENV=testing check above remains the guard.
     */
    private function applicationDatabaseName($app): ?string
    {
        // Deliberately NOT environmentFilePath(): when APP_ENV=testing and a .env.testing
        // exists, Laravel repoints that to .env.testing, so the guard would read the test
        // file and never see the application's own database — the mere presence of a
        // .env.testing would silently switch the protection off while still looking on.
        $path = rtrim((string) $app->environmentPath(), '/').'/.env';

        if (! is_readable($path)) {
            return null;
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            return null;
        }

        $database = $this->environmentValue($contents, 'DB_DATABASE');

        if ($database !== null) {
            return $database;
        }

        $url = $this->environmentValue($contents, 'DB_URL');

        if ($url === null) {
            return null;
        }

        $fromUrl = trim((string) parse_url($url, PHP_URL_PATH), '/');

        return $fromUrl === '' ? null : $fromUrl;
    }

    /**
     * Read one key out of raw .env contents, without booting Dotenv.
     */
    private function environmentValue(string $contents, string $key): ?string
    {
        // `export FOO=bar` is a legal Dotenv line; without the optional export the guard
        // would go inert on a .env that uses it — silently, which is the failure mode.
        if (! preg_match('/^[ \t]*(?:export[ \t]+)?'.preg_quote($key, '/').'[ \t]*=[ \t]*(.*)$/m', $contents, $matches)) {
            return null;
        }

        $value = trim($matches[1]);

        // Strip an inline comment from an unquoted value, then any surrounding quotes.
        if ($value !== '' && $value[0] !== '"' && $value[0] !== "'") {
            $value = trim((string) preg_replace('/\s+#.*$/', '', $value));
        }

        $value = trim($value, "\"'");

        return $value === '' ? null : $value;
    }

    protected function setUpTraits()
    {
        $this->guardTestingDatabase($this->app);

        // LF-100402: o colector de falhas de email ao cliente é estático (vive
        // um pedido HTTP em produção), mas na suite o processo PHP é um só.
        // Um teste que regista uma falha sem a drenar (lembretes agendados,
        // comandos) deixava-a para os seguintes; depois do migrate:fresh do
        // MigrationRollbackTest os ids dos processos recomeçam, e a falha
        // velha colava-se ao processo de outro teste com o mesmo id (o aviso
        // passava a «Os emails … NÃO foram enviados», no plural).
        ProposalEmailLog::takeRecordedFailures();

        // LF-100424: o mesmo para o memo do início da cobertura de recibos das
        // comissões (lido da DB uma vez por processo). Cada teste monta os seus
        // recibos; sem isto, o limite resolvido num teste valia para o seguinte.
        BaseCommissionCalculator::forgetReceiptCoverage();

        try {
            return parent::setUpTraits();
        } catch (QueryException $exception) {
            $message = $this->unreachableTestDatabaseMessage($exception);

            if ($message === null) {
                throw $exception;
            }

            $this->abortRun($message);
        }
    }

    /**
     * LF-100306: quando a base de dados de testes não responde, cada teste que a usa
     * rebentava no RefreshDatabase com o mesmo «Connection refused». Numa suite inteira
     * isso tinha a forma de um colapso: os testes Unit (que não tocam a DB) passavam
     * todos, e depois todas as classes Feature ficavam vermelhas em bloco — 1907 falhas
     * iguais, lidas como estado deixado pelos Unit no processo. Não era: era a ligação
     * mysql a ir para um host:porta onde não há nada.
     *
     * Só as falhas de LIGAÇÃO contam (o servidor não responde, recusa as credenciais, a
     * base não existe, ou o utilizador não tem acesso a ela: 1044, que é o que a
     * mida-test-db devolve para uma DB que não foi criada). O host:porta vem da ligação
     * que falhou, com a configuração em vigor; não se assume host nenhum. Qualquer
     * outro erro de SQL é do teste e sai intacto (null).
     */
    protected function unreachableTestDatabaseMessage(QueryException $exception): ?string
    {
        if (! preg_match('/\[(1044|1045|1049|2002|2005)\]/', $exception->getMessage(), $code)) {
            return null;
        }

        $connection = $exception->getConnectionName();
        $config = $this->app['config']->get("database.connections.{$connection}", []);
        $where = ($config['host'] ?? '?').':'.($config['port'] ?? '?').'/'.($config['database'] ?? '?');

        return "A base de dados de testes não está acessível em [{$connection}] {$where} (erro {$code[1]}).\n"
            ."Isto é ambiente, não um teste: a suite parou aqui em vez de falhar em todas as classes que usam a DB.\n"
            ."O .env da aplicação não traz a DB de testes: exporta as 5 variáveis antes de correr.\n"
            ."Receita (MariaDB de testes mida-test-db neste servidor, uma DB por processo):\n"
            ."  DB_HOST=127.0.0.1 DB_PORT=33306 DB_USERNAME=mida DB_PASSWORD=<pass> DB_DATABASE=<a tua DB> php artisan test\n"
            ."Para parar no primeiro erro de outra natureza usa --stop-on-error (--stop-on-failure não pára em excepções).\n";
    }

    /**
     * Pára o processo inteiro com UMA mensagem. Uma excepção aqui só falharia este
     * teste, e os seguintes repetiriam a mesma falha de ligação. Os testes da guarda
     * substituem isto para poderem observar a mensagem.
     */
    protected function abortRun(string $message): never
    {
        fwrite(STDERR, "\n".$message);

        exit(2);
    }

    /**
     * LF-100642: a retirada RGPD confirma-se por código; com o tipo de email
     * desligado volta ao NIF. Para os testes do que acontece DEPOIS de confirmada.
     */
    protected function confirmRgpdWithdrawalWithNif(): void
    {
        \App\Models\EmailNotificationSetting::whereHas('notificationType', fn ($q) => $q->where('key', 'rgpd_withdrawal_code'))
            ->update(['is_enabled' => false]);
    }
}
