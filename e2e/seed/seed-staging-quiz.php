<?php
/**
 * LF-100841 — seed idempotente do teste de avaliação usado pelo E2E de escrita
 * e2e/regression/write/academia/quiz-envio-duplo.spec.ts, numa STAGING.
 *
 * Garante:
 *   - o formando (academy_trainees) da conta E2E_SEED_QUIZ_TRAINEE_EMAIL, que
 *     tem de existir e ter o papel Trainee (cria candidato + formando se faltar);
 *   - um módulo SEM vídeos (o gate LF-271 não bloqueia) e, nele, o teste
 *     QUIZ_TITLE com 2 perguntas de escolha múltipla de 5 pontos (Certa/Errada,
 *     sem «Outra»): correção automática, a tentativa fica «Avaliada» na entrega;
 *   - uma atribuição desse teste ao formando, sem janela.
 * Nunca altera outros testes, módulos ou formandos. Uma nova tentativa a cada
 * noite vem da própria spec (o Diretor da Academia volta a atribuir), não daqui.
 *
 * Corre DENTRO do contentor da app da staging, lido do stdin — ver
 * e2e/seed/seed-staging.sh. Variáveis:
 *   E2E_SEED_QUIZ_TRAINEE_EMAIL (obrigatória) conta do formando E2E de escrita
 *   E2E_SEED_DRY_RUN=1          (opcional) só mostra o que faria
 */

$base = getcwd();
require $base . '/vendor/autoload.php';
$app = require $base . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AcademyCandidate;
use App\Models\AcademyModule;
use App\Models\AcademyQuiz;
use App\Models\AcademyQuizAssignment;
use App\Models\AcademyQuizQuestion;
use App\Models\AcademyQuizQuestionOption;
use App\Models\AcademyTrainee;
use App\Models\User;
use Illuminate\Support\Facades\DB;

const QUIZ_TITLE = 'E2E · envio duplo (LF-100841)';
const MODULE_NAME = 'E2E · módulo do teste de envio duplo (LF-100841)';

function refuse(string $why): never
{
    file_put_contents('php://stderr', "[seed-e2e-quiz] RECUSADO: {$why}\n");
    exit(2);
}

function say(string $msg): void
{
    echo "[seed-e2e-quiz] {$msg}\n";
}

// ---- Guardas: só stagings (as mesmas de seed-staging-users.php). -----------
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
if (preg_match('~//(lf\.outsmartis\.dev|([a-z0-9-]+\.)?lfimovida\.pt)(?=[:/?#]|$)~i', $appUrl)) {
    refuse("APP_URL {$appUrl} é DEV ou produção");
}
// O host acaba aí (porta, caminho ou fim): `\b` deixava passar
// lf-staging-x.outsmartis.dev.outro-dominio (revisão t3y, #1186).
if (! preg_match('~//lf-staging-[a-z0-9-]+\.outsmartis\.dev(?=[:/?#]|$)~i', $appUrl)) {
    refuse("APP_URL {$appUrl} não é uma staging (lf-staging-*.outsmartis.dev)");
}
if ((string) config('app.env') === 'production') {
    refuse('APP_ENV=production');
}
if (in_array((string) getenv('COOLIFY_RESOURCE_UUID'), ['bbo06wn4h3qix4r3qj5crp20', 'r9n59otj4oqyb8zhosmunqpb'], true)) {
    refuse('este contentor é o DEV');
}

$email = trim((string) getenv('E2E_SEED_QUIZ_TRAINEE_EMAIL'));
if ($email === '') {
    refuse('E2E_SEED_QUIZ_TRAINEE_EMAIL em falta');
}
// Só contas de teste: nunca um formando real de uma staging copiada.
if (! preg_match('~^(e2e|dev)\+[a-z0-9._-]+@invalid\.example$~i', $email)) {
    refuse("{$email} não é uma conta de teste (e2e+…/dev+…@invalid.example)");
}
$dry = getenv('E2E_SEED_DRY_RUN') === '1';

$user = User::where('email', $email)->first();
if (! $user) {
    refuse("conta {$email} não existe (corre primeiro o seed de utilizadores)");
}
if (! $user->hasRole('Trainee')) {
    refuse("{$email} não tem o papel Trainee");
}

if ($dry) {
    $trainee = AcademyTrainee::where('user_id', $user->id)->first();
    $quiz = AcademyQuiz::where('titulo', QUIZ_TITLE)->first();
    say('dry-run: formando ' . ($trainee ? "#{$trainee->id} existe" : 'seria criado')
        . '; teste ' . ($quiz ? "#{$quiz->id} existe" : 'seria criado') . '.');
    exit(0);
}

DB::transaction(function () use ($user, $email) {
    $trainee = AcademyTrainee::where('user_id', $user->id)->first();
    if (! $trainee) {
        $candidate = AcademyCandidate::create([
            'nome_completo' => $user->name, 'email' => $email, 'contacto' => '910000000', 'status' => 'registered',
        ]);
        $trainee = AcademyTrainee::create([
            'candidate_id' => $candidate->id, 'user_id' => $user->id,
            'registration_date' => now()->toDateString(), 'status' => 'in_training',
        ]);
        say("formando #{$trainee->id} criado para {$email}");
    }

    $module = AcademyModule::firstOrCreate(
        ['nome' => MODULE_NAME],
        ['tipo' => 'consultor', 'ordem' => 999, 'is_active' => true],
    );

    $quiz = AcademyQuiz::where('titulo', QUIZ_TITLE)->first();
    if (! $quiz) {
        $quiz = AcademyQuiz::create([
            'module_id' => $module->id, 'titulo' => QUIZ_TITLE, 'pontuacao_maxima' => 10, 'is_active' => true,
        ]);
        foreach ([1, 2] as $n) {
            $q = AcademyQuizQuestion::create([
                'quiz_id' => $quiz->id, 'pergunta' => "Pergunta E2E {$n}?", 'tipo' => 'multiple_choice',
                'ordem' => $n - 1, 'pontuacao' => 5,
            ]);
            AcademyQuizQuestionOption::create(['question_id' => $q->id, 'opcao' => 'Certa', 'is_correct' => true, 'ordem' => 0]);
            AcademyQuizQuestionOption::create(['question_id' => $q->id, 'opcao' => 'Errada', 'is_correct' => false, 'ordem' => 1]);
        }
        say("teste #{$quiz->id} criado (2 perguntas)");
    }

    $assignment = AcademyQuizAssignment::where('quiz_id', $quiz->id)
        ->where('trainee_id', $trainee->id)->whereNull('class_id')->first();
    if (! $assignment) {
        AcademyQuizAssignment::create([
            'quiz_id' => $quiz->id, 'trainee_id' => $trainee->id, 'class_id' => null,
            'available_from' => now(), 'available_until' => null,
        ]);
        say("teste #{$quiz->id} atribuído ao formando #{$trainee->id}");
    }
});

say('feito.');
