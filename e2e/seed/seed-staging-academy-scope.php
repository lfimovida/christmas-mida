<?php
/**
 * LF-100913 — seed idempotente dos registos da Academia por trás da spec
 * e2e/regression/academia/academy-scope.spec.ts (#929, LF-100495 PR-2: um
 * formador só abre os testes, rascunhos e sessões do calendário que são dele).
 *
 * Repõe, de OUTRO formador (uma ficha de formador sintética, conta
 * e2e+formador-ambito@invalid.example SEM papéis, que nunca inicia sessão):
 *   - um teste do diretor (formador_id null), que o formador ABRE: o controlo
 *     positivo da spec (o 403 dos outros só pode vir do âmbito);
 *   - uma turma dele (formador_id = essa ficha; não é global e o formador do
 *     lado só-leitura não está nela como formador adicional);
 *   - um teste (academy_quizzes), um rascunho (academy_quiz_drafts) e uma
 *     sessão do calendário (academy_schedules, nessa turma, daqui a 30 dias).
 * Marcador: títulos «E2E Âmbito — …». Nada é atribuído a formandos, nada é
 * notificado (MAIL=array no processo), nada vai para disco.
 *
 * Recusa se o formador do lado só-leitura (E2E_SCOPE_TRAINER_EMAIL, o
 * E2E_TRAINER_EMAIL do .env.e2e) não existir ou não tiver ficha de formador,
 * ou se for ele o dono sintético (os 403 da spec deixavam de provar o âmbito).
 *
 * Só stagings (lf-staging-*.outsmartis.dev) ou um servidor LOCAL de teste.
 * Corre dentro do contentor da app, lido do stdin (ver seed-staging.sh). A
 * última linha do stdout é `E2E_ACADEMY_SCOPE_JSON=<json>` com os ids.
 *   E2E_SEED_DRY_RUN=1  (opcional) só mostra o que faria
 */

$base = getcwd();
require $base . '/vendor/autoload.php';
$app = require $base . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AcademyClass;
use App\Models\AcademyQuiz;
use App\Models\AcademyQuizDraft;
use App\Models\AcademySchedule;
use App\Models\AcademyTrainer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

const OWNER_EMAIL = 'e2e+formador-ambito@invalid.example';
const CLASS_NAME = 'E2E Âmbito — turma de outro formador';
const QUIZ_TITLE = 'E2E Âmbito — teste de outro formador';
const DRAFT_TITLE = 'E2E Âmbito — rascunho de outro formador';
const SCHEDULE_TITLE = 'E2E Âmbito — sessão de outro formador';
const DIRECTOR_QUIZ_TITLE = 'E2E Âmbito — teste do diretor (controlo)';

function refuse(string $why): never
{
    file_put_contents('php://stderr', "[seed-e2e-academia-ambito] RECUSADO: {$why}\n");
    exit(2);
}

function say(string $msg): void
{
    echo "[seed-e2e-academia-ambito] {$msg}\n";
}

// ---- Guardas (as do seed-staging-detail-pages.php): nunca DEV nem produção. ----
$envUrl = trim((string) getenv('APP_URL'));
$appUrl = (string) config('app.url');
if ($envUrl === '' && $appUrl === '') {
    refuse('APP_URL ilegível (falha fechada)');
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
$isLocal = in_array($host, ['127.0.0.1', 'localhost'], true)
    && in_array((string) config('app.env'), ['local', 'testing'], true)
    && in_array(strtolower((string) config('database.connections.' . config('database.default') . '.host')), ['127.0.0.1', 'localhost'], true);
if (! $isStaging && ! $isLocal) {
    refuse("APP_URL {$appUrl} não é uma staging (lf-staging-*.outsmartis.dev) nem um servidor local de teste");
}
config(['mail.default' => 'array']);

$dry = getenv('E2E_SEED_DRY_RUN') === '1';
$trainerEmail = strtolower(trim((string) getenv('E2E_SCOPE_TRAINER_EMAIL')));
if ($trainerEmail === '') {
    refuse('E2E_SCOPE_TRAINER_EMAIL em falta (o formador do lado só-leitura, E2E_TRAINER_EMAIL)');
}
$reader = User::whereRaw('LOWER(email) = ?', [$trainerEmail])->first();
if (! $reader) {
    refuse("formador do lado só-leitura {$trainerEmail} não existe nesta app");
}
$readerTrainer = AcademyTrainer::where('user_id', $reader->id)->first();
if (! $readerTrainer) {
    refuse("{$trainerEmail} não tem ficha de formador: a rota do formador dava 403 a tudo e a spec não provava o âmbito");
}

/** Uma só linha com o marcador, ou nenhuma; mais de uma é recusa. */
function oneOrNone($query, string $what)
{
    $rows = $query->get();
    if ($rows->count() > 1) {
        refuse("{$what}: {$rows->count()} linhas com o mesmo marcador (esperava 0 ou 1) — limpa à mão antes de repetir");
    }

    return $rows->first();
}

if ($dry) {
    $owner = User::where('email', OWNER_EMAIL)->first();
    say('[DRY RUN] alvo ' . $appUrl . '; formador do lado só-leitura: ficha #' . $readerTrainer->id);
    say('[DRY RUN] conta sintética: ' . ($owner ? "existe (#{$owner->id})" : 'criaria'));
    foreach ([
        'turma' => AcademyClass::where('nome', CLASS_NAME),
        'teste' => AcademyQuiz::where('titulo', QUIZ_TITLE),
        'teste do diretor' => AcademyQuiz::where('titulo', DIRECTOR_QUIZ_TITLE),
        'rascunho' => AcademyQuizDraft::where('titulo', DRAFT_TITLE),
        'sessão' => AcademySchedule::where('title', SCHEDULE_TITLE),
    ] as $what => $q) {
        $row = oneOrNone($q, $what);
        say("[DRY RUN] {$what}: " . ($row ? "repunha #{$row->id}" : 'criaria'));
    }
    say('feito (dry run).');
    exit(0);
}

$ids = DB::transaction(function () use ($readerTrainer) {
    $owner = User::where('email', OWNER_EMAIL)->first();
    if (! $owner) {
        $owner = new User();
        $owner->forceFill([
            'name' => 'E2E Formador Âmbito (sintético)', 'email' => OWNER_EMAIL,
            'email_verified_at' => now(), 'password' => Hash::make(bin2hex(random_bytes(24))),
        ])->save();
        say('conta sintética ' . OWNER_EMAIL . ' criada (sem papéis)');
    }
    if ($owner->roles()->exists()) {
        $owner->syncRoles([]);
        say('conta sintética: papéis retirados');
    }
    $other = AcademyTrainer::firstOrCreate(['user_id' => $owner->id], ['is_active' => true]);
    if ((int) $other->id === (int) $readerTrainer->id) {
        refuse('a ficha sintética é a do formador do lado só-leitura');
    }

    $class = oneOrNone(AcademyClass::where('nome', CLASS_NAME), 'turma');
    $class ??= new AcademyClass();
    $class->forceFill([
        'nome' => CLASS_NAME, 'tipo' => 'consultor', 'formador_id' => $other->id,
        'start_date' => now()->addDays(30)->toDateString(), 'end_date' => now()->addDays(60)->toDateString(),
        'status' => 'scheduled',
    ])->save();
    // O formador do lado só-leitura nunca pode estar nela como formador adicional.
    $detached = $class->additionalTrainers()->detach($readerTrainer->id);
    if ($detached) {
        say('turma: formador do lado só-leitura retirado dos adicionais');
    }

    $quiz = oneOrNone(AcademyQuiz::where('titulo', QUIZ_TITLE), 'teste');
    $quiz ??= new AcademyQuiz();
    $quiz->forceFill([
        'titulo' => QUIZ_TITLE, 'descricao' => 'Sintético (LF-100913): um formador não o abre.',
        'formador_id' => $other->id, 'module_id' => null, 'pontuacao_maxima' => 20, 'is_active' => true,
    ])->save();

    $directorQuiz = oneOrNone(AcademyQuiz::where('titulo', DIRECTOR_QUIZ_TITLE), 'teste do diretor');
    $directorQuiz ??= new AcademyQuiz();
    $directorQuiz->forceFill([
        'titulo' => DIRECTOR_QUIZ_TITLE, 'descricao' => 'Sintético (LF-100913): o formador abre-o (teste do diretor).',
        'formador_id' => null, 'module_id' => null, 'pontuacao_maxima' => 20, 'is_active' => true,
    ])->save();

    $draft = oneOrNone(AcademyQuizDraft::where('titulo', DRAFT_TITLE), 'rascunho');
    $draft ??= new AcademyQuizDraft();
    $draft->forceFill([
        'titulo' => DRAFT_TITLE, 'descricao' => 'Sintético (LF-100913).',
        'formador_id' => $other->id, 'module_id' => null, 'pontuacao_maxima' => 20, 'last_edited_at' => now(),
    ])->save();

    $schedule = oneOrNone(AcademySchedule::where('title', SCHEDULE_TITLE), 'sessão');
    $schedule ??= new AcademySchedule();
    $start = now()->addDays(30)->setTime(10, 0);
    $schedule->forceFill([
        'title' => SCHEDULE_TITLE, 'description' => 'Sintético (LF-100913).', 'schedule_type' => 'aula',
        'class_id' => $class->id, 'formador_id' => $other->id, 'trainee_id' => null, 'module_id' => null,
        'document_id' => null, 'start_time' => $start, 'end_time' => $start->copy()->addHour(),
        'location' => 'Online', 'status' => 'scheduled',
    ])->save();

    return [
        'otherTrainerId' => $other->id, 'readerTrainerId' => $readerTrainer->id, 'classId' => $class->id,
        'quizId' => $quiz->id, 'directorQuizId' => $directorQuiz->id, 'draftId' => $draft->id, 'scheduleId' => $schedule->id,
    ];
});

foreach ($ids as $k => $v) {
    say("{$k} = {$v}");
}
say('feito.');
echo 'E2E_ACADEMY_SCOPE_JSON=' . json_encode($ids) . "\n";
