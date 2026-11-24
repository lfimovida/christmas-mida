<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // LF-100512 — callbacks do worker das reuniões, fora dos grupos web/api
        // (ver o ficheiro).
        then: function () {
            \Illuminate\Support\Facades\Route::group([], __DIR__.'/../routes/mida_meet_callbacks.php');
            // LF-1560 — callbacks do serviço de sessões dos portais (idem).
            \Illuminate\Support\Facades\Route::group([], __DIR__.'/../routes/portal_robot_callbacks.php');
            // LF-100445 — o worker dos vídeos de formação, pelo mesmo motivo.
            \Illuminate\Support\Facades\Route::group([], __DIR__.'/../routes/academy_video_callbacks.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        // LF-1129 — the app is only ever reachable through Traefik (Coolify), which
        // terminates TLS and forwards the real client data in X-Forwarded-*. Until this
        // was added, Laravel's TrustProxies middleware trusted nobody, so every request
        // looked like it came from the Traefik container over plain HTTP:
        //   - $request->ip() returned the proxy's 172.18.0.x for every visitor (one
        //     global per-IP throttle bucket, and the wrong IP written to the RGPD
        //     consent audit columns),
        //   - $request->isSecure() was false and getHost() fell back to the container host.
        // (The old attempt lived in AppServiceProvider and called Symfony's
        // Request::setTrustedProxies(['*'], …) directly. Symfony has no '*' wildcard — it
        // stored the literal string, which matches no IP — and TrustProxies resets the
        // list on every request regardless, so it was both wrong and dead.)
        //
        // We trust the private ranges a reverse proxy can occupy rather than Laravel's
        // `at: '*'` ("trust whichever peer connected to us"). Both are correct when
        // REMOTE_ADDR is the Traefik container, but the Dockerfile also enables Apache
        // mod_remoteip (RemoteIPInternalProxy 10.0.0.0/8 + 172.16.0.0/12), which can hand
        // PHP the real client address as REMOTE_ADDR. With '*' that public client would
        // then be trusted as a proxy and could spoof itself via X-Forwarded-For. Trusting
        // only private ranges gives the right client IP under either arrangement and
        // never trusts a public peer. Add explicit CIDRs here if a proxy ever sits on a
        // public address.
        $middleware->trustProxies(at: [
            '127.0.0.0/8',    // loopback
            '10.0.0.0/8',     // RFC1918
            '172.16.0.0/12',  // RFC1918 — Coolify/Docker bridge networks live here
            '192.168.0.0/16', // RFC1918
            '::1/128',        // loopback (IPv6)
            'fc00::/7',       // unique local address (IPv6)
        ], headers: Request::HEADER_X_FORWARDED_FOR |
            Request::HEADER_X_FORWARDED_HOST |
            Request::HEADER_X_FORWARDED_PORT |
            Request::HEADER_X_FORWARDED_PROTO |
            Request::HEADER_X_FORWARDED_AWS_ELB);

        // Exclude simulation routes from CSRF protection
        // Public simulators should work without authentication/CSRF tokens
        // Authenticated simulators are NOT excepted (LF-100657, audit #46)
        $middleware->validateCsrfTokens(except: [
            // Public simulator routes (no authentication required)
            'publico/simular/vida-pleno',
            'publico/simular/vida-habitacao',
            'publico/simular/saude',
            // LF-100175 — a morada já só serve o redireccionamento 308 para
            // `publico/simular/saude`. Fica na lista porque o CSRF corre ANTES
            // do redireccionamento: tirá-la daqui daria 419 a um separador
            // antigo, em vez de o levar ao simulador que ficou.
            'publico/simular/saude-rvs',
            'publico/simular/acidentes-pessoais',
            'publico/simulacoes',
            'publico/simulacoes/*',

            // LF-100657 (auditoria #46): os simuladores AUTENTICADOS
            // (simular/vida-pleno, vida-habitacao, saude, acidentes-pessoais)
            // saíram desta lista — correm com a sessão do colaborador, por isso
            // validam o CSRF como qualquer outra escrita (o frontend já manda o
            // X-XSRF-TOKEN via fetchWithCsrfRetry). Nenhuma entrada desta lista
            // pode cair numa rota com `auth` (SimulatorCsrfTest).
            // LF-100175 — `simular/saude-rvs` fica: está FORA do grupo auth e
            // só devolve o 308 para `simular/saude`.
            'simular/saude-rvs',

            // RGPD consent token endpoint (public, no session)
            'publico/rgpd/*',

            // WhatsApp delivery-status webhook (Meta signs its POSTs; the
            // controller verifies X-Hub-Signature-256) — LF-152.
            'webhooks/whatsapp',
            // LF-100054 — lead ads da Meta: assinado pela Meta (X-Hub-Signature-256).
            'webhooks/meta-leads',
        ]);

        $middleware->web(append: [
            // LF-100648 — uma sessão (ou um cookie «lembrar-me») aberta com a
            // password anterior acaba no pedido seguinte à mudança/reposição.
            \App\Http\Middleware\EndSessionOnPasswordChange::class,
            // LF-100349 — um Inactive (arquivado) com sessão aberta ou cookie
            // «lembrar-me» é desligado aqui, em QUALQUER rota web, antes de o
            // Inertia partilhar dados com ele.
            \App\Http\Middleware\EnsureUserIsActive::class,
            // LF-1437 — o «3D Designer» é negado por omissão (VisualDesignerAccess).
            \App\Http\Middleware\RestrictVisualDesigner::class,
            // LF-1737 — a conta do jantar de Natal só chega à página do evento
            // (e, com a flag desligada, só a sair).
            \App\Http\Middleware\RestrictMidaEventAccount::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
            // \App\Http\Middleware\EnsureProposalSessionExists::class,
            // Counts arrivals at catalogued feature pages (all work happens in
            // terminate(), after the response) — see CountFeatureVisit.
            \App\Http\Middleware\CountFeatureVisit::class,
            // LF-100558 — as páginas saem com `no-store` (todas: um documento
            // aberto sem sessão passa a ter sessão ao entrar, sem recarregar):
            // depois de sair, o Voltar não mostra a cópia guardada.
            \App\Http\Middleware\NoStoreForPages::class,
        ]);

        $middleware->group('api', [
            // LF-100657 (auditoria #14): o EnsureApiSession saiu. Lia o cookie de
            // sessão ANTES do EncryptCookies e usava-o como id: o cookie de um
            // browser (encriptado) nunca passava, só um id em claro copiado da
            // tabela `sessions` — sem APP_KEY e sem CSRF. A sessão do grupo api
            // vem só do Sanctum stateful (Referer/Origin do APP_URL), que
            // desencripta o cookie e valida o CSRF.
            \Illuminate\Routing\Middleware\ThrottleRequests::class.':api', // Rate limiting
            \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class, // For session-based API auth (Sanctum)
            // LF-100648 — as rotas `auth:web` do grupo api também recusam uma
            // sessão aberta com a password anterior.
            \App\Http\Middleware\EndSessionOnPasswordChange::class,
            // LF-100349 — as rotas `auth:web` do grupo api (/api/news,
            // /api/commission-policies, /api/commission-summary, mock-mode)
            // também autenticam pela sessão: um Inactive não passa delas.
            \App\Http\Middleware\EnsureUserIsActive::class,
            // LF-1437 — as rotas auth:web do grupo api (comissões, salários,
            // notícias) também ficam fora do alcance do «3D Designer».
            \App\Http\Middleware\RestrictVisualDesigner::class,
            // LF-1737 — e da conta do jantar de Natal.
            \App\Http\Middleware\RestrictMidaEventAccount::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class, // Model binding
        ]);

        // LF-1437 — a recusa do «3D Designer» corre antes do model binding:
        // um 403 igual para todas as rotas, sem consultar o recurso pedido.
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Http\Middleware\RestrictVisualDesigner::class,
        );
        // LF-1737 — idem para a conta do jantar de Natal.
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Http\Middleware\RestrictMidaEventAccount::class,
        );

        // LF-100289 — o StartSessionIfCookie (fotografias de imóveis) corre onde
        // correria o StartSession que substitui: antes de quem lê a sessão
        // (recusa do «3D Designer», autenticação, model binding). Não o estende
        // — ver a classe —, por isso a posição tem de ser dada aqui.
        $middleware->appendToPriorityList(
            after: \Illuminate\Session\Middleware\StartSession::class,
            append: \App\Http\Middleware\StartSessionIfCookie::class,
        );

        // LF-100876 — the no-referrer header must wrap the throttles: a 429 on a
        // token page is a full HTML page with a «home» link, and without the
        // header that click hands the token URL to the next page as referrer.
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\ThrottleRequests::class,
            prepend: \App\Http\Middleware\NoReferrerOnTokenRoutes::class,
        );

        $middleware->group('guest', [
            \App\Http\Middleware\RedirectIfAuthenticated::class,
        ]);

        $middleware->group('proposal', [
            \App\Http\Middleware\EnsureProposalSessionExists::class,
            \App\Http\Middleware\CleanProposalSteps::class,
        ]);

        $middleware->alias([
            'staff.access' => \App\Http\Middleware\StaffManagementAccess::class,
            'insurance.access' => \App\Http\Middleware\CanAccessInsurance::class,
            'dashboard.access' => \App\Http\Middleware\DashboardAccess::class,
            'role' => \App\Http\Middleware\RoleMiddleware::class,
            // LF-100159 — declara que a autorização desta rota vive no
            // controlador porque depende do recurso. Não autoriza nada; torna a
            // superfície de escrita auditável em `route:list` e é verificada
            // estaticamente por Tests\Feature\WriteRouteAuthorizationTest.
            'authz' => \App\Http\Middleware\AuthorizedInController::class,
            'national-coordinator.blocked' => \App\Http\Middleware\BlockNationalCoordinator::class,
        ]);
    })

    ->withExceptions(function (Exceptions $exceptions) {
        // LF-100235 (F1 da revisão do #348) — o RENDIMENTO nunca vai para o
        // flash de old input. Quando a validação falha, o Laravel devolve TODO
        // o input à sessão para o formulário se repintar; a lista de exceções
        // trazia só as passwords. O simulador de crédito interno pede o
        // rendimento do cliente, e um 422 (um prazo acima do limite de idade,
        // por exemplo) escrevia-o em `session[_old_input][income_1]` — o
        // caminho do erro é justamente o que ninguém inspeciona.
        //
        // Isto é a rede geral, para qualquer formulário futuro; o endpoint
        // PÚBLICO limpa-os do pedido inteiro (CreditSimulatorController::
        // forgetIncome), porque lá não existe sequer campo de rendimento.
        $exceptions->dontFlash(['income_1', 'income_2']);

        // MIDA alone handles private failures through its existing reporter.
        // Every other module continues through Laravel/Sentry unchanged.
        $exceptions->report(function (\Throwable $e) {
            if (! request()->is('web-api/mida/*')) {
                return null;
            }
            app(\App\Services\Mida\MidaErrorReporter::class)->captureTurnFailure($e, \Illuminate\Support\Facades\Auth::user(), null, 'unhandled');

            return false;
        });

        // Only forward unhandled exceptions to Glitchtip outside of local —
        // we don't want dev-laptop errors filling the shared Discord channel.
        if (env('APP_ENV', 'production') !== 'local') {
            \Sentry\Laravel\Integration::handles($exceptions);
        }

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e, \Illuminate\Http\Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Página não encontrada.'], 404);
            }

            // LF-100646: um link de cliente que deixou de valer (o email foi
            // corrigido, foi substituído) diz o que fazer em vez de «não existe».
            // Igual para um token que nunca existiu: nada se revela.
            $publicLink = $request->is('publico/*');

            // Check if user is authenticated to determine which 404 page to show
            if (! $publicLink && \Illuminate\Support\Facades\Auth::check()) {
                return \Inertia\Inertia::render('Errors/Private404', [
                    'auth' => [
                        'user' => \Illuminate\Support\Facades\Auth::user(),
                    ],
                ])->toResponse($request)->setStatusCode(404);
            }

            // Rendered from the exception handler, which is OUTSIDE the Inertia
            // middleware — measured: every Public404 response carries
            // "props": [] and an empty version, whatever caused the 404. That
            // is why Private404 above re-passes `auth` by hand rather than
            // relying on HandleInertiaRequests.
            //
            // This page renders GuestFooter, so it needs the credit
            // intermediation disclosure passed the same way (LF-100167). Same
            // single source as everywhere else — config/credit_intermediary.php
            // through the same accessor — so this duplicates the plumbing, not
            // the legal text.
            return \Inertia\Inertia::render('Errors/Public404', [
                'creditIntermediary' => \App\Support\CreditIntermediary::all(),
                'linkUnavailable' => $publicLink,
            ])
                ->toResponse($request)
                ->setStatusCode(404);
        });

        // Handle authentication exceptions - redirect to login instead of showing 500 error
        $exceptions->render(function (\Illuminate\Auth\AuthenticationException $e, \Illuminate\Http\Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'message' => 'Não autenticado. Por favor, inicie sessão.',
                    'error' => 'Unauthenticated',
                ], 401);
            }

            // Redirect to login page for web requests
            return redirect()->route('login');
        });

        // Handle CSRF token mismatch - return 419 so frontend can retry
        $exceptions->render(function (\Illuminate\Session\TokenMismatchException $e, \Illuminate\Http\Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'message' => 'CSRF token mismatch. Please refresh and try again.',
                    'error' => 'Token Mismatch',
                ], 419);
            }

            // For non-JSON requests, return 419 status with error page
            // This allows frontend fetchWithCsrfRetry to detect and retry
            return response()->view('errors.419', [], 419);
        });

        // LF-100061 — a POST bigger than PHP's post_max_size dies in global
        // middleware (ValidatePostSize → PostTooLargeException, HTTP 413)
        // BEFORE Laravel validation or even the session start, so the user
        // used to get a crash page. Turn it into a friendly PT response.
        // NOTE: must stay registered before the generic Throwable callback
        // below, whose HttpExceptionInterface branch would otherwise claim it.
        $exceptions->render(function (\Illuminate\Http\Exceptions\PostTooLargeException $e, \Illuminate\Http\Request $request) {
            // This handler is app-wide, but only the Academia video upload has
            // a documented, env-tuned limit and a banner to render it. Any
            // OTHER oversized upload (documents, avatar, microsite, leads…)
            // must NOT be told the academy number — give it a generic message.
            $isAcademyUpload = $request->is('academia/modulos', 'academia/modulos/*');
            $isMidaUpload = $request->is('admin/mida-assets') && $request->isMethod('post');

            if ($isAcademyUpload) {
                $limitMb = \App\Support\UploadLimit::effectiveVideoUploadMb();
                $message = "O ficheiro é demasiado grande para este ambiente (limite atual: {$limitMb} MB).";
            } else {
                $limitMb = null;
                $message = 'O ficheiro é demasiado grande.';
            }

            // Inertia request: 303 back to the referring page. The session is
            // NOT started at this point (the exception fires in global
            // middleware), so flash/withErrors would be silently lost — for the
            // academy and MIDA uploads the error travels as an `upload_error`
            // query flag instead, which their pages render as a banner.
            if ($request->header('X-Inertia')) {
                if ($isMidaUpload) {
                    return redirect()->route('admin.mida-assets.index', ['upload_error' => 1], 303);
                }

                // Never redirect to the raw, client-controlled Referer (open
                // redirect). Constrain the target to an in-app URL, falling
                // back to a safe named route when the Referer is off-host.
                $fallback = $isAcademyUpload ? route('academy.modules.index') : url('/');
                $previous = url()->previous($fallback);

                $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);
                $prevHost = parse_url($previous, PHP_URL_HOST);
                if ($appHost !== null && $prevHost !== null && strcasecmp($appHost, $prevHost) !== 0) {
                    $previous = $fallback;
                }

                if ($isAcademyUpload && ! str_contains($previous, 'upload_error=')) {
                    $previous .= (str_contains($previous, '?') ? '&' : '?').'upload_error='.$limitMb;
                }

                return redirect()->to($previous, 303);
            }

            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => $message], 413);
            }

            return response()->view('errors.generic', [
                'status' => 413,
                'title' => 'Ficheiro Demasiado Grande',
                'message' => $message,
            ], 413);
        });

        // Handle database and other exceptions in production
        $exceptions->render(function (\Throwable $e, \Illuminate\Http\Request $request) {
            // Skip ValidationException - Laravel handles this properly (returns 422)
            if ($e instanceof \Illuminate\Validation\ValidationException) {
                return null;
            }

            // LF-100683 — um HttpResponseException já traz a resposta pronta
            // (é o que o ThrottleRequests lança quando o limite tem
            // ->response(), p. ex. o erro no formulário do recruitment-form e
            // do password-reset-request). Sem esta saída caía no ramo de baixo:
            // página 500 e «Application Error» no GlitchTip, com o erro do
            // formulário perdido. null deixa o Laravel devolver a resposta.
            if ($e instanceof \Illuminate\Http\Exceptions\HttpResponseException) {
                return null;
            }

            // Benign HTTP exceptions (403, 405, 429, 503, …) must render with their
            // natural status code — not be masked as a 500 and logged as "Application
            // Error" (which the `sentry` log channel forwards to GlitchTip). These are
            // deliberate aborts or bots/scanners probing the app — e.g. a POST to "/"
            // carrying a Next.js `next-action` header — not real bugs. (404/419 are
            // already handled by the dedicated render callbacks above.)
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                $status = $e->getStatusCode();

                $titles = [
                    403 => 'Acesso Negado',
                    404 => 'Página Não Encontrada',
                    405 => 'Método Não Permitido',
                    429 => 'Demasiados Pedidos',
                    503 => 'Serviço Indisponível',
                ];
                $messages = [
                    403 => 'Não tem permissão para aceder a este recurso.',
                    404 => 'A página que procura não existe ou foi movida.',
                    405 => 'O pedido efetuado não é suportado por este endereço.',
                    429 => 'Foram efetuados demasiados pedidos. Aguarde um momento e tente novamente.',
                    503 => 'O serviço está temporariamente indisponível. Tente novamente mais tarde.',
                ];

                $title = $titles[$status] ?? 'Ocorreu um Erro';
                $message = $messages[$status] ?? 'Não foi possível processar o pedido.';

                // Um 403 com mensagem escrita à mão é para ser LIDO. Trocá-la
                // pela genérica fazia com que «o titular retirou o consentimento
                // RGPD» (LF-100200) chegasse ao ecrã como «não tem permissão» —
                // indistinguível de um problema de permissões, e a escolha das
                // palavras não servia para nada. As mensagens de 403 desta
                // aplicação são todas texto pt-PT para o utilizador (papéis,
                // âmbito, estado do processo); nenhuma interpola dados.
                //
                // Mas por ADESÃO, não por omissão: quem escreve a recusa marca-a
                // com o cabeçalho `X-Refusal-Reason`. O handler apanha TODOS os
                // 403 da aplicação, e as mensagens de `abort(403, …)` eram
                // 51 de 118 em inglês até ao LF-100226 (hoje estão em pt-PT, com um
                // teste-guarda) — deixar passar qualquer uma sem decisão de quem a
                // escreve punha texto não revisto num ecrã, que é o
                // contrário do que esta mudança quer. A classe exata é o segundo
                // cinto: o `abort()` do Laravel lança um HttpException
                // exatamente desta classe, e as bibliotecas lançam subclasses
                // suas (UnauthorizedException do spatie, AccessDeniedHttpException
                // das políticas), que assim nunca passam a sua mensagem.
                if ($status === 403
                    && $e::class === \Symfony\Component\HttpKernel\Exception\HttpException::class
                    && ($e->getHeaders()['X-Refusal-Reason'] ?? null) === '1'
                    && trim((string) $e->getMessage()) !== '') {
                    $message = $e->getMessage();
                }

                if ($request->expectsJson() || $request->is('api/*')) {
                    return response()->json(['message' => $message], $status);
                }

                return response()->view('errors.generic', [
                    'status' => $status,
                    'title' => $title,
                    'message' => $message,
                ], $status);
            }

            // Only hide errors in production (when APP_DEBUG is false)
            if (! config('app.debug')) {
                // Log the error for debugging purposes
                \Illuminate\Support\Facades\Log::error('Application Error', [
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ] + ($request->is('web-api/mida/*')
                    ? ['exception_class' => $e::class]
                    : ['message' => $e->getMessage(), 'trace' => $e->getTraceAsString()]));

                // Return generic error message
                if ($request->expectsJson() || $request->is('api/*')) {
                    return response()->json([
                        'message' => 'Ocorreu um erro. Por favor, tente novamente mais tarde.',
                        'error' => 'Internal Server Error',
                    ], 500);
                }

                // For web requests, return a generic error page
                return response()->view('errors.500', [], 500);
            }

            // In debug mode, let Laravel handle the error normally
            return null;
        });
    })->create();
