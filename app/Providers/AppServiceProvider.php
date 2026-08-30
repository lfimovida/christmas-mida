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

        // Chave de balde por sessão, partilhada pelos limitadores públicos. Cai
        // para o IP quando não há sessão (pedidos sem cookies).
        $sessionBucket = fn (Request $request, string $prefix) => $prefix.':'.
            ($request->hasSession() ? $request->session()->getId() : $request->ip());

        // LF-100143 — POST /api/real-estate/leads. Terceira superfície pública:
        // o beacon que a página de detalhe do imóvel dispara quando o visitante
        // carrega em "Contacta-me" (PropertyDetails.jsx). Não tem autenticação,
        // grava uma linha em real_estate_leads por pedido e aterra no quadro de
        // um consultor — sem limite nenhum, enche-se o CRM de lixo.
        //
        // Ao contrário das duas rotas públicas de simulações (LF-100143, #246,
        // que traz para aqui os outros dois limitadores com esta mesma forma),
        // ESTA continua com CSRF (não está na lista de exceções do
        // bootstrap/app.php) e é chamada por axios, ou seja tem sessão a sério —
        // por isso o balde por sessão aqui é mesmo por cliente, e não uma
        // formalidade.
        //
        // Mesma forma e mesmos números dessas duas, e pela mesma razão:
        // enquanto o LF-1129 (#241) não aterrar, request->ip() é o IP do
        // contentor do Traefik para toda a gente, portanto um balde "por IP"
        // apertado é na prática um balde GLOBAL. Um `throttle:20,1` simples
        // (que é por IP quando não há autenticação — ThrottleRequests::
        // resolveRequestSignature) daria 20/min para o planeta inteiro: bastava
        // alguém pedir um token CSRF e mandar 21 pedidos por minuto para calar a
        // captação de leads do site todo, silenciosamente. Trocaríamos um CRM
        // sujo (visível, recuperável) por leads perdidas (invisíveis). Daí o
        // balde por sessão apertado + tetos por IP/global folgados.
        RateLimiter::for('public-real-estate-lead', fn (Request $request) => [
            Limit::perMinute(10)->by($sessionBucket($request, 'lead')),
            Limit::perMinute(300)->by('lead-ip:'.$request->ip()),
            Limit::perMinute(600)->by('lead-global'),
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
