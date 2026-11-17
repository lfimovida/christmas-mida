<?php

namespace Tests\Feature\Mida;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyModule;
use App\Models\AcademyModuleVideo;
use App\Models\AcademyTrainee;
use App\Models\AcademyTrainer;
use App\Models\AcademyVideoProgress;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100886 — DEV 15/11, designer+formador: «Quantos formandos tenho e como está
 * o progresso de cada um?» → «não tem estrutura de formandos … não é possível
 * consultar», while the platform gives the Trainer /academia/formador/formandos.
 * Mida follows what the platform offers a role (André 21/09): the tool lists
 * exactly the screen's trainees, with progress, and no contacts.
 */
class MidaTrainerTraineesToolTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, string $name): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create(['name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)).'@invalid.example']);
        $user->assignRole($role);

        return $user;
    }

    private function trainee(string $name, AcademyClass $class, string $enrollment = 'enrolled'): AcademyTrainee
    {
        $user = $this->user('Trainee', $name);
        $candidate = AcademyCandidate::create([
            'nome_completo' => $name, 'email' => 'cand.'.$user->id.'@invalid.example', 'contacto' => '91000000'.$user->id,
            'nif' => 'NIF_SECRET_'.$user->id, 'cargo_pretendido' => 'Consultor', 'status' => 'in_training',
        ]);
        $trainee = AcademyTrainee::create([
            'candidate_id' => $candidate->id, 'user_id' => $user->id, 'class_id' => $class->id,
            'status' => 'in_training', 'registration_date' => now()->toDateString(),
        ]);
        AcademyClassEnrollment::create([
            'class_id' => $class->id, 'trainee_id' => $trainee->id, 'enrollment_date' => now(),
            'attendance_count' => 0, 'absences_count' => 0, 'status' => $enrollment,
        ]);

        return $trainee;
    }

    private function fixture(): array
    {
        $trainerUser = $this->user('Trainer', 'Formador Sintetico');
        $trainer = AcademyTrainer::firstOrCreate(['user_id' => $trainerUser->id], ['is_active' => true]);
        $other = AcademyTrainer::firstOrCreate(['user_id' => $this->user('Trainer', 'Outro Formador')->id], ['is_active' => true]);
        $mine = AcademyClass::create(['nome' => 'Turma Sintetica A', 'tipo' => 'consultor', 'formador_id' => $trainer->id, 'status' => 'scheduled']);
        $theirs = AcademyClass::create(['nome' => 'Turma Alheia', 'tipo' => 'consultor', 'formador_id' => $other->id, 'status' => 'scheduled']);

        $ana = $this->trainee('Ana Sintetica', $mine);
        // t44 #1225 LOW-1: a class where he is a co-trainer (academy_class_trainer) counts too.
        $cotaught = AcademyClass::create(['nome' => 'Turma Partilhada', 'tipo' => 'consultor', 'formador_id' => $other->id, 'status' => 'scheduled']);
        $cotaught->additionalTrainers()->attach($trainer->id);
        $this->trainee('Duarte Partilhado', $cotaught);
        $this->trainee('Bruno Alheio', $theirs);
        $this->trainee('Carla Desistiu', $mine, AcademyClassEnrollment::STATUS_DROPPED);

        $module = AcademyModule::create(['nome' => 'Modulo Sintetico', 'tipo' => AcademyModule::tipoForCargo('Consultor'), 'is_active' => true, 'ordem' => 1]);
        $v1 = AcademyModuleVideo::create(['module_id' => $module->id, 'titulo' => 'V1', 'ordem' => 1, 'path' => 'synthetic/v1.mp4', 'original_name' => 'v1.mp4']);
        AcademyModuleVideo::create(['module_id' => $module->id, 'titulo' => 'V2', 'ordem' => 2, 'path' => 'synthetic/v2.mp4', 'original_name' => 'v2.mp4']);
        AcademyVideoProgress::create(['user_id' => $ana->user_id, 'video_id' => $v1->id, 'completed_at' => now()->subDay()]);

        return [$trainerUser, $ana];
    }

    public function test_the_trainer_gets_the_trainees_of_his_classes_with_progress_and_no_contacts(): void
    {
        [$trainerUser] = $this->fixture();

        $result = app(MidaToolRegistry::class)->execute('list_my_trainees', [], $trainerUser);

        $this->assertTrue($result['ok'], $result['content']);
        $data = json_decode($result['content'], true);
        $names = array_column($data['trainees'], 'name');
        sort($names);
        $this->assertSame(['Ana Sintetica', 'Duarte Partilhado'], $names);
        $this->assertSame(2, $data['total']);
        $this->assertSame(2, $data['shown']);
        $ana = collect($data['trainees'])->firstWhere('name', 'Ana Sintetica');
        $this->assertSame(50, $ana['overall_videos_pct']);
        $this->assertSame(['Turma Sintetica A'], $ana['classes']);
        $this->assertSame(now()->subDay()->toDateString(), $ana['last_video_completed_at']);
        $this->assertSame(['Turma Partilhada'], collect($data['trainees'])->firstWhere('name', 'Duarte Partilhado')['classes']);
        $this->assertStringNotContainsString('@invalid.example', $result['content']);
        $this->assertStringNotContainsString('NIF_SECRET_', $result['content']);
        $this->assertStringNotContainsString('91000000', $result['content']);
    }

    public function test_the_tool_lists_exactly_what_the_formandos_screen_lists(): void
    {
        [$trainerUser] = $this->fixture();

        $screen = $this->withoutVite()->actingAs($trainerUser)
            ->get(route('academy.trainer.trainees.index'))->assertOk()->viewData('page')['props']['trainees'];
        $screenNames = collect($screen)->map(fn ($t) => $t['candidate']['nome_completo'] ?? $t['user']['name'])->sort()->values()->all();

        $tool = json_decode(app(MidaToolRegistry::class)->execute('list_my_trainees', [], $trainerUser)['content'], true);
        $toolNames = collect($tool['trainees'])->pluck('name')->sort()->values()->all();

        $this->assertSame($screenNames, $toolNames);
    }

    public function test_only_roles_with_the_formandos_screen_are_offered_the_tool(): void
    {
        $registry = app(MidaToolRegistry::class);
        $this->assertTrue($registry->mayUseTool('list_my_trainees', $this->user('Trainer', 'Formador Oferta')));
        foreach (['Trainee', 'Consultant', 'TeamDirector'] as $role) {
            $this->assertFalse($registry->mayUseTool('list_my_trainees', $this->user($role, 'Sem Formandos '.$role)), $role);
            $this->assertFalse($registry->execute('list_my_trainees', [], $this->user($role, 'Sem Formandos B '.$role))['ok'], $role);
        }
    }

    public function test_a_trainer_without_a_trainer_record_gets_an_empty_answer_not_an_error(): void
    {
        // A Trainer role creates the record (User::ensureRecordFor); a legacy
        // account without one must still get an answer.
        $user = $this->user('Trainer', 'Formador Sem Ficha');
        DB::table('academy_trainers')->where('user_id', $user->id)->delete();

        $result = app(MidaToolRegistry::class)->execute('list_my_trainees', [], $user);

        $this->assertTrue($result['ok']);
        $this->assertSame([], json_decode($result['content'], true)['trainees']);
    }
}
