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

        // LF-264 — simulador de crédito. Cada submissão/refresh pode abrir
        // chamadas SOAP síncronas ao segurador (5 s de connect + 12 s de
        // timeout, num worker PHP-FPM), por isso as duas superfícies são
        // limitadas.
        //
        // Chave: a SESSÃO, não o IP. Enquanto os trusted proxies não estiverem
        // corrigidos (LF-1128), request->ip() é o do contentor do Traefik para
        // TODOS os visitantes — um balde por IP seria um balde global, onde a
        // 11.ª pessoa do mundo levava 429. O teto por IP fica cá na mesma, mas
        // deliberadamente folgado: apanha um martelo, não tráfego legítimo.
        $sessionBucket = fn (Request $request, string $prefix) => $prefix.':'.
            ($request->hasSession() ? $request->session()->getId() : $request->ip());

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

        // M-5 — o simulador interno também cota o seguro (SOAP de 12 s por
        // cenário). Aqui há utilizador autenticado, portanto o balde é mesmo
        // por pessoa.
        RateLimiter::for('credit-simulator-internal', fn (Request $request) => Limit::perMinute(20)
            ->by('cs-internal:'.($request->user()?->id ?: $sessionBucket($request, 'guest'))));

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
