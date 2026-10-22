<?php

namespace App\Providers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use App\Support\Capabilities\CapabilityCatalogue;
use App\Support\MarketingTagsGuard;
use App\Support\QueueWorkerGuard;
use Illuminate\Foundation\Console\AboutCommand;


class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(
            \App\Services\MidaMeet\Finance\FinancialAlertDelivery::class,
            \App\Services\MidaMeet\Finance\EmailSettingsFinancialAlertDelivery::class,
        );
        // O canal `mail` das notificações com o reenvio dos financiamentos
        // quando o relay recusa a GC como remetente (GcSenderFallback). O
        // ChannelManager resolve o MailChannel pelo container, por isso o
        // nome do canal continua `mail` para tudo o que o lê.
        $this->app->bind(
            \Illuminate\Notifications\Channels\MailChannel::class,
            \App\Notifications\Channels\GcFallbackMailChannel::class,
        );

        // LF-100153 — everything that goes to the log passes through
        // RedactClientData, on every channel (the NIF, email and SQL values of
        // a QueryException reach neither laravel.log nor the `sentry` log
        // channel; Sentry's own exception integration and breadcrumbs are
        // outside Monolog and not covered). `extend`, like mail.manager below:
        // it also applies if `log` was resolved before this provider — and then
        // the Log facade cached the old one, so forget it (measured: without
        // this, Log::error() kept writing through the unprocessed LogManager).
        $this->app->extend('log', function ($manager, $app) {
            if ($manager instanceof \App\Logging\RedactingLogManager) {
                return $manager;
            }
            \Illuminate\Support\Facades\Log::clearResolvedInstance('log');

            return \App\Logging\RedactingLogManager::replacing($manager, $app);
        });

        // LF-100506 — disjuntor do servidor de email: o MailManager passa a
        // envolver o transporte de cada mailer configurado (BreakerMailManager).
        // `extend` e não `singleton`: o MailServiceProvider é diferido e, ao
        // carregar, voltaria a registar o seu; o extender sobrevive a isso. Um
        // Mail::fake() troca a instância e fica como está.
        $this->app->extend('mail.manager', fn ($manager, $app) => $manager instanceof \Illuminate\Mail\MailManager
            && ! $manager instanceof \App\Mail\BreakerMailManager
                ? new \App\Mail\BreakerMailManager($app)
                : $manager);

        // Mida AI agent: resolve the chat provider from config. Only Azure
        // OpenAI is wired today; the contract keeps room for more providers.
        $this->app->bind(
            \App\Services\Mida\Contracts\MidaProvider::class,
            fn () => match (config('services.mida.provider', 'azure')) {
                default => new \App\Services\Mida\AzureOpenAIProvider(),
            }
        );

        // Ticket decisions require JSON, with no fallback request or automatic retry.
        $this->app->bind(\App\Services\Tickets\MidaTicketSuggestionService::class, function ($app) {
            $provider = $app->make(\App\Services\Mida\Contracts\MidaProvider::class);
            $provider = $provider instanceof \App\Services\Mida\AzureOpenAIProvider
                ? new \App\Services\Mida\AzureOpenAIProvider(
                    maxTokens: min(700, (int) config('services.mida.max_tokens', 700)),
                    rateLimitBudgetSeconds: 0,
                    rateLimitMaxAttempts: 1,
                    responseFormat: ['type' => 'json_object'],
                    responseFormatFallback: false,
                )
                : $provider;

            return new \App\Services\Tickets\MidaTicketSuggestionService(
                $app->make(\App\Services\Mida\MidaManualService::class), $provider,
            );
        });

        // LF-100372 — as caixas de email das gestoras lêem-se por IMAP; os
        // testes do poller trocam o conector por um falso.
        // LF-100519: inside the global cap on failed logins per mail host.
        $this->app->bind(
            \App\Services\ProcessEmail\MailboxConnector::class,
            fn ($app) => new \App\Services\ProcessEmail\GuardedMailboxConnector($app->make(\App\Services\ProcessEmail\ImapConnector::class))
        );

        // LF-1165 — a extração da FINE partilha o provider da Mida mas NÃO o
        // seu limite de resposta: 2048 tokens chegam para uma conversa, não
        // para o JSON de uma FINE com vários cenários (chegava cortado em
        // produção, «O serviço de IA não devolveu um resultado válido»).
        $this->app->when(\App\Services\Fine\FineExtractionService::class)
            ->needs(\App\Services\Mida\Contracts\MidaProvider::class)
            ->give(fn () => match (config('services.mida.provider', 'azure')) {
                default => new \App\Services\Mida\AzureOpenAIProvider(
                    maxTokens: (int) config('services.fine.max_tokens'),
                    // LF-100211 (R1) — espera longa em 429 só na FINE.
                    rateLimitBudgetSeconds: (int) config('services.fine.rate_limit_budget_seconds'),
                    rateLimitMaxAttempts: (int) config('services.fine.rate_limit_max_attempts'),
                    // LF-100211 (N1) — temperatura 0: a mesma FINE, os mesmos valores.
                    temperature: (float) config('services.fine.temperature'),
                    // LF-100211 (M1/O1) — JSON mode: nada de `{…},{…}` nem contas no value.
                    responseFormat: ['type' => 'json_object'],
                    // LF-100447 — a FINE lida como imagens demora mais de 60 s.
                    requestTimeoutSeconds: (int) config('services.fine.request_timeout_seconds'),
                ),
            });

        // LF-100211 (decisão André, 11/09) — o rascunho do relatório gasta a
        // mesma quota por minuto que a FINE (costuma ser gerado logo a seguir a
        // aplicá-la), por isso espera pelo 429 com a mesma política longa. O
        // limite de resposta e a temperatura continuam os da Mida.
        $this->app->when(\App\Services\Fine\FineReportWriter::class)
            ->needs(\App\Services\Mida\Contracts\MidaProvider::class)
            ->give(fn () => match (config('services.mida.provider', 'azure')) {
                default => new \App\Services\Mida\AzureOpenAIProvider(
                    rateLimitBudgetSeconds: (int) config('services.fine.rate_limit_budget_seconds'),
                    rateLimitMaxAttempts: (int) config('services.fine.rate_limit_max_attempts'),
                ),
            });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // LF-100160 — QUEUE_CONNECTION=sync é uma dependência de produção.
        // Sem worker de filas, um driver de filas a sério faz com que NENHUM
        // email seja entregue, em silêncio. Isto grita (log `error` → Sentry)
        // em vez de bloquear; ver App\Support\QueueWorkerGuard.
        QueueWorkerGuard::check();

        // LF-1135 — a simétrica: com os valores por omissão do tracking agora
        // vazios, produção SEM as variáveis definidas fica sem tags nenhumas,
        // em silêncio. Mesmo desenho (log `error` → Sentry, nunca uma exceção).
        MarketingTagsGuard::check();

        AboutCommand::add('Filas (LF-100160)', fn () => [
            'Worker' => QueueWorkerGuard::aboutLine(),
        ]);

        Model::preventLazyLoading(! app()->isProduction());
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Public, unauthenticated form + simulator endpoints. These have no auth
        // and (for the simulators) no CSRF, so they are the widest-open door on
        // the site — a per-IP cap is the baseline defence the #195 review asked
        // for (LF-100096). Generous enough for a real person filling forms.
        RateLimiter::for('public-forms', function (Request $request) {
            return Limit::perMinute(20)->by($request->ip());
        });

        // Marketing confirm / unsubscribe. TWO buckets, and it needs both.
        //
        // The per-token bucket is the one that protects the person: these are
        // one-per-address secrets, and a shared corporate IP (NAT / CGNAT /
        // email click-proxy) must never be able to rate-limit a genuine GDPR
        // unsubscribe by burning a bucket someone else filled.
        //
        // But the token is supplied by the caller and the route always has one,
        // so keyed on the token ALONE every distinct string opens a fresh
        // bucket — one host could hammer these endpoints without limit simply
        // by varying the token, and each request costs a DB lookup. The per-IP
        // bucket is therefore set well above what any real person clicking
        // links in their mail would reach, purely to cap that.
        RateLimiter::for('marketing-consent', fn (Request $request) => [
            Limit::perMinute(30)->by('marketing-consent-token:'.($request->route('token') ?: $request->ip())),
            Limit::perMinute(120)->by('marketing-consent-ip:'.$request->ip()),
        ]);
        // LF-100143 — as duas superfícies públicas de simulações. O grupo
        // `publico` não declara middleware nenhum e ambas estão isentas de CSRF
        // (bootstrap/app.php), por isso são alcançáveis com um único `curl` e
        // trivialmente scriptáveis. A consulta aceita um telemóvel, e o espaço
        // dos 9 dígitos dos telemóveis PT é enumerável.
        //
        // SOBRE A CHAVE DOS BALDES (LF-100138) — e isto MUDOU, leia-se antes de
        // mexer nos números.
        //
        // Estes valores foram escolhidos num mundo em que request->ip() devolvia
        // o IP do contentor do Traefik, igual para todos os visitantes do
        // planeta: o boot() chamava Request::setTrustedProxies(['*'], ...) e o
        // '*' do Symfony é lido como um IP/CIDR literal, não como wildcard
        // (IpUtils::checkIp('203.0.113.9', '*') === false), pelo que não se
        // confiava em proxy nenhum. Um balde "por IP" apertado não era então uma
        // proteção por cliente, era um balde único global — com 60/min, o 11.º
        // visitante legítimo do mundo levava 429. Daí os 300/600, folgados de
        // propósito.
        //
        // O LF-1129 (#241) ATERROU: a configuração dos proxies passou para
        // bootstrap/app.php (trustProxies) e request->ip() é hoje o IP real do
        // cliente. Ou seja, o balde por IP tornou-se pela primeira vez o que o
        // nome diz. Os números abaixo continuam os do mundo antigo e estão, por
        // isso, folgados de mais — apertá-los é trabalho do LF-100138, que
        // estava à espera exatamente disto e ficou desbloqueado. Não é para
        // fazer de passagem: mexer aqui muda quem leva 429 numa página pública.
        //
        // Os três baldes, então:
        //  - SESSÃO (10/min): é o que molda o utilizador real e o atacante que
        //    guarda cookies. Contorna-se simplesmente não guardando cookies —
        //    é essa a lacuna que o LF-100138 vai fechar, agora que pode.
        //  - IP (300/min): já é mesmo por cliente. Herdado do mundo antigo,
        //    onde coincidia com o balde global; a rever no LF-100138.
        //  - GLOBAL (600/min): chave constante, logo o único que um enumerador
        //    não consegue rodar. É o teto de verdade, posto ACIMA do balde por
        //    IP para que — agora que o LF-1129 aterrou — seja o martelo por
        //    cliente a bater primeiro e o global a apanhar só varreduras
        //    distribuídas.
        //
        // Nota de proporção: depois da projeção explícita em
        // publicSimulations(), enumerar telemóveis já quase não paga — a
        // resposta deixou de levar public_token, form_data e api_response. Estes
        // limites são defesa em profundidade, não o controlo principal, e é por
        // isso que se erra para o lado da disponibilidade.
        $sessionBucket = fn (Request $request, string $prefix) => $prefix.':'.
            ($request->hasSession() ? $request->session()->getId() : $request->ip());

        RateLimiter::for('public-simulation-lookup', fn (Request $request) => [
            Limit::perMinute(10)->by($sessionBucket($request, 'sim-lookup')),
            Limit::perMinute(300)->by('sim-lookup-ip:'.$request->ip()),
            Limit::perMinute(600)->by('sim-lookup-global'),
        ]);

        RateLimiter::for('public-simulation-contact', fn (Request $request) => [
            Limit::perMinute(10)->by($sessionBucket($request, 'sim-contact')),
            Limit::perMinute(300)->by('sim-contact-ip:'.$request->ip()),
            Limit::perMinute(600)->by('sim-contact-global'),
        ]);

        // LF-100143 — POST /api/real-estate/leads. Terceira superfície pública:
        // o beacon que a página de detalhe do imóvel dispara quando o visitante
        // carrega em "Contacta-me" (PropertyDetails.jsx). Não tem autenticação,
        // grava uma linha em real_estate_leads por pedido e aterra no quadro de
        // um consultor — sem limite nenhum, enche-se o CRM de lixo.
        //
        // Ao contrário das duas rotas acima, ESTA continua com CSRF (não está na
        // lista de exceções do bootstrap/app.php) e é chamada por axios, ou seja
        // tem sessão a sério — por isso o balde por sessão aqui é mesmo por
        // cliente, e não uma formalidade.
        //
        // Mesma forma e mesmos números das duas anteriores, e herdados da mesma
        // razão: foram escolhidos quando request->ip() era o IP do contentor do
        // Traefik para toda a gente, e um balde "por IP" apertado era na prática
        // um balde GLOBAL. Um `throttle:20,1` simples (que é por IP quando não há
        // autenticação — ThrottleRequests::resolveRequestSignature) daria 20/min
        // para o planeta inteiro: bastava alguém pedir um token CSRF e mandar 21
        // pedidos por minuto para calar a captação de leads do site todo, em
        // silêncio. Trocaríamos um CRM sujo (visível, recuperável) por leads
        // perdidas (invisíveis).
        //
        // Com o LF-1129 (#241) aterrado, request->ip() já é o IP do cliente e
        // esse risco deixou de existir nesta forma — os tetos podem ser
        // revistos, no LF-100138 e não aqui.
        // LF-100244 — a proposta de compra pelo link público é a porta mais
        // aberta da F5: escrita anónima, num link feito para circular com o
        // anúncio. DOIS baldes, pelas mesmas razões do `marketing-consent`:
        //
        //  - por TOKEN, para que um IP partilhado (NAT/CGNAT de um escritório,
        //    um proxy de cliques de email) não consiga impedir um comprador
        //    genuíno de enviar a proposta dele gastando o balde de outro;
        //  - por IP, folgado, porque o token vem de quem chama e variá-lo
        //    abriria baldes novos sem limite — cada pedido custa uma consulta.
        //
        // Dez por minuto no mesmo link é muito acima do que uma pessoa a
        // preencher um formulário alcança, e bem abaixo do que serve para
        // encher o ecrã do consultor de propostas falsas.
        RateLimiter::for('public-real-estate-offer', fn (Request $request) => [
            Limit::perMinute(10)->by('re-offer-token:'.($request->route('token') ?: $request->ip())),
            Limit::perMinute(60)->by('re-offer-ip:'.$request->ip()),
        ]);

        // LF-100244 (M3 da revisão) — o CPCV assinado que chega de fora é um
        // upload ANÓNIMO de 16 MB. O raciocínio do tecto foi escrito ao lado,
        // para a proposta, e não tinha sido aplicado aqui.
        //
        // Os números são mais apertados do que os da proposta e por uma razão:
        // este link vai para UMA pessoa, não circula com o anúncio, e um envio
        // substitui o anterior. Ninguém legítimo precisa de mais do que isto —
        // corrigir um PDF errado são dois ou três envios, não trinta.
        RateLimiter::for('public-real-estate-cpcv', fn (Request $request) => [
            Limit::perMinute(5)->by('re-cpcv-token:'.($request->route('token') ?: $request->ip())),
            Limit::perMinute(30)->by('re-cpcv-ip:'.$request->ip()),
        ]);

        // LF-1459 — a resposta do cliente ao email do processo: o mesmo
        // raciocínio do CPCV (upload anónimo, link de uma pessoa, uma resposta).
        RateLimiter::for('public-client-email-reply', fn (Request $request) => [
            Limit::perMinute(5)->by('client-reply-token:'.($request->route('token') ?: $request->ip())),
            Limit::perMinute(30)->by('client-reply-ip:'.$request->ip()),
        ]);

        RateLimiter::for('public-real-estate-lead', fn (Request $request) => [
            Limit::perMinute(10)->by($sessionBucket($request, 'lead')),
            Limit::perMinute(300)->by('lead-ip:'.$request->ip()),
            Limit::perMinute(600)->by('lead-global'),
        ]);

        // LF-264 — simulador de crédito. Cada submissão/refresh pode abrir
        // chamadas SOAP síncronas ao segurador (5 s de connect + 12 s de
        // timeout, num worker PHP-FPM), por isso as duas superfícies são
        // limitadas.
        //
        // Chave: a SESSÃO, não o IP — escolha feita quando os trusted proxies
        // ainda não estavam corrigidos e request->ip() devolvia o IP do
        // contentor do Traefik para TODOS os visitantes, o que fazia de um balde
        // por IP um balde global onde a 11.ª pessoa do mundo levava 429. O teto
        // por IP ficou cá, deliberadamente folgado, só para apanhar um martelo.
        //
        // O LF-1129 (#241) já aterrou e request->ip() é agora o IP real do
        // cliente, portanto estes números estão folgados de mais — a revisão é
        // do LF-100138, junto com as três superfícies públicas acima, e não
        // deve ser feita a solo neste bloco.
        RateLimiter::for('credit-simulator-store', fn (Request $request) => [
            Limit::perMinute(10)->by($sessionBucket($request, 'cs-store')),
            Limit::perMinute(300)->by('cs-store-ip:'.$request->ip()),
        ]);

        RateLimiter::for('credit-simulator-results', fn (Request $request) => [
            // B-1 (defesa em profundidade): as cotações — sucessos E falhas — já
            // ficam em sessão, por isso um refresh não chega ao segurador; este
            // teto é o que impede um dedo no F5 de consumir workers na mesma.
            Limit::perMinute(30)->by($sessionBucket($request, 'cs-results')),
            Limit::perMinute(600)->by('cs-results-ip:'.$request->ip()),
        ]);

        // LF-100512 — callbacks do worker das reuniões da Mida (sem sessão). O
        // balde é por TOKEN apresentado (o worker manda lotes de poucos em
        // poucos segundos; 120/min chega com folga), não por uuid: quem conhece
        // um uuid mas não o token não esgota o balde do worker verdadeiro. Por
        // IP, um teto para quem tente adivinhar tokens.
        RateLimiter::for('mida-meet-callback', fn (Request $request) => [
            Limit::perMinute(120)->by('mida-meet-token:'.hash('sha256', (string) $request->bearerToken())),
            Limit::perMinute(600)->by('mida-meet-ip:'.$request->ip()),
        ]);

        // M-5 — o simulador interno também cota o seguro (SOAP de 12 s por
        // cenário). Aqui há utilizador autenticado, portanto o balde é mesmo
        // por pessoa.
        RateLimiter::for('credit-simulator-internal', fn (Request $request) => Limit::perMinute(20)
            ->by('cs-internal:'.($request->user()?->id ?: $sessionBucket($request, 'guest'))));

        // LF-100482 — um `throttle:N,M` sem nome usa a mesma chave (user id, ou
        // IP em visitantes) em TODAS as rotas, logo partilha UM contador: os
        // heartbeats do vídeo (~1 a cada 4 s) esgotavam a quota e o primeiro
        // `POST tickets` do minuto dava 429. Um limitador com nome por família
        // de rotas mantém o mesmo N/minuto de antes, mas independente. Chave:
        // utilizador autenticado, senão IP (como o throttle sem nome).
        foreach ([
            'microsite-contact' => 10,
            'rgpd-whatsapp-consent' => 10,
            'mida-assets-upload' => 10,
            'process-whatsapp-save-document' => 30,
            'process-notes' => 20,
            'process-client-email-send' => 20,
            'process-email-connect' => 5,
            'process-email-sync' => 6,
            'process-email-send' => 20,
            'process-email-summarize' => 10,
            'whatsapp-webhook-verify' => 30,
            'whatsapp-webhook-handle' => 300,
            'tickets-store' => 10,
            'tickets-comment' => 30,
            'academy-video-progress' => 40,
            'email-verification-verify' => 6,
            'email-verification-send' => 6,
            // LF-100512 — enviar a Mida a uma reunião e os botões do painel.
            'mida-meetings-store' => 10,
            'mida-meetings-action' => 30,
        ] as $name => $perMinute) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute($perMinute)
                ->by($request->user()?->id ?: $request->ip()));
        }

        // O SuperAdmin passa em todas as habilidades FORA do catálogo de
        // capacidades (policies: AcademyCandidatePolicy, HousePolicy;
        // «manage mida visual assets»), como sempre passou.
        //
        // LF-100495 (decisão do André, 07/10): nas capacidades do catálogo
        // responde pela sua matriz, como qualquer outro papel. O CapabilitiesSeeder
        // dá-lhe o que as rotas lhe dão hoje; sem esta exceção, trocar um
        // `role:CEO|FinancialDirector` por `can:` abria-lhe comissões,
        // processos, o painel da equipa…
        Gate::before(function ($user, $ability) {
            if (CapabilityCatalogue::describe((string) $ability) !== null) {
                return null;
            }

            return $user->hasRole('SuperAdmin') ? true : null;
        });

        // Configure Sanctum stateful domains for API authentication
        // This allows session-based auth to work on the server
        $appUrl = config('app.url');
        if ($appUrl) {
            $domain = parse_url($appUrl, PHP_URL_HOST);
            if ($domain) {
                // Set Sanctum stateful domains
                config(['sanctum.stateful' => [
                    $domain,
                    'localhost',
                    '127.0.0.1',
                    '::1',
                ]]);
            }
        }

        // NOTE: trusted proxies are configured in bootstrap/app.php via
        // $middleware->trustProxies(). This used to be a raw
        // Request::setTrustedProxies(['*'], …) here, which never worked: Symfony has
        // no '*' wildcard (only Laravel's TrustProxies middleware translates it), and
        // that middleware resets the trusted-proxy list on every request anyway — so
        // the call was both wrong and dead. See LF-1129.

        // NOTE: App\Listeners\LogProposalEmail (proposal email ledger) is wired
        // by Laravel's event auto-discovery — do NOT also register it here or
        // every email gets logged twice.

        // Redirect every outgoing email to a single inbox (test/staging only).
        // Set MAIL_OVERRIDE_RECIPIENT in .env to enable. Optional MAIL_OVERRIDE_SUBJECT_PREFIX
        // tags the subject so test mail is easy to spot.
        //
        // Read through config(), NEVER env(): `php artisan config:cache` skips
        // LoadEnvironmentVariables, so an env() call outside config/ returns null
        // once the config is cached — the !empty() guard would read "not
        // configured" and this redirect would silently switch itself off on a box
        // running a production dump. config/mail.php holds the env() default.
        $overrideRecipient = config('mail.override.recipient');
        if (!empty($overrideRecipient)) {
            $subjectPrefix = config('mail.override.subject_prefix', '[TESTE] ');

            Event::listen(function (MessageSending $event) use ($overrideRecipient, $subjectPrefix) {
                $message = $event->message;

                $originalTo = collect($message->getTo() ?? [])->map(fn ($addr) => $addr->getAddress())->implode(', ');
                $originalCc = collect($message->getCc() ?? [])->map(fn ($addr) => $addr->getAddress())->implode(', ');
                $originalBcc = collect($message->getBcc() ?? [])->map(fn ($addr) => $addr->getAddress())->implode(', ');

                $headers = $message->getHeaders();
                if ($originalTo !== '') {
                    $headers->addTextHeader('X-Original-To', $originalTo);
                }
                if ($originalCc !== '') {
                    $headers->addTextHeader('X-Original-Cc', $originalCc);
                }
                if ($originalBcc !== '') {
                    $headers->addTextHeader('X-Original-Bcc', $originalBcc);
                }

                $message->to($overrideRecipient);
                $message->cc();
                $message->bcc();

                if ($subjectPrefix !== '' && !str_starts_with((string) $message->getSubject(), $subjectPrefix)) {
                    $message->subject($subjectPrefix . $message->getSubject());
                }
            });
        }
    }
}
