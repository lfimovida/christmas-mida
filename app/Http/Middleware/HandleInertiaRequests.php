<?php

namespace App\Http\Middleware;

use App\Support\Features;
use App\Support\MidaAccess;
use App\Support\MidaVisualAssets;
use App\Support\RouteRoleGate;
use App\Support\VisualDesignerAccess;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        // Mida: configured (MIDA_ENABLED) AND allowed for this user by the
        // «Quem vê a Mida» setting in Definições Gerais — or ?mode=god, the
        // escape hatch kept for testing on production. Exactly the answer the
        // web-api/mida/* routes give, so the UI and the API can never diverge.
        $midaEnabled = MidaAccess::forUser($user, $request);
        // On top of seeing her: the 3D avatar and the voice are per-role
        // capabilities from the environment (MIDA_AVATAR_ROLES / MIDA_VOICE_ROLES).
        // Both are false whenever $midaEnabled is — a capability never opens the door.
        $midaAvatar = $midaEnabled && MidaAccess::avatarForUser($user, $request);
        $designer = VisualDesignerAccess::restricts($user);
        $midaVoice = $midaEnabled && MidaAccess::voiceForUser($user, $request);

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user ? [
                    // Spread the existing user data
                    ...$user->toArray(),
                    // Modify only the roles and permissions
                    'roles' => $user->roles->pluck('name')->toArray(),
                    'permissions' => $user->getAllPermissions()->pluck('name')->toArray(),
                    // LF-1393 — o valor deste mês (com o histórico), não a
                    // coluna: uma mudança agendada não mexe no menu antes do tempo.
                    'receives_salary' => \App\Support\PayFlags::receivesSalary($user, (int) now()->year, (int) now()->month),
                ] : null,
            ],
            // LF-100272 — o que a página inicial pode oferecer, decidido pela
            // MESMA regra que a rota aplica. Um cartão lê daqui; nunca de uma
            // lista de papéis própria no JSX, que diverge da rota sem ninguém
            // dar por isso (foi assim que «Rever Propostas» apareceu a quem a
            // rota devolvia 404). Nem em `auth` nem em `can`: há páginas que
            // substituem esses props pela sua própria forma (as de leads mandam
            // um `can` delas), e um prop partilhado substituído desaparece.
            //
            // LF-100338 — cada entrada chama a guarda da SUA rota (a função ou a
            // declaração `role:` que a rota usa), nunca uma lista escrita aqui.
            // HomepageCardRouteCoherenceTest percorre todas as entradas × todos
            // os papéis e faz o GET da rota: uma entrada nova sem rota no mapa
            // do teste pára-o.
            //
            // LF-1437 — o 3D Designer é recusado em todas estas rotas
            // (RestrictVisualDesigner): nenhum cartão lhe é oferecido.
            'routeAccess' => array_map(fn ($allowed) => $designer ? false : $allowed, [
                'reviewProposals' => \App\Support\ReviewProposalsAccess::allows($user),
                // Ranking / Documentos / Calendário / Leads: open to everyone except the
                // Coordenador Nacional (same answer as their routes' middleware).
                'ranking' => \App\Support\NationalCoordinatorBlockedRoutes::allows($user),
                'documents' => \App\Support\NationalCoordinatorBlockedRoutes::allows($user),
                'calendar' => \App\Support\NationalCoordinatorBlockedRoutes::allows($user),
                'dashboardLeads' => \App\Support\NationalCoordinatorBlockedRoutes::allows($user),
                // LF-100326 — Casas / Configurações / Estatísticas do Imobiliário
                // (as três rotas têm o mesmo middleware; os três cartões leem esta).
                'housingManagement' => \App\Support\HousingManagementAccess::allows($user),
                'processes' => \App\Support\ProcessManagementAccess::allows($user),
                // LF-100195 — o cartão «Organograma»: a mesma guarda do controlador.
                'organograma' => \App\Support\OrganogramaAccess::allows($user),
                // LF-1166 — Processos de Imobiliário (the route's own guard).
                'realEstateProcesses' => \App\Http\Controllers\RealEstateProcessController::canOpen($user),
                'commissionsFinancial' => \App\Http\Controllers\ComissoesController::canOpenFinancial($user),
                'dashboardTeam' => \App\Http\Controllers\DashboardController::canOpenTeamTab($user, 'team'),
                'pdeadsEligible' => RouteRoleGate::allows($user, 'pdeads.eligible'),
                'financialEscriturados' => RouteRoleGate::allows($user, 'financial.escriturados'),
                'generateCommissions' => RouteRoleGate::allows($user, 'commissions.generate'),
                'rvsSync' => RouteRoleGate::allows($user, 'rvs.sync'),
                // LF-100197 — Pagamentos Internos / Consultores (o `role:` das rotas).
                'paymentsInternal' => RouteRoleGate::allows($user, 'payments.internal'),
                'paymentsConsultant' => RouteRoleGate::allows($user, 'payments.consultant'),
                // LF-1653 — «Consulta de Contratos» (o `role:` do grupo
                // painel/consulta-contratos): o cartão da página inicial e o
                // atalho no separador Contratos da Diretora Financeira.
                'consultantContracts' => RouteRoleGate::allows($user, 'consultant-contracts.index'),
                // LF-1656 — «Contabilidade» (flag + CEO/DF, a guarda das rotas).
                'accounting' => \App\Support\AccountingAccess::allows($user),
                // LF-100372 — o envelope do topo (caixa inteligente): a mesma
                // guarda da rota process-email.inbox.
                'processEmail' => \App\Support\ProcessEmailAccess::canUseMailbox($user),
                // LF-1558 — Marketing → Estúdio (flag + Configurações Gerais).
                'marketingStudio' => \App\Support\MarketingStudioAccess::allows($user),
                // LF-100512 — «Reuniões da Mida» no menu: a mesma regra da
                // MidaMeetingPolicy::viewAny (Definições Gerais, só CEO por omissão).
                'midaMeetings' => \App\Support\MidaMeetingAccess::allows($user),
                // Finance is a separate read-only surface; it must not imply
                // access to the operational meetings panel.
                'midaMeetingFinance' => $user && app(\App\Policies\MidaMeetingFinancePolicy::class)->viewAny($user)->allowed(),
                // LF-1161 — «O Meu Contrato»: o formando, ou quem foi convertido
                // e lê o seu contrato (a mesma guarda do controller).
                'myContract' => \App\Support\ConsultantContractAccess::allows($user),
            ]),
            // Card audiences narrower than their routes. Mida navigation reads
            // these same decisions; they are not authorization for the routes.
            'homepageNavigation' => [
                'atRiskPolicies' => \App\Support\HomepageNavigationAccess::atRiskPolicies($user),
                'personalCommissions' => \App\Support\HomepageNavigationAccess::personalCommissions($user),
                'leadCentre' => \App\Support\HomepageNavigationAccess::leadCentre($user),
            ],
            // Emails de processo por ler na caixa da própria gestora (o número
            // no envelope). Só se conta para quem tem o envelope.
            'processEmailUnread' => $user && \App\Support\ProcessEmailAccess::canUseMailbox($user)
                ? \App\Http\Controllers\ProcessEmailController::unreadCount($user)
                : 0,
            // LF-100308 — desenha o cartão «Registos Internos» e o botão «Criar
            // user». A MESMA função que guarda /equipa/criar, para o botão nunca
            // aparecer a quem a rota recusa. Fora de `auth` porque há páginas
            // que substituem esse prop.
            // LF-1132 — o contador «WhatsApp por associar» do menu da conta:
            // null para quem não tem a página (a entrada não se desenha), o
            // número de mensagens à espera para a gestão de crédito. É o sinal
            // de que existem — sem ele a página nascia esquecida.
            'whatsappUnmatchedCount' => \App\Support\WhatsAppUnmatchedAccess::pendingCount($user),
            'canRegisterStaff' => StaffManagementAccess::canRegister($user),
            'unreadNotificationsCount' => $user ? $user->unreadNotifications->count() : 0,
            // LF-1437 — o 3D Designer só chega às rotas de VisualDesignerAccess;
            // o cabeçalho esconde-lhe as notícias e o sino.
            'restrictedToVisualAssets' => $designer,
            // LF-100391 — as categorias do «Novo ticket» da barra de topo (a
            // janela vive no layout, em todas as páginas autenticadas).
            'ticketCategories' => $user ? \App\Http\Controllers\SupportTicketController::categoryOptions() : [],
            // LF-100276 (adenda) — QUEM está autenticado, como um escalar estável.
            //
            // Existe para quem vive FORA do <App> e tem de saber que a PESSOA
            // mudou (a Mida: a conversa dela é da pessoa, não da página). `null`
            // para visitante.
            //
            // Deliberadamente NÃO se lê isto de `auth.user.id`: `auth` é um prop
            // partilhado que algumas páginas SUBSTITUEM com uma forma própria
            // (InsuranceProposalEmissionController manda `Auth::user()` direto,
            // sem o nível `user`). Quem lesse `auth.user.id` via essas páginas
            // via a identidade desaparecer e concluía «mudou de utilizador» —
            // apagando a conversa a meio, numa simples navegação. Um prop só
            // para isto, que nenhuma página substitui, não tem esse problema.
            //
            // E é o ID, não o papel: dois utilizadores podem partilhar cargo, e
            // uma identidade inferida das capacidades não distingue duas pessoas
            // com o mesmo papel.
            'authUserId' => $user?->id,
            // LF-1553 — as visitas guiadas desta pessoa e o que ela já viu
            // (null com GUIDED_TOURS_ENABLED desligado, para o formando e
            // para quem não tem sessão). Ver App\Support\GuidedTours.
            'guidedTours' => fn () => \App\Support\GuidedTours::forUser($user),
            // Mida AI agent — see $midaEnabled above.
            'midaEnabled' => $midaEnabled,
            // This user's role gets the 3D avatar (otherwise the widget shows the static portrait
            // and never fetches the three.js chunk).
            'midaAvatar' => $midaAvatar,
            'midaVisualAssetsEnabled' => (bool) config('services.mida.visual_assets_enabled'),
            // LF-1559 — o widget só manda o contexto da página com a flag ligada.
            'midaPlatformActions' => $midaEnabled && (bool) config('services.mida.platform_actions_enabled'),
            // LF-1661 — o clipe e a câmara do chat só aparecem com a flag ligada.
            'midaChatUploads' => $midaEnabled && \App\Http\Controllers\MidaAttachmentController::enabled(),
            'suppressMidaMount' => $request->routeIs('admin.mida-assets.preview'),
            'midaVisualAssets' => fn () => $midaAvatar && ! $request->routeIs('admin.mida-assets.preview')
                ? MidaVisualAssets::activeUrls() : null,
            'canManageMidaVisualAssets' => (bool) ($user && config('services.mida.visual_assets_enabled')
                && ($user->hasAnyRole(['CEO', 'SuperAdmin']) || $user->can('manage mida visual assets'))),
            // This user's role gets the voice: microphone + read-aloud controls.
            'midaVoice' => $midaVoice,
            // Azure Speech tier available (key configured) → the voice, where the role has one,
            // uses the neural pt-PT voice + lip-sync instead of the browser APIs.
            'midaSpeech' => $midaVoice && (bool) config('services.mida.speech.key'),
            // LF-1919 — MIDA_VOICE_ENGINE=realtime with endpoint+key configured: the voice
            // is Azure OpenAI gpt-realtime (speech-to-speech) instead of the chain above.
            'midaRealtime' => $midaVoice && \App\Services\Mida\MidaRealtimeSession::enabled()
                && \App\Services\Mida\MidaRealtimeSession::configured(),
            'flash' => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                // LF-264 (H-A) — "guardado, MAS": a operação correu bem e ao
                // mesmo tempo houve uma consequência que quem gravou tem de
                // ver (ex.: alterar a tabela de IMT remove a confirmação da
                // L&F). Nem 'success' nem 'error' dizem isso.
                // LF-100146 usa o mesmo canal: ex. uma devolução registada
                // enquanto o email ao cliente falhou a validação — sem isto
                // teria de mentir (success) ou acusar uma falha que não
                // aconteceu (error).
                'warning' => $request->session()->get('warning'),
                // Which banks a partial send reached and which it did not, so
                // the box can untick the ones that already have the documents
                // instead of letting a retry send to them twice.
                'bankSendPartial' => $request->session()->get('bankSendPartial'),
            ],
            // True only for users who can have an active personal post-training
            // form (Consultant / TeamDirector / JuniorDistrictDirector) AND are
            // still inside the 30-day window after their training_end_date.
            // Trainees never have an active form so they are excluded entirely.
            'postTrainingFollowupVisible' => $user
                && $user->hasAnyRole(['Consultant', 'TeamDirector', 'JuniorDistrictDirector'])
                && $user->withinPostTrainingWindow(),
            // The user's most-used features (90 days, frozen per day), for the
            // dynamic "Navegar por objetivo" cards. Only computed on dashboard
            // routes — the only pages that render them — so the rest of the
            // platform pays nothing. Cached until midnight per user.
            'objectiveShortcuts' => $user && $request->routeIs('dashboard*')
                ? app(\App\Services\FeatureUsage\ShortcutService::class)->topKeys($user)
                : null,
            // LF-100124 — the gated /painel/* panels this user can NOT open,
            // read from DashboardAccess's own route→roles map so a homepage
            // card and the gate can never disagree. DashboardCard and
            // ContractsCard render nothing for a denied target instead of
            // leading to "Acesso Negado". Homepage and the /painel routes
            // (CEODashboard hides denied tabs, LF-1795); null everywhere else.
            // Route::has(): o mapa pode classificar uma rota antes de ela
            // existir (uma rota que chega noutro PR em voo — ver o comentário
            // de 'dashboard.close'). Nomear ao cliente uma rota que não existe
            // não esconde cartão nenhum e rebenta em quem tente route($nome).
            // LF-1795: também nas rotas do painel, onde o CEODashboard (que serve
            // o CEO e o SuperAdmin) esconde os separadores recusados.
            'deniedDashboardPanels' => $user && $request->routeIs('homepage', 'dashboard*')
                ? array_keys(array_filter(
                    DashboardAccess::ROUTE_ROLES,
                    fn (array $roles, string $name) => \Illuminate\Support\Facades\Route::has($name)
                        && ! $user->hasAnyRole($roles),
                    ARRAY_FILTER_USE_BOTH
                ))
                : null,
            // LF-100167: the credit-intermediation legal disclosure, from
            // config/credit_intermediary.php — the same source the email footer
            // reads. GuestFooter and CreditIntermediationDisclosure render it
            // and hold no copy of their own.
            //
            // Shared unconditionally, deliberately unlike objectiveShortcuts
            // above. GuestFooter appears on 15 public pages plus the 404, and
            // several of them are rendered by controllers that pass no props at
            // all; a routeIs() gate that missed one would silently delete a
            // regulated disclosure from that page, which is the exact failure
            // this card exists to prevent. It is a static array with no query
            // behind it, so there is nothing to defer.
            'creditIntermediary' => \App\Support\CreditIntermediary::all(),
            // The real-estate counterpart: the footer variant of the public
            // real-estate pages reads its contacts and disclosure from here.
            'realEstateMediator' => \App\Support\RealEstateMediator::all(),
            // LF-100260: flags por ambiente (EXPERIMENTAL_FEATURES na Coolify,
            // ligada em dev, ausente em produção). O frontend lê-as por
            // useFeatures(); o backend por Features::experimental() — a mesma
            // resposta nos dois lados, por construção.
            'features' => [
                'experimental' => Features::experimental(),
                // LF-1683 — banda escura da Plataforma 2.0 (desligada por omissão).
                'platformV2Shell' => Features::platformV2Shell(),
                // LF-1710 — motor «Precisa de ti» (desligado por omissão).
                'needsYou' => Features::needsYou(),
                // LF-1687 — página inicial 2.0 do CEO (desligada por omissão).
                'homeV2Ceo' => Features::homeV2Ceo(),
                // LF-1681 — letra Geist da Plataforma 2.0 (desligada por omissão).
                'platformV2Type' => Features::platformV2Type(),
                // LF-1694 — proposta de seguro 2.0 (desligada por omissão).
                'insuranceProposal2' => Features::insuranceProposal2(),
                // LF-1814 — línguas do seletor das páginas do cliente ([] = sem seletor).
                'clientPageLanguages' => Features::clientPageLanguages(),
            ],
        ];
    }

    /**
     * LF-1835 — uma visita Inertia que acaba num ficheiro (PDF/imagem servido
     * em stream ou como download) tem `getContent()` vazio, e o Inertia
     * responde-lhe com `back()`. Quando o «anterior» da sessão é esse mesmo
     * ficheiro (aberto noutro separador; o site não manda Referer), o 302
     * aponta para si próprio e o browser desiste ao fim de 20 voltas com
     * status 0 — o «Pedido sem resposta (Network Error)». Um ficheiro não é
     * uma página Inertia: abre-se com uma visita normal do browser.
     */
    public function onEmptyResponse(Request $request, Response $response): Response
    {
        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            return Inertia::location($request->fullUrl());
        }

        return parent::onEmptyResponse($request, $response);
    }
}
