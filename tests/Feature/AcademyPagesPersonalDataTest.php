<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyModule;
use App\Models\AcademyQuiz;
use App\Models\AcademyQuizAssignment;
use App\Models\AcademyQuizAttempt;
use App\Models\AcademyQuizDraft;
use App\Models\AcademyQuizQuestion;
use App\Models\AcademySchedule;
use App\Models\AcademyScheduleSession;
use App\Models\AcademyTrainee;
use App\Models\AcademyTrainer;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100412 — painéis, calendário, testes e rascunhos da Academia mandavam
 * nas props o registo inteiro de formandos, candidatos e formadores (NIF, CC,
 * morada, telemóvel, IBAN, data de nascimento). Seguimento do LF-100398 (#452)
 * e do LF-100409/LF-100410 (#454).
 *
 * Um mundo com toda a gente cheia de dados pessoais únicos (sufixo por
 * pessoa); cada página, vista pelo papel que a abre, tem de continuar a trazer
 * os nomes que mostra (âncora positiva) e nenhum valor sensível, em nenhuma
 * chave (fora `auth`, que é o próprio visitante).
 */
class AcademyPagesPersonalDataTest extends TestCase
{
    use RefreshDatabase;

    private const SECRETS = [
        'nif' => '298765431',
        'numero_cc' => '13579246 8ZZ4',
        'morada' => 'Rua Secreta da Academia 77',
        'codigo_postal' => '4719-503',
        'telemovel' => '919876543',
        'iban' => 'PT50003506518888777766665',
        'taxpayer_number' => '287654329',
        'phone_number' => '932109876',
    ];

    private const SUFFIXES = ['t', 'x', 'd', 'p'];

    private AcademyTrainer $rita;      // formadora principal (t)
    private AcademyTrainer $xavier;    // formador adicional / responsável de sessão (x)
    private AcademyTrainee $duarte;    // formando inscrito (d)
    private AcademyClass $class;
    private AcademySchedule $schedule;
    private AcademySchedule $individual;
    private AcademyQuiz $quiz;
    private AcademyQuizAttempt $attempt;
    private AcademyQuizDraft $draft;
    private Document $document;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['OperationsDirector', 'AcademyDirector', 'CEO', 'SuperAdmin', 'Trainer', 'Trainee'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->rita = $this->trainer('Rita Formadora', 't');
        $this->xavier = $this->trainer('Xavier Adicional', 'x');

        $module = AcademyModule::create(['nome' => 'Módulo 1', 'tipo' => 'consultor', 'ordem' => 0, 'is_active' => true]);

        $this->class = AcademyClass::create([
            'nome' => 'Turma LF-100412',
            'tipo' => 'consultor',
            'formador_id' => $this->rita->id,
            'start_date' => now()->addDay()->toDateString(),
            'status' => 'scheduled',
        ]);
        $this->class->additionalTrainers()->sync([$this->xavier->id]);

        $this->duarte = $this->trainee('Duarte Formando', 'Dora Candidatura', 'd');
        AcademyClassEnrollment::create([
            'class_id' => $this->class->id,
            'trainee_id' => $this->duarte->id,
            'enrollment_date' => now(),
            'attendance_count' => 0,
            'absences_count' => 0,
            'status' => 'enrolled',
        ]);

        // Candidatura pendente (painel do Diretor da Academia).
        $this->candidate('Paula Candidata', 'p', 'pending');

        $this->schedule = AcademySchedule::create([
            'schedule_type' => 'aula',
            'class_id' => $this->class->id,
            'module_id' => $module->id,
            'formador_id' => $this->rita->id,
            'title' => 'Aula LF-100412',
            'start_time' => now()->addDay(),
            'end_time' => now()->addDay()->addHours(2),
            'status' => 'scheduled',
        ]);
        AcademyScheduleSession::create([
            'schedule_id' => $this->schedule->id,
            'start_time' => now()->addDay(),
            'end_time' => now()->addDay()->addHours(2),
            'ordem' => 0,
            'responsible_trainer_id' => $this->xavier->id,
        ]);

        // Agendamento individual (sem turma) com formando: é o único caminho
        // de `trainee.user` / `trainee.candidate` no calendário.
        $this->individual = AcademySchedule::create([
            'schedule_type' => 'other',
            'formador_id' => $this->rita->id,
            'trainee_id' => $this->duarte->id,
            'title' => 'Acompanhamento LF-100412',
            'start_time' => now()->addDays(2),
            'end_time' => now()->addDays(2)->addHour(),
            'status' => 'scheduled',
        ]);

        $this->quiz = AcademyQuiz::create([
            'module_id' => $module->id,
            'formador_id' => $this->rita->id,
            'titulo' => 'Teste LF-100412',
            'pontuacao_maxima' => 10,
            'is_active' => true,
        ]);
        AcademyQuizQuestion::create([
            'quiz_id' => $this->quiz->id,
            'pergunta' => 'Pergunta?',
            'tipo' => 'text',
            'ordem' => 0,
            'pontuacao' => 10,
        ]);
        AcademyQuizAssignment::create([
            'quiz_id' => $this->quiz->id,
            'class_id' => $this->class->id,
            'trainee_id' => $this->duarte->id,
            'available_from' => now()->subDay()->toDateString(),
            'available_until' => now()->addWeek()->toDateString(),
        ]);
        $this->attempt = AcademyQuizAttempt::create([
            'quiz_id' => $this->quiz->id,
            'trainee_id' => $this->duarte->id,
            'started_at' => now()->subHour(),
            'completed_at' => now(),
            'status' => 'completed',
        ]);

        $this->draft = AcademyQuizDraft::create([
            'formador_id' => $this->rita->id,
            'module_id' => $module->id,
            'titulo' => 'Rascunho LF-100412',
            'pontuacao_maxima' => 10,
        ]);

        // Documento da biblioteca carregado pelo Xavier e atribuído ao Duarte:
        // o autor e os atribuídos vão nas props das listas e da edição.
        $this->document = Document::create([
            'name' => 'Manual LF-100412.pdf',
            'academy_specific' => true,
            'category' => 'Formações',
            'created_by' => $this->xavier->user_id,
        ]);
        $this->document->assignedUsers()->attach($this->duarte->user_id);
    }

    private function withPersonalData(User $user, string $suffix): User
    {
        $user->forceFill([
            'iban' => self::SECRETS['iban'].$suffix,
            'taxpayer_number' => self::SECRETS['taxpayer_number'].$suffix,
            'phone_number' => self::SECRETS['phone_number'].$suffix,
            'birth_date' => '1988-06-23',
        ])->save();

        return $user;
    }

    private function trainer(string $name, string $suffix): AcademyTrainer
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole('Trainer');
        $this->withPersonalData($user, $suffix);

        return AcademyTrainer::firstOrCreate(['user_id' => $user->id], ['is_active' => true]);
    }

    private function candidate(string $name, string $suffix, string $status): AcademyCandidate
    {
        return AcademyCandidate::create([
            'nome_completo' => $name,
            'email' => "candidatura.{$suffix}@invalid.example",
            'contacto' => self::SECRETS['telemovel'].$suffix,
            'telemovel' => self::SECRETS['telemovel'].$suffix,
            'data_nascimento' => '1991-04-17',
            'morada' => self::SECRETS['morada'].$suffix,
            'codigo_postal' => self::SECRETS['codigo_postal'].$suffix,
            'nif' => self::SECRETS['nif'].$suffix,
            'numero_cc' => self::SECRETS['numero_cc'].$suffix,
            'validade_cc' => '2031-02-11',
            'cargo_pretendido' => 'Consultor',
            'status' => $status,
        ]);
    }

    private function trainee(string $name, string $candidateName, string $suffix): AcademyTrainee
    {
        $user = User::factory()->create(['name' => $name, 'email' => "formando.{$suffix}@invalid.example"]);
        $user->assignRole('Trainee');
        $this->withPersonalData($user, $suffix);
        // Nome da candidatura sem o nome do utilizador: cada âncora só passa
        // pela relação que guarda.
        $candidate = $this->candidate($candidateName, $suffix, 'in_training');

        return AcademyTrainee::create([
            'candidate_id' => $candidate->id,
            'user_id' => $user->id,
            'class_id' => $this->class->id,
            'status' => 'in_training',
            'registration_date' => now()->toDateString(),
        ]);
    }

    private function viewer(string $who): User
    {
        return match ($who) {
            'rita' => $this->rita->user,
            'xavier' => $this->xavier->user,
            'duarte' => $this->duarte->user,
            default => tap(User::factory()->create(), fn (User $u) => $u->assignRole($who)),
        };
    }

    /**
     * [quem vê, rota, parâmetros (chaves do mundo), âncoras caminho => nome
     * ou `id:<pessoa>` para o id do utilizador].
     *
     * Cada âncora aponta para o sítio exacto da relação restringida (`*` = cada
     * elemento da lista): se a relação vier nula (coluna-chave em falta) ou
     * desaparecer, a âncora falha — mesmo que o nome venha noutra prop.
     */
    public static function pages(): array
    {
        $trainers = ['trainers.*.user.name' => ['Rita Formadora', 'Xavier Adicional']];
        $trainees = ['trainees.*.user.name' => 'Duarte Formando', 'trainees.*.candidate.nome_completo' => 'Dora Candidatura'];
        $scheduleRows = [
            'schedules.*.trainer.user.name' => 'Rita Formadora',
            'schedules.*.sessions.*.responsible_trainer.user.name' => 'Xavier Adicional',
            'schedules.*.trainee.user.name' => 'Duarte Formando',
            'schedules.*.trainee.candidate.nome_completo' => 'Dora Candidatura',
        ];

        return [
            'painel da Academia (só leitura)' => ['OperationsDirector', 'academy.dashboard', [], [
                'recentCandidates.*.nome_completo' => 'Paula Candidata',
                'activeFormations.*.trainer.user.name' => 'Rita Formadora',
                'upcomingSchedule.*.trainer.user.name' => 'Rita Formadora',
                'recentTrainees.*.user.name' => 'Duarte Formando',
                'recentTrainees.*.candidate.nome_completo' => 'Dora Candidatura',
            ]],
            'painel do formador (adicional)' => ['xavier', 'academy.trainer.dashboard', [], [
                'trainer.user.name' => 'Xavier Adicional',
                'myClasses.*.trainer.user.name' => 'Rita Formadora',
            ]],
            'calendário (só leitura)' => ['OperationsDirector', 'academy.schedule.index', [], $scheduleRows + $trainers + $trainees],
            'calendário: criar' => ['AcademyDirector', 'academy.schedule.create', [], $trainers + $trainees],
            'calendário: agendamento' => ['OperationsDirector', 'academy.schedule.show', ['schedule'], $trainers + $trainees + [
                'schedule.trainer.user.name' => 'Rita Formadora',
                'schedule.sessions.*.responsible_trainer.user.name' => 'Xavier Adicional',
                'enrollments.*.trainee.user.name' => 'Duarte Formando',
                'enrollments.*.trainee.candidate.nome_completo' => 'Dora Candidatura',
            ]],
            'calendário: agendamento individual' => ['OperationsDirector', 'academy.schedule.show', ['individual'], [
                'schedule.trainee.user.name' => 'Duarte Formando',
                'schedule.trainee.candidate.nome_completo' => 'Dora Candidatura',
            ]],
            'calendário do formador' => ['rita', 'academy.trainer.schedule.index', [], $scheduleRows + $trainees + [
                'trainers.*.user.name' => 'Rita Formadora',
            ]],
            'calendário do formador: criar' => ['rita', 'academy.trainer.schedule.create', [], $trainees + [
                'trainers.*.user.name' => 'Rita Formadora',
            ]],
            'calendário do formando' => ['duarte', 'academy.trainee.schedule', [], [
                'schedules.*.trainer.user.name' => 'Rita Formadora',
                'schedules.*.sessions.*.responsible_trainer.user.name' => 'Xavier Adicional',
            ]],
            'testes (só leitura)' => ['OperationsDirector', 'academy.quizzes.index', [], ['quizzes.*.trainer.user.name' => 'Rita Formadora']],
            'testes do formador' => ['rita', 'academy.trainer.quizzes.index', [], ['quizzes.*.trainer.user.name' => 'Rita Formadora']],
            'teste' => ['AcademyDirector', 'academy.quizzes.show', ['quiz'], ['quiz.trainer.user.name' => 'Rita Formadora']],
            'teste: criar' => ['AcademyDirector', 'academy.quizzes.create', [], $trainers],
            'teste: editar' => ['AcademyDirector', 'academy.quizzes.edit', ['quiz'], $trainers],
            'teste: atribuir' => ['AcademyDirector', 'academy.quizzes.assign-form', ['quiz'], $trainees + [
                'quiz.trainer.user.name' => 'Rita Formadora',
                'quiz.assignments.*.trainee.user.name' => 'Duarte Formando',
            ]],
            'teste: atribuir (formador)' => ['rita', 'academy.trainer.quizzes.assign-form', ['quiz'], $trainees + [
                'quiz.trainer.user.name' => 'Rita Formadora',
                'quiz.assignments.*.trainee.user.name' => 'Duarte Formando',
            ]],
            'testes do formando' => ['duarte', 'academy.trainee.quizzes', [], ['quizzes.*.quiz.trainer.user.name' => 'Rita Formadora']],
            'resultado de tentativa' => ['AcademyDirector', 'academy.trainer.quiz-attempts.show', ['attempt'], ['attempt.trainee.user.name' => 'Duarte Formando']],
            'rascunhos' => ['AcademyDirector', 'academy.drafts.index', [], ['drafts.*.trainer.user.name' => 'Rita Formadora']],
            'rascunhos do formador' => ['rita', 'academy.trainer.drafts.index', [], ['drafts.*.trainer.user.name' => 'Rita Formadora']],
            'rascunho: criar' => ['AcademyDirector', 'academy.drafts.create', [], $trainers],
            'rascunho: editar' => ['AcademyDirector', 'academy.drafts.edit', ['draft'], $trainers],
            'turma: criar (seletor de formadores)' => ['AcademyDirector', 'academy.classes.create', [], $trainers],
            'turma: editar (seletor de formadores)' => ['AcademyDirector', 'academy.classes.edit', ['class'], $trainers],
            'turma: criar (formador)' => ['rita', 'academy.trainer.classes.create', [], [
                'trainer.user.name' => 'Rita Formadora',
                'trainers.*.user.name' => 'Rita Formadora',
            ]],
            'documentos' => ['AcademyDirector', 'academy.documents.index', [], [
                'documents.*.creator.name' => 'Xavier Adicional',
                'documents.*.assigned_users.*.name' => 'Duarte Formando',
            ]],
            'documento: editar' => ['AcademyDirector', 'academy.documents.edit', ['document'], [
                'document.name' => 'Manual LF-100412.pdf',
                'document.assigned_users.*.name' => 'Duarte Formando',
                // Edit.jsx marca os atribuídos pelo id.
                'document.assigned_users.*.id' => 'id:duarte',
            ]],
            'documentos do formador' => ['rita', 'academy.trainer.documents.index', [], [
                'documents.*.creator.name' => 'Xavier Adicional',
                'documents.*.assigned_users.*.name' => 'Duarte Formando',
            ]],
            'documentos do formando' => ['duarte', 'academy.trainee.documents', [], [
                'documents.*.name' => 'Manual LF-100412.pdf',
                'documents.*.creator.name' => 'Xavier Adicional',
            ]],
        ];
    }

    /** @dataProvider pages */
    public function test_page_sends_names_but_no_personal_data(string $who, string $route, array $params, array $anchors): void
    {
        $ids = array_map(fn ($key) => $this->{$key}->id, $params);
        $this->actingAs($this->viewer($who));

        $response = $this->get(route($route, $ids));
        $response->assertOk();
        $props = array_diff_key($response->viewData('page')['props'], ['auth' => true]);
        $json = json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $tree = json_decode($json, true);

        // Âncora positiva: cada relação restringida continua a trazer o nome
        // que a página mostra, no sítio de onde o JSX o lê.
        foreach ($anchors as $path => $names) {
            $found = Arr::flatten((array) data_get($tree, $path));
            foreach ((array) $names as $name) {
                if (str_starts_with($name, 'id:')) {
                    $name = $this->viewer(substr($name, 3))->id;
                }
                $this->assertContains($name, $found, "{$name} devia vir em {$path} nas props de {$route}");
            }
        }

        foreach (self::SUFFIXES as $suffix) {
            foreach (self::SECRETS as $field => $value) {
                $this->assertStringNotContainsString($value.$suffix, $json, "{$field} ({$suffix}) saiu nas props de {$route}");
            }
        }
        $this->assertStringNotContainsString('1991-04-17', $json, "data de nascimento do candidato saiu nas props de {$route}");
        $this->assertStringNotContainsString('1988-06-23', $json, "birth_date do utilizador saiu nas props de {$route}");
        $this->assertStringNotContainsString('2031-02-11', $json, "validade do CC saiu nas props de {$route}");
    }
}
