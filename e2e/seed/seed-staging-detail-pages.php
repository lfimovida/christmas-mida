<?php
/**
 * LF-100898 (parte B) — seed idempotente dos registos sintéticos por trás das
 * páginas de detalhe que a nocturna não abria, para a spec
 * e2e/regression/write/detalhes/detalhes-corrigidos.spec.ts.
 *
 * Cria (ou repõe no estado inicial) um registo de cada, todos sintéticos
 * (@invalid.example, títulos «E2E Detalhe …»), achados por um marcador estável:
 *
 *   imobiliário     /imobiliario/processos/detalhe/{id}   owner_email e2e+detalhe-imob-dono@
 *   ticket          /tickets/{id}                          título
 *   notícia         /admin/noticias/{id}/editar            título (NÃO publicada)
 *   manual          /admin/manual/{id}/editar              slug (rascunho, fora da Mida)
 *   reunião Mida    /mida/reunioes/{uuid}                  título (terminada, sem Recall/Azure)
 *   fonte Mida      /admin/mida/fontes/{key}               nome (desligada)
 *   agendamento     /academia/calendario/{id} (+ formador) título
 *   tentativa       /academia/tentativas/{id}              quiz+formando (do e2e+trainee)
 *   RGPD crédito    /publico/rgpd/{token}                  number E2E-DETALHE-RGPD
 *   RGPD imobiliário /publico/rgpd-imobiliario/{token}     client_email e2e+detalhe-imob-rgpd@
 *
 * A conta sintética e2e+detalhes@ (autora do ticket, notícia, manual, reunião e
 * fonte) NÃO tem papéis: um segundo titular de CreditManager anula a Super
 * Gestora (ProcessAssignmentService::superCreditManager() exige exactamente um)
 * e mudaria a atribuição em todas as specs seguintes; RealEstateAgent pô-la-ia
 * nas listas de consultores. Se uma corrida antiga lhos deu, o seed retira-os.
 * Os processos de crédito e de imobiliário pertencem às contas e2e+ já
 * existentes (recusa se faltarem, como o Formando e o Formador).
 *
 * Os dois tokens públicos de RGPD são NOVOS (aleatórios, 64 caracteres) a cada
 * corrida e SOBRESCREVEM o anterior: o da corrida passada deixa de abrir. A
 * spec só abre as páginas (GET); o consentimento volta a «pendente» em cada
 * corrida do seed.
 *
 * Os ids saem para o JSON de E2E_DETAILS_OUT (se definida) e, sempre, para a
 * última linha do stdout, `E2E_DETAIL_PAGES_JSON=<json>` — é o que o
 * seed-staging.sh (a correr fora do contentor) grava no ficheiro que a spec lê.
 *
 * Nenhum email sai: o seed força MAIL_MAILER=array no próprio processo, e todas
 * as pessoas são @invalid.example. Nenhuma chamada a Recall/Azure: a reunião
 * da Mida é uma linha na base de dados, no estado «terminada». Não grava
 * ficheiros em disco (por isso não há apagamentos depois do commit).
 *
 * Corre DENTRO do contentor da app (staging) ou da árvore local, lido do
 * stdin: ver e2e/seed/seed-staging.sh. Variáveis:
 *   E2E_DETAILS_OUT           (opcional) onde escrever o JSON
 *   E2E_DETAIL_TRAINEE_EMAIL  (opcional) conta do Formando da escrita (por omissão e2e+trainee@invalid.example)
 *   E2E_DETAIL_TRAINER_EMAIL  (opcional) conta do Formador da escrita (por omissão e2e+trainer@invalid.example)
 *   E2E_DETAIL_CREDIT_MANAGER_EMAIL (opcional) Gestora de Crédito dona do processo RGPD de crédito
 *                             (por omissão e2e+creditmanager@invalid.example)
 *   E2E_DETAIL_AGENT_EMAIL    (opcional) Consultor Imobiliário dono do processo de imobiliário e do
 *                             consentimento (por omissão e2e+realestateagent@invalid.example)
 *   E2E_SEED_DRY_RUN=1        (opcional) só mostra o que faria
 */

$base = getcwd();
require $base . '/vendor/autoload.php';
$app = require $base . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AcademyCandidate;
use App\Models\AcademyQuiz;
use App\Models\AcademyQuizAttempt;
use App\Models\AcademySchedule;
use App\Models\AcademyTrainee;
use App\Models\AcademyTrainer;
use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\ManualArticle;
use App\Models\MidaDataSource;
use App\Models\MidaMeeting;
use App\Models\News;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\RealEstateProcess;
use App\Models\RealEstateRgpdConsent;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

const SEED_USER_EMAIL = 'e2e+detalhes@invalid.example';
const CREDIT_NUMBER = 'E2E-DETALHE-RGPD';
const IMOB_OWNER_EMAIL = 'e2e+detalhe-imob-dono@invalid.example';
const IMOB_RGPD_EMAIL = 'e2e+detalhe-imob-rgpd@invalid.example';
const TICKET_TITLE = 'E2E Detalhe — pedido de teste (sintético)';
const NEWS_TITLE = 'E2E Detalhe — notícia de teste (sintética)';
const MANUAL_SLUG = 'e2e-detalhe-artigo-de-teste';
const MANUAL_TITLE = 'E2E Detalhe — artigo de teste (sintético)';
const MEETING_TITLE = 'E2E Detalhe — reunião de teste (sintética)';
const SOURCE_NAME = 'E2E Detalhe — fonte de teste (sintética)';
const SCHEDULE_TITLE = 'E2E Detalhe — agendamento de teste (sintético)';
const QUIZ_TITLE = 'E2E Detalhe — teste de formação (sintético)';
const CANDIDATE_EMAIL = 'e2e+detalhe-candidato@invalid.example';

function refuse(string $why): never
{
    file_put_contents('php://stderr', "[seed-e2e-detalhes] RECUSADO: {$why}\n");
    exit(2);
}

function say(string $msg): void
{
    echo "[seed-e2e-detalhes] {$msg}\n";
}

// ---- Guardas: só stagings, ou um servidor LOCAL de teste. ------------------
// As de seed-staging-users.php (nunca o DEV, nunca produção) + o local.
$envUrl = trim((string) getenv('APP_URL'));
$appUrl = (string) config('app.url');
if ($envUrl === '' && $appUrl === '') {
    refuse('APP_URL ilegível (falha fechada)');
}
foreach ([$envUrl, $appUrl] as $u) {
    if ($u !== '' && stripos($u, 'lf.outsmartis.dev') !== false) {
        refuse("APP_URL {$u} é o DEV (lf.outsmartis.dev)");
    }
}
foreach ([$envUrl, $appUrl] as $u) {
    if ($u !== '' && preg_match('~//(lf\.outsmartis\.dev|([a-z0-9-]+\.)?lfimovida\.pt)(?=[:/?#]|$)~i', $u)) {
        refuse("APP_URL {$u} é DEV ou produção");
    }
}
if ((string) config('app.env') === 'production') {
    refuse('APP_ENV=production');
}
if (in_array((string) getenv('COOLIFY_RESOURCE_UUID'), ['bbo06wn4h3qix4r3qj5crp20', 'r9n59otj4oqyb8zhosmunqpb'], true)) {
    refuse('este contentor é o DEV');
}
$host = strtolower((string) parse_url($appUrl, PHP_URL_HOST));
$isStaging = (bool) preg_match('~^lf-staging-[a-z0-9-]+\.outsmartis\.dev$~', $host);
// Local: o host é exactamente 127.0.0.1/localhost (não «localhost.outro.dominio»),
// APP_ENV local/testing e a base de dados também local — um servidor local
// apontado a uma base remota não é «local».
$isLocal = in_array($host, ['127.0.0.1', 'localhost'], true)
    && in_array((string) config('app.env'), ['local', 'testing'], true)
    && in_array(strtolower((string) config('database.connections.' . config('database.default') . '.host')), ['127.0.0.1', 'localhost'], true);
if (! $isStaging && ! $isLocal) {
    refuse("APP_URL {$appUrl} não é uma staging (lf-staging-*.outsmartis.dev) nem um servidor local de teste");
}

// Nenhum email sai deste processo, aconteça o que acontecer nos observers.
config(['mail.default' => 'array']);
// O ticket sintético nunca pode chegar ao board real: com a integração ligada
// (PROJECTSTASKS_TICKETS_URL/SECRET preenchidos), o tickets:sync-projectstasks
// do agendador podia empurrá-lo. Recusa em vez de confiar no blueprint.
if (App\Services\Tickets\ProjectsTasksTicketSync::isConfigured()) {
    refuse('integração ProjectsTasks ligada nesta app (PROJECTSTASKS_TICKETS_URL/SECRET preenchidos): o ticket sintético iria para o board real');
}

$dry = getenv('E2E_SEED_DRY_RUN') === '1';
$traineeEmail = strtolower(trim((string) getenv('E2E_DETAIL_TRAINEE_EMAIL')) ?: 'e2e+trainee@invalid.example');
$trainerEmail = strtolower(trim((string) getenv('E2E_DETAIL_TRAINER_EMAIL')) ?: 'e2e+trainer@invalid.example');
$creditManagerEmail = strtolower(trim((string) getenv('E2E_DETAIL_CREDIT_MANAGER_EMAIL')) ?: 'e2e+creditmanager@invalid.example');
$agentEmail = strtolower(trim((string) getenv('E2E_DETAIL_AGENT_EMAIL')) ?: 'e2e+realestateagent@invalid.example');

/** Uma só linha com o marcador, ou nenhuma; mais de uma é recusa (nunca duplicar nem adivinhar qual). */
function oneOrNone($query, string $what)
{
    $rows = $query->get();
    if ($rows->count() > 1) {
        refuse("{$what}: {$rows->count()} linhas com o mesmo marcador (esperava 0 ou 1) — limpa à mão antes de repetir");
    }

    return $rows->first();
}

if ($dry) {
    $checks = [
        'imobiliário' => RealEstateProcess::where('owner_email', IMOB_OWNER_EMAIL),
        'RGPD imobiliário' => RealEstateRgpdConsent::where('client_email', IMOB_RGPD_EMAIL),
        'ticket' => SupportTicket::where('title', TICKET_TITLE),
        'notícia' => News::where('title', NEWS_TITLE),
        'manual' => ManualArticle::where('slug', MANUAL_SLUG),
        'reunião Mida' => MidaMeeting::where('title', MEETING_TITLE),
        'fonte Mida' => MidaDataSource::where('name', SOURCE_NAME),
        'agendamento' => AcademySchedule::where('title', SCHEDULE_TITLE),
        'quiz' => AcademyQuiz::where('titulo', QUIZ_TITLE),
        'RGPD crédito' => Proposal::where('number', CREDIT_NUMBER),
    ];
    foreach ($checks as $k => $q) {
        $n = $q->count();
        say("dry-run: {$k} " . ($n === 1 ? 'existe (seria reposto)' : ($n === 0 ? 'seria criado' : "RECUSARIA ({$n} linhas)")));
    }
    foreach (['Trainee' => $traineeEmail, 'Trainer' => $trainerEmail, 'CreditManager' => $creditManagerEmail, 'RealEstateAgent' => $agentEmail] as $r => $e) {
        $u = User::where('email', $e)->first();
        say("dry-run: conta {$r} {$e} " . (! $u ? 'NÃO EXISTE (recusaria)' : ($u->hasRole($r) ? 'existe' : "SEM O PAPEL {$r} (recusaria)")));
    }
    exit(0);
}

// ---- Dados de referência: nas stagings já existem; num servidor local vazio, semeiam-se. ----
if (Role::count() === 0) {
    Artisan::call('db:seed', ['--class' => 'RolesSeeder', '--force' => true]);
}
if (FundingRequiredDocument::forType('Nova Aquisição')->count() === 0) {
    Artisan::call('db:seed', ['--class' => 'FundingRequiredDocumentsSeeder', '--force' => true]);
}
if (BusinessSector::count() === 0) {
    Artisan::call('db:seed', ['--class' => 'BusinessSectorSeeder', '--force' => true]);
}
BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
$status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
if (! $status) {
    $status = new ProposalStatus();
    $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2])->save();
}

// Os utilizadores a quem o registo pertence (Formando, Formador, Gestora, Consultor Imobiliário): têm de existir
// e ter o papel; o seed NUNCA os cria nem lhes mexe na password.
$trainee = User::where('email', $traineeEmail)->first();
if (! $trainee || ! $trainee->hasRole('Trainee')) {
    refuse("a conta do Formando {$traineeEmail} não existe ou não tem o papel Trainee (corre antes o seed de utilizadores, ou define E2E_DETAIL_TRAINEE_EMAIL)");
}
$trainer = User::where('email', $trainerEmail)->first();
if (! $trainer || ! $trainer->hasRole('Trainer')) {
    refuse("a conta do Formador {$trainerEmail} não existe ou não tem o papel Trainer (corre antes o seed de utilizadores, ou define E2E_DETAIL_TRAINER_EMAIL)");
}
$creditManager = User::where('email', $creditManagerEmail)->first();
if (! $creditManager || ! $creditManager->hasRole('CreditManager')) {
    refuse("a conta da Gestora {$creditManagerEmail} não existe ou não tem o papel CreditManager (inclui CreditManager em E2E_SEED_ROLES, ou define E2E_DETAIL_CREDIT_MANAGER_EMAIL)");
}
$agent = User::where('email', $agentEmail)->first();
if (! $agent || ! $agent->hasRole('RealEstateAgent')) {
    refuse("a conta do Consultor Imobiliário {$agentEmail} não existe ou não tem o papel RealEstateAgent (inclui RealEstateAgent em E2E_SEED_ROLES, ou define E2E_DETAIL_AGENT_EMAIL)");
}

// Tokens NOVOS (64 caracteres aleatórios, como os reais) a cada corrida.
$T = [
    'rgpdToken' => bin2hex(random_bytes(32)),
    'rgpdImobToken' => bin2hex(random_bytes(32)),
];
$OUT = [];

DB::transaction(function () use (&$OUT, $T, $status, $trainee, $trainer, $creditManager, $agent) {
    // Autora dos registos sem dono de negócio: uma conta sintética, sem password utilizável e SEM papéis.
    $creator = User::where('email', SEED_USER_EMAIL)->first();
    if (! $creator) {
        $creator = new User();
        $creator->forceFill([
            'name' => 'E2E Detalhes (sintético)', 'email' => SEED_USER_EMAIL,
            'email_verified_at' => now(), 'password' => Hash::make(bin2hex(random_bytes(24))),
        ])->save();
        say('conta sintética ' . SEED_USER_EMAIL . ' criada');
    }
    // Corridas antigas davam-lhe CreditManager + RealEstateAgent: retira-os (ver o cabeçalho).
    foreach (['CreditManager', 'RealEstateAgent'] as $r) {
        if ($creator->hasRole($r)) {
            $creator->removeRole($r);
            say('conta sintética: papel ' . $r . ' retirado');
        }
    }

    // ---- RGPD de crédito: um processo com o consentimento PENDENTE e token novo. ----
    $proposal = oneOrNone(Proposal::where('number', CREDIT_NUMBER), 'processo RGPD de crédito');
    if (! $proposal) {
        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $status->id,
            'creator_id' => $creditManager->id, 'credit_manager_id' => $creditManager->id,
            'stage' => 'RGPD enviado', 'priority' => 'media', 'number' => CREDIT_NUMBER,
        ]);
        $details = FundingProposal::create([
            'proposal_id' => $proposal->id, 'financing_type' => 'Nova Aquisição', 'requested_capital' => 150000,
        ]);
        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $details->id, 'name' => 'Cliente RGPD E2E',
            'email' => 'e2e+detalhe-rgpd@invalid.example', 'phone_number' => '910000000', 'first_holder' => true,
        ])->save();
        say("RGPD crédito: processo #{$proposal->id} criado");
    } else {
        $holder = oneOrNone(AccountHolder::where('email', 'e2e+detalhe-rgpd@invalid.example'), 'titular do RGPD de crédito');
        // Processos de corridas antigas pertenciam à conta sintética.
        $proposal->forceFill(['creator_id' => $creditManager->id, 'credit_manager_id' => $creditManager->id])->save();
        say("RGPD crédito: processo #{$proposal->id} reposto");
    }
    if (! $holder) {
        refuse('titular do RGPD de crédito em falta (processo existe sem ele) — limpa à mão antes de repetir');
    }
    $consent = oneOrNone(ProposalRgpdConsent::where('proposal_id', $proposal->id), 'consentimento RGPD de crédito') ?? new ProposalRgpdConsent();
    $consent->forceFill([
        'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
        'client_email' => $holder->email, 'client_name' => $holder->name, 'client_nif' => '999999990',
        // Sobrescreve o token: o da corrida anterior deixa de abrir.
        'token' => $T['rgpdToken'],
        'sent_at' => now()->subDay(), 'signed_at' => null, 'rejected_at' => null, 'superseded_at' => null,
        'rejected_ip' => null, 'marketing_consent' => null,
    ])->save();

    // ---- Imobiliário: processo + consentimento RGPD pendente do proprietário. ----
    $process = oneOrNone(RealEstateProcess::where('owner_email', IMOB_OWNER_EMAIL), 'processo de imobiliário');
    if (! $process) {
        $process = RealEstateProcess::create([
            'owner_name' => 'Dono Detalhe E2E', 'owner_email' => IMOB_OWNER_EMAIL, 'owner_phone' => '910000000',
            'stage' => 'Anúncio do Imóvel', 'priority' => 'media',
            'creator_id' => $agent->id, 'assigned_user_id' => $agent->id,
        ])->fresh();
        say("imobiliário: processo #{$process->id} ({$process->number}) criado");
    } else {
        $process->forceFill(['creator_id' => $agent->id, 'assigned_user_id' => $agent->id])->save();
        say("imobiliário: processo #{$process->id} ({$process->number}) reposto");
    }
    $imobConsent = oneOrNone(RealEstateRgpdConsent::where('client_email', IMOB_RGPD_EMAIL), 'consentimento RGPD de imobiliário') ?? new RealEstateRgpdConsent();
    $imobConsent->forceFill([
        'real_estate_process_id' => $process->id, 'consultant_id' => $agent->id,
        'client_name' => 'Dono RGPD E2E', 'client_email' => IMOB_RGPD_EMAIL, 'client_nif' => '999999990',
        'token' => $T['rgpdImobToken'],
        'sent_at' => now()->subDay(), 'signed_at' => null, 'rejected_at' => null, 'superseded_at' => null,
        'rejected_ip' => null, 'marketing_consent' => null,
    ])->save();

    // ---- Ticket (autor sintético; quem gere — CEO/SuperAdmin — abre-o). ----
    $ticket = oneOrNone(SupportTicket::where('title', TICKET_TITLE), 'ticket') ?? new SupportTicket();
    $ticket->forceFill([
        'user_id' => $creator->id, 'category' => 'duvida', 'title' => TICKET_TITLE,
        'description' => 'Pedido sintético do E2E para abrir o detalhe do ticket. Não responder.',
        'status' => SupportTicket::STATUS_OPEN,
    ])->save();

    // ---- Notícia: NÃO publicada, não pública. ----
    $news = oneOrNone(News::where('title', NEWS_TITLE), 'notícia') ?? new News();
    $news->forceFill([
        'title' => NEWS_TITLE, 'slug' => 'e2e-detalhe-noticia-de-teste', 'content' => '<p>Conteúdo sintético do E2E.</p>',
        'excerpt' => 'Resumo sintético do E2E.', 'published' => false, 'is_public' => false, 'author_id' => $creator->id,
    ])->save();

    // ---- Manual: rascunho, fora da Mida (nunca chega a quem não gere o manual). ----
    $manual = oneOrNone(ManualArticle::where('slug', MANUAL_SLUG), 'artigo do manual') ?? new ManualArticle();
    $manual->forceFill([
        'slug' => MANUAL_SLUG, 'title' => MANUAL_TITLE, 'category' => 'Gestão', 'summary' => 'Resumo sintético do E2E.',
        'body' => 'Corpo sintético do E2E.', 'is_general' => true, 'include_in_mida' => false, 'status' => 'draft',
        'order' => 9999, 'created_by' => $creator->id, 'updated_by' => $creator->id,
        // A marca que os seeders do arranque respeitam (LF-100437).
        'admin_edited_at' => now(),
    ])->save();

    // ---- Reunião da Mida: uma linha «terminada», sem Recall nem Azure. ----
    $meeting = oneOrNone(MidaMeeting::where('title', MEETING_TITLE), 'reunião da Mida') ?? new MidaMeeting();
    $meeting->forceFill([
        'uuid' => $meeting->uuid ?: (string) Str::uuid(), 'title' => MEETING_TITLE, 'platform' => 'zoom', 'variant' => 'web_gpu',
        'status' => MidaMeeting::STATUS_ENDED, 'requested_by' => $creator->id,
        'callback_token_hash' => $meeting->callback_token_hash ?: hash('sha256', bin2hex(random_bytes(16))),
        'started_at' => now()->subDays(2), 'ended_at' => now()->subDays(2)->addHour(), 'final_state_at' => now()->subDays(2)->addHour(),
    ])->save();

    // ---- Fonte da Mida: desligada (nunca indexa nada). ----
    $source = oneOrNone(MidaDataSource::where('name', SOURCE_NAME), 'fonte da Mida') ?? new MidaDataSource();
    $source->forceFill([
        'key' => $source->key ?: (string) Str::uuid(), 'name' => SOURCE_NAME, 'description' => 'Fonte sintética do E2E.',
        'type' => 'internal_document', 'enabled' => false, 'configuration' => [], 'status' => 'never_run',
        'created_by' => $creator->id, 'updated_by' => $creator->id,
    ])->save();

    // ---- Academia: ficha do formador (a do e2e+trainer, se já existe), agendamento, tentativa. ----
    $trainerRow = oneOrNone(AcademyTrainer::where('user_id', $trainer->id), 'ficha de formador') ?? AcademyTrainer::create(['user_id' => $trainer->id, 'is_active' => true]);

    $schedule = oneOrNone(AcademySchedule::where('title', SCHEDULE_TITLE), 'agendamento da academia') ?? new AcademySchedule();
    $schedule->forceFill([
        'schedule_type' => 'other', 'title' => SCHEDULE_TITLE, 'description' => 'Agendamento sintético do E2E.',
        'formador_id' => $trainerRow->id, 'location' => 'Sala E2E',
        'start_time' => $schedule->start_time ?: now()->addYear()->startOfHour(),
        'end_time' => $schedule->end_time ?: now()->addYear()->startOfHour()->addHour(),
        'status' => AcademySchedule::STATUS_SCHEDULED,
    ])->save();

    // O registo de formando da conta e2e+trainee: reutiliza o que já tem; só cria se não houver.
    $traineeRow = oneOrNone(AcademyTrainee::where('user_id', $trainee->id), 'registo de formando');
    if (! $traineeRow) {
        $candidate = oneOrNone(AcademyCandidate::where('email', CANDIDATE_EMAIL), 'candidato sintético');
        if (! $candidate) {
            $candidate = new AcademyCandidate();
            $candidate->forceFill(['nome_completo' => 'Candidato Detalhe E2E', 'email' => CANDIDATE_EMAIL, 'contacto' => '910000000'])->save();
        }
        $traineeRow = new AcademyTrainee();
        $traineeRow->forceFill([
            'candidate_id' => $candidate->id, 'user_id' => $trainee->id,
            'registration_date' => now()->toDateString(), 'status' => 'in_training',
        ])->save();
        say("formando: registo #{$traineeRow->id} criado para {$trainee->email}");
    }
    $quiz = oneOrNone(AcademyQuiz::where('titulo', QUIZ_TITLE), 'quiz da academia') ?? new AcademyQuiz();
    // Inactivo: não aparece na lista de testes de ninguém.
    $quiz->forceFill(['titulo' => QUIZ_TITLE, 'descricao' => 'Teste sintético do E2E.', 'is_active' => false])->save();
    $attempt = oneOrNone(AcademyQuizAttempt::where('quiz_id', $quiz->id)->where('trainee_id', $traineeRow->id), 'tentativa de quiz') ?? new AcademyQuizAttempt();
    $attempt->forceFill([
        'quiz_id' => $quiz->id, 'trainee_id' => $traineeRow->id, 'status' => 'completed',
        'started_at' => $attempt->started_at ?: now()->subDay(), 'completed_at' => $attempt->completed_at ?: now()->subDay()->addMinutes(20),
    ])->save();

    $OUT = [
        'realEstateProcessId' => $process->id, 'realEstateProcessNumber' => $process->number,
        'ticketId' => $ticket->id, 'newsId' => $news->id, 'manualId' => $manual->id,
        'meetingUuid' => $meeting->uuid, 'sourceKey' => $source->key,
        'scheduleId' => $schedule->id, 'attemptId' => $attempt->id,
    ];
});

$OUT = array_merge($OUT, $T);
$json = json_encode($OUT, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
$out = trim((string) getenv('E2E_DETAILS_OUT'));
if ($out !== '') {
    file_put_contents($out, $json . "\n");
    say("ids e tokens em {$out}");
}
say('feito.');
echo 'E2E_DETAIL_PAGES_JSON=' . json_encode($OUT, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
