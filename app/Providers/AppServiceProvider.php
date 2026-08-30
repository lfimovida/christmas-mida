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


class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Mida AI agent: resolve the chat provider from config. Only Azure
        // OpenAI is wired today; the contract keeps room for more providers.
        $this->app->bind(
            \App\Services\Mida\Contracts\MidaProvider::class,
            fn () => match (config('services.mida.provider', 'azure')) {
                default => new \App\Services\Mida\AzureOpenAIProvider(),
            }
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::preventLazyLoading(! app()->isProduction());
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // LF-100143 — as duas superfícies públicas de simulações. O grupo
        // `publico` não declara middleware nenhum e ambas estão isentas de CSRF
        // (bootstrap/app.php), por isso são alcançáveis com um único `curl` e
        // trivialmente scriptáveis. A consulta aceita um telemóvel, e o espaço
        // dos 9 dígitos dos telemóveis PT é enumerável.
        //
        // Três baldes, porque nenhum deles chega sozinho:
        //  - SESSÃO: aperta o utilizador real e o atacante que guarda cookies,
        //    sem o meter no mesmo balde que o resto do mundo. Contorna-se
        //    simplesmente não guardando cookies.
        //  - IP: o balde normal. ATENÇÃO: este mesmo boot() chama, mais abaixo,
        //    Request::setTrustedProxies(['*']) — o X-Forwarded-For é aceite de
        //    QUALQUER origem, ou seja hoje request->ip() é controlado pelo
        //    cliente e este balde contorna-se rodando o cabeçalho. Fica porque
        //    apanha o caso normal, e deixa de ser contornável quando LF-1129
        //    corrigir os trusted proxies.
        //  - GLOBAL: chave constante, logo NÃO falsificável. É o único teto que
        //    um enumerador não consegue contornar, e é essa a sua razão de ser.
        //    Custo assumido: quem martelar o endpoint tira a consulta a toda a
        //    gente durante um minuto — numa página self-service de baixíssimo
        //    tráfego isso é preferível a distribuir tokens e PII.
        $sessionBucket = fn (Request $request, string $prefix) => $prefix.':'.
            ($request->hasSession() ? $request->session()->getId() : $request->ip());

        RateLimiter::for('public-simulation-lookup', fn (Request $request) => [
            Limit::perMinute(10)->by($sessionBucket($request, 'sim-lookup')),
            Limit::perMinute(60)->by('sim-lookup-ip:'.$request->ip()),
            Limit::perMinute(200)->by('sim-lookup-global'),
        ]);

        RateLimiter::for('public-simulation-contact', fn (Request $request) => [
            Limit::perMinute(10)->by($sessionBucket($request, 'sim-contact')),
            Limit::perMinute(60)->by('sim-contact-ip:'.$request->ip()),
            Limit::perMinute(200)->by('sim-contact-global'),
        ]);

        // Implicitly grant "Super Admin" role all permissions
        // This works in the app by using gate-related functions like auth()->user->can() and @can()
        Gate::before(function ($user, $ability) {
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

        // Configure trusted proxies for HTTPS detection behind proxy/load balancer
        // This ensures Laravel properly detects HTTPS when behind shared hosting proxies
        Request::setTrustedProxies(
            ['*'], // Trust all proxies (safe for shared hosting)
            Request::HEADER_X_FORWARDED_FOR |
            Request::HEADER_X_FORWARDED_HOST |
            Request::HEADER_X_FORWARDED_PORT |
            Request::HEADER_X_FORWARDED_PROTO |
            Request::HEADER_X_FORWARDED_AWS_ELB
        );

        // NOTE: App\Listeners\LogProposalEmail (proposal email ledger) is wired
        // by Laravel's event auto-discovery — do NOT also register it here or
        // every email gets logged twice.

        // Redirect every outgoing email to a single inbox (test/staging only).
        // Set MAIL_OVERRIDE_RECIPIENT in .env to enable. Optional MAIL_OVERRIDE_SUBJECT_PREFIX
        // tags the subject so test mail is easy to spot.
        $overrideRecipient = env('MAIL_OVERRIDE_RECIPIENT');
        if (!empty($overrideRecipient)) {
            $subjectPrefix = env('MAIL_OVERRIDE_SUBJECT_PREFIX', '[TESTE] ');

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
