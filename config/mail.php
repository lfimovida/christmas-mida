<?php

use App\Support\EnvDefault;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mailer
    |--------------------------------------------------------------------------
    |
    | This option controls the default mailer that is used to send all email
    | messages unless another mailer is explicitly specified when sending
    | the message. All additional mailers can be configured within the
    | "mailers" array. Examples of each type of mailer are provided.
    |
    */

    // LF-100120 — env() de propósito: aqui vazio é melhor do que o default.
    // Razão em EMPTY_IS_NOT_UNSET, tests/Unit/ComposeEnvDefaultsTest.php.
    'default' => env('MAIL_MAILER', 'log'),

    /*
    |--------------------------------------------------------------------------
    | Mailer Configurations
    |--------------------------------------------------------------------------
    |
    | Here you may configure all of the mailers used by your application plus
    | their respective settings. Several examples have been configured for
    | you and you are free to add your own as your application requires.
    |
    | Laravel supports a variety of mail "transport" drivers that can be used
    | when delivering an email. You may specify which one you're using for
    | your mailers below. You may also add additional mailers if needed.
    |
    | Supported: "smtp", "sendmail", "mailgun", "ses", "ses-v2",
    |            "postmark", "resend", "log", "array",
    |            "failover", "roundrobin"
    |
    */

    'mailers' => [

        'smtp' => [
            'transport' => 'smtp',
            'url' => env('MAIL_URL'),
            'host' => EnvDefault::get('MAIL_HOST', '127.0.0.1'),
            'port' => EnvDefault::get('MAIL_PORT', 2525),
            'encryption' => EnvDefault::get('MAIL_ENCRYPTION', 'tls'),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            // HOTFIX 10.2 / LF-100506: um servidor de email inalcançável falha depressa em vez
            // de prender o pedido (ou o scheduler) até ao timeout TCP. É o tempo máximo
            // de ligar e de cada leitura do socket (Symfony SocketStream), em segundos. 15 e não 5:
            // a leitura da resposta ao DATA conta, e anexos de ~15 MB num relay que analisa conteúdo
            // demoram a ser aceites (um erro falso levaria a reenvio duplicado).
            'timeout' => max(1, (int) EnvDefault::get('MAIL_TIMEOUT', 15)),
            // LF-100519: um só método de autenticação por envio (login, plain,
            // cram-md5, xoauth2). O Symfony tentava todos os que o servidor
            // anuncia, e cada tentativa recusada conta para o banimento do IP
            // pelo alojamento (5 numa hora). Vale também para o SMTP das caixas
            // das gestoras (ProcessEmailSender::smtpConfig).
            'auth_mode' => EnvDefault::get('MAIL_AUTH_MODE', \App\Support\SmtpAuthMode::DEFAULT),
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url(env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        'ses' => [
            'transport' => 'ses',
        ],

        'postmark' => [
            'transport' => 'postmark',
            // 'message_stream_id' => env('POSTMARK_MESSAGE_STREAM_ID'),
            // 'client' => [
            //     'timeout' => 5,
            // ],
        ],

        'resend' => [
            'transport' => 'resend',
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

        'failover' => [
            'transport' => 'failover',
            'mailers' => [
                'smtp',
                'log',
            ],
        ],

        'roundrobin' => [
            'transport' => 'roundrobin',
            'mailers' => [
                'ses',
                'postmark',
            ],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Global "From" Address
    |--------------------------------------------------------------------------
    |
    | You may wish for all emails sent by your application to be sent from
    | the same address. Here you may specify a name and address that is
    | used globally for all emails that are sent by your application.
    |
    */

    'from' => [
        // LF-100120 — env() de propósito: aqui vazio é melhor do que o default.
        // Razão em EMPTY_IS_NOT_UNSET, tests/Unit/ComposeEnvDefaultsTest.php.
        'address' => env('MAIL_FROM_ADDRESS', 'hello@example.com'),
        'name' => env('MAIL_FROM_NAME', 'Example'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Contact Email Addresses
    |--------------------------------------------------------------------------
    |
    | These email addresses are used for contact forms and recruitment
    | submissions. Configure them in your .env file.
    |
    */

    'contact' => [
        'recruitment' => env('RECRUTAMENTO_EMAIL'),
        'contact' => env('CONTACTO_EMAIL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Email Footer Contacts (company defaults)
    |--------------------------------------------------------------------------
    |
    | Contactos genéricos da empresa mostrados no rodapé / blocos de contacto
    | dos emails. Nos emails de cliente de um processo de crédito com Gestor(a)
    | de Crédito atribuído(a) são substituídos, campo a campo, pelos contactos
    | da GC (LF-100134) — ver Proposal::footerContact().
    |
    */

    'footer_contacts' => [
        'phone' => '+351 912 653 866',
        'email' => 'financiamento@lfimovida.pt',
    ],

    /*
    |--------------------------------------------------------------------------
    | Credit-process Client Sender (LF-308)
    |--------------------------------------------------------------------------
    |
    | Remetente (From) dos emails de CLIENTE do processo de crédito: em vez do
    | noreply genérico (mail.from), o cliente vê o endereço dos financiamentos.
    | Desde 30/09 é só o RECURSO: com Gestor(a) de Crédito atribuída o email
    | sai em nome dela (Proposal::clientCreditSender). Aplica-se às 13
    | notificações de cliente (BaseNotification::CLIENT_CREDIT_KEYS) e às
    | pernas de cliente de ClientReportMail / ProcessNoteAlertMail. Emails de staff, bancos e seguros mantêm o default.
    |
    | Override por ambiente com MAIL_CREDIT_FROM_ADDRESS / MAIL_CREDIT_FROM_NAME
    | (as duas estão enumeradas no docker-compose.yml, nos serviços `app` e
    | `scheduler` — sem isso o override é letra morta e um staging manda emails
    | do endereço real de produção).
    |
    | EnvDefault::get (LF-100120) e não o segundo argumento de env(): o Coolify
    | passa uma variável não definida ao compose como STRING VAZIA, não como
    | ausente, e nesse caso env() devolve "" em vez do default — o remetente
    | caía silenciosamente no noreply genérico. O EnvDefault trata o vazio como
    | não definido.
    |
    */

    'credit_from' => [
        'address' => EnvDefault::get('MAIL_CREDIT_FROM_ADDRESS', 'financiamento@lfimovida.pt'),
        'name' => EnvDefault::get('MAIL_CREDIT_FROM_NAME', 'L&F Financiamentos'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Desvio de correio (test/staging)
    |--------------------------------------------------------------------------
    |
    | Com `recipient` preenchido, o AppServiceProvider redireciona TODO o
    | correio de saída para esse endereço, preservando o destinatário original
    | em X-Original-To. É a única coisa que impede um ambiente montado sobre um
    | dump de produção (lf.outsmartis.dev) de escrever a clientes reais.
    |
    | Tem de viver AQUI, e não num env() dentro do provider: o `config:cache`
    | salta o carregamento do .env, e um env() fora de config/ passaria a
    | devolver null — desarmando o desvio em silêncio, com a variável ainda
    | definida no ambiente.
    |
    | Uma variável não definida chega do Coolify como "" (não como ausente),
    | por isso o provider testa com !empty() e "" vale como desligado.
    |
    */

    'override' => [
        'recipient' => env('MAIL_OVERRIDE_RECIPIENT'),
        'subject_prefix' => EnvDefault::get('MAIL_OVERRIDE_SUBJECT_PREFIX', '[TESTE] '),
    ],

];
