<?php

use App\Http\Controllers\CalendarController;
use App\Http\Controllers\CancellationDebtController;
use App\Http\Controllers\ComissoesController;
use App\Http\Controllers\CommissionController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentsController;
use App\Http\Controllers\HomepageController;
use App\Http\Controllers\NewsController;
use App\Http\Controllers\VouchersController;
use App\Http\Controllers\PaymentsController;
use App\Http\Controllers\PerformanceAnalysisController;
use App\Http\Controllers\PolicyController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\FinanciamentoController;
use App\Http\Controllers\RecrutamentoController;
use App\Http\Controllers\SimulateController;
use App\Http\Controllers\RealEstateController;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Auth::check() ? redirect('pagina-inicial') : redirect('inicio');
})->name('home');

Route::get('/inicio', function () {
    return Auth::check() ? redirect('pagina-inicial') : Inertia::render('Welcome');
})->name('welcome');

Route::get('/sobre', function () {
    return Inertia::render('About');
})->name('about');

Route::post('/sobre', [ContactController::class, 'store'])->middleware('throttle:public-forms')->name('contact.store');

Route::get('/condicoes-gerais', function () {
    return Inertia::render('TermsOfUse');
})->name('terms-of-use');

Route::get('/politica-privacidade', function () {
    return Inertia::render('PrivacyPolicy');
})->name('privacy-policy');

Route::get('/cookies', function () {
    return Inertia::render('Cookies');
})->name('cookies');

// LF-1572 — publicitação do apoio do PRR (Linha IA nas PME): a ficha do
// projeto, obrigatória no site do beneficiário. O rodapé público liga-lhe.
Route::get('/projetos-cofinanciados', function () {
    return Inertia::render('ProjetosCofinanciados', [
        'sheet' => config('prr_publicity.sheet'),
        'objectives' => config('prr_publicity.objectives'),
    ]);
})->name('cofinanced-projects');

// Per-agent lead-generation microsite (Leads Fase 2, LF-100053) — public, no
// auth: these pages are shared on social media / WhatsApp.
Route::get('/consultor/{slug}', [\App\Http\Controllers\MicrositeController::class, 'show'])->name('microsite.show');
Route::post('/consultor/{slug}/contacto', [\App\Http\Controllers\MicrositeController::class, 'store'])
    ->middleware('throttle:microsite-contact')
    ->name('microsite.store');
// LF-1138 — candidatura «Junta-te à minha equipa» no microsite de um diretor:
// os mesmos limites do formulário público de recrutamento (por IP; o por email
// vive no controller).
Route::post('/consultor/{slug}/candidatura', [\App\Http\Controllers\MicrositeRecruitmentController::class, 'apply'])
    ->middleware(['throttle:public-forms', 'throttle:recruitment-form'])
    ->name('microsite.apply');

Route::get('/imobiliario', [RealEstateController::class, 'index'])->name('real-estate');
Route::get('/imobiliario/search', [RealEstateController::class, 'search'])->name('real-estate.search');
// O hub dos Processos de Imobiliário (LF-1166) tem de ficar ANTES de
// /imobiliario/{id}: registado depois, o {id} público apanhava «processos» e
// devolvia 404 do imóvel. O resto do módulo (/imobiliario/processos/...) tem
// mais segmentos e não colide; vive no grupo autenticado mais abaixo.
Route::get('/imobiliario/processos', [\App\Http\Controllers\RealEstateProcessController::class, 'index'])
    ->middleware('auth')
    ->name('real-estate.processes');
Route::get('/imobiliario/{id}', [RealEstateController::class, 'show'])->whereNumber('id')->name('property-details');
Route::get('/favoritos', [RealEstateController::class, 'favorites'])->name('favorites');

// Email copy-link helper — auto-copies a URL to clipboard when opened in browser
Route::get('/copiar-link', function (\Illuminate\Http\Request $request) {
    $url = $request->query('url', '');
    // LF-100657 (auditoria #59): só para os nossos hosts ou um URL exato da lista.
    if (! \App\Support\CopyLinkDestination::isAllowed($url, $request)) {
        abort(400);
    }
    return view('copy-link', ['url' => $url]);
})->name('public.copy-link');

// API routes for real estate leads (public, no auth required). Throttled: a
// public, unauthenticated capture endpoint must be rate-limited so it cannot be
// used to flood the CRM / a consultant's board. The limiter is the named one in
// AppServiceProvider, not a bare `throttle:N,1`, because a bare throttle is
// keyed on request->ip() — which is Traefik's container IP for every visitor
// until LF-1129 (#241) lands, i.e. one global bucket. See the note there.
Route::post('/api/real-estate/leads', [\App\Http\Controllers\Api\RealEstateLeadController::class, 'store'])
    ->middleware('throttle:public-real-estate-lead');

// Public document downloads (no auth) — only documents flagged is_public=true
// are served here; anything else 404s. Used by the public property page so
// downloaded files keep their friendly name instead of the hashed storage path.
Route::get('/documentos-publicos/{id}/ver', [\App\Http\Controllers\DocumentsController::class, 'publicView'])->name('documents.public.view');
Route::get('/documentos-publicos/{id}/descarregar', [\App\Http\Controllers\DocumentsController::class, 'publicDownload'])->name('documents.public.download');

// Fotografias dos imoveis (LF-1421). Rota publica SEM autenticacao de raiz,
// porque um visitante anonimo tem de ver as fotografias de um imovel anunciado
// — mas a autorizacao esta no controlador e e a regra de negocio da LF-100243:
// a fotografia e publica exactamente enquanto o imovel estiver anunciado. Fora
// disso exige sessao com acesso ao processo, e recusa com 404.
Route::get('/fotografias-imovel/{id}', [\App\Http\Controllers\HouseImageController::class, 'show'])
    ->whereNumber('id')
    // LF-100289 — sem cookie de sessão não há sessão (nem INSERT por imagem):
    // o anónimo só vê o que está anunciado, como antes. O Inertia e os erros de
    // sessão não fazem nada numa resposta de ficheiro.
    ->withoutMiddleware([
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        // Só GET, e o cookie XSRF sairia de uma sessão que não existe.
        \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
        \App\Http\Middleware\HandleInertiaRequests::class,
        \App\Http\Middleware\CountFeatureVisit::class,
    ])
    ->middleware(\App\Http\Middleware\StartSessionIfCookie::class)
    ->name('house-images.show');

// Visitas virtuais dos imoveis (LF-1554): a regra das fotografias acima, e ao
// publico so as visitas publicadas. Autorizacao no controlador; recusa 404.
Route::get('/visitas-virtuais/divisoes/{id}/{variant}', [\App\Http\Controllers\HouseVirtualTourMediaController::class, 'scene'])
    ->whereNumber('id')
    ->whereIn('variant', ['viewer', 'thumb'])
    ->name('house-virtual-tours.scene');
Route::get('/visitas-virtuais/{id}/capa', [\App\Http\Controllers\HouseVirtualTourMediaController::class, 'cover'])
    ->whereNumber('id')
    ->name('house-virtual-tours.cover');

Route::get('/financiamento', [FinanciamentoController::class, 'show'])->name('financiamento');

Route::post('/financiamento', [FinanciamentoController::class, 'store'])->middleware('throttle:public-forms')->name('financiamento.store');

// LF-264 / LF-100171 — simulador de crédito público: resultados SEM dados do
// cliente (o POST guarda só os inputs em sessão; a página de resultados
// calcula os cenários). A lead nasce num passo OPCIONAL, depois dos
// resultados — /simular-credito/contacto — que é o único que escreve leads:
// no Centro de Leads (origem «Simulador de Crédito»), LF-1137.
Route::get('/simular-credito', [\App\Http\Controllers\CreditSimulatorController::class, 'publicShow'])->name('credit-simulator.public');
Route::post('/simular-credito', [\App\Http\Controllers\CreditSimulatorController::class, 'publicStore'])
    ->middleware('throttle:credit-simulator-store')
    ->name('credit-simulator.public.store');
// Throttle também no GET: as cotações ficam em sessão (sucesso E falha), mas o
// teto é a segunda linha de defesa contra um refresh em cadeia (B-1).
Route::get('/simular-credito/resultados', [\App\Http\Controllers\CreditSimulatorController::class, 'publicResults'])
    ->middleware('throttle:credit-simulator-results')
    ->name('credit-simulator.public.results');
// O passo de contacto pode cotar o seguro (se a sessão ainda não o tiver) e
// manda email: mesmo balde do POST da simulação.
Route::post('/simular-credito/contacto', [\App\Http\Controllers\CreditSimulatorController::class, 'publicContact'])
    ->middleware('throttle:credit-simulator-store')
    ->name('credit-simulator.public.contact');

// LF-100369 G5 — sitemap das páginas públicas indexáveis (App\Support\PageMeta).
Route::get('/sitemap.xml', function () {
    $urls = array_map(fn ($name) => route($name), \App\Support\PageMeta::sitemapRoutes());

    return response()
        ->view('sitemap', ['urls' => $urls])
        ->header('Content-Type', 'application/xml; charset=UTF-8');
})->name('sitemap');

Route::get('/recrutamento', function () {
    return Inertia::render('Recrutamento', RecrutamentoController::pageProps());
})->name('recrutamento');

Route::post('/recrutamento', [RecrutamentoController::class, 'store'])->middleware(['throttle:public-forms', 'throttle:recruitment-form'])->name('recrutamento.store');

// Marketing consent — double opt-in confirmation + unsubscribe/withdrawal.
// Public and token-based: the token proves the link reached the address. These
// are the read/withdrawal side of marketing_consents (PR #195 records; this
// honours). See MarketingConsentController.
//
// Each action is GET (inert landing page) + POST (the side effect, behind the
// page's CSRF-protected button) so an email-link scanner's GET can't spend a
// token. Throttle is keyed by TOKEN, not IP: a corporate NAT / CGNAT / click
// proxy must never be able to 429 a genuine GDPR unsubscribe by sharing an IP.
Route::middleware('throttle:marketing-consent')->group(function () {
    Route::get('/marketing/confirmar/{token}', [\App\Http\Controllers\MarketingConsentController::class, 'showConfirm'])
        ->name('marketing.confirm.show');
    Route::post('/marketing/confirmar/{token}', [\App\Http\Controllers\MarketingConsentController::class, 'confirm'])
        ->name('marketing.confirm');
    Route::get('/marketing/anular-subscricao/{token}', [\App\Http\Controllers\MarketingConsentController::class, 'showUnsubscribe'])
        ->name('marketing.unsubscribe.show');
    Route::post('/marketing/anular-subscricao/{token}', [\App\Http\Controllers\MarketingConsentController::class, 'unsubscribe'])
        ->name('marketing.unsubscribe');
});

// Simulate routes (public and authenticated)
Route::group(['prefix' => 'simular'], function () {
    Route::get('/', [SimulateController::class, 'index'])->name('simulate');

    // Data-lookup routes used by both public and authenticated simulators
    // LF-100649 — anónimas e a falar com a Real Vida: limite próprio (por
    // utilizador ou IP), e o id da profissão só com dígitos (entra no URL da
    // seguradora).
    Route::middleware('throttle:simulator-lookups')->group(function () {
        Route::get('/acidentes-pessoais/profissoes', [SimulateController::class, 'getPersonalAccidentsProfessions'])->name('simulate-personal-accidents-professions');
        Route::get('/acidentes-pessoais/perguntas/{professionId}', [SimulateController::class, 'getPersonalAccidentsQuestions'])
            ->whereNumber('professionId')
            ->name('simulate-personal-accidents-questions');
    });

    // LF-100175 — o simulador de saúde estático (`saude-rvs`) foi retirado:
    // fica só o `/simular/saude`, o único com escolha de coberturas e com o
    // Total corrigido. As moradas antigas continuam a responder, para não
    // partir marcadores nem separadores ainda abertos com o bundle antigo.
    // O GET é 301 (permanente, para o Google trocar a morada); o POST é 308,
    // que ao contrário do 301 obriga o cliente a repetir o POST com o mesmo
    // corpo — um 301 num POST vira GET e a simulação perdia-se em silêncio.
    // Ficam FORA do grupo `auth` para que um marcador vá directo à morada
    // nova e seja essa a ser guardada pelo `auth`.
    // Um `Route::redirect()` aqui registava-se como ANY e apanhava também o
    // POST com 301 — fica a valer o verbo, um de cada vez, para que a
    // diferença entre os dois códigos não dependa da ordem do ficheiro.
    Route::get('/saude-rvs', fn () => redirect('/simular/saude', 301));
    Route::post('/saude-rvs', fn () => redirect('/simular/saude', 308));

    Route::middleware(['auth', 'verified', 'insurance.access'])->group(function () {
        Route::get('/vida-pleno', [SimulateController::class, 'vp'])->name('simulate.vp');
        Route::get('/vida-habitacao', [SimulateController::class, 'vh'])->name('simulate.vh');
        Route::get('/saude', [SimulateController::class, 'health'])->name('simulate.health');
        Route::get('/acidentes-pessoais', [SimulateController::class, 'personalAccidents'])->name('simulate.personal-accidents');
        Route::post('/vida-pleno', [SimulateController::class, 'simulateVP'])->name('simulate-vp');
        Route::post('/saude', [SimulateController::class, 'simulateHealth'])->name('simulate-health');
        Route::post('/vida-habitacao', [SimulateController::class, 'simulateVH'])->name('simulate-vh');
        Route::post('/acidentes-pessoais', [SimulateController::class, 'simulatePersonalAccidents'])->name('simulate-personal-accidents');
    });
});

Route::get('/pagina-inicial', HomepageController::class)->middleware(['auth', 'verified'])->name('homepage');

// DEV-ONLY: simulador dos pop-ups da homepage (aniversários e apólices em
// risco). Não escreve nada na base de dados — guarda na sessão "por quem" e
// "em que data" a homepage deve construir os pop-ups, e os serviços reais
// correm com esses dois valores. Todas as rotas dão 404 em produção; o portão
// está no controlador e também no HomepageController, não só aqui.
Route::middleware(['auth', 'verified'])->prefix('dev/popups')->group(function () {
    Route::post('/', [\App\Http\Controllers\DevPopupSimulatorController::class, 'apply'])
        ->name('dev.popups.apply');
    Route::delete('/', [\App\Http\Controllers\DevPopupSimulatorController::class, 'clear'])
        ->name('dev.popups.clear');
    Route::get('/ajuda', [\App\Http\Controllers\DevPopupSimulatorController::class, 'help'])
        ->name('dev.popups.help');
});

// Public simulator routes (no auth required)
// LF-100876: as páginas com {token} deste grupo levam um tecto de leituras por
// IP (o limitador não conta mais nada) e Referrer-Policy: no-referrer.
Route::group(['prefix' => 'publico', 'middleware' => [\App\Http\Middleware\NoReferrerOnTokenRoutes::class, 'throttle:public-token-view']], function () {
    Route::get('/simular/vida-pleno', [SimulateController::class, 'vpPublic'])->name('simulate.vp.public');
    Route::get('/simular/vida-habitacao', [SimulateController::class, 'vhPublic'])->name('simulate.vh.public');
    Route::get('/simular/saude', [SimulateController::class, 'healthPublic'])->name('simulate.health.public');
    // LF-100175 — a morada pública do simulador estático: era esta que o site
    // divulgava, e esteve também num email transaccional, por isso
    // redirecciona em vez de dar 404. Ver acima o porquê de 301/308.
    Route::get('/simular/saude-rvs', fn () => redirect('/publico/simular/saude', 301));
    Route::post('/simular/saude-rvs', fn () => redirect('/publico/simular/saude', 308));
    Route::get('/simular/acidentes-pessoais', [SimulateController::class, 'personalAccidentsPublic'])->name('simulate.personal-accidents.public');
    // Throttled: these five are CSRF-exempt and unauthenticated (the public
    // simulators), so they are the site's widest-open door. A rate limit is the
    // baseline defence flagged by the #195 review (LF-100096).
    Route::middleware('throttle:public-forms')->group(function () {
        Route::post('/simular/vida-pleno', [SimulateController::class, 'simulateVPPublic'])->name('simulate-vp-public');
        Route::post('/simular/vida-habitacao', [SimulateController::class, 'simulateVHPublic'])->name('simulate-vh-public');
        Route::post('/simular/saude', [SimulateController::class, 'simulateHealthPublic'])->name('simulate-health-public');
        Route::post('/simular/acidentes-pessoais', [SimulateController::class, 'simulatePersonalAccidentsPublic'])->name('simulate-personal-accidents-public');
    });

    // Public view to check simulations. The GET is just the search page and is
    // NOT throttled — reloading a page must never earn a 429. Only the POST
    // does the lookup, and only the POST is enumerable, so only it is limited.
    // (Both verbs keep the same URL, so route('simulations.public') still
    // generates the address the page POSTs to.)
    Route::get('/simulacoes', [SimulateController::class, 'publicSimulations'])->name('simulations.public');
    // LF-100143 — takes an email/phone, unauthenticated and CSRF-exempt, so it
    // is directly enumerable: throttled per session, per IP and under a global
    // ceiling (limiters live in AppServiceProvider).
    Route::post('/simulacoes', [SimulateController::class, 'publicSimulations'])
        ->middleware('throttle:public-simulation-lookup')
        ->name('simulations.public.search');
    // LF-100637 — the one-time link the lookup emails. The GET only remembers it
    // in the session and redirects to the clean search page (mail scanners fetch
    // links; page scripts must not see the token); the POST uses it and grants
    // this session.
    Route::get('/simulacoes/acesso/{token}', [SimulateController::class, 'showPublicSimulationAccess'])
        ->name('simulations.public.access');
    Route::post('/simulacoes/acesso', [SimulateController::class, 'usePublicSimulationAccess'])
        ->middleware('throttle:public-simulation-lookup')
        ->name('simulations.public.access.use');
    // Opened from the lookup above: by id, gated on that session's grant, so
    // the lookup never has to hand out the permanent token.
    Route::get('/simulacoes/consulta/{id}', [SimulateController::class, 'viewPublicSimulationFromLookup'])
        ->whereNumber('id')
        ->name('simulations.public.lookup-view');
    Route::get('/simulacoes/{token}', [SimulateController::class, 'viewPublicSimulation'])->name('simulation.view.public');
    // LF-100143 — the simulation's public_token is now the proof of ownership;
    // this used to take the row id and check nothing at all.
    Route::post('/simulacoes/{token}/atualizar-contacto', [SimulateController::class, 'updateContactPreference'])
        ->middleware('throttle:public-simulation-contact')
        ->name('simulations.update-contact');

    // RGPD consent (token-based, no auth)
    Route::get('/rgpd/{token}', [\App\Http\Controllers\RgpdConsentController::class, 'show'])->name('public.rgpd.show');
    Route::post('/rgpd/{token}/aceitar', [\App\Http\Controllers\RgpdConsentController::class, 'accept'])->middleware('throttle:public-token-action')->name('public.rgpd.accept');
    // LF-252: NIF-checked withdrawal, same limiter as the real-estate one.
    Route::post('/rgpd/{token}/recusar', [\App\Http\Controllers\RgpdConsentController::class, 'reject'])
        ->middleware('throttle:rgpd-withdrawal')
        ->name('public.rgpd.reject');
    // LF-100642: o código de uso único que confirma a retirada.
    Route::post('/rgpd/{token}/codigo-retirada', [\App\Http\Controllers\RgpdConsentController::class, 'sendWithdrawalCode'])
        ->middleware('throttle:rgpd-withdrawal')
        ->name('public.rgpd.withdrawal-code');
    // Change just the WhatsApp permission, after signing (LF-152). Art. 7(3):
    // withdrawing has to be as easy as giving, and the only withdrawal this page
    // offered cancelled the financing process along with it.
    Route::post('/rgpd/{token}/whatsapp', [\App\Http\Controllers\RgpdConsentController::class, 'updateWhatsAppConsent'])
        ->middleware('throttle:rgpd-whatsapp-consent')
        ->name('public.rgpd.whatsapp');

    // RGPD de uma pessoa numa proposta de SEGURO (LF-1113 fase 1b) — o mesmo
    // mecanismo, tabela e texto próprios. Com a flag desligada responde 404.
    Route::get('/rgpd-seguro/{token}', [\App\Http\Controllers\InsuranceRgpdConsentController::class, 'show'])->name('public.insurance-rgpd.show');
    Route::post('/rgpd-seguro/{token}/aceitar', [\App\Http\Controllers\InsuranceRgpdConsentController::class, 'accept'])->middleware('throttle:public-token-action')->name('public.insurance-rgpd.accept');
    Route::post('/rgpd-seguro/{token}/recusar', [\App\Http\Controllers\InsuranceRgpdConsentController::class, 'reject'])->middleware('throttle:public-token-action')->name('public.insurance-rgpd.reject');
    Route::post('/rgpd-seguro/{token}/retirar', [\App\Http\Controllers\InsuranceRgpdConsentController::class, 'withdraw'])->middleware('throttle:rgpd-withdrawal')->name('public.insurance-rgpd.withdraw');
    // LF-1773 — the holder's «Como prefere ser contactado?» on the same page.
    Route::post('/rgpd-seguro/{token}/contacto', [\App\Http\Controllers\InsuranceRgpdConsentController::class, 'updateContact'])->middleware('throttle:public-token-action')->name('public.insurance-rgpd.contact');

    // RGPD do proprietário num processo de imobiliário (LF-1166) — o mesmo
    // mecanismo do crédito, noutra tabela e com o âmbito da mediação.
    Route::get('/rgpd-imobiliario/{token}', [\App\Http\Controllers\RealEstateRgpdConsentController::class, 'show'])->name('public.real-estate-rgpd.show');
    Route::post('/rgpd-imobiliario/{token}/aceitar', [\App\Http\Controllers\RealEstateRgpdConsentController::class, 'accept'])->middleware('throttle:public-token-action')->name('public.real-estate-rgpd.accept');
    Route::post('/rgpd-imobiliario/{token}/recusar', [\App\Http\Controllers\RealEstateRgpdConsentController::class, 'reject'])->middleware('throttle:public-token-action')->name('public.real-estate-rgpd.reject');
    // LF-252: retirar DEPOIS de assinar (confirma com o NIF; idempotente).
    Route::post('/rgpd-imobiliario/{token}/retirar', [\App\Http\Controllers\RealEstateRgpdConsentController::class, 'withdraw'])
        ->middleware('throttle:rgpd-withdrawal')
        ->name('public.real-estate-rgpd.withdraw');
    Route::post('/rgpd-imobiliario/{token}/codigo-retirada', [\App\Http\Controllers\RealEstateRgpdConsentController::class, 'sendWithdrawalCode'])
        ->middleware('throttle:rgpd-withdrawal')
        ->name('public.real-estate-rgpd.withdrawal-code');

    // LF-1773: the insurance client confirms or changes whether we may
    // contact them by email and by WhatsApp. 64-character token on the
    // policyholder, no login; the same link can be used again.
    Route::get('/contacto/{token}', [\App\Http\Controllers\ContactPreferencesController::class, 'show'])->name('public.contact-preferences.show');
    Route::post('/contacto/{token}', [\App\Http\Controllers\ContactPreferencesController::class, 'update'])
        ->middleware('throttle:public-token-action')
        ->name('public.contact-preferences.update');

    // LF-1772 (fatia 2): o cliente autoriza (ou recusa / retira) que a Mida
    // grave as reuniões do seu registo e faça a ata. Token de 64 caracteres,
    // sem autenticação; pedido uma vez por registo.
    Route::get('/gravacao/{token}', [\App\Http\Controllers\TeamRecordingConsentController::class, 'show'])->name('public.team-recording-consent.show');
    Route::post('/gravacao/{token}/aceitar', [\App\Http\Controllers\TeamRecordingConsentController::class, 'accept'])
        ->middleware('throttle:team-recording-consent')
        ->name('public.team-recording-consent.accept');
    Route::post('/gravacao/{token}/retirar', [\App\Http\Controllers\TeamRecordingConsentController::class, 'withdraw'])
        ->middleware('throttle:team-recording-consent')
        ->name('public.team-recording-consent.withdraw');

    // O proprietário revê as condições e envia-nos o contrato de angariação
    // assinado (LF-1166 / decisão do Ricardo 22/09). Mesma mecânica do RGPD
    // acima: token de 64 caracteres, sem autenticação, sem sessão.
    Route::get('/contrato-angariacao/{token}', [\App\Http\Controllers\RealEstateListingContractController::class, 'show'])->name('public.real-estate-listing-contract.show');
    Route::post('/contrato-angariacao/{token}', [\App\Http\Controllers\RealEstateListingContractController::class, 'upload'])->middleware(['throttle:public-token-upload', 'throttle:public-real-estate-listing-contract'])->name('public.real-estate-listing-contract.upload');
    Route::get('/contrato-angariacao/{token}/documento', [\App\Http\Controllers\RealEstateListingContractController::class, 'document'])->name('public.real-estate-listing-contract.document');

    // O proprietário envia os documentos do imóvel pedidos (LF-100242, decisão
    // do Ricardo 23/09) — como o crédito faz com os documentos do cliente.
    Route::get('/documentos-imovel/{token}', [\App\Http\Controllers\RealEstatePropertyDocsController::class, 'show'])->name('public.real-estate-property-docs.show');
    Route::post('/documentos-imovel/{token}', [\App\Http\Controllers\RealEstatePropertyDocsController::class, 'upload'])->middleware('throttle:public-token-upload')->name('public.real-estate-property-docs.upload');
    Route::post('/documentos-imovel/{token}/submeter', [\App\Http\Controllers\RealEstatePropertyDocsController::class, 'submit'])->middleware('throttle:public-token-action')->name('public.real-estate-property-docs.submit');
    // LF-100383 — o proprietário remove um ficheiro seu ainda não aceite.
    Route::delete('/documentos-imovel/{token}/{documentId}', [\App\Http\Controllers\RealEstatePropertyDocsController::class, 'delete'])->whereNumber('documentId')->middleware('throttle:public-token-upload')->name('public.real-estate-property-docs.delete');

    // ---------------------------------------------- Imobiliário F5 (LF-100244)

    // O COMPRADOR envia uma proposta de compra. Ao contrário das duas páginas
    // acima, este link não é para uma pessoa conhecida: circula com o anúncio.
    // Daí o rate limit próprio (ver AppServiceProvider) — é a porta mais
    // aberta do módulo.
    Route::get('/proposta-imovel/{token}', [\App\Http\Controllers\RealEstateOfferController::class, 'show'])
        ->name('public.real-estate-offer.show');
    Route::post('/proposta-imovel/{token}', [\App\Http\Controllers\RealEstateOfferController::class, 'store'])
        ->middleware('throttle:public-real-estate-offer')
        ->name('public.real-estate-offer.store');

    // O PROPRIETÁRIO escolhe entre as propostas que lhe foram enviadas e
    // descarrega o registo (Margarida 09/09 — o ecrã que ela disse estar «por
    // desenhar»).
    Route::get('/propostas-imovel/{token}', [\App\Http\Controllers\RealEstateOfferChoiceController::class, 'show'])
        ->name('public.real-estate-offer-choice.show');
    Route::post('/propostas-imovel/{token}/escolher', [\App\Http\Controllers\RealEstateOfferChoiceController::class, 'choose'])
        ->middleware('throttle:public-token-action')->name('public.real-estate-offer-choice.choose');
    Route::get('/propostas-imovel/{token}/registo', [\App\Http\Controllers\RealEstateOfferChoiceController::class, 'register'])
        ->name('public.real-estate-offer-choice.register');

    // O CPCV assinado chega de fora. Fica RECEBIDO até o consultor o validar.
    // Tecto próprio (M3): é um upload anónimo de 16 MB, e o raciocínio do
    // tecto da proposta vale aqui — ver AppServiceProvider.
    Route::get('/cpcv-imobiliario/{token}', [\App\Http\Controllers\RealEstateCpcvSignatureController::class, 'show'])
        ->name('public.real-estate-cpcv.show');
    Route::post('/cpcv-imobiliario/{token}', [\App\Http\Controllers\RealEstateCpcvSignatureController::class, 'upload'])
        ->middleware('throttle:public-real-estate-cpcv')
        ->name('public.real-estate-cpcv.upload');

    // Funding documents upload (token-based, no auth)
    Route::get('/docs/{token}', [\App\Http\Controllers\DocumentUploadController::class, 'show'])->name('public.docs.show');
    Route::get('/docs/{token}/ver/{documentId}', [\App\Http\Controllers\DocumentUploadController::class, 'viewDocument'])->name('public.docs.view')
        ->where('documentId', '[0-9]{1,18}'); // LF-100471: id não numérico/enorme era um 500
    // LF-1792 — o formulário que a gestora anexou a um pedido «Outros documentos».
    Route::get('/docs/{token}/formulario/{requestId}', [\App\Http\Controllers\DocumentUploadController::class, 'downloadExtraTemplate'])->name('public.docs.extra-template')
        ->where('requestId', '[0-9]{1,18}');
    Route::post('/docs/{token}/upload', [\App\Http\Controllers\DocumentUploadController::class, 'upload'])->middleware('throttle:public-token-upload')->name('public.docs.upload');
    Route::delete('/docs/{token}/upload', [\App\Http\Controllers\DocumentUploadController::class, 'deleteUpload'])->middleware('throttle:public-token-upload')->name('public.docs.delete');
    Route::post('/docs/{token}/submit', [\App\Http\Controllers\DocumentUploadController::class, 'submit'])->middleware('throttle:public-token-action')->name('public.docs.submit');
    // LF-1460 — «Enviar à gestora» da secção «Imóvel» (documentos para a avaliação).
    Route::post('/docs/{token}/imovel/enviar', [\App\Http\Controllers\DocumentUploadController::class, 'submitProperty'])->middleware('throttle:public-token-action')->name('public.docs.property-submit');
    // LF-1560 (fatia 2) — «Obter automaticamente» das Finanças / Segurança
    // Social: abrir, consultar e cancelar a sessão de login transmitido. O
    // login em si vai da página diretamente para o serviço de sessões.
    Route::middleware('throttle:public-portal-robot')->group(function () {
        Route::post('/docs/{token}/portais/sessoes', [\App\Http\Controllers\PortalRobotSessionController::class, 'start'])->name('public.docs.portal.start');
        // LF-1629: the page re-reads its sessions while one runs (no uuid, like the page props)
        Route::get('/docs/{token}/portais/sessoes', [\App\Http\Controllers\PortalRobotSessionController::class, 'index'])->name('public.docs.portal.index');
        Route::get('/docs/{token}/portais/sessoes/{uuid}', [\App\Http\Controllers\PortalRobotSessionController::class, 'show'])->whereUuid('uuid')->name('public.docs.portal.show');
        Route::post('/docs/{token}/portais/sessoes/{uuid}/bilhete', [\App\Http\Controllers\PortalRobotSessionController::class, 'ticket'])->whereUuid('uuid')->name('public.docs.portal.ticket');
        Route::post('/docs/{token}/portais/sessoes/{uuid}/cancelar', [\App\Http\Controllers\PortalRobotSessionController::class, 'cancel'])->whereUuid('uuid')->name('public.docs.portal.cancel');
    });

    // LF-1459 — «Responder com o documento assinado»: a resposta do cliente
    // ao email enviado do processo (token, sem login; a mecânica da /docs).
    // Tecto próprio: é um upload anónimo (ver AppServiceProvider).
    Route::get('/resposta/{token}', [\App\Http\Controllers\ProcessClientEmailReplyController::class, 'show'])
        ->name('public.client-email-reply.show');
    Route::post('/resposta/{token}', [\App\Http\Controllers\ProcessClientEmailReplyController::class, 'upload'])
        ->middleware('throttle:public-client-email-reply')
        ->name('public.client-email-reply.upload');

    // Bank choice — "Simulações e Comparações" (token-based, no auth; LF-100065)
    Route::get('/escolha/{token}', [\App\Http\Controllers\BankChoiceController::class, 'show'])->name('public.bank-choice.show');
    Route::post('/escolha/{token}/confirmar', [\App\Http\Controllers\BankChoiceController::class, 'choose'])->middleware('throttle:public-token-action')->name('public.bank-choice.choose');
    Route::get('/escolha/{token}/fine/{fineId}', [\App\Http\Controllers\BankChoiceController::class, 'viewFine'])->name('public.bank-choice.fine')
        ->where('fineId', '[0-9]{1,18}'); // LF-100471
});

// LF-1737 — a entrada no jantar de Natal sem palavra-passe: uma ligação assinada
// (php artisan mida:event-link) que só abre a conta do evento, dentro da janela.
Route::get('/mida/evento/entrar', \App\Http\Controllers\MidaEventEntryController::class)
    ->middleware(['signed:relative', 'throttle:20,1'])->name('mida.event.enter');

Route::middleware('auth')->group(function () {
    // MIDA visual releases: disabled outside environments that opt in explicitly.
    Route::get('/mida/visual-assets/current', [\App\Http\Controllers\Admin\MidaVisualAssetsController::class, 'current'])->name('mida.visual-assets.current');
    Route::get('/mida/visual-assets/{release}/environment/{hash}.glb', [\App\Http\Controllers\Admin\MidaVisualAssetsController::class, 'activeEnvironment'])->whereNumber('release')->name('mida.visual-assets.environment');
    Route::get('/mida/visual-assets/{release}/{slot}/{hash}.glb', [\App\Http\Controllers\Admin\MidaVisualAssetsController::class, 'activeFile'])->whereNumber('release')->where('slot', 'bust|full')->name('mida.visual-assets.file');
    Route::prefix('admin/mida-assets')->name('admin.mida-assets.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\MidaVisualAssetsController::class, 'index'])->name('index');
        Route::get('/release-options', [\App\Http\Controllers\Admin\MidaVisualAssetsController::class, 'releaseOptions'])->name('release-options');
        Route::post('/', [\App\Http\Controllers\Admin\MidaVisualAssetsController::class, 'store'])->middleware(['throttle:mida-assets-upload', 'authz:manage'])->name('store');
        Route::get('/{release}/preview', [\App\Http\Controllers\Admin\MidaVisualAssetsController::class, 'preview'])->whereNumber('release')->name('preview');
        Route::get('/{release}/files/{slot}/{hash}.glb', [\App\Http\Controllers\Admin\MidaVisualAssetsController::class, 'previewFile'])->whereNumber('release')->name('file');
        Route::get('/{release}/environment/{hash}.glb', [\App\Http\Controllers\Admin\MidaVisualAssetsController::class, 'previewEnvironment'])->whereNumber('release')->name('environment');
        Route::post('/{release}/activate', [\App\Http\Controllers\Admin\MidaVisualAssetsController::class, 'activate'])->whereNumber('release')->middleware('authz:manage')->name('activate');
        Route::delete('/{release}', [\App\Http\Controllers\Admin\MidaVisualAssetsController::class, 'destroy'])->whereNumber('release')->middleware('authz:manage')->name('destroy');
    });

    // LF-1737 — a Mida no jantar de Natal (modo evento): a página da lista de
    // preparação + palco e o GET do passo «internet». Só a conta do evento com
    // MIDA_EVENT_MODE_ENABLED; para o resto, 404 (MidaEventController).
    Route::get('/mida/evento', [\App\Http\Controllers\MidaEventController::class, 'show'])->name('mida.event.show');
    Route::get('/mida/evento/ligacao', [\App\Http\Controllers\MidaEventController::class, 'health'])->name('mida.event.health');
    // André 27/11: the stage survives a reload (MidaEventStage).
    Route::post('/mida/evento/palco', [\App\Http\Controllers\MidaEventController::class, 'saveStage'])->middleware('throttle:120,1')->name('mida.event.stage');
    // LF-1737 item 3 — a fotografia da «História da Mida», a quem usa a Mida.
    Route::get('/mida/historia/foto', [\App\Http\Controllers\Admin\MidaHistoryController::class, 'photo'])->name('mida.history.photo');
    Route::middleware('role:CEO|SuperAdmin')->prefix('admin/mida/historia')->name('admin.mida.history.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\MidaHistoryController::class, 'edit'])->name('edit');
        Route::post('/', [\App\Http\Controllers\Admin\MidaHistoryController::class, 'update'])->name('update');
    });

    // LF-100443 — MIDA knowledge sources are managed by SuperAdmin only.
    Route::middleware('role:SuperAdmin')->prefix('admin/mida/fontes')->name('admin.mida.sources.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\MidaDataSourcesController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\Admin\MidaDataSourcesController::class, 'store'])->name('store');
        Route::get('/{source}', [\App\Http\Controllers\Admin\MidaDataSourcesController::class, 'show'])->name('show');
        Route::put('/{source}', [\App\Http\Controllers\Admin\MidaDataSourcesController::class, 'update'])->name('update');
        Route::post('/{source}/documents', [\App\Http\Controllers\Admin\MidaDataSourcesController::class, 'storeDocument'])->name('documents.store');
        Route::delete('/{source}/documents/{document}', [\App\Http\Controllers\Admin\MidaDataSourcesController::class, 'destroyDocument'])->whereNumber('document')->name('documents.destroy');
        Route::get('/{source}/documents/{document}/download', [\App\Http\Controllers\Admin\MidaDataSourcesController::class, 'downloadDocument'])->whereNumber('document')->name('documents.download');
    });

    Route::get('/perfil', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/perfil', [ProfileController::class, 'update'])->middleware('throttle:profile-update')->name('profile.update');
    Route::delete('/perfil', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // LF-1493 — cartão de visita: ver (o próprio e a gestão que abre a ficha) e
    // carregar/remover (o próprio; o CEO pelo outro). Ficheiro em disco privado.
    Route::get('/cartao-visita/{user}', [\App\Http\Controllers\BusinessCardController::class, 'show'])->whereNumber('user')->name('business-card.show');
    Route::post('/cartao-visita/{user}', [\App\Http\Controllers\BusinessCardController::class, 'store'])->whereNumber('user')->middleware(['throttle:business-card-upload', 'authz:canManage'])->name('business-card.store');
    Route::delete('/cartao-visita/{user}', [\App\Http\Controllers\BusinessCardController::class, 'destroy'])->whereNumber('user')->middleware('authz:canManage')->name('business-card.destroy');

    // Notifications routes
    Route::get('/notificacoes', [\App\Http\Controllers\NotificationsController::class, 'index'])->name('notifications.index');
    Route::post('/notificacoes/marcar-todas', [\App\Http\Controllers\NotificationsController::class, 'markAllAsRead'])->name('notifications.mark-all-read');
    Route::post('/notificacoes/{id}/marcar-lida', [\App\Http\Controllers\NotificationsController::class, 'markAsRead'])->name('notifications.mark-read');

    // Post-Training Follow-up routes
    // Admins (CEO, SuperAdmin, AcademyDirector) have full access; the trainee's
    // commercial superiors (TeamDirector, JDD, Coordinators) have read-only
    // access — controller methods enforce the admin-vs-viewer split. Not the
    // Coordenador Nacional (NationalCoordinatorBlockedRoutes).
    Route::prefix('acompanhamento-pos-formacao')->name('post-training-followup.')->middleware(['verified', 'role:CEO|SuperAdmin|AcademyDirector|TeamDirector|JuniorDistrictDirector|Coordinator|NorthCoordinator|SouthCoordinator'])->group(function () {
        Route::get('/', [\App\Http\Controllers\PostTrainingFollowupController::class, 'index'])->name('index');
        Route::get('/criar', [\App\Http\Controllers\PostTrainingFollowupController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\PostTrainingFollowupController::class, 'store'])->name('store');
        // LF-262 — Diretor(a) de Academia records an acompanhamento during a call (XD screens 08/05/09)
        Route::get('/registar', [\App\Http\Controllers\PostTrainingFollowupController::class, 'recordCreate'])->name('record.create');
        Route::post('/registar', [\App\Http\Controllers\PostTrainingFollowupController::class, 'recordStore'])->name('record.store');
        Route::get('/submissao/{id}', [\App\Http\Controllers\PostTrainingFollowupController::class, 'showSubmission'])->name('submission.show');
        Route::get('/{id}', [\App\Http\Controllers\PostTrainingFollowupController::class, 'show'])->name('show');
        Route::put('/{id}', [\App\Http\Controllers\PostTrainingFollowupController::class, 'update'])->name('update');
        Route::post('/enviar', [\App\Http\Controllers\PostTrainingFollowupController::class, 'sendForm'])->name('send');
        Route::get('/utilizadores/lista', [\App\Http\Controllers\PostTrainingFollowupController::class, 'getUsers'])->name('users.list');
        Route::get('/submissoes/lista', [\App\Http\Controllers\PostTrainingFollowupController::class, 'getSubmissions'])->name('submissions.list');
        Route::post('/{id}/marcar-revisado', [\App\Http\Controllers\PostTrainingFollowupController::class, 'markAsReviewed'])->name('mark-reviewed');
        Route::post('/{id}/fechar', [\App\Http\Controllers\PostTrainingFollowupController::class, 'closeQuestionSet'])->name('close');

        // Notes routes
        Route::post('/notas', [\App\Http\Controllers\PostTrainingFollowupNotesController::class, 'store'])->name('notes.store');
        Route::put('/notas/{id}', [\App\Http\Controllers\PostTrainingFollowupNotesController::class, 'update'])->name('notes.update');
        Route::delete('/notas/{id}', [\App\Http\Controllers\PostTrainingFollowupNotesController::class, 'destroy'])->name('notes.destroy');
    });

    // User routes (Consultant, Trainee, TeamDirector, JuniorDistrictDirector) - Access checked in controller
    Route::prefix('meu-acompanhamento-pos-formacao')->name('my-post-training-followup.')->group(function () {
        Route::get('/', [\App\Http\Controllers\PostTrainingFollowupUserController::class, 'index'])->name('index');
        Route::get('/{id}', [\App\Http\Controllers\PostTrainingFollowupUserController::class, 'show'])->name('show');
        Route::post('/{id}/submeter', [\App\Http\Controllers\PostTrainingFollowupUserController::class, 'submit'])->middleware('authz:checkAccess')->name('submit');
        Route::put('/{id}/atualizar', [\App\Http\Controllers\PostTrainingFollowupUserController::class, 'update'])->middleware('authz:checkAccess')->name('update');
        Route::post('/{id}/nota', [\App\Http\Controllers\PostTrainingFollowupUserController::class, 'addNote'])->middleware('authz:checkAccess')->name('note.add');
    });

    // API routes that need session auth (moved from api.php)
    Route::prefix('web-api')->group(function () {
        Route::get('/news', [NewsController::class, 'apiIndex'])->name('web.news');
        Route::get('/commission-policies', [CommissionController::class, 'getCommissionPolicies'])->name('web.commission-policies');
        Route::get('/commission-summary/{commissionId}', [CommissionController::class, 'getCommissionSummary'])->name('web.commission-summary');

        // Mida — internal AI agent. Each route is scoped to the current user's
        // own conversations inside the controller.
        Route::prefix('mida')->name('mida.')->group(function () {
            Route::post('/speech/token', [\App\Http\Controllers\MidaController::class, 'speechToken'])->middleware('authz:voiceForUser')->name('speech.token');
            // LF-1919 — voz em tempo real (MIDA_VOICE_ENGINE=realtime; desligada dá 404):
            // a sessão efémera do Azure e as ferramentas que o modelo pede a meio da conversa.
            Route::post('/realtime/session', [\App\Http\Controllers\MidaController::class, 'realtimeSession'])->middleware(['authz:voiceForUser', 'throttle:mida-realtime'])->name('realtime.session');
            Route::post('/realtime/tool', [\App\Http\Controllers\MidaController::class, 'realtimeTool'])->middleware(['authz:voiceForUser', 'throttle:mida-realtime'])->name('realtime.tool');
            Route::post('/realtime/usage', [\App\Http\Controllers\MidaController::class, 'realtimeUsage'])->middleware(['authz:voiceForUser', 'throttle:mida-realtime-usage'])->name('realtime.usage');
            Route::post('/realtime/report', [\App\Http\Controllers\MidaController::class, 'realtimeReport'])->middleware(['authz:voiceForUser', 'throttle:mida-realtime'])->name('realtime.report');
            // O único sítio onde a Mida fala primeiro: o resumo do dia,
            // no máximo 3 linhas, sempre no âmbito do papel de quem pergunta.
            Route::get('/digest', [\App\Http\Controllers\MidaDigestController::class, 'index'])->name('digest');
            Route::get('/conversations', [\App\Http\Controllers\MidaController::class, 'index'])->name('conversations');
            Route::post('/conversations', [\App\Http\Controllers\MidaController::class, 'store'])->name('conversations.store');
            Route::get('/conversations/{id}', [\App\Http\Controllers\MidaController::class, 'show'])->name('conversations.show');
            Route::post('/conversations/{id}/messages', [\App\Http\Controllers\MidaController::class, 'sendMessage'])->middleware('authz:ownedConversation')->name('conversations.messages');
            // LF-101111 — the turns of a realtime voice session, saved like typed ones.
            Route::post('/conversations/{id}/realtime-turns', [\App\Http\Controllers\MidaController::class, 'realtimeTurn'])->middleware(['authz:ownedConversation', 'authz:voiceForUser', 'throttle:mida-realtime-turns'])->name('conversations.realtime-turns');
            // Streaming twin of the line above (SSE: tool / delta / done / error).
            // Same session auth, same persistence — only the latency differs.
            Route::post('/conversations/{id}/messages/stream', [\App\Http\Controllers\MidaController::class, 'streamMessage'])->middleware('authz:ownedConversation')->name('conversations.messages.stream');
            Route::put('/conversations/{id}/title', [\App\Http\Controllers\MidaController::class, 'updateTitle'])->middleware('authz:ownedConversation')->name('conversations.title');
            Route::delete('/conversations/{id}', [\App\Http\Controllers\MidaController::class, 'destroy'])->middleware('authz:ownedConversation')->name('conversations.destroy');
            // LF-1661 — anexos (PDF/fotografias) no chat, atrás de MIDA_CHAT_UPLOADS_ENABLED.
            // CitizenCardPrivacy: sem Debugbar nem Sentry (podem levar um CC), no-store.
            Route::post('/conversations/{id}/attachments', [\App\Http\Controllers\MidaAttachmentController::class, 'store'])
                ->middleware(['authz:ownedConversation', 'throttle:mida-attachments-upload', \App\Http\Middleware\CitizenCardPrivacy::class])
                ->whereNumber('id')->name('attachments.store');
            Route::get('/attachments/{attachment}/ficheiro', [\App\Http\Controllers\MidaAttachmentController::class, 'show'])
                ->middleware(['authz:ownedAttachment', \App\Http\Middleware\CitizenCardPrivacy::class])
                ->whereNumber('attachment')->name('attachments.show');
            Route::post('/attachments/{attachment}/titular', [\App\Http\Controllers\MidaAttachmentController::class, 'linkCitizenCard'])
                ->middleware(['authz:ownedAttachment', 'throttle:mida-attachments-link', \App\Http\Middleware\CitizenCardPrivacy::class])
                ->whereNumber('attachment')->name('attachments.link-citizen-card');
            // LF-1661 fatia B — a lista de processo/titular do seletor do CC. POST
            // e não GET: a pesquisa (nome de um titular) vai no corpo, fora do URL
            // que os logs de acesso e os breadcrumbs do GlitchTip guardam.
            Route::post('/attachments/{attachment}/titulares', [\App\Http\Controllers\MidaAttachmentController::class, 'holders'])
                ->middleware(['authz:ownedAttachment', 'throttle:mida-attachments-holders', \App\Http\Middleware\CitizenCardPrivacy::class])
                ->whereNumber('attachment')->name('attachments.holders');
            // LF-1676 fase 1 — a corrida no browser da pessoa (a flag desligada dá 404).
            Route::post('/browser-runs/{run}/step', [\App\Http\Controllers\MidaBrowserController::class, 'step'])->middleware(['authz:ownedRun', 'throttle:mida-browser-step'])->name('browser.step');
            Route::post('/browser-runs/{run}/stop', [\App\Http\Controllers\MidaBrowserController::class, 'stop'])->middleware('authz:ownedRun')->name('browser.stop');
        });
    });

    Route::group([
        'prefix' => 'painel',
        // LF-100124 — o gate de papel vem PRIMEIRO, e é ele que decide o
        // acesso (App\Http\Middleware\DashboardAccess: mapa rota→papéis, com
        // recusa por omissão). O closure a seguir é o interruptor "em breve"
        // (DASHBOARDS_AVAILABLE), que nunca foi controlo de acesso; com esta
        // ordem, quem não pode ver um painel leva 403 seja qual for o valor
        // dessa variável de ambiente.
        'middleware' => ['dashboard.access', function ($request, $next) {
            // Top-level roles always have the dashboards available, even when the
            // "coming soon" gate (DASHBOARDS_AVAILABLE) is off for everyone else.
            // LF-1574 (André 02/11): the National Coordinator too, and only him
            // of the coordinators. This only skips "em breve": what he can open
            // is still DashboardAccess's map (it ran first), and the
            // national-coordinator.blocked tabs still send him home.
            $topRoles = ['CEO', 'CreditManager', 'FinancialDirector', 'NationalCoordinator'];
            $user = $request->user();
            $isTopUser = $user && $user->getRoleNames()
                ->map(fn ($r) => str_replace(' ', '', $r))
                ->intersect($topRoles)
                ->isNotEmpty();

            if (! $isTopUser && ! config('lf.dashboards_available')) {
                return redirect()->route('coming-soon', ['feature' => 'Dashboard']);
            }
            return $next($request);
        }],
    ], function () {
        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('/analisar', [DashboardController::class, 'analyse'])->name('dashboard.analyse')->middleware('national-coordinator.blocked');
        Route::get('/leads', [DashboardController::class, 'leads'])->name('dashboard.leads')->middleware('national-coordinator.blocked');
        Route::get('/contratos', [DashboardController::class, 'contracts'])->name('dashboard.contracts')->middleware('national-coordinator.blocked');
        Route::get('/equipa', [DashboardController::class, 'team'])->name('dashboard.team');
        Route::get('/ddjs', [DashboardController::class, 'ddjs'])->name('dashboard.ddjs');
        Route::get('/des', [DashboardController::class, 'des'])->name('dashboard.des');
        Route::get('/cs', [DashboardController::class, 'cs'])->name('dashboard.cs');
        Route::get('/pagamentos', [DashboardController::class, 'payments'])->name('dashboard.payments');
        Route::get('/despesas', [DashboardController::class, 'expenses'])->name('dashboard.expenses');
        Route::get('/total', [DashboardController::class, 'total'])->name('dashboard.total');
        Route::get('/cobrancas', [DashboardController::class, 'charges'])->name('dashboard.charges');
        Route::get('/credito', [DashboardController::class, 'credit'])->name('dashboard.credit');
        Route::get('/carteiras', [DashboardController::class, 'wallets'])->name('dashboard.wallets');
        Route::get('/producao', [DashboardController::class, 'production'])->name('dashboard.production');

        // LF-1376 — «Fecho do mês» da Direção Financeira. É uma PROPOSTA:
        // o controlador devolve 404 enquanto Features::experimental() estiver
        // desligada (produção), por isso a rota não existe na prática fora de
        // dev. O papel é o mesmo dos ecrãs que o separador atalha
        // (/financeira/escriturados, /comissoes/gerar, /comissoes/financeira,
        // /pagamentos/interno): CEO e Diretora Financeira.
        Route::get('/fecho', [DashboardController::class, 'close'])
            ->middleware(['role:'.implode('|', DashboardController::FINANCIAL_CLOSE_ROLES)])
            ->name('dashboard.close');
    });

    // "Consulta de Contratos" — reached from the CONTRATOS dashboard cards.
    // Lists every consultant and holds one contract file per consultant.
    // Audience: CEO, Coordenadora Administrativa and, since LF-1653 (André,
    // 08/11/2026), the Diretora Financeira. This `role:` is the one rule: the
    // homepage card and the link in her CONTRATOS tab read it through
    // RouteRoleGate (routeAccess.consultantContracts).
    Route::middleware(['role:CEO|AdministrativeCoordinator|FinancialDirector'])
        ->prefix('painel/consulta-contratos')
        ->group(function () {
            Route::get('/', [\App\Http\Controllers\ConsultantContractController::class, 'index'])->name('consultant-contracts.index');
            Route::get('/{userId}', [\App\Http\Controllers\ConsultantContractController::class, 'show'])->whereNumber('userId')->name('consultant-contracts.show');
            Route::post('/{userId}', [\App\Http\Controllers\ConsultantContractController::class, 'store'])->whereNumber('userId')->name('consultant-contracts.store');
            Route::patch('/{userId}/estado', [\App\Http\Controllers\ConsultantContractController::class, 'updateStatus'])->whereNumber('userId')->name('consultant-contracts.status');
            Route::get('/{userId}/ficheiro', [\App\Http\Controllers\ConsultantContractController::class, 'view'])->whereNumber('userId')->name('consultant-contracts.view');
            Route::delete('/{userId}', [\App\Http\Controllers\ConsultantContractController::class, 'destroy'])->whereNumber('userId')->name('consultant-contracts.destroy');
        });

    // Leads (CRM) — general consultant leads pipeline. Visibility is scoped in
    // the controller (consultant: own/assigned, manager: structure, top roles:
    // all), so the group only needs auth. Verified keeps it consistent with the
    // other authenticated tooling.
    Route::group(['prefix' => 'leads', 'middleware' => ['verified']], function () {
        Route::get('/', [\App\Http\Controllers\LeadController::class, 'index'])->name('leads.index');
        Route::get('/relatorio', [\App\Http\Controllers\LeadController::class, 'report'])->name('leads.report');
        // LF-1137 — exportação CSV (a do LF-1131, agora por origem) e apagamento
        // RGPD; ambos reservados a quem gere a base de contactos (ver o
        // controlador). Antes de /{id}: "exportar" nunca pode ser lido como id.
        Route::get('/exportar', [\App\Http\Controllers\LeadController::class, 'export'])->name('leads.export');
        // LF-1402 — separador «Consentimentos» (registo de marketing visto a
        // partir das leads) e a sua exportação; escopo e acesso no controlador.
        Route::get('/consentimentos', [\App\Http\Controllers\LeadConsentController::class, 'index'])->name('leads.consents');
        Route::get('/consentimentos/exportar', [\App\Http\Controllers\LeadConsentController::class, 'export'])->name('leads.consents.export');
        Route::post('/', [\App\Http\Controllers\LeadController::class, 'store'])->name('leads.store');
        Route::get('/{id}', [\App\Http\Controllers\LeadController::class, 'show'])->whereNumber('id')->name('leads.show');
        Route::put('/{id}', [\App\Http\Controllers\LeadController::class, 'update'])->middleware('authz:findOwnedLead')->whereNumber('id')->name('leads.update');
        Route::patch('/{id}/mover', [\App\Http\Controllers\LeadController::class, 'move'])->middleware('authz:findOwnedLead')->whereNumber('id')->name('leads.move');
        Route::patch('/{id}/atribuir', [\App\Http\Controllers\LeadController::class, 'assign'])->middleware('authz:findScopedLead')->whereNumber('id')->name('leads.assign');
        Route::patch('/{id}/sinalizar', [\App\Http\Controllers\LeadController::class, 'updateFlags'])->middleware('authz:findOwnedLead')->whereNumber('id')->name('leads.flags');
        Route::post('/{id}/apanhar', [\App\Http\Controllers\LeadController::class, 'claim'])->middleware('authz:findScopedLead')->whereNumber('id')->name('leads.claim');
        Route::post('/{id}/distribuir', [\App\Http\Controllers\LeadController::class, 'distribute'])->middleware('authz:canDistribute')->whereNumber('id')->name('leads.distribute');
        Route::post('/{id}/tentativa', [\App\Http\Controllers\LeadController::class, 'recordAttempt'])->middleware('authz:findOwnedLead')->whereNumber('id')->name('leads.attempt');
        Route::post('/{id}/resgatar', [\App\Http\Controllers\LeadController::class, 'rescue'])->middleware('authz:findScopedLead')->whereNumber('id')->name('leads.rescue');
        Route::post('/{id}/nota', [\App\Http\Controllers\LeadController::class, 'addNote'])->middleware('authz:findOwnedLead')->whereNumber('id')->name('leads.note');
        Route::post('/{id}/converter', [\App\Http\Controllers\LeadController::class, 'convertToProposal'])->middleware('authz:findOwnedLead')->whereNumber('id')->name('leads.convert');
        Route::delete('/{id}', [\App\Http\Controllers\LeadController::class, 'destroy'])->middleware('authz:canManageLeads,findScopedLead')->whereNumber('id')->name('leads.destroy');
    });

    // Commission generation is a company-wide financial close — restricted to
    // CEO/FinancialDirector. Other roles (e.g. CreditTeamManager) only receive
    // and view commissions, never generate them.
    Route::group(['prefix' => 'comissoes', 'middleware' => ['role:CEO|FinancialDirector']], function () {
        Route::get('/gerar', [CommissionController::class, 'generateCommissions'])->name('commissions.generate');
        Route::post('/gerar-post', [CommissionController::class, 'generateCommissionsPost'])->name('commissions.generate-post');
    });

    // Sincronização RVS — refresh policy/payment status without generating
    // commissions. A sync imports the whole RVS file and updates company-wide
    // policy status — it is NOT scoped per book, so only the financial
    // top-level roles may reach it.
    Route::middleware(['role:CEO|FinancialDirector'])->prefix('rvs')->group(function () {
        Route::get('/sincronizacao', [\App\Http\Controllers\RvsSyncController::class, 'index'])->name('rvs.sync');
        Route::post('/sincronizacao', [\App\Http\Controllers\RvsSyncController::class, 'store'])->name('rvs.sync.store');
    });

    // Reminders lists. Both are visible to every authenticated user: the
    // controller scopes each list to the viewer's portfolio
    // (AtRiskPolicyService::scopeFor — CEO/FinancialDirector see the whole
    // company, anyone with a team sees their own book plus the team's, a
    // consultant only their own), and the pages hide the consultant columns
    // when there is no one else to tell apart.
    //
    // "Apólices em Risco" was CEO/FinancialDirector-only until the client
    // pointed out it is the same thing the dashboard offered as "Cancelados"
    // and "Pagamentos em Atraso" — cards a consultant sees. It is insurance
    // data, so credit-only users stay walled off.
    Route::prefix('lembretes')->group(function () {
        Route::get('/aniversarios', [\App\Http\Controllers\RemindersController::class, 'anniversaries'])->name('reminders.anniversaries');
        Route::get('/apolices-em-risco', [\App\Http\Controllers\RemindersController::class, 'atRisk'])
            ->middleware('insurance.access')
            ->name('reminders.at-risk');
    });


    // Insurance policies — credit-only users are walled off (default true keeps
    // every existing user's access unchanged).
    Route::middleware('insurance.access')->group(function () {
        Route::get('/apolices', PolicyController::class)->name('policies');
        // Revisão adversarial do LF-100159 (06/09) — estas seis rotas passavam
        // pelo teste-guarda só por estarem atrás de `insurance.access`, que
        // decide pela flag `can_access_insurance` (vê-se a área de seguros) e
        // não por cargo nem por registo. A verificação a sério está no
        // controlador e é de cargo (`in_array($user_role, ['CEO'])` no delete,
        // ['AdministrativeCoordinator','CEO'] nas outras). Ficam declaradas com
        // a mesma marca fraca dos dois métodos de financiamento — só garante
        // que a leitura do cargo não desaparece do método — porque também
        // decidem com `getRoleNames()->first()` e subi-las para `role:`
        // alargaria o acesso. Normalização: LF-100140.
        Route::patch('/apolices/{id}', [PolicyController::class, 'update'])->middleware('authz:getRoleNames')->name('policy.update');
        Route::patch('/apolices/{id}/api', [PolicyController::class, 'updateApi'])->middleware('authz:getRoleNames')->name('policy.update-api');
        Route::delete('/apolices/{id}', [PolicyController::class, 'delete'])->middleware('authz:getRoleNames')->name('policy.delete');
        Route::post('/apolices/{id}/cancel', [PolicyController::class, 'cancel'])->middleware('authz:getRoleNames')->name('policy.cancel');
        Route::post('/apolices/{id}/reactivate', [PolicyController::class, 'reactivate'])->middleware('authz:getRoleNames')->name('policy.reactivate');
    });

    // Documents routes (accessible to all authenticated users)
    // …except the Coordenador Nacional (NationalCoordinatorBlockedRoutes).
    Route::middleware('national-coordinator.blocked')->group(function () {
        Route::get('/documentos', [DocumentsController::class, 'index'])->name('documents');
        Route::get('/documentos/{id}/ver', [DocumentsController::class, 'view'])->name('documents.view');
        Route::get('/documentos/{id}/descarregar', [DocumentsController::class, 'download'])->name('documents.download');
    });

    // Vouchers routes (accessible to all authenticated users)
    Route::get('/vales', [VouchersController::class, 'index'])->name('vouchers');
    Route::get('/vales/{id}/descarregar', [VouchersController::class, 'download'])->name('vouchers.download');

    Route::get('/calendario', CalendarController::class)->name('calendar')->middleware('national-coordinator.blocked');
    // LF-1712 (AG3, S1) — a agenda da própria pessoa, só leitura. 404 com a
    // flag PLATFORM_V2_AGENDA_ENABLED desligada (no controlador). Email
    // verificado, como as outras páginas da plataforma; a guarda de papel é a
    // do /calendario (= calendario.ver no RouteCapabilities, que o
    // CapabilityParityTest compara papel a papel). Revisão do Vitor 20/11.
    Route::get('/agenda/entradas', [\App\Http\Controllers\AgendaEntryController::class, 'index'])
        ->name('agenda.entries.index')
        ->middleware(['verified', 'national-coordinator.blocked', 'throttle:agenda-entries']);

    // LF-1404 — histórico das simulações internas (seguros e crédito) do
    // próprio e da sua estrutura. Fora do insurance.access: um perfil só de
    // crédito vê aqui as de crédito (o controlador tira-lhe as de seguros).
    Route::get('/simulacoes/historico', [\App\Http\Controllers\SimulationHistoryController::class, 'index'])->name('simulations.history');

    // Insurance simulations — credit-only users are walled off.
    Route::middleware('insurance.access')->group(function () {
        Route::get('/simulacoes', [SimulateController::class, 'indexSimulations'])->name('simulations.index');
        Route::get('/simulacoes/{id}/ver', [SimulateController::class, 'viewSimulation'])->name('simulation.view');
        Route::post('/simulacoes/{id}/atribuir', [SimulateController::class, 'assignSimulation'])->middleware('authz:getRoleNames')->name('simulations.assign');
    });

    Route::get('/processos', [\App\Http\Controllers\ProcessManagementController::class, 'index'])->name('processes');

    Route::group(['prefix' => 'processos'], function () {
        Route::get('/criar', [\App\Http\Controllers\ProcessManagementController::class, 'create'])->name('process.create');
        // LF-100159 — `role:` espelha a lista do controlador. Não há registo
        // ainda (é uma criação), por isso a verificação é puramente de cargo.
        // O controlador continua a repeti-la (defesa em profundidade) e é lá
        // que fica o `getRoleNames()->first()` a corrigir no LF-100140 — o que
        // torna a verificação interna MAIS restrita, nunca mais permissiva.
        Route::post('/criar', [\App\Http\Controllers\ProcessManagementController::class, 'store'])
            ->middleware('role:CreditManager|CEO|OperationsDirector|Coordinator|NationalCoordinator|NorthCoordinator|SouthCoordinator|JuniorDistrictDirector|TeamDirector|CreditTeamManager')
            ->name('process.store');

        Route::get('/prioridade/{priority}', [\App\Http\Controllers\ProcessManagementController::class, 'showByPriority'])
            ->name('process.priority');

        Route::get('/etapa/{stage}', [\App\Http\Controllers\ProcessManagementController::class, 'showByStage'])
            ->name('process.stage');

        Route::get('/concluidos/{status}', [\App\Http\Controllers\ProcessManagementController::class, 'showCompleted'])
            ->name('process.completed');

        Route::get('/emissor/{issuerId}', [\App\Http\Controllers\ProcessManagementController::class, 'showByIssuer'])
            ->whereNumber('issuerId')
            ->name('process.issuer');

        // Credit processes still awaiting a Gestor(a) de Crédito — the triage
        // queue. Declared before the {gcId} route below; the numeric constraint
        // there keeps the two from ever colliding.
        Route::get('/gestor-credito/por-atribuir', [\App\Http\Controllers\ProcessManagementController::class, 'showUnassigned'])
            ->name('process.credit-manager.unassigned');

        // Processes assigned to one Gestor(a) de Crédito (LF-148). Authorization
        // lives in the controller, like its sibling listing routes.
        Route::get('/gestor-credito/{gcId}', [\App\Http\Controllers\ProcessManagementController::class, 'showByCreditManager'])
            ->whereNumber('gcId')
            ->name('process.credit-manager');

        // LF-100373: entrada por id -> redirecciona para o URL canónico (número).
        Route::get('/por-id/{id}', [\App\Http\Controllers\ProcessManagementController::class, 'detailById'])
            ->whereNumber('id')
            ->name('process.detail.by-id');

        Route::get('/detalhe/{processId}', [\App\Http\Controllers\ProcessManagementController::class, 'showDetail'])
            ->name('process.detail');

        // Sentinela do detalhe (LF-1087): assinatura do estado do processo, para
        // a página aberta perceber que algo mudou do lado do servidor (o cliente
        // submeteu documentos, a etapa avançou sozinha) e se recarregar sozinha.
        Route::get('/detalhe/{processId}/estado', [\App\Http\Controllers\ProcessManagementController::class, 'detailState'])
            ->name('process.detail.state');

        // Timeline única do processo (LF-100452): só leitura; o acesso ao
        // processo e a cada fonte é decidido no controlador/serviço.
        Route::get('/detalhe/{processId}/timeline', [\App\Http\Controllers\ProcessManagementController::class, 'timeline'])
            ->name('process.timeline');

        // API endpoints for drag-and-drop
        Route::patch('/{id}/priority', [\App\Http\Controllers\ProcessManagementController::class, 'updatePriority'])
            ->middleware('authz:canEditProposal')
            ->name('process.update-priority');

        Route::patch('/{id}/stage', [\App\Http\Controllers\ProcessManagementController::class, 'updateStage'])
            ->middleware('authz:canEditProposal')
            ->name('process.update-stage');

        Route::patch('/{id}/stage-detail', [\App\Http\Controllers\ProcessManagementController::class, 'updateStageFromDetail'])
            ->middleware('authz:canEditProposal')
            ->name('process.update-stage-detail');

        // Detail page updates
        Route::patch('/{proposalId}/holder/{holderId}', [\App\Http\Controllers\ProcessManagementController::class, 'updateAccountHolder'])
            ->middleware('authz:canEditProposal')
            ->name('process.update-holder');

        // Add a 2.º titular to a process already running (LF-100084)
        Route::post('/{proposalId}/holder', [\App\Http\Controllers\ProcessManagementController::class, 'addAccountHolder'])
            ->middleware('authz:canAddAccountHolder')
            ->name('process.add-holder');

        // Undo that addition — only for a titular carrying added_at
        Route::delete('/{proposalId}/holder/{holderId}', [\App\Http\Controllers\ProcessManagementController::class, 'removeAccountHolder'])
            ->middleware('authz:canAddAccountHolder')
            ->name('process.remove-holder');

        // DEV-ONLY reminder-day simulator (404s in production; see controller).
        // LF-100159 — o portão de ambiente era a autorização toda: fora de
        // produção qualquer autenticado corria o pipeline real de expiração
        // contra QUALQUER processo por id. Passa a exigir os cargos da gestão
        // de crédito aqui e o âmbito por processo no controlador.
        Route::post('/{proposalId}/dev/simulate-reminder-day', [\App\Http\Controllers\DevReminderDebugController::class, 'simulateReminderDay'])
            ->middleware(['role:CreditManager|CreditTeamManager|CEO', 'authz:assertCanSimulateFor'])
            ->name('process.dev.simulate-reminder-day');

        // Per-holder RGPD resend (button on the detail page)
        Route::post('/{proposalId}/holder/{holderId}/rgpd/resend', [\App\Http\Controllers\ProcessManagementController::class, 'resendRgpdForHolder'])
            ->middleware('authz:canEditProposal')
            ->name('process.holder.rgpd-resend');

        // LF-1164 — canal das notificações automáticas ao cliente (Email /
        // Email + WhatsApp), escolhido pela GC no detalhe do processo.
        Route::put('/{proposalId}/canal-notificacoes', [\App\Http\Controllers\ProcessManagementController::class, 'updateNotificationChannel'])
            ->whereNumber('proposalId')
            ->middleware('authz:canEditProposal')
            ->name('process.notification-channel.update');

        // Resend the docs-request email (used when the auto-dispatch failed)
        Route::post('/{proposalId}/docs-request/resend', [\App\Http\Controllers\ProcessManagementController::class, 'resendDocsRequest'])
            ->middleware('authz:canEditProposal')
            ->name('process.docs-request.resend');

        // Resend the docs-request email after the financing_type was corrected,
        // so the client gets the document list matching the new type.
        Route::post('/{proposalId}/docs-request/resend-type-change', [\App\Http\Controllers\ProcessManagementController::class, 'resendDocsForTypeChange'])
            ->middleware('authz:canEditProposal')
            ->name('process.docs-request.resend-type-change');

        // Fecho do ciclo de validação: aprova ou devolve ao cliente conforme o
        // estado por documento, e é o único ponto que notifica o cliente.
        Route::post('/{proposalId}/docs/finalizar', [\App\Http\Controllers\ProcessManagementController::class, 'finalizeDocsValidation'])
            ->middleware('authz:canManageDocsValidation')
            ->name('process.docs.finalize');
        // LF-100442 — a equipa carregou todos os documentos obrigatórios: a
        // gestora fecha a fase documental sem esperar pelo «Submeter» do cliente.
        Route::post('/{proposalId}/docs/avancar', [\App\Http\Controllers\ProcessManagementController::class, 'advanceStaffCompletedDocs'])
            ->middleware('authz:canManageDocsValidation')
            ->name('process.docs.advance-staff');
        // Reenviar o email da última devolução, sem mexer no estado do processo.
        Route::post('/{proposalId}/docs/reenviar-devolucao', [\App\Http\Controllers\ProcessManagementController::class, 'resendDocsRejection'])
            ->middleware('authz:canManageDocsValidation')
            ->name('process.docs.resend-rejection');
        // Lembrete manual dos documentos ainda em falta — o mesmo email que o
        // cron envia, disparado pela equipa (1 por processo por dia).
        Route::post('/{proposalId}/docs/lembrete', [\App\Http\Controllers\ProcessManagementController::class, 'sendDocsReminder'])
            ->middleware('authz:canManageDocsValidation')
            ->name('process.docs.reminder');
        // LF-1101 — «Outros documentos»: pedidos opcionais com título da gestora.
        Route::post('/{proposalId}/docs/pedidos-adicionais', [\App\Http\Controllers\ProcessManagementController::class, 'storeExtraDocRequests'])
            ->middleware('authz:canManageDocsValidation,canEditProposal')
            ->name('process.docs.extra-requests.store');
        Route::patch('/{proposalId}/docs/pedidos-adicionais/{requestId}', [\App\Http\Controllers\ProcessManagementController::class, 'updateExtraDocRequest'])
            ->middleware('authz:canManageDocsValidation,canEditProposal')
            ->whereNumber('requestId')
            ->name('process.docs.extra-requests.update');
        Route::delete('/{proposalId}/docs/pedidos-adicionais/{requestId}', [\App\Http\Controllers\ProcessManagementController::class, 'destroyExtraDocRequest'])
            ->middleware('authz:canManageDocsValidation,canEditProposal')
            ->whereNumber('requestId')
            ->name('process.docs.extra-requests.destroy');
        // LF-1792 — o formulário (opcional) de um pedido: anexar/substituir,
        // tirar, e descarregar (este com a regra dos documentos do processo).
        Route::post('/{proposalId}/docs/pedidos-adicionais/{requestId}/formulario', [\App\Http\Controllers\ProcessManagementController::class, 'storeExtraDocRequestTemplate'])
            ->middleware('authz:canManageDocsValidation,canEditProposal')
            ->whereNumber('requestId')
            ->name('process.docs.extra-requests.template.store');
        Route::delete('/{proposalId}/docs/pedidos-adicionais/{requestId}/formulario', [\App\Http\Controllers\ProcessManagementController::class, 'destroyExtraDocRequestTemplate'])
            ->middleware('authz:canManageDocsValidation,canEditProposal')
            ->whereNumber('requestId')
            ->name('process.docs.extra-requests.template.destroy');
        Route::get('/{proposalId}/docs/pedidos-adicionais/{requestId}/formulario', [\App\Http\Controllers\ProcessManagementController::class, 'showExtraDocRequestTemplate'])
            ->middleware('authz:canViewProposalDocuments')
            ->whereNumber('requestId')
            ->name('process.docs.extra-requests.template.show');
        // LF-1460 — documentos do imóvel para a avaliação: pedir/reenviar,
        // lembrar o cliente, e o estado «Avaliação pedida em <data>».
        Route::post('/{proposalId}/imovel/pedido', [\App\Http\Controllers\ProcessManagementController::class, 'sendPropertyDocsRequest'])
            ->middleware('authz:canManageDocsValidation')
            ->name('process.property-docs.request');
        Route::post('/{proposalId}/imovel/lembrete', [\App\Http\Controllers\ProcessManagementController::class, 'sendPropertyDocsReminder'])
            ->middleware('authz:canManageDocsValidation')
            ->name('process.property-docs.reminder');
        Route::post('/{proposalId}/imovel/avaliacao', [\App\Http\Controllers\ProcessManagementController::class, 'markPropertyValuation'])
            ->middleware('authz:canManageDocsValidation')
            ->name('process.property-docs.valuation');
        Route::post('/{proposalId}/imovel/documento', [\App\Http\Controllers\ProcessManagementController::class, 'uploadPropertyDocument'])
            ->middleware('authz:canManageDocsValidation')
            ->name('process.property-docs.upload');
        // Painel "Documentos Submetidos pelo Cliente" — ações por seleção (estado por documento).
        Route::post('/{proposalId}/docs/approve-selected', [\App\Http\Controllers\ProcessManagementController::class, 'approveSelectedDocs'])
            ->middleware('authz:canManageDocsValidation')
            ->name('process.docs.approve-selected');
        Route::post('/{proposalId}/docs/reject-selected', [\App\Http\Controllers\ProcessManagementController::class, 'rejectSelectedDocs'])
            ->middleware('authz:canManageDocsValidation')
            ->name('process.docs.reject-selected');
        // LF-1097 — invalidar um documento já validado após a aprovação da
        // documentação: reabre o ciclo pelo caminho sancionado do serviço e
        // devolve o processo a "Documentos requisitados".
        Route::post('/{proposalId}/docs/invalidar', [\App\Http\Controllers\ProcessManagementController::class, 'invalidateValidatedDoc'])
            ->middleware('authz:canManageDocsValidation')
            ->name('process.docs.invalidate');
        Route::get('/{proposalId}/docs/download-selected', [\App\Http\Controllers\ProcessManagementController::class, 'downloadSelectedDocs'])
            ->name('process.docs.download-selected');

        // CC Document routes for existing proposals
        Route::post('/{proposalId}/titulares/{holderId}/cc/{documentId}/extrair', [\App\Http\Controllers\ProcessManagementController::class, 'extractCitizenCard'])
            ->middleware(['authz:citizenCardContext', 'throttle:citizen-card-extract', \App\Http\Middleware\CitizenCardPrivacy::class])
            ->name('process.cc-ocr.extract');
        Route::post('/{proposalId}/titulares/{holderId}/cc/{documentId}/confirmar', [\App\Http\Controllers\ProcessManagementController::class, 'confirmCitizenCard'])
            ->middleware(['authz:citizenCardContext', \App\Http\Middleware\CitizenCardPrivacy::class])
            ->name('process.cc-ocr.confirm');
        Route::post('/{proposalId}/cc-documents', [\App\Http\Controllers\CCDocumentController::class, 'uploadForExistingProposal'])->middleware('authz:checkProposalAccess')->name('proposals.cc-documents.upload');
        Route::delete('/cc-documents/{documentId}', [\App\Http\Controllers\CCDocumentController::class, 'delete'])->middleware('authz:checkProposalAccess')->name('proposals.cc-documents.delete');

        Route::post('/{proposalId}/documents', [\App\Http\Controllers\ProcessManagementController::class, 'uploadDocument'])
            ->middleware('authz:canEditProposal')
            ->name('process.upload-document');



        Route::delete('/documents/{documentId}', [\App\Http\Controllers\ProcessManagementController::class, 'deleteDocument'])
            ->middleware('authz:canEditProposal')
            ->name('process.delete-document');

        // Ficheiros da conversa WhatsApp (LF-100371): abrir/descarregar e
        // «Guardar como documento». A autorização é a dos documentos do processo
        // (canViewProposalDocuments), verificada no controlador.
        Route::get('/{proposalId}/whatsapp/mensagens/{messageId}/ficheiro', [\App\Http\Controllers\ProcessManagementController::class, 'whatsappMedia'])
            ->whereNumber('proposalId')
            ->whereNumber('messageId')
            ->name('process.whatsapp.media');
        Route::post('/{proposalId}/whatsapp/mensagens/{messageId}/guardar-documento', [\App\Http\Controllers\ProcessManagementController::class, 'saveWhatsAppMediaAsDocument'])
            ->whereNumber('proposalId')
            ->whereNumber('messageId')
            ->middleware('authz:canViewProposalDocuments,canEditProposal')
            ->middleware('throttle:process-whatsapp-save-document')
            ->name('process.whatsapp.media.save-document');

        // LF-1465 — «Transcrever» uma nota de voz da conversa. A pedido e uma vez
        // por mensagem (o 2.º clique devolve o texto guardado); cada chamada que
        // chega ao Azure custa dinheiro, por isso o limite é curto (limitador próprio,
        // por utilizador: não partilha o contador com as outras rotas).
        Route::post('/{proposalId}/whatsapp/mensagens/{messageId}/transcrever', \App\Http\Controllers\WhatsAppTranscriptionController::class)
            ->whereNumber('proposalId')
            ->whereNumber('messageId')
            ->middleware(['authz:authorizeAndStart', 'throttle:whatsapp-transcribe'])
            ->name('process.whatsapp.transcribe');
        Route::get('/{proposalId}/whatsapp/mensagens/{messageId}/transcrever', \App\Http\Controllers\WhatsAppTranscriptionController::class)
            ->whereNumber('proposalId')->whereNumber('messageId')
            ->name('process.whatsapp.transcription-status');

        // Throttled since LF-152: a note addressed to the client can now carry a
        // free-text WhatsApp, which is the one action on this page that puts a
        // message on a client's personal handset. Nothing else bounds free text
        // — the 60s dedupe only catches the SAME text twice. 20/min is far above
        // anyone writing notes and far below anything automated.
        Route::post('/{id}/notes', [\App\Http\Controllers\ProcessManagementController::class, 'addProcessNote'])
            ->middleware('authz:canEditProposal')
            ->middleware('throttle:process-notes')
            ->name('process.add-note');

        // LF-1478 (fase 1) — «Chamada Zoom» / «Relatório Zoom»: regista o pedido
        // como nota interna de texto fixo. Mesma autorização e mesmo limite de
        // «Criar nota».
        Route::post('/{id}/zoom-pedido', [\App\Http\Controllers\ProcessManagementController::class, 'requestZoom'])
            ->whereNumber('id')
            ->middleware('authz:canEditProposal')
            ->middleware('throttle:process-notes')
            ->name('process.zoom-request');

        // LF-1459 — «Enviar email ao cliente» (cartão das notas): o estado do
        // compositor e o envio, com anexos. Autorização no controlador
        // (canWriteToClient + a regra dos documentos para os anexos).
        Route::get('/{id}/email-cliente', [\App\Http\Controllers\ProcessClientEmailController::class, 'state'])
            ->whereNumber('id')
            ->name('process.client-email.state');
        Route::post('/{id}/email-cliente', [\App\Http\Controllers\ProcessClientEmailController::class, 'send'])
            ->whereNumber('id')
            ->middleware(['authz:authorizeWriter', 'throttle:process-client-email-send'])
            ->name('process.client-email.send');
        Route::post('/{id}/email-cliente/links/{linkId}/fechar', [\App\Http\Controllers\ProcessClientEmailController::class, 'closeLink'])
            ->whereNumber('id')
            ->whereNumber('linkId')
            ->middleware('authz:authorizeWriter')
            ->name('process.client-email.close-link');

        // LF-100372 + LF-100393 — email dos processos: cada gestora liga a SUA
        // caixa @lfimovida.pt; os emails de um processo aparecem no detalhe e
        // na caixa inteligente. Autorização no controlador (ProcessEmailAccess:
        // a regra dos Bancos Mutuantes), declarada aqui por nome.
        // LF-100454 — a página Email é a caixa de email de cada gestora: todos
        // os emails da caixa ligada (MailboxController; só os DELA).
        Route::get('/email', [\App\Http\Controllers\MailboxController::class, 'index'])
            ->name('process-email.inbox');
        Route::post('/email/resumos-ia', [\App\Http\Controllers\EmailAiSummaryController::class, 'store'])
            ->middleware(['authz:assertCanUseMailbox', 'throttle:process-email-summarize'])
            ->name('process-email.ai-summary');
        Route::get('/email/resumos-ia/{summaryId}', [\App\Http\Controllers\EmailAiSummaryController::class, 'show'])
            ->whereNumber('summaryId')
            ->name('process-email.ai-summary-status');
        Route::post('/email/enviar', [\App\Http\Controllers\MailboxController::class, 'send'])
            ->middleware(['authz:assertCanUseMailbox', 'throttle:process-email-send'])
            ->name('process-email.send');
        Route::post('/email/{emailId}/processo', [\App\Http\Controllers\MailboxController::class, 'link'])
            ->whereNumber('emailId')
            ->middleware('authz:assertCanUseMailbox')
            ->name('process-email.link');
        Route::post('/email/{emailId}/desligar-processo', [\App\Http\Controllers\MailboxController::class, 'unlink'])
            ->whereNumber('emailId')
            ->middleware('authz:assertCanUseMailbox')
            ->name('process-email.unlink');
        // LF-100456 — a sugestão da triagem («parece do processo X»): ela
        // confirma (liga, como acima) ou rejeita. Nunca liga sozinho.
        Route::post('/email/{emailId}/sugestao/confirmar', [\App\Http\Controllers\MailboxController::class, 'confirmSuggestion'])
            ->whereNumber('emailId')
            ->middleware('authz:assertCanUseMailbox')
            ->name('process-email.suggestion.confirm');
        Route::post('/email/{emailId}/sugestao/rejeitar', [\App\Http\Controllers\MailboxController::class, 'rejectSuggestion'])
            ->whereNumber('emailId')
            ->middleware('authz:assertCanUseMailbox')
            ->name('process-email.suggestion.reject');
        // Anexo de um email do índice: lido do servidor de email, não guardado.
        Route::get('/email/{emailId}/anexos-servidor/{index}', [\App\Http\Controllers\MailboxController::class, 'liveAttachment'])
            ->whereNumber('emailId')
            ->whereNumber('index')
            ->name('process-email.live-attachment');
        Route::get('/email/processos', [\App\Http\Controllers\MailboxController::class, 'processSearch'])
            ->name('process-email.processes');
        Route::get('/email/anexos/{attachmentId}', [\App\Http\Controllers\MailboxController::class, 'attachment'])
            ->whereNumber('attachmentId')
            ->name('process-email.attachment');
        // Testa a palavra-passe no servidor de email: limitado, para a rota não
        // servir de banco de ensaio de palavras-passe.
        Route::post('/email/caixa', [\App\Http\Controllers\ProcessEmailController::class, 'connect'])
            ->middleware(['authz:assertCanUseMailbox', 'throttle:process-email-connect'])
            ->name('process-email.connect');
        Route::delete('/email/caixa', [\App\Http\Controllers\ProcessEmailController::class, 'disconnect'])
            ->middleware('authz:assertCanUseMailbox')
            ->name('process-email.disconnect');
        Route::post('/email/caixa/sincronizar', [\App\Http\Controllers\ProcessEmailController::class, 'syncNow'])
            ->middleware(['authz:assertCanUseMailbox', 'throttle:process-email-sync'])
            ->name('process-email.sync');
        Route::post('/email/lidos', [\App\Http\Controllers\ProcessEmailController::class, 'markAllRead'])
            ->middleware('authz:assertCanUseMailbox')
            ->name('process-email.read-all');
        Route::get('/{id}/emails', [\App\Http\Controllers\ProcessEmailController::class, 'thread'])
            ->whereNumber('id')
            ->name('process.email.thread');
        // Um email para fora, da caixa dela: o mesmo teto das notas (LF-152).
        Route::post('/{id}/emails', [\App\Http\Controllers\ProcessEmailController::class, 'send'])
            ->whereNumber('id')
            ->middleware(['authz:authorizeProcess', 'throttle:process-email-send'])
            ->name('process.email.send');
        Route::post('/{id}/emails/resumo', [\App\Http\Controllers\ProcessEmailController::class, 'summarize'])
            ->whereNumber('id')
            ->middleware(['authz:authorizeProcess', 'throttle:process-email-summarize'])
            ->name('process.email.summarize');
        Route::get('/{id}/emails/anexos/{attachmentId}', [\App\Http\Controllers\ProcessEmailController::class, 'attachment'])
            ->whereNumber('id')
            ->whereNumber('attachmentId')
            ->name('process.email.attachment');
        Route::post('/{id}/emails/anexos/{attachmentId}/documento', [\App\Http\Controllers\ProcessEmailController::class, 'saveAsDocument'])
            ->whereNumber('id')
            ->whereNumber('attachmentId')
            ->middleware('authz:authorizeProcess')
            ->name('process.email.save-document');

        Route::post('/{id}/enviar-aos-bancos', [\App\Http\Controllers\ProcessManagementController::class, 'sendDocumentsToBanks'])
            ->middleware('authz:assertBankManagerProcessScope')
            ->name('process.send-documents-to-banks');
        Route::post('/{id}/enviar-aos-bancos/agendar', [\App\Http\Controllers\ProcessManagementController::class, 'scheduleBankSend'])
            ->middleware('authz:assertBankManagerProcessScope')
            ->name('process.schedule-bank-send');
        Route::post('/{id}/enviar-aos-bancos/rascunho', [\App\Http\Controllers\ProcessManagementController::class, 'saveBankSendDraft'])
            ->middleware('authz:assertBankManagerProcessScope')
            ->name('process.bank-send-draft');
        Route::post('/{id}/bancos-responderam', [\App\Http\Controllers\ProcessManagementController::class, 'markBanksResponded'])
            ->middleware('authz:assertBankManagerProcessScope')
            ->name('process.mark-banks-responded');
        Route::post('/{id}/banco-respondeu', [\App\Http\Controllers\ProcessManagementController::class, 'markBankResponded'])
            ->middleware('authz:assertBankManagerProcessScope')
            ->name('process.bank-responded');
        Route::post('/{id}/banco-lembretes', [\App\Http\Controllers\ProcessManagementController::class, 'muteBankReminders'])
            ->middleware('authz:assertBankManagerProcessScope')
            ->name('process.bank-reminders-mute');
        Route::post('/{id}/lembrete-diario-bancos', [\App\Http\Controllers\ProcessManagementController::class, 'setBanksDailyReminder'])
            ->middleware('authz:assertBankManagerProcessScope')
            ->name('process.banks-daily-reminder');
        Route::post('/{id}/cancelar-envio-agendado', [\App\Http\Controllers\ProcessManagementController::class, 'cancelScheduledBankSend'])
            ->middleware('authz:checkBankManagerAccess,assertBankManagerProcessScope')
            ->name('process.cancel-scheduled-bank-send');
        Route::post('/{id}/escolha-banco/reabrir', [\App\Http\Controllers\ProcessManagementController::class, 'reopenBankChoice'])
            ->middleware('authz:assertBankManagerProcessScope')
            ->name('process.bank-choice.reopen');

        // Dados do Gestor Responsável por banco, POR PROCESSO (secção do mapa).
        Route::patch('/{id}/gestor-banco', [\App\Http\Controllers\ProcessManagementController::class, 'updateBankManager'])
            ->middleware('authz:assertBankManagerProcessScope')
            ->name('process.update-bank-manager');
        // LF-1100: emails em CC de um banco, POR PROCESSO.
        Route::patch('/{id}/gestor-banco/cc', [\App\Http\Controllers\ProcessManagementController::class, 'updateBankManagerCc'])
            ->middleware('authz:assertBankManagerProcessScope')
            ->name('process.update-bank-manager-cc');

        // Bancos Mutuantes (Fase 3): FINES por banco + relatório ao cliente.
        //
        // Revisão adversarial do LF-100159 (06/09) — `authz:` com DUAS guardas.
        // Estas ações têm duas: o portão de CARGO (`checkBankManagerAccess()`)
        // e o âmbito POR PROCESSO (`assertBankManagerProcessScope()`). Declarar
        // só a segunda deixava a primeira invisível à verificação estática:
        // apagá-la abria a ação a qualquer perfil interno — o `checkAccess()`
        // do controlador deixa passar Consultor(a) e até Formando(a) — e a
        // suite ficava verde. É a forma exata do LF-100158. Onde o portão de
        // cargo está escrito à mão dentro do método (o bloco `enviar-aos-bancos`
        // acima) não há nome para declarar: essas ficam presas pelo
        // comportamento, em
        // WriteRouteRoleEnforcementTest::test_the_bank_endpoints_are_all_denied_to_a_consultant.
        Route::post('/{id}/fines', [\App\Http\Controllers\ProcessManagementController::class, 'uploadFine'])
            ->middleware('authz:checkBankManagerAccess,assertBankManagerProcessScope')
            ->name('process.fines.upload');
        // Authenticated FINE stream (LF-100074). FINEs are on the private disk,
        // so this route — not a /storage URL — is how an internal user opens one.
        Route::get('/{id}/fines/{fineId}', [\App\Http\Controllers\ProcessManagementController::class, 'viewFine'])
            ->whereNumber('fineId')
            ->name('process.fines.view');
        Route::delete('/fines/{fineId}', [\App\Http\Controllers\ProcessManagementController::class, 'deleteFine'])
            ->middleware('authz:checkBankManagerAccess,assertBankManagerProcessScope')
            ->name('process.fines.delete');
        // Associar/corrigir o banco de uma FINE já submetida (LF-1092): sem
        // banco, a FINE nunca aparece na página de escolha do cliente. O id do
        // processo faz parte da rota para a FINE ficar sempre no seu processo
        // (process.fines.delete tem a mesma lacuna — corrigida no PR #191).
        Route::patch('/{id}/fines/{fineId}/banco', [\App\Http\Controllers\ProcessManagementController::class, 'assignFineBank'])
            ->middleware('authz:checkBankManagerAccess,assertBankManagerProcessScope')
            ->name('process.fines.assign-bank');
        Route::post('/{id}/relatorio-cliente', [\App\Http\Controllers\ProcessManagementController::class, 'saveClientReport'])
            ->middleware('authz:checkBankManagerAccess,assertBankManagerProcessScope')
            ->name('process.client-report.save');

        // LF-1146 — simulação de seguro emitida pela Real Vida, carregada pela
        // GC para seguir no relatório em vez da que geramos a partir do mapa.
        // Uma por processo, disco PRIVADO: a leitura é esta rota autenticada,
        // nunca um /storage/… público.
        Route::post('/{id}/relatorio-cliente/simulacao-seguro', [\App\Http\Controllers\ProcessManagementController::class, 'uploadClientReportInsurance'])
            ->middleware('authz:checkBankManagerAccess,assertBankManagerProcessScope')
            ->name('process.client-report.insurance.upload');
        Route::get('/{id}/relatorio-cliente/simulacao-seguro', [\App\Http\Controllers\ProcessManagementController::class, 'viewClientReportInsurance'])
            ->name('process.client-report.insurance.view');
        Route::delete('/{id}/relatorio-cliente/simulacao-seguro', [\App\Http\Controllers\ProcessManagementController::class, 'deleteClientReportInsurance'])
            ->middleware('authz:checkBankManagerAccess,assertBankManagerProcessScope')
            ->name('process.client-report.insurance.delete');

        // LF-100091 — Mida escreve o relatório: gera um rascunho (coluna ai_draft,
        // nunca por cima do body) a partir do mapa de simulações aprovado. Não
        // envia nada; o "Enviar" da GC continua a ser o portão humano.
        Route::post('/{id}/relatorio-cliente/rascunho-ia', [\App\Http\Controllers\ProcessManagementController::class, 'generateClientReportDraft'])
            ->middleware('authz:checkBankManagerAccess,assertBankManagerProcessScope')
            ->name('process.client-report.ai-draft');

        Route::patch('/{id}/funding-details', [\App\Http\Controllers\ProcessManagementController::class, 'updateFundingDetails'])
            ->middleware('authz:canEditProposal')
            ->name('process.update-funding-details');

        Route::patch('/{id}/simulation-map', [\App\Http\Controllers\ProcessManagementController::class, 'updateSimulationMap'])
            ->middleware('authz:canEditProposal')
            ->name('process.update-simulation-map');

        // POST alias for the on-unload beacon (HIGH-3): the last-second flush of
        // the Mapa de Simulações hits the same controller through this route.
        // It started life as a navigator.sendBeacon (POST-only, no headers, CSRF
        // token in the JSON body); LF-1149 moved it to a keepalive fetch that
        // sends X-XSRF-TOKEN from the cookie, but the alias stays — the flush
        // still POSTs here and the URL is baked into the shipped ziggy routes.
        Route::post('/{id}/simulation-map', [\App\Http\Controllers\ProcessManagementController::class, 'updateSimulationMap'])
            ->middleware('authz:canEditProposal')
            ->name('process.update-simulation-map.beacon');

        // FINE auto-analysis (Phase 1) — upload a FINE PDF for a bank row and get
        // back a prefill suggestion. Feature-flag gated (404 when disabled).
        Route::post('/{id}/analyze-fine', [\App\Http\Controllers\ProcessManagementController::class, 'analyzeFine'])
            ->middleware('authz:checkBankManagerAccess,assertBankManagerProcessScope')
            ->name('process.analyze-fine');
        // Explicit SUBMIT of an analysed FINE (#187 review, HIGH-1). Analysing only
        // previews; this is the confirm step that publishes the FINE as a BankFine.
        Route::post('/{id}/analyze-fine/submit', [\App\Http\Controllers\ProcessManagementController::class, 'submitAnalysedFine'])
            ->middleware('authz:checkBankManagerAccess,assertBankManagerProcessScope')
            ->name('process.fines.submit-analysed');

        // LF-100130 — «Cancelar» no diálogo de revisão: apaga o PDF analisado que
        // nunca chegou a FINE submetida (a limpeza diária apanha o separador fechado).
        Route::post('/{id}/analyze-fine/{extractionId}/cancel', [\App\Http\Controllers\ProcessManagementController::class, 'cancelAnalysedFine'])
            ->whereNumber('extractionId')
            ->middleware('authz:checkBankManagerAccess,assertBankManagerProcessScope')
            ->name('process.fines.cancel-analysed');

        // Seguro de vida do mapa: SEMPRE simulado por nós (Real Vida), nunca o
        // valor da FINE do banco (Excel linha 340).
        Route::post('/{id}/simular-seguro-vida', [\App\Http\Controllers\ProcessManagementController::class, 'quoteLifeInsurance'])
            ->middleware('authz:canEditProposal')
            ->name('process.simulate-life-insurance');

        // LF-1163: IMT + Imposto do Selo de uma coluna do mapa, calculados com a
        // MESMA tabela e o mesmo algoritmo do simulador de crédito público.
        Route::post('/{id}/impostos-escritura', [\App\Http\Controllers\ProcessManagementController::class, 'quoteDeedTaxes'])
            ->middleware('authz:canEditProposal')
            ->name('process.deed-taxes');

        Route::patch('/{id}/pending-side', [\App\Http\Controllers\ProcessManagementController::class, 'updatePendingSide'])
            ->middleware('authz:canEditProposal')
            ->name('process.update-pending-side');

        Route::patch('/{id}/atribuir', [\App\Http\Controllers\ProcessManagementController::class, 'updateAssignment'])
            ->middleware('role:CreditManager,CEO,Coordinator,NationalCoordinator,NorthCoordinator,SouthCoordinator,JuniorDistrictDirector,TeamDirector')
            ->name('process.update-assignment');

        // LF-148 — assign/reassign/clear the Gestor(a) de Crédito of a credit
        // process. CEO/CreditManager anywhere; DDJ only inside his own
        // structure (checked in the controller).
        Route::post('/{id}/gestora-credito', [\App\Http\Controllers\ProcessManagementController::class, 'updateCreditManager'])
            ->middleware('role:CreditManager,CEO,JuniorDistrictDirector')
            ->name('process.update-credit-manager');

        // Associar/alterar/remover o Parceiro(a) de Negócio de um processo de
        // crédito. Equipa de crédito em qualquer processo; o Consultor apenas no
        // seu (LF-100085). O middleware não vê a proposta, por isso o scope do
        // consultor é validado no controller — mesmo padrão da rota
        // process.update-credit-manager acima.
        // LF-1124: o dono do processo (ex.: DE/DDJ que o submeteu) também associa;
        // a rota admite todos os papéis dos processos e é canAssignBusinessPartner
        // (403 a terceiros) que decide.
        Route::post('/{id}/parceiro-negocio', [\App\Http\Controllers\ProcessManagementController::class, 'updateBusinessPartner'])
            ->middleware('role:'.implode(',', \App\Support\ProcessManagementAccess::ROLES))
            ->name('process.update-business-partner');

        Route::get('/assignable-users', [\App\Http\Controllers\ProcessManagementController::class, 'getAssignableUsers'])
            ->middleware('role:CreditManager,CEO,Coordinator,NationalCoordinator,NorthCoordinator,SouthCoordinator,JuniorDistrictDirector,TeamDirector')
            ->name('process.assignable-users');

        // LF-100159 — apagar um processo de crédito é decisão de cargo fixo, sem
        // componente por registo: o controlador exige CEO ou Super Gestor(a) de
        // Crédito e nada mais. Sobe para a rota; a verificação fica no método.
        Route::delete('/{id}', [\App\Http\Controllers\ProcessManagementController::class, 'delete'])
            ->middleware('role:CEO|CreditManager')
            ->name('process.delete');
    });

    // Processos de Imobiliário (LF-1166, F0–F2). O acesso por papel é
    // verificado no controlador (403 para quem não tem papel no módulo), como
    // no crédito; a visibilidade é o scope RealEstateProcess::visibleTo.
    // (o GET do hub, /imobiliario/processos, está registado no topo do ficheiro
    // — ver a nota junto a /imobiliario/{id}.)
    Route::group(['prefix' => 'imobiliario/processos', 'as' => 'real-estate.process.'], function () {
        Route::get('/criar', [\App\Http\Controllers\RealEstateProcessController::class, 'create'])->name('create');
        Route::post('/criar', [\App\Http\Controllers\RealEstateProcessController::class, 'store'])->middleware('authz:checkAccess')->name('store');
        Route::get('/pesquisa', [\App\Http\Controllers\RealEstateProcessController::class, 'search'])->name('search');
        Route::get('/prioridade/{priority}', [\App\Http\Controllers\RealEstateProcessController::class, 'showByPriority'])->name('priority');
        Route::get('/etapa/{stage}', [\App\Http\Controllers\RealEstateProcessController::class, 'showByStage'])->name('stage');
        Route::get('/concluidos/{status}', [\App\Http\Controllers\RealEstateProcessController::class, 'showCompleted'])->name('completed');
        Route::get('/consultor/{userId}', [\App\Http\Controllers\RealEstateProcessController::class, 'showByConsultant'])->whereNumber('userId')->name('consultant');
        Route::get('/detalhe/{id}', [\App\Http\Controllers\RealEstateProcessController::class, 'showDetail'])->whereNumber('id')->name('detail');

        Route::patch('/{id}/prioridade', [\App\Http\Controllers\RealEstateProcessController::class, 'updatePriority'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('update-priority');
        Route::patch('/{id}/etapa', [\App\Http\Controllers\RealEstateProcessController::class, 'updateStage'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('update-stage');
        Route::patch('/{id}/pendencia', [\App\Http\Controllers\RealEstateProcessController::class, 'updatePendingSide'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('update-pending-side');
        Route::patch('/{id}/proprietario', [\App\Http\Controllers\RealEstateProcessController::class, 'updateOwner'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('update-owner');
        Route::patch('/{id}/imovel', [\App\Http\Controllers\RealEstateProcessController::class, 'updateHouse'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('update-house');
        Route::post('/{id}/notas', [\App\Http\Controllers\RealEstateProcessController::class, 'addNote'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('add-note');
        Route::post('/{id}/rgpd/enviar', [\App\Http\Controllers\RealEstateProcessController::class, 'sendRgpd'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('send-rgpd');
        Route::post('/{id}/contrato', [\App\Http\Controllers\RealEstateProcessController::class, 'saveListingContract'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('save-contract');
        Route::post('/{id}/contrato/pedir', [\App\Http\Controllers\RealEstateProcessController::class, 'sendListingContractLink'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('request-contract');
        Route::post('/{id}/contrato/validar', [\App\Http\Controllers\RealEstateProcessController::class, 'validateListingContract'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('validate-contract');
        Route::patch('/{id}/lembretes', [\App\Http\Controllers\RealEstateProcessController::class, 'updateReminders'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('update-reminders');
        Route::post('/{id}/lembretes/enviar', [\App\Http\Controllers\RealEstateProcessController::class, 'sendReminderNow'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('send-reminder');

        // LF-100242 — documentos do imóvel, marketing e avanço automático.
        Route::post('/{id}/documentos-imovel', [\App\Http\Controllers\RealEstateProcessController::class, 'uploadPropertyDocument'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('upload-property-document');
        Route::post('/{id}/documentos-imovel/pedir', [\App\Http\Controllers\RealEstateProcessController::class, 'requestPropertyDocuments'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('request-property-documents');
        // LF-100383 — validação por seleção, fecho da ronda e invalidar, como no crédito.
        Route::post('/{id}/documentos-imovel/aprovar', [\App\Http\Controllers\RealEstateProcessController::class, 'approvePropertyDocuments'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('approve-property-documents');
        Route::post('/{id}/documentos-imovel/rejeitar', [\App\Http\Controllers\RealEstateProcessController::class, 'rejectPropertyDocuments'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('reject-property-documents');
        Route::post('/{id}/documentos-imovel/concluir', [\App\Http\Controllers\RealEstateProcessController::class, 'finalizePropertyDocuments'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('finalize-property-documents');
        Route::post('/{id}/documentos-imovel/{documentId}/invalidar', [\App\Http\Controllers\RealEstateProcessController::class, 'invalidatePropertyDocument'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('documentId')->name('invalidate-property-document');
        Route::delete('/{id}/documentos-imovel/{documentId}', [\App\Http\Controllers\RealEstateProcessController::class, 'deletePropertyDocument'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('documentId')->name('delete-property-document');
        // LF-1482 — documentos dos intervenientes (CC, Ficha BCFT do IMPIC, outro).
        Route::post('/{id}/documentos-clientes', [\App\Http\Controllers\RealEstateProcessController::class, 'uploadClientDocument'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('upload-client-document');
        Route::delete('/{id}/documentos-clientes/{documentId}', [\App\Http\Controllers\RealEstateProcessController::class, 'deleteClientDocument'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('documentId')->name('delete-client-document');
        Route::post('/{id}/marketing/fotografias', [\App\Http\Controllers\RealEstateProcessController::class, 'uploadHouseImages'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('upload-house-images');
        Route::delete('/{id}/marketing/fotografias/{imageId}', [\App\Http\Controllers\RealEstateProcessController::class, 'deleteHouseImage'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('imageId')->name('delete-house-image');
        Route::post('/{id}/marketing/texto', [\App\Http\Controllers\RealEstateProcessController::class, 'saveMarketingText'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('save-marketing-text');
        Route::post('/{id}/marketing/texto/mida', [\App\Http\Controllers\RealEstateProcessController::class, 'generateMarketingText'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('generate-marketing-text');
        Route::post('/{id}/marketing/material', [\App\Http\Controllers\RealEstateProcessController::class, 'uploadMarketingMaterial'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('upload-marketing-material');
        Route::delete('/{id}/marketing/material/{documentId}', [\App\Http\Controllers\RealEstateProcessController::class, 'deleteMarketingMaterial'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('documentId')->name('delete-marketing-material');
        // LF-1554 — visitas virtuais 360° (secção do cartão de Marketing).
        Route::post('/{id}/marketing/visitas', [\App\Http\Controllers\RealEstateProcessController::class, 'storeVirtualTour'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('store-virtual-tour');
        Route::patch('/{id}/marketing/visitas/ordem', [\App\Http\Controllers\RealEstateProcessController::class, 'reorderVirtualTours'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('reorder-virtual-tours');
        Route::post('/{id}/marketing/visitas/{tourId}', [\App\Http\Controllers\RealEstateProcessController::class, 'updateVirtualTour'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('tourId')->name('update-virtual-tour');
        Route::patch('/{id}/marketing/visitas/{tourId}/publicacao', [\App\Http\Controllers\RealEstateProcessController::class, 'publishVirtualTour'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('tourId')->name('publish-virtual-tour');
        Route::delete('/{id}/marketing/visitas/{tourId}', [\App\Http\Controllers\RealEstateProcessController::class, 'deleteVirtualTour'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('tourId')->name('delete-virtual-tour');
        Route::post('/{id}/marketing/visitas/{tourId}/divisoes', [\App\Http\Controllers\RealEstateProcessController::class, 'uploadVirtualTourScenes'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('tourId')->name('upload-virtual-tour-scenes');
        Route::patch('/{id}/marketing/visitas/{tourId}/divisoes/ordem', [\App\Http\Controllers\RealEstateProcessController::class, 'reorderVirtualTourScenes'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('tourId')->name('reorder-virtual-tour-scenes');
        Route::patch('/{id}/marketing/visitas/{tourId}/divisoes/{sceneId}', [\App\Http\Controllers\RealEstateProcessController::class, 'renameVirtualTourScene'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('tourId')->whereNumber('sceneId')->name('rename-virtual-tour-scene');
        Route::delete('/{id}/marketing/visitas/{tourId}/divisoes/{sceneId}', [\App\Http\Controllers\RealEstateProcessController::class, 'deleteVirtualTourScene'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('tourId')->whereNumber('sceneId')->name('delete-virtual-tour-scene');
        Route::patch('/{id}/avanco-automatico', [\App\Http\Controllers\RealEstateProcessController::class, 'updateAutoAdvance'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('update-auto-advance');

        // LF-100243 — suspend / resume the public advertisement without changing the stage.
        Route::patch('/{id}/anuncio/suspender', [\App\Http\Controllers\RealEstateProcessController::class, 'suspendAdvertising'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('suspend-advertising');
        Route::patch('/{id}/anuncio/retomar', [\App\Http\Controllers\RealEstateProcessController::class, 'resumeAdvertising'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('resume-advertising');

        // LF-100243 — campanhas em registo manual, leads do Centro de Leads e flyers.
        Route::post('/{id}/campanhas', [\App\Http\Controllers\RealEstateProcessController::class, 'storeCampaign'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('store-campaign');
        Route::patch('/{id}/campanhas/{campaignId}', [\App\Http\Controllers\RealEstateProcessController::class, 'updateCampaign'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('campaignId')->name('update-campaign');
        Route::delete('/{id}/campanhas/{campaignId}', [\App\Http\Controllers\RealEstateProcessController::class, 'deleteCampaign'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('campaignId')->name('delete-campaign');
        Route::post('/{id}/campanhas/{campaignId}/leads', [\App\Http\Controllers\RealEstateProcessController::class, 'storeCampaignLead'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('campaignId')->name('store-campaign-lead');

        Route::post('/{id}/flyers', [\App\Http\Controllers\RealEstateProcessController::class, 'storeFlyer'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('store-flyer');
        Route::patch('/{id}/flyers/{flyerId}', [\App\Http\Controllers\RealEstateProcessController::class, 'updateFlyer'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('flyerId')->name('update-flyer');
        Route::delete('/{id}/flyers/{flyerId}', [\App\Http\Controllers\RealEstateProcessController::class, 'deleteFlyer'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('flyerId')->name('delete-flyer');
        // LF-100460 — publicações para redes sociais (imagem no tamanho da rede + legenda).
        Route::post('/{id}/publicacoes', [\App\Http\Controllers\RealEstateProcessController::class, 'storeSocialPost'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('store-social-post');
        Route::patch('/{id}/publicacoes/{postId}', [\App\Http\Controllers\RealEstateProcessController::class, 'updateSocialPost'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('postId')->name('update-social-post');
        Route::delete('/{id}/publicacoes/{postId}', [\App\Http\Controllers\RealEstateProcessController::class, 'deleteSocialPost'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('postId')->name('delete-social-post');
        Route::get('/{id}/flyers/{flyerId}/imprimir', [\App\Http\Controllers\RealEstateProcessController::class, 'printFlyer'])->whereNumber('id')->whereNumber('flyerId')->name('print-flyer');

        // ------------------------------------------- propostas (LF-100244)
        Route::post('/{id}/propostas', [\App\Http\Controllers\RealEstateProcessController::class, 'storeOffer'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('store-offer');
        Route::patch('/{id}/propostas/{offerId}', [\App\Http\Controllers\RealEstateProcessController::class, 'updateOffer'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('offerId')->name('update-offer');
        Route::post('/{id}/propostas/{offerId}/registar', [\App\Http\Controllers\RealEstateProcessController::class, 'registerOffer'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('offerId')->name('register-offer');
        Route::post('/{id}/propostas/{offerId}/recusar', [\App\Http\Controllers\RealEstateProcessController::class, 'rejectOffer'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('offerId')->name('reject-offer');
        Route::post('/{id}/propostas/{offerId}/retirar', [\App\Http\Controllers\RealEstateProcessController::class, 'withdrawOffer'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('offerId')->name('withdraw-offer');
        Route::post('/{id}/propostas/{offerId}/aceitar', [\App\Http\Controllers\RealEstateProcessController::class, 'acceptOffer'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('offerId')->name('accept-offer');
        Route::post('/{id}/propostas/link', [\App\Http\Controllers\RealEstateProcessController::class, 'createOfferLink'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('create-offer-link');
        Route::delete('/{id}/propostas/link/{linkId}', [\App\Http\Controllers\RealEstateProcessController::class, 'revokeOfferLink'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->whereNumber('linkId')->name('revoke-offer-link');
        Route::post('/{id}/propostas/enviar', [\App\Http\Controllers\RealEstateProcessController::class, 'sendOfferChoice'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('send-offer-choice');
        Route::post('/{id}/propostas/escolha/registar', [\App\Http\Controllers\RealEstateProcessController::class, 'acknowledgeOfferChoice'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('acknowledge-offer-choice');
        Route::get('/{id}/propostas/registo', [\App\Http\Controllers\RealEstateProcessController::class, 'downloadOfferRegister'])->whereNumber('id')->name('offer-register');

        // ------------------------------------------------ CPCV (LF-100244)
        Route::post('/{id}/cpcv/clausulas', [\App\Http\Controllers\RealEstateProcessController::class, 'saveCpcvClauses'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('save-cpcv-clauses');
        Route::post('/{id}/cpcv/elementos', [\App\Http\Controllers\RealEstateProcessController::class, 'saveCpcvParticulars'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('save-cpcv-particulars');
        Route::post('/{id}/cpcv/clausulas/mida', [\App\Http\Controllers\RealEstateProcessController::class, 'draftCpcvClause'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('draft-cpcv-clause');
        Route::post('/{id}/cpcv/assinado', [\App\Http\Controllers\RealEstateProcessController::class, 'uploadSignedCpcv'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('upload-signed-cpcv');
        Route::post('/{id}/cpcv/pedir', [\App\Http\Controllers\RealEstateProcessController::class, 'sendCpcvSignatureLink'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('request-cpcv');
        Route::post('/{id}/cpcv/validar', [\App\Http\Controllers\RealEstateProcessController::class, 'validateCpcvSignature'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('validate-cpcv');
        Route::get('/{id}/cpcv/imprimir', [\App\Http\Controllers\RealEstateProcessController::class, 'printCpcv'])->whereNumber('id')->name('print-cpcv');

        // -------------------------------- análise de crédito (LF-100244)
        Route::patch('/{id}/credito/via', [\App\Http\Controllers\RealEstateProcessController::class, 'updateCreditMode'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('update-credit-mode');
        Route::post('/{id}/credito/abrir', [\App\Http\Controllers\RealEstateProcessController::class, 'openCreditAnalysis'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('open-credit-analysis');
        Route::post('/{id}/credito/aprovado', [\App\Http\Controllers\RealEstateProcessController::class, 'uploadCreditApproval'])->middleware('authz:checkAccess,findVisible,canEdit')->whereNumber('id')->name('upload-credit-approval');
    });

    // Gestão dos Bancos Mutuantes — credit management (GC / SGC / CEO) and the
    // Administrativo, who maintains the company defaults (LF-1102).
    Route::group(['prefix' => 'bancos-mutuantes', 'middleware' => ['role:CreditManager|CreditTeamManager|CEO|AdministrativeCoordinator']], function () {
        Route::get('/', [\App\Http\Controllers\BancoMutuanteController::class, 'index'])->name('bancos-mutuantes.index');
        // O contacto habitual da própria gestora (camada do meio). Sem id de
        // utilizador na rota: o dono é sempre quem está autenticada.
        Route::patch('/{banco}/o-meu-contacto', [\App\Http\Controllers\BancoMutuanteController::class, 'updateMine'])->name('bancos-mutuantes.update-mine');
        // As predefinições da empresa: a Gestora de Crédito já não as edita
        // (LF-1102). = BancoMutuanteController::COMPANY_EDITOR_ROLES. A antiga
        // `PATCH /{banco}/gestor` (sem leitor no ecrã) escrevia aqui a partir de
        // qualquer gestora e saiu.
        Route::middleware('role:CEO|AdministrativeCoordinator|CreditManager')->group(function () {
            Route::post('/', [\App\Http\Controllers\BancoMutuanteController::class, 'store'])->name('bancos-mutuantes.store');
            Route::patch('/{banco}', [\App\Http\Controllers\BancoMutuanteController::class, 'update'])->name('bancos-mutuantes.update');
            Route::delete('/{banco}', [\App\Http\Controllers\BancoMutuanteController::class, 'destroy'])->name('bancos-mutuantes.destroy');
        });
    });

    // LF-1132 — mensagens WhatsApp por associar (whatsapp_unmatched_messages):
    // só quem vê TODOS os processos (Super Gestora e CEO). Uma linha retida não
    // tem processo, logo não tem gestora: não há âmbito por gestora possível
    // para ler ou descartar, e a Gestor(a) de Crédito fica de fora. O contador
    // do menu e a Mida leem este `role:` (RouteRoleGate).
    Route::group(['prefix' => 'whatsapp/por-associar', 'middleware' => ['role:CreditManager|CEO']], function () {
        Route::get('/', [\App\Http\Controllers\WhatsAppUnmatchedController::class, 'index'])->name('whatsapp-unmatched.index');
        Route::get('/titulares', [\App\Http\Controllers\WhatsAppUnmatchedController::class, 'search'])->name('whatsapp-unmatched.search');
        Route::post('/{id}/associar', [\App\Http\Controllers\WhatsAppUnmatchedController::class, 'associate'])->whereNumber('id')->name('whatsapp-unmatched.associate');
        Route::delete('/{id}', [\App\Http\Controllers\WhatsAppUnmatchedController::class, 'destroy'])->whereNumber('id')->name('whatsapp-unmatched.destroy');
    });

    // LF-100389 (fase 1) — conversa WhatsApp das equipas de Seguros e
    // Imobiliário. NÃO ENVIA NADA (grava «Simulação — não enviado»). Flag
    // WHATSAPP_TEAMS_ENABLED desligada = 404. O acesso é o da página do assunto
    // (apólice / proposta de seguro / processo de imobiliário), verificado no
    // controlador.
    Route::group(['prefix' => 'whatsapp-equipas/{subject}/{id}', 'middleware' => ['throttle:team-whatsapp', 'authz:resolveWritable']], function () {
        Route::post('/mensagens', [\App\Http\Controllers\TeamWhatsAppController::class, 'send'])->whereIn('subject', ['apolice', 'proposta', 'imobiliario'])->whereNumber('id')->name('team-whatsapp.send');
        // Só fora de produção: uma mensagem «do cliente» para a demonstração.
        Route::post('/simular-recebida', [\App\Http\Controllers\TeamWhatsAppController::class, 'simulateInbound'])->whereIn('subject', ['apolice', 'proposta', 'imobiliario'])->whereNumber('id')->name('team-whatsapp.simulate-inbound');
        // LF-1772 (fatia 2): marcar uma reunião no registo e enviar o convite.
        Route::post('/reunioes', [\App\Http\Controllers\TeamWhatsAppController::class, 'scheduleMeeting'])->whereIn('subject', ['apolice', 'proposta', 'imobiliario'])->whereNumber('id')->name('team-whatsapp.meeting');
    });

    Route::group(['prefix' => 'analise-performance'], function () {
        // Main unified route for all performance analysis - redirects based on user role
        Route::get('/', [PerformanceAnalysisController::class, 'index'])->name('performance.analysis');

        // Tab-specific routes
        Route::get('/equipa', [PerformanceAnalysisController::class, 'team'])->name('performance.analysis.team');
        Route::get('/pessoal', [PerformanceAnalysisController::class, 'personal'])->name('performance.analysis.personal');

        // Historical analysis route
        Route::get('/historico/{year}/{month}', [PerformanceAnalysisController::class, 'historicalAnalysis'])->name('performance.analysis-historical');

        Route::post('/pessoal/post', [ PerformanceAnalysisController::class, 'personalPerformanceAnalysisPost'])->name('performance.personal-analysis-post');
    });


    Route::get('/comissoes', ComissoesController::class)->name('comissoes');
    Route::get('/comissoes/ultima', [ComissoesController::class, 'last'])->name('comissoes.last');
    // LF-1399 — as comissões, os pagamentos e a carteira da estrutura de quem
    // chefia (DE, DDJ, Coordenador Nacional). O `role:` é
    // HierarchyFinanceScope::ROLES; o âmbito por pessoa vive no controlador.
    Route::middleware(['role:'.implode('|', \App\Support\HierarchyFinanceScope::ROLES)])->group(function () {
        Route::get('/comissoes/equipa', [\App\Http\Controllers\TeamCommissionsController::class, 'index'])->name('commissions.team');
        Route::get('/comissoes/equipa/exportar', [\App\Http\Controllers\TeamCommissionsController::class, 'export'])->name('commissions.team.export');
    });
    Route::get('/comissoes/financeira', [ComissoesController::class, 'financial'])->name('commissions.financial');
    Route::get('/comissoes/comissoes-test', [ComissoesController::class, 'ceoDebug'])->middleware(['role:CEO|FinancialDirector'])->name('commissions.test');
    Route::get('/comissoes/em-atraso', [ComissoesController::class, 'overdueReport'])->middleware(['role:CEO|FinancialDirector'])->name('commissions.overdue');
    // LF-1492 — painel de comissões pagas / por pagar (global e por processo).
    // CEO e DF veem tudo; os coordenadores só a sua estrutura (no controlador).
    Route::get('/comissoes/painel', [\App\Http\Controllers\CommissionsDashboardController::class, 'index'])
        ->middleware(['role:CEO|FinancialDirector|Coordinator|NationalCoordinator|NorthCoordinator|SouthCoordinator'])
        ->name('commissions.dashboard');

    // LF-1651 — comissões a guardar (em atraso + fundo dos cancelados), por
    // pessoa e acumulado até ao mês. O `role:` é CommissionSavingsController::ROLES.
    Route::middleware(['role:'.implode('|', \App\Http\Controllers\CommissionSavingsController::ROLES)])->group(function () {
        Route::get('/comissoes/a-guardar', [\App\Http\Controllers\CommissionSavingsController::class, 'index'])->name('commissions.savings');
        Route::get('/comissoes/a-guardar/exportar', [\App\Http\Controllers\CommissionSavingsController::class, 'export'])->name('commissions.savings.export');
    });

    // Cancellation debt management (CEO and FinancialDirector only)
    Route::middleware(['role:CEO|FinancialDirector'])->prefix('comissoes/divida-cancelados')->group(function () {
        Route::get('/importar', [CancellationDebtController::class, 'importPage'])->name('cancellation-debt.import');
        Route::post('/importar', [CancellationDebtController::class, 'importCsv'])->name('cancellation-debt.import-csv');
        Route::get('/{user}', [CancellationDebtController::class, 'summary'])->name('cancellation-debt.summary');
        Route::get('/{user}/page', [CancellationDebtController::class, 'page'])->name('cancellation-debt.page');
        Route::post('/{user}/recovery', [CancellationDebtController::class, 'recover'])->name('cancellation-debt.recover');
        Route::post('/{user}/opening-balances', [CancellationDebtController::class, 'updateOpeningBalances'])->name('cancellation-debt.opening-balances');
    });

    // Financial Escriturados Routes (Financial and CEO)
    Route::middleware(['role:CEO|FinancialDirector'])->group(function () {
        Route::get('/financeira/escriturados', [\App\Http\Controllers\FinancialEscrituradosController::class, 'index'])->name('financial.escriturados');
        Route::post('/financeira/escriturados/bulk-update', [\App\Http\Controllers\FinancialEscrituradosController::class, 'bulkUpdateToFundingDeeded'])->name('financial.escriturados.bulk-update');
    });

    // PDEADS Eligible Consultants Report (CEO and FinancialDirector)
    Route::get('/financeira/pdeads-elegiveis', [\App\Http\Controllers\PdeadsEligibleController::class, 'index'])
        ->middleware(['role:CEO|FinancialDirector|OperationsDirector'])
        ->name('pdeads.eligible');

    // LF-1656 — «Contabilidade»: o pacote mensal para a contabilidade. Flag
    // ACCOUNTING_PACK_ENABLED + CEO/Direção Financeira (App\Support\AccountingAccess,
    // a mesma regra do cartão da página inicial); 404 para os outros.
    Route::middleware(\App\Http\Middleware\AccountingAccess::class)->prefix('contabilidade')->name('accounting.')->group(function () {
        Route::get('/', [\App\Http\Controllers\AccountingController::class, 'index'])->name('index');
        Route::post('/documentos', [\App\Http\Controllers\AccountingController::class, 'upload'])->name('upload');
        Route::post('/documentos/mover', [\App\Http\Controllers\AccountingController::class, 'move'])->name('move');
        Route::patch('/documentos/{document}', [\App\Http\Controllers\AccountingController::class, 'update'])->whereNumber('document')->name('update');
        Route::delete('/documentos/{document}', [\App\Http\Controllers\AccountingController::class, 'destroy'])->whereNumber('document')->name('destroy');
        Route::post('/documentos/{document}/excluir', [\App\Http\Controllers\AccountingController::class, 'exclude'])->whereNumber('document')->name('exclude');
        Route::post('/documentos/{document}/incluir', [\App\Http\Controllers\AccountingController::class, 'include'])->whereNumber('document')->name('include');
        Route::post('/documentos/{document}/ler', [\App\Http\Controllers\AccountingController::class, 'retry'])->whereNumber('document')->name('retry');
        // LF-1657 — documentos captados das caixas de email.
        Route::post('/documentos/{document}/confirmar', [\App\Http\Controllers\AccountingController::class, 'confirm'])->whereNumber('document')->name('confirm');
        Route::post('/documentos/{document}/rejeitar', [\App\Http\Controllers\AccountingController::class, 'reject'])->whereNumber('document')->name('reject');
        Route::get('/documentos/{document}/ficheiro', [\App\Http\Controllers\AccountingController::class, 'file'])->whereNumber('document')->name('file');
        Route::get('/{year}/{month}', [\App\Http\Controllers\AccountingController::class, 'show'])->whereNumber(['year', 'month'])->name('month');
        Route::post('/{year}/{month}/ler-por-ler', [\App\Http\Controllers\AccountingController::class, 'retryFailed'])->whereNumber(['year', 'month'])->name('retry-failed');
        Route::get('/{year}/{month}/zip', [\App\Http\Controllers\AccountingController::class, 'exportZip'])->whereNumber(['year', 'month'])->name('export.zip');
        Route::get('/{year}/{month}/excel', [\App\Http\Controllers\AccountingController::class, 'exportSpreadsheet'])->whereNumber(['year', 'month'])->name('export.xlsx');
    });

    // Commission Receipt Routes
    Route::prefix('api/commissions')->group(function () {
        // Carregar/ver/descarregar/apagar o recibo depende do REGISTO
        // (canAccessCommission: a própria comissão, a da equipa, ou CEO/DF), por
        // isso não cabe num `role:` — LF-100159 declara-o com `authz:`.
        // Use explicit parameter name to avoid model binding for mock commission IDs
        Route::post('/{commissionId}/receipt', [\App\Http\Controllers\CommissionReceiptController::class, 'upload'])->middleware('authz:canAccessCommission')->where('commissionId', '[0-9]+|mock_commission_\d+_\d+');
        Route::get('/{commissionId}/receipt/view', [\App\Http\Controllers\CommissionReceiptController::class, 'view'])->where('commissionId', '[0-9]+|mock_commission_\d+_\d+');
        Route::get('/{commissionId}/receipt/download', [\App\Http\Controllers\CommissionReceiptController::class, 'download'])->where('commissionId', '[0-9]+|mock_commission_\d+_\d+');
        Route::delete('/{commissionId}/receipt', [\App\Http\Controllers\CommissionReceiptController::class, 'delete'])->middleware('authz:canAccessCommission')->where('commissionId', '[0-9]+|mock_commission_\d+_\d+');

        // Marcar como paga/não paga e exportar recibos são decisões da direção
        // financeira, sem componente por registo: `hasAnyRole(['FinancialDirector',
        // 'CEO'])` nos quatro métodos. LF-100159 sobe-o para a rota; a
        // verificação do controlador mantém-se como defesa em profundidade.
        Route::middleware('role:CEO|FinancialDirector')->group(function () {
            Route::post('/bulk-mark-paid', [\App\Http\Controllers\CommissionReceiptController::class, 'bulkMarkPaid']);
            Route::post('/{commissionId}/mark-paid', [\App\Http\Controllers\CommissionReceiptController::class, 'markPaid'])->where('commissionId', '[0-9]+|mock_commission_\d+_\d+');
            Route::post('/{commissionId}/mark-unpaid', [\App\Http\Controllers\CommissionReceiptController::class, 'markUnpaid'])->where('commissionId', '[0-9]+|mock_commission_\d+_\d+');
            Route::get('/export-receipts', [\App\Http\Controllers\CommissionReceiptController::class, 'exportReceipts']);
        });
    });

    // Salary Payment Routes (Financial and CEO)
    Route::middleware(['role:CEO|FinancialDirector'])->prefix('api/salaries')->group(function () {
        Route::get('/', [\App\Http\Controllers\SalaryPaymentController::class, 'index']);
        Route::post('/', [\App\Http\Controllers\SalaryPaymentController::class, 'store']);
        Route::post('/{salary}/receipt', [\App\Http\Controllers\SalaryPaymentController::class, 'uploadReceipt']);
        Route::get('/{salary}/receipt/view', [\App\Http\Controllers\SalaryPaymentController::class, 'viewReceipt']);
        Route::get('/{salary}/receipt/download', [\App\Http\Controllers\SalaryPaymentController::class, 'downloadReceipt']);
        Route::delete('/{salary}/receipt', [\App\Http\Controllers\SalaryPaymentController::class, 'deleteReceipt']);
        Route::put('/{salary}', [\App\Http\Controllers\SalaryPaymentController::class, 'update']);
        Route::post('/bulk-mark-paid', [\App\Http\Controllers\SalaryPaymentController::class, 'bulkMarkPaid']);
        Route::post('/{salary}/mark-paid', [\App\Http\Controllers\SalaryPaymentController::class, 'markPaid']);
        Route::post('/{salary}/mark-unpaid', [\App\Http\Controllers\SalaryPaymentController::class, 'markUnpaid']);
        Route::get('/export-receipts', [\App\Http\Controllers\SalaryPaymentController::class, 'exportReceipts']);
    });

    // LF-286 — o utilizador interno vê os seus pagamentos de salário e descarrega
    // os seus recibos. Só leitura e só do próprio (o controlador filtra por
    // user_id = utilizador autenticado); as rotas da DF acima não mudam.
    Route::get('/pagamentos/meus-recibos', [PaymentsController::class, 'myReceipts'])->name('payments.my-receipts');
    Route::get('/api/my-salaries', [\App\Http\Controllers\SalaryPaymentController::class, 'myPayments'])->name('salaries.mine');
    Route::get('/api/my-salaries/{salary}/receipt/download', [\App\Http\Controllers\SalaryPaymentController::class, 'downloadOwnReceipt'])
        ->where('salary', '[0-9]+')->name('salaries.mine.download');

    // LF-100197 — audiência decidida pelo André (29/09): CEO, SuperAdmin,
    // Direção Financeira e Coordenação Administrativa. Antes só havia `auth`:
    // qualquer papel via a lista de internos e de consultores. O cartão da
    // página inicial e o atalho seguem este `role:` (routeAccess, via
    // RouteRoleGate). O SuperAdmin e a Coordenação Administrativa abrem as
    // páginas (a lista de pessoas), mas os dados de salários e comissões por
    // trás (/api/salaries, commissions.financial) continuam só do CEO e da
    // Direção Financeira — escolha deliberada, fixada em teste.
    Route::group(['prefix' => 'pagamentos', 'middleware' => ['role:CEO|SuperAdmin|FinancialDirector|AdministrativeCoordinator']], function () {
        Route::get('/interno', [PaymentsController::class, 'internal'])->name('payments.internal');
        Route::get('/consultor', [PaymentsController::class, 'consultant'])->name('payments.consultant');
    });

    Route::get('/em-breve', function () {
        return Inertia::render('ComingSoon', [
            'feature' => request()->query('feature')
        ]);
    })->name('coming-soon');

    // News management routes (protected by NewsManagementAccess middleware)
    Route::group(['prefix' => 'admin/noticias', 'middleware' => [\App\Http\Middleware\NewsManagementAccess::class]], function () {
        Route::get('/', [NewsController::class, 'index'])->name('news.index');
        Route::get('/criar', [NewsController::class, 'create'])->name('news.create');
        Route::post('/', [NewsController::class, 'store'])->name('news.store');
        Route::get('/{id}/editar', [NewsController::class, 'edit'])->name('news.edit');
        Route::patch('/{id}', [NewsController::class, 'update'])->name('news.update');
        Route::delete('/{id}', [NewsController::class, 'destroy'])->name('news.destroy');
        Route::patch('/{id}/alternar-publicacao', [NewsController::class, 'togglePublish'])->name('news.toggle-publish');
    });

    // Public news detail route (accessible to all authenticated users)
    Route::get('/noticias/{slug}', [NewsController::class, 'show'])->name('news.show');

    // Documents management routes (protected by DocumentsManagementAccess middleware)
    Route::group(['prefix' => 'admin/documentos', 'middleware' => [\App\Http\Middleware\DocumentsManagementAccess::class]], function () {
        Route::get('/', [DocumentsController::class, 'manage'])->name('documents.manage');
        Route::get('/criar', [DocumentsController::class, 'create'])->name('documents.create');
        Route::post('/', [DocumentsController::class, 'store'])->name('documents.store');
        Route::get('/{id}/editar', [DocumentsController::class, 'edit'])->name('documents.edit');
        Route::patch('/{id}', [DocumentsController::class, 'update'])->name('documents.update');
        Route::delete('/{id}', [DocumentsController::class, 'destroy'])->name('documents.destroy');
        Route::post('/{id}/atribuir', [DocumentsController::class, 'assignUsers'])->name('documents.assign');
    });

    // Secure CC document view/download routes (authenticated users with proposal access)
    Route::get('/documentos/cc/{id}/visualizar', [\App\Http\Controllers\CCDocumentController::class, 'view'])->name('documents.cc.view');
    Route::get('/documentos/cc/{id}/descarregar', [\App\Http\Controllers\CCDocumentController::class, 'download'])->name('documents.cc.download');

    // Vouchers management routes (protected by DocumentsManagementAccess middleware)
    Route::group(['prefix' => 'admin/vales', 'middleware' => [\App\Http\Middleware\DocumentsManagementAccess::class]], function () {
        Route::get('/', [VouchersController::class, 'manage'])->name('vouchers.manage');
        Route::get('/criar', [VouchersController::class, 'create'])->name('vouchers.create');
        Route::post('/', [VouchersController::class, 'store'])->name('vouchers.store');
        Route::get('/{id}/editar', [VouchersController::class, 'edit'])->name('vouchers.edit');
        Route::patch('/{id}', [VouchersController::class, 'update'])->name('vouchers.update');
        Route::delete('/{id}', [VouchersController::class, 'destroy'])->name('vouchers.destroy');
    });

    // Real Estate management routes (protected by HousingManagementAccess middleware)
    Route::group(['prefix' => 'admin/imoveis', 'middleware' => [\App\Http\Middleware\HousingManagementAccess::class]], function () {
        Route::get('/', [\App\Http\Controllers\Admin\HouseController::class, 'index'])->name('admin.houses.index');
        Route::get('/criar', [\App\Http\Controllers\Admin\HouseController::class, 'create'])->name('admin.houses.create');
        Route::post('/', [\App\Http\Controllers\Admin\HouseController::class, 'store'])->name('admin.houses.store');
        Route::get('/{id}/editar', [\App\Http\Controllers\Admin\HouseController::class, 'edit'])->name('admin.houses.edit');
        Route::match(['put', 'post'], '/{id}', [\App\Http\Controllers\Admin\HouseController::class, 'update'])->name('admin.houses.update');
        Route::delete('/{id}', [\App\Http\Controllers\Admin\HouseController::class, 'destroy'])->name('admin.houses.destroy');
        Route::patch('/{id}/alternar-ativo', [\App\Http\Controllers\Admin\HouseController::class, 'toggleActive'])->name('admin.houses.toggle-active');
        // LF-100650 — a gestão fica com a suspensão de um processo.
        Route::patch('/{id}/manter-desligada', [\App\Http\Controllers\Admin\HouseController::class, 'keepOff'])->name('admin.houses.keep-off');
        Route::post('/{id}/documents', [\App\Http\Controllers\Admin\HouseController::class, 'uploadDocument'])->name('admin.houses.documents.upload');
        Route::delete('/{id}/documents/{documentId}', [\App\Http\Controllers\Admin\HouseController::class, 'deleteDocument'])->name('admin.houses.documents.delete');
        Route::post('/{id}/aprovar', [\App\Http\Controllers\Admin\HouseController::class, 'approve'])->name('admin.houses.approve');
        Route::post('/{id}/rejeitar', [\App\Http\Controllers\Admin\HouseController::class, 'reject'])->name('admin.houses.reject');
    });

    // Real Estate Agent routes
    // LF-100326 — o Gestor(a) de Imobiliário VÊ as estatísticas e as leads dos
    // agentes (decisão do André, 24/09): as duas páginas de leitura abrem aos
    // papéis de RealEstateAgentController::VIEWER_ROLES. Criar/editar/apagar
    // uma lead continua só do agente dono dela.
    Route::middleware(['auth', 'role:'.implode('|', \App\Http\Controllers\RealEstateAgentController::VIEWER_ROLES)])->group(function () {
        Route::get('/agente-imobiliario/estatisticas', [\App\Http\Controllers\RealEstateAgentController::class, 'statistics'])->name('real-estate-agent.statistics');
        Route::get('/agente-imobiliario/leads', [\App\Http\Controllers\RealEstateAgentController::class, 'leads'])->name('real-estate-agent.leads');
    });

    Route::middleware(['auth', 'role:RealEstateAgent'])->group(function () {
        Route::post('/agente-imobiliario/leads', [\App\Http\Controllers\RealEstateAgentController::class, 'storeLead'])->name('real-estate-agent.leads.store');
        Route::put('/agente-imobiliario/leads/{id}', [\App\Http\Controllers\RealEstateAgentController::class, 'updateLead'])->name('real-estate-agent.leads.update');
        Route::delete('/agente-imobiliario/leads/{id}', [\App\Http\Controllers\RealEstateAgentController::class, 'deleteLead'])->name('real-estate-agent.leads.delete');
    });

    // Real Estate settings routes (protected by HousingManagementAccess middleware)
    Route::group(['prefix' => 'admin/imobiliario', 'middleware' => [\App\Http\Middleware\HousingManagementAccess::class]], function () {
        Route::get('/definicoes', [\App\Http\Controllers\Admin\RealEstateSettingsController::class, 'index'])->name('admin.real-estate.settings');
        Route::put('/definicoes', [\App\Http\Controllers\Admin\RealEstateSettingsController::class, 'update'])->name('admin.real-estate.settings.update');
        Route::post('/estatisticas', [\App\Http\Controllers\Admin\RealEstateSettingsController::class, 'storeStatistic'])->name('admin.real-estate.statistics.store');
        Route::put('/estatisticas/{id}', [\App\Http\Controllers\Admin\RealEstateSettingsController::class, 'updateStatistic'])->name('admin.real-estate.statistics.update');
        Route::delete('/estatisticas/{id}', [\App\Http\Controllers\Admin\RealEstateSettingsController::class, 'destroyStatistic'])->name('admin.real-estate.statistics.destroy');
        Route::get('/estatisticas', [\App\Http\Controllers\Admin\RealEstateAnalyticsController::class, 'index'])->name('admin.real-estate.analytics');
    });
});

// (LF-100143) The duplicate registration of POST /api/real-estate/leads that
// used to sit here was byte-identical to the one at the top of this file; the
// last registration silently won, which made the endpoint's real middleware
// hard to read. Removed — the single public registration above is the live one.

// WhatsApp webhook (LF-152, public — Meta signs its POSTs and we verify the
// signature; the GET handshake echoes a verify-token challenge). CSRF is
// excepted in bootstrap/app.php. Phase 2 ingests inbound client messages here
// as well as the delivery statuses of Phase 1.
//
// Both routes are throttled because both are reachable by anyone on the
// internet and both do work before they can refuse: the POST hashes the whole
// request body to check the signature, and the GET compares a token. Without a
// limiter, a stranger could pin a worker per request all day for free.
//
// The sizes are set from Meta's real behaviour, not from caution. Meta batches
// several messages into one POST and the L&F volume is a handful of credit
// processes a day, so 300 requests/minute (5/s) is orders of magnitude above
// anything Meta will ever send while still capping a flood; the GET handshake
// happens a few times in a webhook's whole lifetime, so 30/minute is generous.
// A throttled request gets a 429, which is a non-2xx — Meta's own retry policy
// then redelivers it, so nothing is lost even if the ceiling is ever touched.
Route::get('/webhooks/whatsapp', [\App\Http\Controllers\WhatsAppWebhookController::class, 'verify'])
    ->middleware('throttle:whatsapp-webhook-verify');
Route::post('/webhooks/whatsapp', [\App\Http\Controllers\WhatsAppWebhookController::class, 'handle'])
    ->middleware('throttle:whatsapp-webhook-handle');

// LF-100054 — Leads Fase 3: lead ads da Meta (Facebook/Instagram). Público como
// o do WhatsApp: a Meta assina cada POST (X-Hub-Signature-256, verificado) e o
// GET é o aperto de mão do verify token. 404 enquanto META_LEADS_ENABLED estiver
// desligado. CSRF excecionado em bootstrap/app.php.
Route::get('/webhooks/meta-leads', [\App\Http\Controllers\MetaLeadWebhookController::class, 'verify'])
    ->middleware('throttle:meta-leads-webhook-verify');
Route::post('/webhooks/meta-leads', [\App\Http\Controllers\MetaLeadWebhookController::class, 'handle'])
    ->middleware('throttle:meta-leads-webhook-handle');

Route::middleware('auth')->group(function () {

    // Email settings routes (CEO only)
    Route::group(['prefix' => 'admin/definicoes-email', 'middleware' => [\App\Http\Middleware\EmailSettingsAccess::class]], function () {
        Route::get('/', [\App\Http\Controllers\Admin\EmailSettingsController::class, 'index'])->name('admin.email-settings.index');
        // Before PUT /{id}, or that route would take "whatsapp" as an id.
        Route::put('/whatsapp', [\App\Http\Controllers\Admin\EmailSettingsController::class, 'updateWhatsApp'])->name('admin.email-settings.whatsapp');
        // LF-100389 — números de WhatsApp das equipas (flag WHATSAPP_TEAMS_ENABLED).
        Route::put('/whatsapp-equipas', [\App\Http\Controllers\Admin\EmailSettingsController::class, 'updateWhatsAppTeams'])->name('admin.email-settings.whatsapp-teams');
        Route::put('/{id}', [\App\Http\Controllers\Admin\EmailSettingsController::class, 'update'])->name('admin.email-settings.update');
        Route::post('/bulk-update', [\App\Http\Controllers\Admin\EmailSettingsController::class, 'bulkUpdate'])->name('admin.email-settings.bulk-update');
        Route::post('/{id}/testar', [\App\Http\Controllers\Admin\EmailSettingsController::class, 'sendTest'])->name('admin.email-settings.test');
        Route::post('/{id}/testar-customizado', [\App\Http\Controllers\Admin\EmailSettingsController::class, 'sendTestCustom'])->name('admin.email-settings.test-custom');
    });

    // Marketing consents admin (CEO / SuperAdmin / MarketingDirector) — view the
    // state of every recorded consent and honour a withdrawal by hand. Same
    // access gate as email settings.
    Route::group(['prefix' => 'admin/consentimentos-marketing', 'middleware' => [\App\Http\Middleware\EmailSettingsAccess::class]], function () {
        Route::get('/', [\App\Http\Controllers\Admin\MarketingConsentController::class, 'index'])->name('admin.marketing-consents.index');
        // LF-1141: o CSV do registo (CEO / SuperAdmin; o controlador volta a verificar).
        Route::get('/exportar', [\App\Http\Controllers\Admin\MarketingConsentController::class, 'export'])->name('admin.marketing-consents.export');
        Route::post('/{id}/retirar', [\App\Http\Controllers\Admin\MarketingConsentController::class, 'withdraw'])->name('admin.marketing-consents.withdraw');
    });

    // General settings routes (CEO only)
    // LF-100159 — `role:` espelha o `checkAccess()` do controlador (hasRole
    // ['CEO','SuperAdmin']), que se mantém como defesa em profundidade.
    Route::group(['prefix' => 'admin/definicoes-gerais', 'middleware' => ['role:CEO|SuperAdmin']], function () {
        Route::get('/', [\App\Http\Controllers\Admin\GeneralSettingsController::class, 'index'])->name('admin.general-settings.index');
        Route::put('/', [\App\Http\Controllers\Admin\GeneralSettingsController::class, 'update'])->name('admin.general-settings.update');
        Route::post('/', [\App\Http\Controllers\Admin\GeneralSettingsController::class, 'update'])->name('admin.general-settings.update');
    });

    // User manual (Manual / Ajuda) — visible to every authenticated user; the
    // controller filters articles by the viewer's roles (with a "ver tudo"
    // toggle for privileged roles).
    Route::middleware('verified')->group(function () {
        Route::get('/manual', [\App\Http\Controllers\ManualController::class, 'index'])->name('manual.index');
        Route::get('/manual/{slug}', [\App\Http\Controllers\ManualController::class, 'show'])->name('manual.show');
        // LF-1553 — progresso nas visitas guiadas (visto / saltado).
        Route::post('/visitas-guiadas/{key}', [\App\Http\Controllers\GuidedTourController::class, 'store'])
            ->where('key', '[a-z0-9-]{1,64}')
            ->middleware('throttle:guided-tours-progress')
            ->name('guided-tours.progress');
    });

    // LF-100391 — caixa de tickets. Qualquer utilizador abre um ticket e vê os
    // seus; SuperAdmin e CEO veem e gerem todos. O ticket de outra pessoa dá
    // 404 (SupportTicketController::findVisible).
    // LF-100154 — sem `verified`, de propósito: quem ficou com o email por
    // verificar tem de conseguir pedir ajuda.
    Route::group([], function () {
        Route::get('/tickets', [\App\Http\Controllers\SupportTicketController::class, 'index'])->name('tickets.index');
        Route::post('/tickets', [\App\Http\Controllers\SupportTicketController::class, 'store'])
            ->middleware('throttle:tickets-store')
            ->name('tickets.store');
        Route::get('/tickets/{ticket}', [\App\Http\Controllers\SupportTicketController::class, 'show'])->whereNumber('ticket')->name('tickets.show');
        Route::post('/tickets/{ticket}/respostas', [\App\Http\Controllers\SupportTicketController::class, 'comment'])
            ->whereNumber('ticket')
            ->middleware(['authz:findVisible', 'throttle:tickets-comment'])
            ->name('tickets.comment');
        Route::get('/tickets/{ticket}/anexo', [\App\Http\Controllers\SupportTicketController::class, 'attachment'])->whereNumber('ticket')->name('tickets.attachment');
        Route::post('/tickets/{ticket}/mida-feedback', [\App\Http\Controllers\SupportTicketController::class, 'feedback'])
            ->whereNumber('ticket')->middleware(['authz:findVisible', 'throttle:tickets-comment'])->name('tickets.mida-feedback');
    });
    Route::group(['prefix' => 'admin/tickets', 'middleware' => ['verified', 'role:SuperAdmin|CEO']], function () {
        Route::get('/', [\App\Http\Controllers\SupportTicketController::class, 'manage'])->name('admin.tickets.index');
        Route::patch('/{ticket}', [\App\Http\Controllers\SupportTicketController::class, 'update'])->whereNumber('ticket')->name('admin.tickets.update');
        Route::post('/{ticket}/mida-sugestao', [\App\Http\Controllers\SupportTicketController::class, 'suggest'])
            ->whereNumber('ticket')->middleware('throttle:tickets-mida-suggest')->name('admin.tickets.suggest');
    });

    // LF-100513 — leitura financeira independente; policy direta, sem Gate::before.
    Route::middleware('verified')->prefix('mida/financeiro')->group(function () {
        Route::get('/', [\App\Http\Controllers\MidaMeetingController::class, 'finance'])->name('mida-meetings.finance');
        Route::get('/estado', [\App\Http\Controllers\MidaMeetingController::class, 'financeState'])->name('mida-meetings.finance-state');
        // LF-1922: authorised in the controller by MidaMeetingFinancePolicy::update (CEO/SuperAdmin, no Gate::before).
        Route::post('/limite', [\App\Http\Controllers\MidaMeetingController::class, 'financeLimit'])
            ->middleware('authz:update')->name('mida-meetings.finance-limit');
    });

    // LF-100512 — «Reuniões da Mida». Quem entra decide a MidaMeetingPolicy
    // (Definições Gerais → mida_meetings_access_roles, por omissão só o CEO),
    // chamada em cada método por authorizeMeeting().
    Route::middleware('verified')->prefix('mida/reunioes')->group(function () {
        Route::get('/', [\App\Http\Controllers\MidaMeetingController::class, 'index'])
            ->middleware('authz:authorizeMeeting')
            ->name('mida-meetings.index');
        Route::post('/', [\App\Http\Controllers\MidaMeetingController::class, 'store'])
            ->middleware(['authz:authorizeMeeting', 'throttle:mida-meetings-store'])
            ->name('mida-meetings.store');
        Route::get('/{uuid}', [\App\Http\Controllers\MidaMeetingController::class, 'show'])
            ->whereUuid('uuid')
            ->middleware('authz:authorizeMeeting')
            ->name('mida-meetings.show');
        Route::get('/{uuid}/estado', [\App\Http\Controllers\MidaMeetingController::class, 'state'])
            ->whereUuid('uuid')
            ->middleware('authz:authorizeMeeting')
            ->name('mida-meetings.state');
        Route::post('/{uuid}/acoes', [\App\Http\Controllers\MidaMeetingController::class, 'action'])
            ->whereUuid('uuid')
            ->middleware(['authz:authorizeMeeting', 'throttle:mida-meetings-action'])
            ->name('mida-meetings.action');
        Route::get('/{uuid}/artefactos/{kind}', [\App\Http\Controllers\MidaMeetingController::class, 'artifact'])
            ->whereUuid('uuid')
            ->whereIn('kind', \App\Models\MidaMeeting::ARTIFACTS)
            ->middleware('authz:authorizeMeeting')
            ->name('mida-meetings.artifact');
    });

    // LF-1558 — Marketing → Estúdio (imagens por IA). Quem entra decide
    // MarketingStudioAccess (MARKETING_STUDIO_ENABLED + Configurações Gerais →
    // marketing_studio_roles), chamada em cada método por authorizeStudio().
    Route::middleware('verified')->prefix('marketing/estudio')->group(function () {
        Route::get('/', [\App\Http\Controllers\MarketingStudioController::class, 'index'])
            ->middleware('authz:authorizeStudio')
            ->name('marketing-studio.index');
        Route::post('/', [\App\Http\Controllers\MarketingStudioController::class, 'store'])
            ->middleware(['authz:authorizeStudio', 'throttle:marketing-studio-generate'])
            ->name('marketing-studio.store');
        Route::get('/{generation}', [\App\Http\Controllers\MarketingStudioController::class, 'show'])
            ->whereNumber('generation')
            ->middleware('authz:authorizeStudio')
            ->name('marketing-studio.show');
        Route::post('/{generation}/regenerar', [\App\Http\Controllers\MarketingStudioController::class, 'regenerate'])
            ->whereNumber('generation')
            ->middleware(['authz:authorizeStudio', 'throttle:marketing-studio-generate'])
            ->name('marketing-studio.regenerate');
        Route::get('/{generation}/imagens/{index}', [\App\Http\Controllers\MarketingStudioController::class, 'file'])
            ->whereNumber('generation')->whereNumber('index')
            ->middleware('authz:authorizeStudio')
            ->name('marketing-studio.file');
        Route::delete('/{generation}', [\App\Http\Controllers\MarketingStudioController::class, 'destroy'])
            ->whereNumber('generation')
            ->middleware('authz:authorizeStudio')
            ->name('marketing-studio.destroy');
    });

    // LF-264 — simulador de crédito interno: todos os perfis autenticados
    // (como o manual), sem captura de lead.
    Route::middleware('verified')->group(function () {
        Route::get('/simulador-credito', [\App\Http\Controllers\CreditSimulatorController::class, 'internalShow'])->name('credit-simulator.internal');
        // M-5 — cada simulação abre chamadas SOAP síncronas ao segurador; o
        // balde é por utilizador autenticado.
        Route::post('/simulador-credito/simular', [\App\Http\Controllers\CreditSimulatorController::class, 'internalSimulate'])
            ->middleware('throttle:credit-simulator-internal')
            ->name('credit-simulator.internal.simulate');
    });

    // Manual management (content owners only)
    Route::group(['prefix' => 'admin/manual', 'middleware' => [\App\Http\Middleware\ManualManagementAccess::class]], function () {
        Route::get('/', [\App\Http\Controllers\Admin\ManualController::class, 'index'])->name('admin.manual.index');
        Route::get('/criar', [\App\Http\Controllers\Admin\ManualController::class, 'create'])->name('admin.manual.create');
        Route::post('/', [\App\Http\Controllers\Admin\ManualController::class, 'store'])->name('admin.manual.store');
        Route::post('/imagens', [\App\Http\Controllers\Admin\ManualController::class, 'uploadImage'])->name('admin.manual.images.upload');
        Route::get('/{id}/editar', [\App\Http\Controllers\Admin\ManualController::class, 'edit'])->name('admin.manual.edit');
        Route::match(['put', 'post'], '/{id}', [\App\Http\Controllers\Admin\ManualController::class, 'update'])->name('admin.manual.update');
        Route::delete('/{id}', [\App\Http\Controllers\Admin\ManualController::class, 'destroy'])->name('admin.manual.destroy');
        Route::patch('/{id}/alternar-estado', [\App\Http\Controllers\Admin\ManualController::class, 'toggleStatus'])->name('admin.manual.toggle-status');
    });

    // LF-1137 — a listagem própria das leads do simulador (/admin/leads-simulador,
    // LF-1131) foi retirada: tudo vive no Centro de Leads. Os dois caminhos
    // antigos ficam como redirecionamentos porque há emails internos já
    // enviados com o link do detalhe («Ver Lead»): o índice vai para o Centro
    // de Leads em «Todas» (LF-100481: o separador do simulador não existe; a
    // exportação «Exportar leads do simulador (CSV)» está nessa vista), o detalhe procura a lead migrada pelo id
    // antigo (lead_credit_simulations.legacy_id).
    Route::get('/admin/leads-simulador', fn () => redirect()->route('leads.index', ['origin' => 'todas']));
    Route::get('/admin/leads-simulador/{legacy}', function (int $legacy) {
        $leadId = \App\Models\LeadCreditSimulation::where('legacy_id', $legacy)->value('lead_id');

        return $leadId
            ? redirect()->route('leads.show', $leadId)
            : redirect()->route('leads.index', ['origin' => 'todas']);
    })->whereNumber('legacy');

    // Ranking Nacional (DDJ / DE / Consultores × Seguros / Crédito). Everyone sees everyone.
    Route::get('/ranking', [\App\Http\Controllers\RankingController::class, 'index'])->name('ranking.index')->middleware('national-coordinator.blocked');

    // Organograma (hierarchy visualization)
    Route::get('/organograma', [\App\Http\Controllers\OrganogramaController::class, 'index'])->name('organograma.index');
    // Reassign a user's supervisor via drag & drop.
    // LF-100159 — o middleware espelha OrganogramaController::EDIT_ROLES. A
    // verificação do controlador fica, e é MAIS restrita do que este portão:
    // usa `getRoleNames()->first()`, por isso recusa quem tenha o cargo numa
    // posição que não a primeira. O efeito é a interseção dos dois — este
    // middleware não alarga nada. O `first()` é o padrão do LF-100140 e é lá
    // que deve ser corrigido, não aqui.
    Route::patch('/organograma/{user}/supervisor', [\App\Http\Controllers\OrganogramaController::class, 'updateSupervisor'])
        ->middleware('role:CEO|OperationsDirector|NationalCoordinator|AdministrativeCoordinator|FinancialDirector')
        ->name('organograma.update-supervisor');
    // LF-1394 — várias pessoas para o mesmo supervisor; as mesmas regras, pessoa a pessoa.
    Route::patch('/organograma/supervisor-em-massa', [\App\Http\Controllers\OrganogramaController::class, 'bulkUpdateSupervisor'])
        ->middleware('role:CEO|OperationsDirector|NationalCoordinator|AdministrativeCoordinator|FinancialDirector')
        ->name('organograma.bulk-update-supervisor');

    // Ajustes de comissões, exclusão/reposição de apólices e publicação do mês.
    // LF-100159 — cada um destes métodos abre com o MESMO `hasAnyRole(['CEO',
    // 'FinancialDirector'])`; o middleware sobe essa verificação para a rota,
    // sem a alargar nem a apertar. A verificação continua no controlador como
    // defesa em profundidade (padrão do #256), e as regras que dependem do
    // registo — não mexer numa comissão já paga — ficam onde estão, porque o
    // middleware não vê a comissão.
    Route::middleware('role:CEO|FinancialDirector')->group(function () {
        Route::post('/web-api/commission/{id}/adjustments', [\App\Http\Controllers\CommissionController::class, 'addAdjustment']);
        Route::put('/web-api/commission/{id}/adjustments/{adjustmentId}', [\App\Http\Controllers\CommissionController::class, 'updateAdjustment']);
        Route::delete('/web-api/commission/{id}/adjustments/{adjustmentId}', [\App\Http\Controllers\CommissionController::class, 'deleteAdjustment']);

        Route::post('/web-api/commission-policy/{id}/exclude', [\App\Http\Controllers\CommissionController::class, 'excludeCommissionPolicy']);
        Route::post('/web-api/commission-policy/{id}/restore', [\App\Http\Controllers\CommissionController::class, 'restoreCommissionPolicy']);
        Route::get('/web-api/commission-months', [\App\Http\Controllers\CommissionController::class, 'listCommissionMonths']);
        Route::get('/web-api/commission-list', [\App\Http\Controllers\CommissionController::class, 'listCommissionsForMonth']);
        Route::post('/web-api/commission-publish/{year}/{month}', [\App\Http\Controllers\CommissionController::class, 'toggleCommissionMonthPublish']);
    });

    // Commission settings routes (CEO and FinancialDirector - access checked in controller)
    // LF-100159 — `role:` espelha o `checkAccess()` do controlador
    // (hasAnyRole ['CEO','SuperAdmin','FinancialDirector']), que se mantém.
    Route::group(['prefix' => 'admin/definicoes-comissoes', 'middleware' => ['role:CEO|SuperAdmin|FinancialDirector']], function () {
        Route::get('/', [\App\Http\Controllers\Admin\CommissionSettingsController::class, 'index'])->name('admin.commission-settings.index');
        Route::post('/', [\App\Http\Controllers\Admin\CommissionSettingsController::class, 'update'])->name('admin.commission-settings.update');
        Route::post('/excecao-gc', [\App\Http\Controllers\Admin\CommissionSettingsController::class, 'storeCreditGcException'])->name('admin.commission-settings.credit-gc-exception');
        Route::get('/historico', [\App\Http\Controllers\Admin\CommissionSettingsController::class, 'history'])->name('admin.commission-settings.history');
    });

    Route::get('admin/variaveis-dinamicas', [\App\Http\Controllers\Admin\DynamicSettingsController::class, 'index'])
        ->name('admin.dynamic-settings.index');
    Route::post('admin/variaveis-dinamicas/{proposal}/decidir', [\App\Http\Controllers\Admin\DynamicSettingsController::class, 'decide'])
        ->middleware('authz:canDecide')
        ->whereNumber('proposal')->name('admin.dynamic-settings.decide');

    // LF-264 (A1/A2/A3) — valores regulatórios do simulador de crédito
    // (escalões de IMT, Imposto do Selo, apresentação da TAEG). CEO/SuperAdmin.
    Route::group(['prefix' => 'admin/definicoes-simulador-credito', 'middleware' => [\App\Http\Middleware\CreditSimulatorSettingsAccess::class]], function () {
        Route::get('/', [\App\Http\Controllers\Admin\CreditSimulatorSettingsController::class, 'index'])->name('admin.credit-simulator-settings.index');
        Route::match(['put', 'post'], '/', [\App\Http\Controllers\Admin\CreditSimulatorSettingsController::class, 'update'])->name('admin.credit-simulator-settings.update');
        // M-B — IMT antes/depois com a tabela proposta, antes de guardar.
        Route::post('/pre-visualizar', [\App\Http\Controllers\Admin\CreditSimulatorSettingsController::class, 'preview'])->name('admin.credit-simulator-settings.preview');
        // H-B — histórico de alterações, só de leitura.
        Route::get('/historico', [\App\Http\Controllers\Admin\CreditSimulatorSettingsController::class, 'history'])->name('admin.credit-simulator-settings.history');
    });

    // LF-100242 — Documentos Exigidos: as duas checklists (documentos do
    // imóvel e documentos de financiamento) editáveis pela L&F. CEO/SuperAdmin.
    Route::group(['prefix' => 'admin/documentos-exigidos', 'middleware' => [\App\Http\Middleware\RequiredDocumentsSettingsAccess::class]], function () {
        Route::get('/', [\App\Http\Controllers\Admin\RequiredDocumentsController::class, 'index'])->name('admin.required-documents.index');
        Route::match(['put', 'post'], '/', [\App\Http\Controllers\Admin\RequiredDocumentsController::class, 'update'])->name('admin.required-documents.update');
        Route::post('/confirmar', [\App\Http\Controllers\Admin\RequiredDocumentsController::class, 'confirm'])->name('admin.required-documents.confirm');
        // LF-1460 — pedido automático dos documentos do imóvel na escolha do banco.
        Route::post('/imovel-automatico', [\App\Http\Controllers\Admin\RequiredDocumentsController::class, 'updatePropertyAutoRequest'])->name('admin.required-documents.property-auto');
        // O modo do pedido de documentos de cada tipo de financiamento (lista própria / Crédito Pessoal / em pausa).
        Route::post('/modo-financiamento', [\App\Http\Controllers\Admin\RequiredDocumentsController::class, 'updateFundingMode'])->name('admin.required-documents.funding-mode');
    });

    // Homepage content routes (CEO and MarketingDirector)
    // LF-100159 — `role:` espelha o `checkAccess()` do controlador
    // (hasRole ['CEO','SuperAdmin','MarketingDirector']), que se mantém.
    Route::group(['prefix' => 'admin/conteudo-homepage', 'middleware' => ['role:CEO|SuperAdmin|MarketingDirector']], function () {
        Route::get('/', [\App\Http\Controllers\Admin\HomepageContentController::class, 'index'])->name('admin.homepage-content.index');
        Route::put('/', [\App\Http\Controllers\Admin\HomepageContentController::class, 'update'])->name('admin.homepage-content.update');
        Route::post('/', [\App\Http\Controllers\Admin\HomepageContentController::class, 'update'])->name('admin.homepage-content.update');
    });
});

if (app()->environment('local')) {
    Route::get('/_dev/email-preview/{view}', function (string $view) {
        // Documentos do preview por tipo de financiamento (espelha o seeder).
        $fdType = request('type', 'Crédito Pessoal');
        $fdBase = [
            ['title' => 'Cartão de Cidadão',                              'subtitle' => 'Atualizado e legível.'],
            ['title' => 'Declaração de IRS + Nota de Liquidação',         'subtitle' => 'Disponível no Portal das Finanças.'],
            ['title' => 'Mapa de Responsabilidades do Banco de Portugal', 'subtitle' => 'No portal do Banco de Portugal.'],
            ['title' => 'Recibos de vencimento',                          'subtitle' => 'Últimos 3 meses.'],
            ['title' => 'Declaração de efetividade',                      'subtitle' => 'Emitida pela entidade patronal.'],
            ['title' => 'Extratos bancários',                             'subtitle' => 'Últimos 3 meses.'],
        ];
        $fdExtra = [
            'Transferência' => [
                ['title' => 'Escritura do imóvel', 'subtitle' => 'Documento necessário para análise do imóvel e crédito atual.'],
            ],
            'Financiamento a 100%' => [
                ['title' => 'Certidão Predial Negativa – AT',                 'subtitle' => 'Documento emitido pela Autoridade Tributária.'],
                ['title' => 'Certidão de Não Dívida – AT e Segurança Social', 'subtitle' => 'Necessária para validação da situação contributiva.'],
                ['title' => 'Certidão de Domicílio Fiscal – AT',              'subtitle' => 'Documento disponível no Portal das Finanças.'],
            ],
            // 'Nova Aquisição' usa apenas a base 6.
        ];
        $fdDocs = array_merge($fdBase, $fdExtra[$fdType] ?? []);
        // «Documentos Abrangidos» dos emails de RGPD (LF-225): a mesma lista por
        // tipo de financiamento, na forma que App\Support\ConsentDocumentScope
        // devolve — só os títulos, porque nestas superfícies a lista é o âmbito
        // do consentimento e não o progresso da entrega.
        $scopeDocs = collect($fdDocs)->values()->map(fn ($d) => [
            'title'    => $d['title'],
            'subtitle' => $d['subtitle'] ?? null,
        ])->all();

        $samples = [
            'rgpd-consent-request' => [
                'client_name'       => 'Maria Silva',
                'consultant_name'   => 'João Mendes',
                'financing_type'    => 'Análise de Crédito',
                'signing_url'       => url('/public/rgpd/preview-token-1234'),
                'rgpd_withdraw_url' => url('/public/rgpd/preview-token-1234'),
                'proposal_id'       => 9999,
                // No pedido o NIF e o telefone ainda não existem — é o cliente que
                // os preenche na página — e a pré-visualização mostra-os como «—».
                'client_email'      => 'maria@example.com',
                'client_nif'        => null,
                'client_phone'      => null,
                'scope_documents'   => $scopeDocs,
            ],
            'rgpd-consent-rejected' => [
                'client_name' => 'Maria Silva',
                'reason'      => request('reason', 'client_explicit'),
            ],
            'rgpd-consent-expired' => [
                'client_name'  => 'Maria Silva',
                'client_email' => 'maria@example.com',
                'reason'       => request('reason', 'timeout'),
                'proposal_id'  => 9999,
                'sent_at'      => now()->subDays(7)->format('Y-m-d H:i'),
                'rejected_at'  => now()->format('Y-m-d H:i'),
            ],
            'new-funding-proposal' => [
                'proposal_id'       => 9999,
                'client_name'       => 'Maria Silva',
                'client_email'      => 'maria@example.com',
                'client_phone'      => '912345678',
                'requested_capital' => 150000,
                'priority'          => 'alta',
                'submitted_by'      => 'João Mendes',
            ],
            'rgpd-consent-confirmed' => [
                'client_name'           => 'Maria Silva',
                'client_email'          => 'maria@example.com',
                'client_nif'            => '123456789',
                'client_phone'          => '912 345 678',
                'signed_at_formatted'   => now()->format('d-m-Y H:i:s'),
                'proposal_id'           => 9999,
                'proposal_number'       => 'GC-2026-0042',
                'financing_type'        => 'Crédito Pessoal',
                // Toggle via ?remaining=1 to preview the two-holder pending variant.
                'remaining_signatures'  => (int) request('remaining', 0),
                'rgpd_withdraw_url'     => url('/public/rgpd/preview-token-1234'),
                // ?marketing=0 pré-visualiza a variante recusada; sem o parâmetro,
                // autorizada. Um consentimento anterior à funcionalidade não traz
                // a chave de todo e a linha não aparece.
                'marketing_consent'     => (bool) request('marketing', 1),
                'scope_documents'       => $scopeDocs,
                'scope_note'            => 'Vamos pedir-te estes documentos em breve.',
                // ?marketing=0 tira também o bloco das comunicações de marketing.
                'marketing_unsubscribe_url' => request('marketing', 1) ? url('/marketing/anular-subscricao/preview-token-1234') : null,
            ],
            'funding-documents-request' => [
                'client_name'        => 'Maria Silva',
                'second_holder_name' => request('with_second') ? 'João Costa' : null,
                'has_second_holder'  => (bool) request('with_second'),
                'financing_type'     => $fdType,
                'proposal_id'        => 9999,
                'upload_url'         => url('/public/docs/preview-token-1234'),
                'documents'          => $fdDocs,
                'rgpd_withdraw_url'  => url('/public/rgpd/preview-token-1234'),
            ],
            'funding-documents-submitted' => [
                'proposal_id'             => 9999,
                'client_name'             => 'Maria Silva',
                'financing_type'          => 'Crédito Pessoal',
                'submitted_at_formatted'  => now()->format('d-m-Y H:i'),
                'documents_count'         => 12,
                'proposal_detail_url'     => url('/processos/detalhe/9999'),
            ],
            'funding-documents-rejected' => [
                'client_name'           => 'Maria Silva',
                'proposal_id'           => 9999,
                'financing_type'        => 'Crédito Pessoal',
                'rejection_note'        => "O recibo de vencimento do 2º titular está ilegível na parte do salário base.\n\nE o extrato bancário do 1º titular está incompleto — falta a página com o saldo final do último mês. Por favor substitui esses dois ficheiros.",
                'rejected_at_formatted' => now()->format('d-m-Y H:i'),
                'upload_url'            => url('/publico/docs/preview-token-1234'),
                'rgpd_withdraw_url'     => url('/public/rgpd/preview-token-1234'),
            ],
            'funding-documents-approved' => [
                'client_name'           => 'Maria Silva',
                'proposal_id'           => 9999,
                'financing_type'        => 'Crédito Pessoal',
                'approved_at_formatted' => now()->format('d-m-Y H:i'),
                'rgpd_withdraw_url'     => url('/public/rgpd/preview-token-1234'),
            ],
            'funding-created' => [
                'funding_number' => 'FIN-2026-0042',
                'deed_date'      => '2026-05-20',
                'deed_amount'    => 185000,
                'proposal_id'    => 9999,
            ],
            'funding-stage-changed' => [
                'proposal_id'     => 9999,
                'proposal_number' => 'GC-2026-0042',
                'client_name'     => 'Maria Silva',
                'old_stage'       => 'Documentos em validação',
                'new_stage'       => 'Documentos Aprovados',
            ],
            // --- Lembretes automáticos (LF-143/144). Estado via ?day=N e ?final=1 ---
            'rgpd-consent-reminder' => (function () use ($scopeDocs) {
                $day   = (int) request('day', request('final') ? 7 : 4);
                $final = (bool) request('final') || $day >= 7;
                return [
                    'client_name'       => 'Maria Silva',
                    'financing_type'    => request('type', 'Análise de Crédito'),
                    'signing_url'       => url('/public/rgpd/preview-token-1234'),
                    'rgpd_withdraw_url'  => url('/public/rgpd/preview-token-1234'),
                    'proposal_id'       => 9999,
                    'reminder_day'      => $day,
                    'reminder_window'   => 'rgpd',
                    'days_left'         => max(0, 7 - $day),
                    'is_final_day'      => $final,
                    'deadline_date'     => now()->addDays(max(0, 7 - $day))->format('d-m-Y'),
                    'consent_id'        => 1,
                    'client_email'      => 'maria@example.com',
                    'client_nif'        => null,
                    'client_phone'      => null,
                    'scope_documents'   => $scopeDocs,
                ];
            })(),
            'funding-documents-reminder' => (function () {
                $day = (int) request('day', 5);
                // ?partial=1 previews the variant sent to a client who already
                // submitted part of the set: lists what is missing and never
                // mentions the deadline (those processes are not cancelled).
                $partial = (bool) request('partial');
                // ?returned=1 previews the variant sent while a devolution is
                // open: repeats the corrections instead of asking for a
                // submission, and keeps the deadline copy (those processes do
                // get cancelled). Combine with &day=30 for the ultimatum.
                $returned = (bool) request('returned');
                return [
                    'client_name'       => 'Maria Silva',
                    'financing_type'    => request('type', 'Crédito Pessoal'),
                    'upload_url'         => url('/public/docs/preview-token-1234'),
                    'rgpd_withdraw_url'  => url('/public/rgpd/preview-token-1234'),
                    'proposal_id'       => 9999,
                    'reminder_day'      => $day,
                    'reminder_window'   => 'docs',
                    'days_left'         => $partial ? null : max(0, 30 - $day),
                    'is_final_day'      => !$partial && $day >= 30,
                    'is_partial'        => $partial,
                    'is_returned'       => $returned,
                    'rejection_lines'   => $returned ? [
                        'João Silva — Recibos de vencimento, Extratos bancários: Os ficheiros estão ilegíveis. Volta a submeter com melhor qualidade.',
                        'João Silva — Cartão de Cidadão (frente): A frente do Cartão de Cidadão está cortada no canto inferior direito.',
                        'Maria Santos — Declaração de efetividade: O documento está fora do prazo de validade.',
                    ] : [],
                    'deadline_date'     => now()->addDays(max(0, 30 - $day))->format('d-m-Y'),
                    'documents_filled'  => request('filled', $partial ? 4 : null),
                    'documents_total'   => request('total', $partial ? 12 : null),
                    // Um processo devolvido normalmente já tem tudo preenchido:
                    // ?returned=1 sozinho mostra só as correções, &missing=1
                    // acrescenta a segunda lista para ver os dois blocos.
                    'missing_documents' => ($returned && !request('missing')) ? [] : [
                        'Declaração de IRS + Nota de Liquidação — 2º Titular',
                        'Mapa de Responsabilidades do Banco de Portugal — 1º Titular',
                        'Recibos de vencimento — 1º Titular',
                        'Recibos de vencimento — 2º Titular',
                        'Extratos bancários — 1º Titular',
                    ],
                    'has_pending_uploads' => (bool) request('pending'),
                ];
            })(),
            'funding-documents-expired' => [
                'client_name'       => 'Maria Silva',
                'proposal_id'       => 9999,
                'proposal_number'   => 'GC-2026-0042',
                'financing_type'    => 'Crédito Pessoal',
                'status_label'      => request('status', 'Cancelado'),
                'reason'            => request('reason_text'),
                'window_days'       => 30,
                'requested_at'      => now()->subDays(31)->format('d-m-Y'),
                'rgpd_withdraw_url' => url('/public/rgpd/preview-token-1234'),
            ],
            'funding-documents-expired-consultant' => [
                'client_name'         => 'Maria Silva',
                'client_email'        => 'maria@example.com',
                'proposal_id'         => 9999,
                'proposal_number'     => 'GC-2026-0042',
                'financing_type'      => 'Crédito Pessoal',
                'window_days'         => 30,
                'requested_at'        => now()->subDays(31)->format('d-m-Y'),
                'proposal_detail_url' => url('/processos/detalhe/9999'),
            ],
        ];

        // The client report also lives outside emails.notifications. ?internal=1
        // previews the staff copy (no choice button).
        if ($view === 'client-report') {
            $internal = request()->boolean('internal');
            return view('emails.client-report', [
                'bodyText'      => "Analisámos as propostas dos bancos para o teu financiamento.\nEm anexo segue o mapa de simulações e as FINEs para comparação.",
                'processNumber' => '5010',
                'clientName'    => 'Maria Silva',
                'recipientName' => $internal ? 'Liliana Maio Meireles' : 'Maria Silva',
                'audience'      => $internal ? 'internal' : 'client',
                'choiceUrl'     => $internal ? null : url('/publico/escolha/preview-token-1234'),
            ]);
        }

        // The bank email lives outside emails.notifications and takes direct
        // variables. ?reminder=1 previews the no-attachment daily reminder.
        if ($view === 'process-documents-to-banks') {
            $isReminder = request()->boolean('reminder');
            return view('emails.process-documents-to-banks', [
                'bankName'      => 'Bankinter',
                'noteText'      => $isReminder
                    ? \App\Console\Commands\SendDailyBankReminders::REMINDER_TEXT
                    : "Enviamos em anexo a documentação do processo para a vossa análise.\nAgradecemos o envio da vossa proposta de simulação.",
                // Current numbering is the plain 5000-series (e.g. 5006).
                'processNumber' => '5010',
                'clientName'    => 'Maria Silva',
                'hasAttachment' => !$isReminder,
            ]);
        }

        abort_unless(isset($samples[$view]), 404, 'No sample data for view: ' . $view);

        return view('emails.notifications.' . $view, ['data' => $samples[$view]]);
    })->name('dev.email-preview');

    Route::get('/_dev/rgpd-preview/{state}', function (string $state) {
        return \Inertia\Inertia::render('Public/RgpdConsent', [
            'state'            => $state, // pending | accepted | expired
            'token'            => 'preview-token-1234',
            'clientName'       => 'Maria Silva',
            'clientData'       => [
                'name'  => 'Maria Silva',
                'email' => 'maria@example.com',
                // Vazio no pendente (cliente preenche); preenchido nos restantes (mostra o que foi consentido).
                'nif'   => $state === 'pending' ? '' : '123456789',
                'phone' => '912 345 678',
            ],
            'signedAt'         => now()->toIso8601String(),
            'rejectedAt'       => now()->toIso8601String(),
            'rejectedExplicit' => true,
        ]);
    })->name('dev.rgpd-preview');

    Route::get('/_dev/docs-preview', function () {
        $withSecond = request('with_second', true);
        $mkSlots = function () use ($withSecond) {
            $slots = [['holder_id' => 1, 'holder_label' => '1º Titular', 'holder_name' => 'Maria Silva', 'uploaded' => []]];
            if ($withSecond) {
                $slots[] = ['holder_id' => 2, 'holder_label' => '2º Titular', 'holder_name' => 'João Costa', 'uploaded' => []];
            }
            return $slots;
        };
        $docs = [
            ['id' => 1, 'order' => 1, 'title' => 'Cartão de Cidadão',                      'subtitle' => 'Atualizado e legível.',              'slots' => $mkSlots()],
            ['id' => 2, 'order' => 2, 'title' => 'Declaração de IRS + Nota de Liquidação', 'subtitle' => 'Disponível no Portal das Finanças.', 'slots' => $mkSlots()],
            ['id' => 3, 'order' => 3, 'title' => 'Mapa de Responsabilidades',              'subtitle' => 'No portal do Banco de Portugal.',    'slots' => $mkSlots()],
            ['id' => 4, 'order' => 4, 'title' => 'Recibos de vencimento',                  'subtitle' => 'Últimos 3 meses.',                   'slots' => $mkSlots()],
            ['id' => 5, 'order' => 5, 'title' => 'Declaração de efetividade',              'subtitle' => 'Emitida pela entidade patronal.',    'slots' => $mkSlots()],
            ['id' => 6, 'order' => 6, 'title' => 'Extratos bancários',                     'subtitle' => 'Últimos 3 meses.',                   'slots' => $mkSlots()],
        ];
        // 1.º titular entregou Cartão de Cidadão na criação → slot "já no processo" (só-leitura).
        // 2.º titular entregou OUTRO documento (ex.: Passaporte) → o slot NÃO é pré-preenchido:
        //    continua a pedir o Cartão de Cidadão na página de submissão.
        $docs[0]['slots'][0]['on_file'] = ['type_label' => 'Cartão de Cidadão'];
        // Demo do multi-ficheiro: o slot do 1.º titular dos recibos tem 2 ficheiros.
        $docs[3]['slots'][0]['uploaded'] = [
            ['id' => 901, 'name' => 'recibo-janeiro.pdf', 'uploaded_at_formatted' => now()->format('d-m-Y H:i')],
            ['id' => 902, 'name' => 'recibo-fevereiro.pdf', 'uploaded_at_formatted' => now()->format('d-m-Y H:i')],
        ];

        return \Inertia\Inertia::render('Public/DocumentsRequest', [
            'token'                => 'preview-token-1234',
            'financingType'        => request('type', 'Crédito Pessoal'),
            'isSubmitted'          => (bool) request('submitted'),
            'isApproved'           => (bool) request('approved'),
            'wasRejected'          => (bool) request('rejected'),
            'canSubmit'            => true,
            'submittedAtFormatted' => now()->format('d-m-Y H:i'),
            'approvedAtFormatted'  => now()->format('d-m-Y H:i'),
            'rejectionNote'        => request('rejected') ? 'O extrato bancário do 1º titular está incompleto — falta a página com o saldo final do último mês.' : null,
            'rejectedAtFormatted'  => now()->format('d-m-Y H:i'),
            'firstHolder'          => ['name' => 'Maria Silva'],
            'hasSecondHolder'      => (bool) $withSecond,
            'requiredDocuments'    => $docs,
        ]);
    })->name('dev.docs-preview');
}

require __DIR__ . '/auth.php';
require __DIR__ . '/emit_proposals.php';
require __DIR__ . '/proposals.php';
require __DIR__ . '/staff.php';
require __DIR__ . '/academy.php';
