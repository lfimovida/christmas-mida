<?php

namespace Tests\Unit;

use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * LF-100120 / LF-100161 — os defaults de config/ têm de valer no Coolify.
 *
 * O docker-compose.yml passa cada variável como `KEY: ${KEY}` e o compose
 * transforma uma variável não definida numa string VAZIA. Estes testes arrancam
 * a configuração (config/ + a do framework) num processo à parte, com ambiente
 * limpo, e comparam "todas as variáveis do compose vazias" com "nenhuma
 * definida": têm de dar a mesma configuração, salvo as exceções listadas.
 *
 * O processo à parte é obrigatório: é a única forma de ter a variável mesmo
 * vazia no ambiente, sem .env, sem config em cache e sem o phpunit.xml pelo meio.
 */
class ComposeEnvDefaultsTest extends TestCase
{
    /**
     * Chaves em que "" continua, de propósito, a NÃO ser o default escrito.
     * Cada entrada diz porquê; acrescentar aqui é uma decisão, não um remendo.
     */
    private const EMPTY_IS_NOT_UNSET = [
        // O default `http://localhost` é pior do que vazio: na consola os links
        // saem iguais (http://localhost) nos dois casos, mas com "" o Sanctum não
        // regista `localhost` como domínio e o BankEmailCorrelation recua para
        // lfimovida.pt nos Message-ID; com o default passava a usar `localhost`.
        'app.url' => 'APP_URL',
        'mail.mailers.smtp.local_domain' => 'APP_URL',
        // "" é um prefixo legítimo (os dois .env.example trazem `CACHE_PREFIX=`) e
        // mudá-lo renomeia as chaves de cache e os locks do scheduler.
        'cache.prefix' => 'CACHE_PREFIX',
        // Vazio falha alto («Mailer [] is not defined»); o default `log` escrevia
        // os emails no log e dava-os como enviados (LF-100161 §7).
        'mail.default' => 'MAIL_MAILER',
        // Vazio falha alto (RFC 2822) / sai só o endereço; os defaults do Laravel
        // mandavam email de `hello@example.com` com o nome `Example`.
        'mail.from.address' => 'MAIL_FROM_ADDRESS',
        'mail.from.name' => 'MAIL_FROM_NAME',
        // A compressão de PDF reescreve o ficheiro carregado no sítio (assinaturas
        // digitais e digitalizações a 150 dpi): ligá-la é uma decisão própria, não um
        // efeito lateral desta varredura. O GS_BINARY continua corrigido.
        'services.pdf_compression.enabled' => 'PDF_COMPRESSION_ENABLED',
        // Vazio fecha os painéis a quem não é CEO/CreditManager/FinancialDirector,
        // como hoje. O default `true` abria-os a toda a gente num ambiente onde a
        // variável tenha ficado vazia — decisão de produto, não desta varredura.
        'lf.dashboards_available' => 'DASHBOARDS_AVAILABLE',
    ];

    /** @var array<string, array> */
    private static array $boots = [];

    /** Com as variáveis vazias, cada chave cai no default escrito em config/. */
    #[DataProvider('defaults')]
    public function test_empty_compose_variable_falls_back_to_the_default(string $key, mixed $expected): void
    {
        $config = self::bootConfig(array_fill_keys(self::composeVariables(), ''));

        $this->assertArrayHasKey($key, $config, "A chave [{$key}] não existe na configuração.");
        $this->assertSame($expected, $config[$key], "[{$key}] com a variável do compose vazia");
    }

    public static function defaults(): array
    {
        return [
            // Laravel (config/app.php)
            'APP_NAME' => ['app.name', 'Grupo L&F'],
            'APP_ENV' => ['app.env', 'production'],
            'APP_TIMEZONE' => ['app.timezone', 'Europe/Lisbon'],
            'APP_LOCALE' => ['app.locale', 'pt'],
            'APP_FALLBACK_LOCALE' => ['app.fallback_locale', 'pt'],
            'APP_FAKER_LOCALE' => ['app.faker_locale', 'en_US'],
            'APP_MAINTENANCE_DRIVER' => ['app.maintenance.driver', 'file'],
            'APP_MAINTENANCE_STORE' => ['app.maintenance.store', 'database'],
            // Framework sem ficheiro próprio até aqui (config/hashing.php, config/broadcasting.php)
            'BCRYPT_ROUNDS' => ['hashing.bcrypt.rounds', 12],
            'BROADCAST_CONNECTION' => ['broadcasting.default', 'null'],
            // Base de dados
            'DB_DATABASE' => ['database.connections.mariadb.database', 'laravel'],
            'DB_USERNAME' => ['database.connections.mariadb.username', 'root'],
            'APP_NAME no prefixo do redis' => ['database.redis.options.prefix', 'laravel_database_'],
            // Sessão / cache / ficheiros
            'SESSION_DRIVER' => ['session.driver', 'database'],
            'SESSION_LIFETIME' => ['session.lifetime', 480],
            'SESSION_ENCRYPT' => ['session.encrypt', false],
            'SESSION_PATH' => ['session.path', '/'],
            'APP_NAME no cookie de sessão' => ['session.cookie', 'laravel_session'],
            'CACHE_STORE' => ['cache.default', 'database'],
            'FILESYSTEM_DISK' => ['filesystems.default', 'local'],
            // Logging
            'LOG_CHANNEL' => ['logging.default', 'stack'],
            'LOG_DEPRECATIONS_CHANNEL' => ['logging.deprecations.channel', 'null'],
            'LOG_STACK' => ['logging.channels.stack.channels.0', 'single'],
            'LOG_LEVEL_SENTRY' => ['logging.channels.sentry.level', 'error'],
            'SENTRY_TRACES_SAMPLE_RATE' => ['sentry.traces_sample_rate', null],
            // Mail
            'MAIL_HOST' => ['mail.mailers.smtp.host', '127.0.0.1'],
            'MAIL_PORT' => ['mail.mailers.smtp.port', 2525],
            'MAIL_ENCRYPTION' => ['mail.mailers.smtp.encryption', 'tls'],
            'MAIL_OVERRIDE_SUBJECT_PREFIX' => ['mail.override.subject_prefix', '[TESTE] '],
            // Serviços
            'PDF_COMPRESSION_ENABLED (mantido)' => ['services.pdf_compression.enabled', ''],
            'GS_BINARY' => ['services.pdf_compression.gs_binary', '/bin/gs'],
            'MIDA_ENABLED' => ['services.mida.enabled', false],
            'MIDA_PROVIDER' => ['services.mida.provider', 'azure'],
            'MIDA_EMAIL_SUMMARY_PROVIDER' => ['services.mida.email_summary_provider', 'azure'],
            'MIDA_TICKET_DRAFTS_PROVIDER' => ['services.mida.ticket_drafts_provider', 'azure'],
            'MIDA_AI_FALLBACK_AZURE' => ['services.mida.fallback_azure', false],
            'FIREWORKS_BASE_URL' => ['services.mida.fireworks.base_url', 'https://api.fireworks.ai/inference/v1'],
            'FIREWORKS_MODEL' => ['services.mida.fireworks.model', 'accounts/fireworks/models/deepseek-v4p1-flash'],
            'FIREWORKS_TIMEOUT' => ['services.mida.fireworks.timeout', 60],
            'FIREWORKS_STREAM_TIMEOUT' => ['services.mida.fireworks.stream_timeout', 120],
            'MIDA_AZURE_DEPLOYMENT' => ['services.mida.azure.deployment', 'gpt-4-1'],
            'MIDA_AZURE_API_VERSION' => ['services.mida.azure.api_version', '2024-10-21'],
            'FINE_EXTRACTION_ENABLED' => ['services.fine.enabled', false],
            // Exceções deliberadas (EMPTY_IS_NOT_UNSET): vazio fica vazio.
            'APP_URL (mantido)' => ['app.url', ''],
            'CACHE_PREFIX (mantido)' => ['cache.prefix', ''],
            'MAIL_MAILER (mantido)' => ['mail.default', ''],
            'MAIL_FROM_ADDRESS (mantido)' => ['mail.from.address', ''],
            'MAIL_FROM_NAME (mantido)' => ['mail.from.name', ''],
            'DASHBOARDS_AVAILABLE (mantido)' => ['lf.dashboards_available', false],
        ];
    }

    /**
     * LF-100120 (revisão HIGH-1) — com a variável vazia, o relógio da aplicação tem de
     * ser o que a imagem JÁ impõe pelo `date.timezone` do php.ini (Dockerfile). Não se
     * compara com um literal escrito aqui: o valor esperado é lido do Dockerfile, por
     * isso o teste falha se qualquer um dos lados se afastar do outro — mudar o default
     * do config/app.php e a expectativa ao mesmo tempo não passa despercebido.
     */
    public function test_an_empty_timezone_keeps_the_clock_the_image_already_imposes(): void
    {
        $imageTimezone = self::dockerfileTimezone();

        $config = self::bootConfig(array_fill_keys(self::composeVariables(), ''), $imageTimezone);

        $this->assertSame($imageTimezone, $config['app.timezone'], 'O default escrito afastou-se do php.ini da imagem.');
        $this->assertSame($imageTimezone, $config['__effective_timezone'], 'O relógio efetivo mudou com a variável vazia.');

        // E quem define a variável continua a mandar.
        $explicit = self::bootConfig(['APP_TIMEZONE' => 'UTC'] + array_fill_keys(self::composeVariables(), ''), $imageTimezone);
        $this->assertSame('UTC', $explicit['app.timezone']);
        $this->assertSame('UTC', $explicit['__effective_timezone']);
    }

    /**
     * LF-100120 (revisão HIGH-2) — o que interessa não é o nome do locale, é o texto que
     * o utilizador lê. Com as variáveis vazias, o ecrã de login e as mensagens de
     * validação têm de sair em português.
     */
    public function test_an_empty_locale_keeps_the_interface_in_portuguese(): void
    {
        $strings = self::bootTranslations(array_fill_keys(self::composeVariables(), ''));

        // O texto vem do ficheiro pt (LF-100369 reescreveu-o: «palavra-passe»), não de um
        // literal daqui: o que se prova é que sai o português, seja qual for a redação.
        $this->assertSame((require dirname(__DIR__, 2).'/lang/pt/auth.php')['failed'], $strings['auth.failed']);
        $this->assertSame('O campo "nome" é obrigatório.', $strings['validation.required']);
        $this->assertNotSame('These credentials do not match our records.', $strings['auth.failed']);
    }

    /**
     * A proteção contra a reincidência: qualquer `env('VAR_DO_COMPOSE', 'x')` novo
     * em config/ (ou num ficheiro do framework) faz "vazio" ≠ "não definida" e
     * falha aqui. `null` e "" contam como o mesmo valor.
     */
    public function test_empty_compose_variables_give_the_same_config_as_unset_ones(): void
    {
        $unset = self::bootConfig([]);
        $empty = self::bootConfig(array_fill_keys(self::composeVariables(), ''));

        $differences = [];
        foreach (array_unique(array_merge(array_keys($unset), array_keys($empty))) as $key) {
            if (array_key_exists($key, self::EMPTY_IS_NOT_UNSET)) {
                continue;
            }
            $u = $unset[$key] ?? null;
            $e = $empty[$key] ?? null;
            if (($u ?? '') !== ($e ?? '')) {
                $differences[] = sprintf('%s: não definida=%s, vazia=%s', $key, json_encode($u), json_encode($e));
            }
        }

        $this->assertSame([], $differences, "Defaults que o compose mata (usar App\\Support\\EnvDefault::get):\n".implode("\n", $differences));
    }

    /**
     * config/hashing.php repete o bloco `bcrypt` inteiro (o Laravel junta ao
     * primeiro nível): uma chave do framework que falte aqui desaparece sem
     * erro — sem `verify`, o BcryptHasher deixava de confirmar o algoritmo.
     */
    public function test_the_bcrypt_override_keeps_every_framework_key(): void
    {
        $framework = require self::basePath().'/vendor/laravel/framework/config/hashing.php';
        $ours = require self::basePath().'/config/hashing.php';

        $this->assertContains('verify', array_keys($framework['bcrypt']), 'O framework deixou de ter bcrypt.verify: rever este teste.');
        $this->assertSame([], array_values(array_diff(array_keys($framework['bcrypt']), array_keys($ours['bcrypt']))), 'Chaves do bcrypt do framework em falta em config/hashing.php.');
    }

    /** Uma exceção que já não difere é lixo e esconde a próxima regressão. */
    public function test_every_exception_still_differs(): void
    {
        $unset = self::bootConfig([]);
        $empty = self::bootConfig(array_fill_keys(self::composeVariables(), ''));

        foreach (self::EMPTY_IS_NOT_UNSET as $key => $variable) {
            $this->assertContains($variable, self::composeVariables(), "[{$variable}] já não vem do compose.");
            $this->assertNotSame(
                $unset[$key] ?? '',
                $empty[$key] ?? '',
                "[{$key}] já dá o mesmo vazia ou não definida — tirar de EMPTY_IS_NOT_UNSET."
            );
        }
    }

    /**
     * Valores definidos de propósito passam intactos — incluindo os falsy que um
     * `?:` teria trocado pelo default.
     */
    #[DataProvider('explicitValues')]
    public function test_explicit_values_are_kept(string $variable, string $raw, string $key, mixed $expected): void
    {
        $config = self::bootConfig([$variable => $raw] + array_fill_keys(self::composeVariables(), ''));

        $this->assertSame($expected, $config[$key] ?? null, "[{$key}] com {$variable}={$raw}");
    }

    public static function explicitValues(): array
    {
        return [
            'compressão desligada com false' => ['PDF_COMPRESSION_ENABLED', 'false', 'services.pdf_compression.enabled', false],
            'compressão desligada com 0' => ['PDF_COMPRESSION_ENABLED', '0', 'services.pdf_compression.enabled', '0'],
            'MAIL_ENCRYPTION=null continua null' => ['MAIL_ENCRYPTION', 'null', 'mail.mailers.smtp.encryption', null],
            'traces a 0 continuam 0' => ['SENTRY_TRACES_SAMPLE_RATE', '0', 'sentry.traces_sample_rate', 0.0],
            'sessão de 30 minutos' => ['SESSION_LIFETIME', '30', 'session.lifetime', '30'],
            'prefixo vazio explícito com (empty)' => ['MAIL_OVERRIDE_SUBJECT_PREFIX', '(empty)', 'mail.override.subject_prefix', ''],
            'stack com sentry' => ['LOG_STACK', 'single,sentry', 'logging.channels.stack.channels.1', 'sentry'],
            'Mida ligada' => ['MIDA_ENABLED', 'true', 'services.mida.enabled', true],
            'painéis abertos' => ['DASHBOARDS_AVAILABLE', 'true', 'lf.dashboards_available', true],
            'painéis fechados' => ['DASHBOARDS_AVAILABLE', 'false', 'lf.dashboards_available', false],
        ];
    }

    /** @return list<string> todas as `${VAR}` do docker-compose.yml */
    private static function composeVariables(): array
    {
        preg_match_all('/\$\{([A-Z0-9_]+)\}/', file_get_contents(self::basePath().'/docker-compose.yml'), $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * Arranca LoadEnvironmentVariables + LoadConfiguration num processo com
     * `env -i` (o proc_open descarta variáveis de valor "", o `env` não).
     *
     * @param  array<string, string>  $variables
     * @return array<string, mixed> configuração em notação de pontos
     */
    private static function bootConfig(array $variables, ?string $iniTimezone = null): array
    {
        ksort($variables);
        $cacheKey = md5(json_encode($variables).'|'.$iniTimezone);

        if (isset(self::$boots[$cacheKey])) {
            return self::$boots[$cacheKey];
        }

        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->loadEnvironmentFrom('.env.compose-env-defaults-test-none');
            $app->bootstrapWith([
                Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables::class,
                Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
            ]);
            echo json_encode(
                $app['config']->all() + ['__effective_timezone' => date_default_timezone_get()],
                JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION
            );
            PHP;

        $command = ['/usr/bin/env', '-i', 'PATH='.getenv('PATH'), 'APP_CONFIG_CACHE=/nonexistent/compose-env-defaults-test.php'];
        foreach ($variables as $name => $value) {
            $command[] = $name.'='.$value;
        }
        array_push($command, PHP_BINARY, '-d', 'error_reporting=0');
        if ($iniTimezone !== null) {
            // O php.ini da imagem fixa o date.timezone; é debaixo dele que se mede.
            array_push($command, '-d', 'date.timezone='.$iniTimezone);
        }
        array_push($command, '-r', $code);

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::basePath());
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        proc_close($process);

        $config = json_decode($stdout, true);
        if (! is_array($config)) {
            self::fail("A configuração não arrancou:\n".$stderr.substr($stdout, 0, 2000));
        }

        return self::$boots[$cacheKey] = Arr::dot($config);
    }

    /** O `date.timezone` que a imagem instala no php.ini — a fonte da verdade do relógio. */
    private static function dockerfileTimezone(): string
    {
        preg_match('/date\.timezone=([^\'\s]+)/', file_get_contents(self::basePath().'/Dockerfile'), $matches);

        self::assertNotEmpty($matches[1] ?? '', 'O Dockerfile deixou de fixar o date.timezone.');

        return $matches[1];
    }

    /**
     * Arranca a aplicação inteira (não só a config) e devolve texto traduzido.
     *
     * Todas as variáveis do compose vão vazias, APP_KEY incluída: o arranque não resolve
     * o encrypter, por isso chega-se ao tradutor sem chave — é o cenário do Coolify tal
     * e qual, sem nada emprestado por este teste.
     *
     * @param  array<string, string>  $variables
     * @return array<string, string>
     */
    private static function bootTranslations(array $variables): array
    {
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->loadEnvironmentFrom('.env.compose-env-defaults-test-none');
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            echo json_encode([
                'locale' => $app->getLocale(),
                'auth.failed' => __('auth.failed'),
                'validation.required' => __('validation.required', ['attribute' => 'nome']),
            ]);
            PHP;

        $command = ['/usr/bin/env', '-i', 'PATH='.getenv('PATH'), 'APP_CONFIG_CACHE=/nonexistent/compose-env-defaults-test.php'];
        foreach ($variables as $name => $value) {
            $command[] = $name.'='.$value;
        }
        array_push($command, PHP_BINARY, '-d', 'error_reporting=0', '-r', $code);

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::basePath());
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        proc_close($process);

        $strings = json_decode($stdout, true);
        if (! is_array($strings)) {
            self::fail("A aplicação não arrancou:\n".$stderr.substr($stdout, 0, 2000));
        }

        return $strings;
    }

    private static function basePath(): string
    {
        return dirname(__DIR__, 2);
    }
}
