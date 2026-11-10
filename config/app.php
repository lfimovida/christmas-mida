<?php

use App\Support\EnvDefault;

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application, which will be used when the
    | framework needs to place the application's name in a notification or
    | other UI elements where an application name needs to be displayed.
    |
    */

    'name' => EnvDefault::get('APP_NAME', 'Grupo L&F'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => EnvDefault::get('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | the application so that it's available within Artisan commands.
    |
    */

    // LF-100120 — env() de propósito: aqui vazio é melhor do que o default.
    // Razão em EMPTY_IS_NOT_UNSET, tests/Unit/ComposeEnvDefaultsTest.php.
    'url' => env('APP_URL', 'http://localhost'),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. The timezone
    | is set to "UTC" by default as it is suitable for most use cases.
    |
    */

    // LF-100120 (revisão HIGH-1) — 'Europe/Lisbon', não o 'UTC' de fábrica: é o
    // valor que os ambientes reais definem, e é o que já está em vigor quando a
    // variável chega vazia (o date_default_timezone_set('') falha e fica a valer o
    // date.timezone=Europe/Lisbon do php.ini da imagem). Com o 'UTC' escrito, uma
    // APP_TIMEZONE vazia passava o relógio da aplicação para UTC: −1 h no verão em
    // todos os created_at novos, nas datas mostradas e nas janelas dos lembretes,
    // deixando o histórico misturado e irrecuperável sem saber a data do deploy.
    'timezone' => EnvDefault::get('APP_TIMEZONE', 'Europe/Lisbon'),

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by Laravel's translation / localization methods. This option can be
    | set to any locale for which you plan to have translation strings.
    |
    */

    // LF-100120 (revisão HIGH-2) — 'pt', não o 'en' de fábrica do Laravel: esta
    // aplicação é pt-PT, o lang/pt está completo e os ambientes reais definem
    // APP_LOCALE=pt. Com o 'en' escrito, uma APP_LOCALE vazia (e uma
    // APP_FALLBACK_LOCALE definida a pt, combinação normal no Coolify) trocava o
    // ecrã de login, as mensagens de validação e os emails de recuperação de
    // password de português para inglês.
    'locale' => EnvDefault::get('APP_LOCALE', 'pt'),

    'fallback_locale' => EnvDefault::get('APP_FALLBACK_LOCALE', 'pt'),

    'faker_locale' => EnvDefault::get('APP_FAKER_LOCALE', 'en_US'),

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is utilized by Laravel's encryption services and should be set
    | to a random, 32 character string to ensure that all encrypted values
    | are secure. You should do this prior to deploying the application.
    |
    */

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache"
    |
    */

    'maintenance' => [
        'driver' => EnvDefault::get('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => EnvDefault::get('APP_MAINTENANCE_STORE', 'database'),
    ],

    'base_path' => env('BASE_PATH', '/'),

    /*
    | LF-100657 (auditoria #9): password das contas criadas pelos seeders de
    | utilizadores (UsersSeeder, MockUsersSeeder, RealEstateUsersSeeder). Sem
    | ela, cada corrida gera uma aleatória e mostra-a na consola. Os seeders
    | recusam correr em produção de qualquer forma.
    */
    'seed_user_password' => EnvDefault::get('SEED_USER_PASSWORD'),

    /*
    | Endereço das avaliações Google da L&F, pedido nos emails ao cliente
    | (financiamento escriturado, apólice criada). LF-100657 (auditoria #59):
    | é o único URL de fora do nosso host que o /copiar-link aceita.
    */
    'google_review_url' => 'https://g.page/r/CQLkQnd1G_lBEBI/review',

];
