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

        // Mida AI agent. LF-100059 — the bare MidaProvider is Azure: each AI
        // consumer picks its own provider in MidaProviderFactory::CONSUMERS,
        // and only MidaChatService follows MIDA_AI_PROVIDER (#761 review, H2).
        // Nested lifecycle calls share lock ordering and erasure ownership for
        // this request/job, without retaining user state across requests.
        $this->app->scoped(\App\Services\Mida\MidaFragmentStore::class);
        Event::listen(\Illuminate\Database\Events\TransactionRolledBack::class, static function ($event): void {
            if (app()->resolved(\App\Services\Mida\MidaFragmentStore::class)) {
                app(\App\Services\Mida\MidaFragmentStore::class)->transactionRolledBack($event);
            }
        });
        $this->app->bind(
            \App\Services\Mida\Contracts\MidaProvider::class,
            fn () => \App\Services\Mida\MidaProviderFactory::forFeature(\App\Services\Mida\MidaProviderFactory::AZURE_ONLY)
        );

        // LF-1661 (D1 b) — fotografias do chat lidas pelo modelo de visão do
        // Azure da Mida; os testes trocam por um falso.
        $this->app->bind(
            \App\Services\Mida\Attachments\Contracts\MidaImageReader::class,
            \App\Services\Mida\Attachments\AzureMidaImageReader::class
        );

        // LF-1465 — a transcrição das notas de voz do WhatsApp (Azure Speech);
        // os testes trocam-no por um falso.
        $this->app->bind(
            \App\Services\Speech\SpeechTranscriber::class,
            \App\Services\Speech\AzureSpeechTranscriber::class
        );

        // LF-1558 — o Estúdio de Marketing desenha pelo Azure OpenAI; os testes
        // ligam um falso a este contrato. LF-101136: com uma segunda via
        // configurada (MARKETING_STUDIO_IMAGE_FALLBACK_DEPLOYMENT) passa por ela
        // quando a primeira não responde; sem ela, o mesmo de sempre.
        $this->app->bind(
            \App\Services\MarketingStudio\Contracts\ImageGenerator::class,
            function () {
                $primary = new \App\Services\MarketingStudio\AzureOpenAIImageGenerator;
                if (! filled(config('services.marketing_studio.image_fallback.deployment'))) {
                    return $primary;
                }

                return new \App\Services\MarketingStudio\FallbackImageGenerator(
                    $primary,
                    new \App\Services\MarketingStudio\AzureOpenAIImageGenerator('services.marketing_studio.image_fallback'),
                );
            }
        );

        // Ticket decisions require JSON, with no fallback request or automatic retry.
        $this->app->bind(\App\Services\Tickets\MidaTicketSuggestionService::class, function ($app) {
            $provider = $app->make(\App\Services\Mida\Contracts\MidaProvider::class);
            // LF-100059 — the real provider is chosen by MIDA_TICKET_DRAFTS_PROVIDER,
            // not by the chat's; a fake bound by a test is kept as is.
            $provider = \App\Services\Mida\MidaProviderFactory::forConsumer(\App\Services\Tickets\MidaTicketSuggestionService::class, $provider, [
                'maxTokens' => min(700, (int) config('services.mida.max_tokens', 700)),
                'rateLimitBudgetSeconds' => 0,
                'rateLimitMaxAttempts' => 1,
                'responseFormat' => ['type' => 'json_object'],
                'responseFormatFallback' => false,
            ]);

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
        // LF-100612 (decisão André, 04/11) — com MIDA_FINE_PROVIDER=fireworks lê o
        // Fireworks (por omissão é o Azure, André 05/11) e, se falhar, o Azure com as opções de sempre. O
        // serviço é construído aqui (e não por contexto do MidaProvider) porque
        // recebe dois providers.
        $this->app->bind(\App\Services\Fine\FineExtractionService::class, function ($app) {
            $azure = [
                'maxTokens' => (int) config('services.fine.max_tokens'),
                // LF-100211 (R1) — espera longa em 429 só na FINE.
                'rateLimitBudgetSeconds' => (int) config('services.fine.rate_limit_budget_seconds'),
                'rateLimitMaxAttempts' => (int) config('services.fine.rate_limit_max_attempts'),
                // LF-100211 (N1) — temperatura 0: a mesma FINE, os mesmos valores.
                'temperature' => (float) config('services.fine.temperature'),
                // LF-100211 (M1/O1) — JSON mode: nada de `{…},{…}` nem contas no value.
                'responseFormat' => ['type' => 'json_object'],
                // LF-100447 — a FINE lida como imagens demora mais de 60 s.
                'requestTimeoutSeconds' => (int) config('services.fine.request_timeout_seconds'),
            ];
            // LF-100612 — o Fireworks: limite de resposta próprio (o raciocínio
            // do modelo conta para ele), ~60 s por pedido e UMA tentativa num
            // 429 — o Azure está à espera, não vale a pena esperar pelo Fireworks.
            $fireworks = [
                'maxTokens' => (int) config('services.fine.fireworks_max_tokens'),
                'rateLimitBudgetSeconds' => 0,
                'rateLimitMaxAttempts' => 1,
                'temperature' => (float) config('services.fine.temperature'),
                'responseFormat' => ['type' => 'json_object'],
                'requestTimeoutSeconds' => (int) config('services.fine.fireworks_timeout_seconds'),
            ];
            [$provider, $fallback] = \App\Services\Mida\MidaProviderFactory::forFine($azure, $fireworks);

            return new \App\Services\Fine\FineExtractionService(
                $provider,
                $app->make(\App\Services\Fine\FineFieldMapper::class),
                fallbackProvider: $fallback,
            );
        });

        // LF-1509 — a leitura do Cartão de Cidadão do formando usa o mesmo
        // deployment, com temperatura 0 e JSON mode como a FINE: a mesma
        // imagem dá os mesmos valores. Resposta curta (cinco campos).
        // Corre no GET da página do formando (um worker do Apache em mod_php
        // fica preso enquanto espera), por isso: UMA tentativa, sem esperar o
        // Retry-After de um 429 (rateLimitMaxAttempts 1), e 20 s por pedido.
        // Falhar só deixa o formulário a pedir o que falta.
        $this->app->when(\App\Services\Academy\CitizenCardReader::class)
            ->needs(\App\Services\Mida\Contracts\MidaProvider::class)
            // LF-1846 (t40 a1 MED) — the same setting as the shared CC reader it
            // extends: MIDA_VISION_CC_* moves both, never one without the other.
            ->give(fn () => \App\Services\Mida\MidaProviderFactory::forFeature('vision_cc', [
                'maxTokens' => 400,
                'rateLimitMaxAttempts' => 1,
                'temperature' => 0.0,
                'responseFormat' => ['type' => 'json_object'],
                'requestTimeoutSeconds' => \App\Services\Academy\CitizenCardReader::REQUEST_TIMEOUT_SECONDS,
            ]));

        // LF-1556 — o leitor partilhado do CC na emissão de propostas: o mesmo
        // deployment, temperatura 0 e JSON mode, dados sensíveis (nada do pedido
        // nem da resposta vai para o log do fornecedor), UMA tentativa e 30 s —
        // o consultor está à espera no passo do CC, e falhar só deixa o
        // formulário por preencher à mão.
        $this->app->when(\App\Services\CitizenCard\CitizenCardReader::class)
            ->needs(\App\Services\Mida\Contracts\MidaProvider::class)
            // LF-1846 — Azure unless MIDA_VISION_CC_PROVIDER/MODEL say otherwise.
            ->give(fn () => \App\Services\Mida\MidaProviderFactory::forFeature('vision_cc', [
                'maxTokens' => 500,
                'rateLimitBudgetSeconds' => 0,
                'rateLimitMaxAttempts' => 1,
                'temperature' => 0.0,
                'responseFormat' => ['type' => 'json_object'],
                'requestTimeoutSeconds' => 30,
                'sensitiveData' => true,
            ]));

        // LF-100211 (decisão André, 11/09) — o rascunho do relatório gasta a
        // mesma quota por minuto que a FINE (costuma ser gerado logo a seguir a
        // aplicá-la), por isso espera pelo 429 com a mesma política longa. O
        // limite de resposta e a temperatura continuam os da Mida.
        // LF-100059 — Azure por omissão (dados da FINE); LF-1846: MIDA_FINE_REPORT_*.
        $this->app->when(\App\Services\Fine\FineReportWriter::class)
            ->needs(\App\Services\Mida\Contracts\MidaProvider::class)
            ->give(fn () => \App\Services\Mida\MidaProviderFactory::forFeature('fine_report', [
                'rateLimitBudgetSeconds' => (int) config('services.fine.rate_limit_budget_seconds'),
                'rateLimitMaxAttempts' => (int) config('services.fine.rate_limit_max_attempts'),
            ]));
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

        // LF-100486 — o provider de utilizadores sobe o custo do bcrypt no
        // login por UPDATE direto, sem alargar a guarda das passwords
        // (config/auth.php, driver `eloquent-rehash`).
        \Illuminate\Support\Facades\Auth::provider('eloquent-rehash', fn ($app, array $config) => new \App\Auth\RehashingUserProvider($app['hash'], $config['model']));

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

        // LF-1465 — «Transcrever» (cada chamada ao Azure custa dinheiro): 20/min por
        // utilizador, contador só desta rota.
        RateLimiter::for('whatsapp-transcribe', fn (Request $request) => Limit::perMinute(20)->by('whatsapp-transcribe:' . ($request->user()?->id ?? $request->ip())));

        // Public, unauthenticated form + simulator endpoints. These have no auth
        // and (for the simulators) no CSRF, so they are the widest-open door on
        // the site — a per-IP cap is the baseline defence the #195 review asked
        // for (LF-100096). Generous enough for a real person filling forms.
        RateLimiter::for('public-forms', function (Request $request) {
            return Limit::perMinute(20)->by($request->ip());
        });

        // LF-100558 — GET /sessao/utilizador, a pergunta da guarda do botão
        // Voltar (lib/historyGuard.js). É pública (responde null sem sessão) e
        // cada pedido de visitante abre uma sessão: com limite, por utilizador
        // ou por IP. 60/min é muito acima de quem carrega em Voltar; um 429 faz
        // o browser recarregar a página em vez de mostrar a guardada.
        RateLimiter::for('session-user', fn (Request $request) => Limit::perMinute(60)->by(
            $request->user() ? 'session-user:'.$request->user()->id : 'session-user-ip:'.$request->ip()
        ));

        // LF-1676 — os passos de uma corrida da Mida no browser (um por clique ou
        // download). Balde próprio por utilizador, 60/min como antes (o throttle
        // sem nome que o #1026 trouxe partilhava a chave com os outros sem nome).
        RateLimiter::for('mida-browser-step', fn (Request $request) => Limit::perMinute(60)->by(
            $request->user() ? 'mida-browser-step:'.$request->user()->id : 'mida-browser-step-ip:'.$request->ip()
        ));

        // LF-1919 — a voz em tempo real: sessões efémeras e as ferramentas que o
        // modelo chama a meio da conversa. Balde próprio por utilizador, por minuto
        // MIDA_REALTIME_RATE_PER_MINUTE; o limite diário da Mida (MidaDailyLimit)
        // aplica-se por cima, como no chat.
        RateLimiter::for('mida-realtime', fn (Request $request) => Limit::perMinute(\App\Services\Mida\MidaRealtimeSession::ratePerMinute())->by(
            $request->user() ? 'mida-realtime:'.$request->user()->id : 'mida-realtime-ip:'.$request->ip()
        ));
        // LF-1919 — o uso que o browser comunica de cada resposta (response.done).
        RateLimiter::for('mida-realtime-usage', fn (Request $request) => Limit::perMinute(\App\Services\Mida\MidaRealtimeSession::usageRatePerMinute())->by(
            $request->user() ? 'mida-realtime-usage:'.$request->user()->id : 'mida-realtime-usage-ip:'.$request->ip()
        ));
        // LF-101111 — the spoken turns the browser saves in the history (two per exchange).
        RateLimiter::for('mida-realtime-turns', fn (Request $request) => Limit::perMinute(\App\Services\Mida\MidaRealtimeSession::turnsRatePerMinute())->by(
            $request->user() ? 'mida-realtime-turns:'.$request->user()->id : 'mida-realtime-turns-ip:'.$request->ip()
        ));

        // LF-100649 — consultas de profissões/perguntas do simulador de
        // Acidentes Pessoais (falam com a Real Vida, também usadas pelo staff).
        // Balde próprio, por utilizador ou IP; 60/min cobre muito bem uma
        // cotação (1 lista + 1 pedido por profissão escolhida).
        RateLimiter::for('simulator-lookups', fn (Request $request) => Limit::perMinute(60)->by(
            $request->user() ? 'simulator-lookups:'.$request->user()->id : 'simulator-lookups-ip:'.$request->ip()
        ));
        // LF-100648 — POST /redefinir-password (token + email + password nova)
        // é público. Por IP: um balde por email deixaria qualquer pessoa
        // bloquear a reposição de outra. 6/min chega para quem erra a
        // confirmação.
        RateLimiter::for('password-reset-submit', fn (Request $request) => Limit::perMinute(6)
            ->by('password-reset-submit:'.$request->ip()));

        // LF-100683 — POST /recuperar-password (pedir o link) também é
        // público. O Laravel só trava a mesma conta (1/min): sem isto, uma
        // máquina disparava pedidos para muitos emails diferentes e enchia o
        // servidor de email (que já baniu o IP partilhado). Por IP, 6/min, com
        // balde próprio (não gasta o do password-reset-submit). A resposta é o
        // erro do próprio formulário, não uma página 429, e não depende do
        // email: não revela se a conta existe.
        RateLimiter::for('password-reset-request', fn (Request $request) => Limit::perMinute(6)
            ->by('password-reset-request:'.$request->ip())
            ->response(fn () => back()->withErrors([
                'email' => 'Demasiados pedidos. Tente novamente daqui a um minuto.',
            ])));

        // LF-319 — the recruitment form stores a CV (up to 5 MB) per submission:
        // public-forms alone allowed ~190 GB/day per IP onto the private disk.
        // Per IP only, counting every submission. The per-EMAIL allowance lives in
        // RecrutamentoController and counts only stored candidacies: a key here
        // would let anyone who knows an address lock that candidate out.
        // The answer is the form's own error, not a bare 429 page.
        RateLimiter::for('recruitment-form', function (Request $request) {
            return Limit::perHour(max(1, (int) config('academy.recruitment_form_per_ip_per_hour')))
                ->by('ip:' . $request->ip())
                ->response(fn () => back()->withErrors([
                    'email' => 'Recebemos várias candidaturas num curto espaço de tempo. Por favor, tente novamente mais tarde.',
                ])->withInput($request->except('curriculo')));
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
        // SOBRE A CHAVE DOS BALDES (LF-100138).
        //
        // Os números antigos (sessão 10 + IP 300 + global 600) foram escolhidos
        // quando request->ip() era o IP do contentor do Traefik para todos os
        // visitantes (o '*' do Request::setTrustedProxies é lido pelo Symfony
        // como IP literal, não como wildcard): um balde "por IP" apertado era
        // um balde GLOBAL, e o 11.º visitante do mundo levava 429. Com o
        // LF-1129 (#241) a configuração passou para bootstrap/app.php e
        // request->ip() é o IP real do cliente — o balde por IP passa a ser o
        // controlo principal e o global o teto de recurso.
        //
        // Os três baldes, então:
        //  - CLIENTE (10/min): a sessão, mas SÓ quando o pedido a trouxe no
        //    cookie (sessão retomada). Um cliente sem cookies recebe uma sessão
        //    nova a cada pedido, e com ela um balde novo — era assim que um
        //    robô sem cookies passava ao lado deste teto. Sem cookie, o balde
        //    passa a ser o IP: o robô leva 429 ao 11.º pedido. Quem está no
        //    browser carrega a página antes de submeter e traz sempre o cookie.
        //  - IP (30-90/min, por superfície): o teto de um IP inteiro, com
        //    cookies ou sem eles. Folgado o suficiente para um escritório atrás
        //    de um NAT (a L&F tem várias pessoas no mesmo IP), cada uma com o
        //    seu balde de cliente; apertado o suficiente para um robô que
        //    rode sessões não chegar às centenas.
        //  - GLOBAL (600/min): chave constante, logo o único que um enumerador
        //    com muitos IPs não consegue rodar. Fica ACIMA da soma de alguns
        //    IPs, para apanhar só varreduras distribuídas.
        //
        // Nota de proporção: depois da projeção explícita em
        // publicSimulations(), enumerar telemóveis já quase não paga — a
        // resposta deixou de levar public_token, form_data e api_response.
        $clientBucket = function (Request $request, string $prefix): string {
            $resumed = $request->hasSession()
                && $request->cookies->get(config('session.cookie')) === $request->session()->getId();

            return $prefix.':'.($resumed ? $request->session()->getId() : 'ip:'.$request->ip());
        };

        RateLimiter::for('public-simulation-lookup', fn (Request $request) => [
            Limit::perMinute(10)->by($clientBucket($request, 'sim-lookup')),
            Limit::perMinute(60)->by('sim-lookup-ip:'.$request->ip()),
            Limit::perMinute(600)->by('sim-lookup-global'),
        ]);

        RateLimiter::for('public-simulation-contact', fn (Request $request) => [
            Limit::perMinute(10)->by($clientBucket($request, 'sim-contact')),
            Limit::perMinute(30)->by('sim-contact-ip:'.$request->ip()),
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
        // esse risco deixou de existir nesta forma: o LF-100138 apertou o
        // balde por IP para 60/min (a definição está mais abaixo).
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
        // LF-1560 (fatia 2) — a página consulta o estado da sessão a cada
        // poucos segundos enquanto o robô trabalha (~5 min no máximo): 60/min
        // por link chega para isso e para abrir/cancelar; o tecto de sessões
        // por dia está no serviço (portal_robot.stream.daily_limit).
        RateLimiter::for('public-portal-robot', fn (Request $request) => [
            Limit::perMinute(60)->by('portal-robot-token:'.($request->route('token') ?: $request->ip())),
            Limit::perMinute(120)->by('portal-robot-ip:'.$request->ip()),
        ]);
        // Os callbacks vêm de um só serviço (um IP) com várias sessões.
        RateLimiter::for('portal-robot-callback', fn (Request $request) => [
            Limit::perMinute(120)->by('portal-robot-cb:'.($request->route('uuid') ?: $request->ip())),
        ]);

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

        // LF-100876 — as outras escritas por link com token (documentos do
        // processo, documentos do imóvel, contrato de angariação, RGPD, escolha
        // do banco/proposta) não tinham tecto: quem tivesse o link podia encher
        // o disco ou remexer uploads sem limite. Mesma forma da proposta e do
        // CPCV: um balde por LINK (um NAT partilhado não bloqueia um cliente
        // genuíno) e um tecto por IP (variar o token abriria baldes novos).
        //
        // Uploads e remoções: o cliente carrega muitos documentos seguidos
        // (o pedido de documentos tem 10+ linhas por titular), por isso 30 por
        // minuto no mesmo link, 120 no IP.
        // A chave do balde leva um hash do token, nunca o token: as chaves de
        // cache podem acabar em logs, e o token é a única credencial da página.
        $tokenKey = fn (Request $request) => ($t = $request->route('token')) ? hash('sha256', (string) $t) : $request->ip();
        // The upload pages send one request per file, so picking more than 30
        // files at once trips the limit mid-batch. An Inertia request gets the
        // same field error the page already shows (instead of one raw 429 modal
        // per extra file); anything else keeps the plain 429.
        $tooManyUploads = function (Request $request, array $headers) {
            if (! $request->header('X-Inertia')) {
                throw new \Illuminate\Http\Exceptions\ThrottleRequestsException('Too Many Attempts.', null, $headers);
            }

            // LF-1835 — no pedido de documentos, volta à página do pedido e não
            // ao `back()`: sem Referer, o «anterior» pode ser o PDF aberto
            // noutro separador, e o aviso perdia-se a caminho do ficheiro.
            $to = str_starts_with((string) $request->route()?->getName(), 'public.docs.')
                ? redirect()->route('public.docs.show', ['token' => $request->route('token')])
                : back();

            return $to->withErrors([
                'file' => 'Está a enviar muitos ficheiros seguidos. Aguarde um minuto e carregue os restantes.',
            ]);
        };
        RateLimiter::for('public-token-upload', fn (Request $request) => [
            Limit::perMinute(30)->by('token-upload:'.$tokenKey($request))->response($tooManyUploads),
            Limit::perMinute(120)->by('token-upload-ip:'.$request->ip())->response($tooManyUploads),
        ]);
        // LF-100646 — o contrato de angariação é UM ficheiro de uma pessoa (o
        // raciocínio do CPCV): 5 por minuto no link, 30 no IP. Soma-se ao
        // public-token-upload na mesma rota; corre o mais apertado. Chave com hash.
        RateLimiter::for('public-real-estate-listing-contract', fn (Request $request) => [
            Limit::perMinute(5)->by('re-contract-token:'.$tokenKey($request))->response($tooManyUploads),
            Limit::perMinute(30)->by('re-contract-ip:'.$request->ip())->response($tooManyUploads),
        ]);
        // Ações de um clique (aceitar/recusar RGPD, submeter, escolher): uma
        // pessoa faz uma ou duas; 10 por minuto no link, 60 no IP.
        RateLimiter::for('public-token-action', fn (Request $request) => [
            Limit::perMinute(10)->by('token-action:'.$tokenKey($request)),
            Limit::perMinute(60)->by('token-action-ip:'.$request->ip()),
        ]);
        // Leituras: tecto por IP em qualquer GET/HEAD de /publico/ com {token}
        // (tentar adivinhar links). Posto no grupo /publico inteiro; tudo o
        // resto do grupo (simuladores, escritas, que têm o seu limitador) fica
        // sem limite AQUI. 120/min chega para a página de documentos com o
        // robô a consultar o estado de poucos em poucos segundos.
        RateLimiter::for('public-token-view', fn (Request $request) => in_array($request->method(), ['GET', 'HEAD'], true) && $request->route('token') !== null
            ? Limit::perMinute(120)->by('token-view-ip:'.$request->ip())
            : Limit::none());

        RateLimiter::for('public-real-estate-lead', fn (Request $request) => [
            Limit::perMinute(10)->by($clientBucket($request, 'lead')),
            Limit::perMinute(60)->by('lead-ip:'.$request->ip()),
            Limit::perMinute(600)->by('lead-global'),
        ]);

        // LF-264 — simulador de crédito. Cada submissão/refresh pode abrir
        // chamadas SOAP síncronas ao segurador (5 s de connect + 12 s de
        // timeout, num worker PHP-FPM), por isso as duas superfícies são
        // limitadas.
        //
        // Chave (LF-100138): o balde de cliente acima — sessão retomada, ou o
        // IP quando o pedido não traz cookie — mais um teto por IP de 30/min
        // (submissões) e 90/min (resultados). Um robô sem cookies deixa de
        // ter um balde novo a cada pedido; um escritório atrás de um NAT
        // continua a ter um balde de 10 por pessoa, até 30 por minuto no IP.
        RateLimiter::for('credit-simulator-store', fn (Request $request) => [
            Limit::perMinute(10)->by($clientBucket($request, 'cs-store')),
            Limit::perMinute(30)->by('cs-store-ip:'.$request->ip()),
        ]);

        RateLimiter::for('credit-simulator-results', fn (Request $request) => [
            // B-1 (defesa em profundidade): as cotações — sucessos E falhas — já
            // ficam em sessão, por isso um refresh não chega ao segurador; este
            // teto é o que impede um dedo no F5 de consumir workers na mesma.
            Limit::perMinute(30)->by($clientBucket($request, 'cs-results')),
            Limit::perMinute(90)->by('cs-results-ip:'.$request->ip()),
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

        // LF-1843 — a porta de canais da Mida: 20 turnos/10 min por conta externa
        // (canal + id) e 200/dia por utilizador ligado — só para pedidos com a
        // assinatura certa, para quem não tem a chave não gastar o balde de uma
        // conta verdadeira — e um teto por IP para tudo o resto.
        RateLimiter::for('mida-channel-inbound', function (Request $request) {
            $limits = [Limit::perMinute(300)->by('mida-channel-ip:'.$request->ip())];
            $who = \App\Http\Controllers\MidaChannelInboundController::signedAccount($request);
            if ($who !== null) {
                $limits[] = Limit::perMinutes(10, 20)->by('mida-channel:'.hash('sha256', $who['channel'].'|'.$who['account']));
                if ($who['user_id'] !== null) {
                    $limits[] = Limit::perDay(200)->by('mida-channel-user:'.$who['user_id']);
                }
            }

            return $limits;
        });

        // LF-100445 — o worker dos vídeos de formação devolve um resultado por
        // vídeo (poucos por minuto). Mesmo desenho do de cima: por token e por IP.
        RateLimiter::for('academy-video-callback', fn (Request $request) => [
            Limit::perMinute(60)->by('academy-video-token:'.hash('sha256', (string) $request->bearerToken())),
            Limit::perMinute(300)->by('academy-video-ip:'.$request->ip()),
        ]);

        // M-5 — o simulador interno também cota o seguro (SOAP de 12 s por
        // cenário). Aqui há utilizador autenticado, portanto o balde é mesmo
        // por pessoa.
        RateLimiter::for('credit-simulator-internal', fn (Request $request) => Limit::perMinute(20)
            ->by('cs-internal:'.($request->user()?->id ?: $clientBucket($request, 'guest'))));

        // LF-100482 — um `throttle:N,M` sem nome usa a mesma chave (user id, ou
        // IP em visitantes) em TODAS as rotas, logo partilha UM contador: os
        // heartbeats do vídeo (~1 a cada 4 s) esgotavam a quota e o primeiro
        // `POST tickets` do minuto dava 429. Um limitador com nome por família
        // de rotas mantém o mesmo N/minuto de antes, mas independente. Chave:
        // utilizador autenticado, senão IP (como o throttle sem nome).
        foreach ([
            'microsite-contact' => 10,
            'rgpd-whatsapp-consent' => 10,
            // LF-252 / LF-100642 — retirada do RGPD e envio do código que a confirma.
            'rgpd-withdrawal' => 10,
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
            // LF-100054 — webhook dos lead ads da Meta: o mesmo raciocínio do
            // WhatsApp (a Meta reenvia um 429, nada se perde).
            'meta-leads-webhook-verify' => 30,
            'meta-leads-webhook-handle' => 300,
            'tickets-store' => 10,
            'tickets-comment' => 30,
            'academy-video-progress' => 40,
            'email-verification-verify' => 6,
            'email-verification-send' => 6,
            // LF-100154 — guardar o perfil (pode mandar um link ao email novo;
            // o limite por pessoa de emails de verificação está no User).
            'profile-update' => 10,
            // LF-100512 — enviar a Mida a uma reunião e os botões do painel.
            'mida-meetings-store' => 10,
            'mida-meetings-action' => 30,
            // LF-1493 — carregar o cartão de visita (perfil / ficha).
            'business-card-upload' => 20,
            // LF-1553 — guardar o progresso nas visitas guiadas (visto / saltado).
            'guided-tours-progress' => 60,
            // Ler o cartão de cidadão por OCR (ficha do processo) e a sugestão
            // da Mida num ticket: os 6/minuto que tinham como `throttle:6,1`.
            'citizen-card-extract' => 6,
            'tickets-mida-suggest' => 6,
            // LF-1558 — pedir imagens ao Estúdio de Marketing (gerar e repetir).
            'marketing-studio-generate' => 6,
            // LF-1556 — ler o CC no primeiro passo da emissão (os 20/minuto do throttle:20,1).
            'emission-cc-first-read' => 20,
            // LF-324 — gravar e importar os rascunhos da emissão na conta.
            'proposal-drafts-store' => 30,
            'proposal-drafts-import' => 60,
            // LF-1661 — anexos do chat da Mida (o limite diário de ficheiros é à parte).
            'mida-attachments-upload' => 20,
            'mida-attachments-link' => 10,
            'mida-attachments-holders' => 60,
            // LF-100389 — escrever na conversa WhatsApp das equipas (os 60/minuto do throttle:60,1).
            'team-whatsapp' => 60,
            // LF-1772 fatia 2 — o cliente dá / retira o consentimento de gravação (página pública).
            'team-recording-consent' => 20,
            // LF-1113 fase 1b — reenviar o pedido RGPD e corrigir uma pessoa da proposta de
            // seguro (os 30/minuto do throttle:30,1 de #1451; LF-100482 quer limitadores com nome).
            'insurance-rgpd-resend' => 30,
            'insurance-person-edit' => 30,
            // LF-1773 — the team confirms the RGPD erasure of an insurance proposal.
            'insurance-rgpd-erase' => 30,
            // LF-1712 — ler a própria agenda (os 60/minuto que tinha como `throttle:60,1`).
            'agenda-entries' => 60,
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
