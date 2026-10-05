<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyTrainee;
use App\Models\AcademyTrainer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100409 — as listas de turmas (Academia e Formador) mandavam o registo
 * inteiro do formador de cada turma (IBAN, NIF, morada…).
 * LF-100410 — a ficha e a lista de formandos mandavam o registo inteiro de
 * candidatura e de utilizador; e a ficha decidia «é formador» pelo primeiro
 * papel, pelo que um formador com outro papel à frente via qualquer formando.
 *
 * Os valores sensíveis são únicos (com sufixo por pessoa) e procurados no JSON
 * inteiro das props, fora `auth` (o registo de quem está a ver).
 */
class AcademyListsAndTraineePrivacyTest extends TestCase
{
    use RefreshDatabase;

    private const SECRETS = [
        'nif' => '298765431',
        'numero_cc' => '13579246 8ZZ4',
        'morada' => 'Rua Secreta do Formando 77',
        'codigo_postal' => '4719-503',
        'telemovel' => '919876543',
        'iban' => 'PT50003506518888777766665',
        'taxpayer_number' => '287654329',
        'phone_number' => '932109876',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // OperationsDirector antes de Trainer: com os dois, `roles->first()` é
        // o OperationsDirector (o caso que saltava a verificação).
        foreach (['OperationsDirector', 'AcademyDirector', 'CEO', 'SuperAdmin', 'Trainer'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    private function userWithRoles(string ...$roles): User
    {
        $user = User::factory()->create();
        foreach ($roles as $role) {
            $user->assignRole($role);
        }

        return $user;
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

    private function trainerRecord(string $name, string $suffix, ?User $user = null): AcademyTrainer
    {
        $user ??= $this->userWithRoles('Trainer');
        $user->forceFill(['name' => $name])->save();
        $this->withPersonalData($user, $suffix);

        return AcademyTrainer::firstOrCreate(['user_id' => $user->id], ['is_active' => true]);
    }

    private function classFor(AcademyTrainer $trainer, string $nome): AcademyClass
    {
        return AcademyClass::create([
            'nome' => $nome,
            'tipo' => 'consultor',
            'formador_id' => $trainer->id,
            'status' => 'scheduled',
        ]);
    }

    private function trainee(string $name, string $suffix, ?AcademyClass $class = null): AcademyTrainee
    {
        $user = User::factory()->create([
            'name' => $name,
            'email' => "formando.{$suffix}@invalid.example",
            'agent_code' => '7'.ord($suffix).'1',
        ]);
        $this->withPersonalData($user, $suffix);

        $candidate = AcademyCandidate::create([
            'nome_completo' => "{$name} Candidatura",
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
            'status' => 'in_training',
        ]);

        $trainee = AcademyTrainee::create([
            'candidate_id' => $candidate->id,
            'user_id' => $user->id,
            'class_id' => $class?->id,
            'status' => 'in_training',
            'registration_date' => now()->toDateString(),
        ]);

        if ($class) {
            AcademyClassEnrollment::create([
                'class_id' => $class->id,
                'trainee_id' => $trainee->id,
                'enrollment_date' => now(),
                'attendance_count' => 0,
                'absences_count' => 0,
                'status' => 'enrolled',
            ]);
        }

        return $trainee;
    }

    private function props(string $url): array
    {
        return $this->get($url)->assertOk()->viewData('page')['props'];
    }

    private function assertNoPersonalData(array $props, array $suffixes): void
    {
        $json = json_encode(array_diff_key($props, ['auth' => true]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach ($suffixes as $suffix) {
            foreach (self::SECRETS as $field => $value) {
                $this->assertStringNotContainsString($value.$suffix, $json, "{$field} ({$suffix}) saiu nas props");
            }
        }
        $this->assertStringNotContainsString('1991-04-17', $json, 'data de nascimento do candidato saiu nas props');
        $this->assertStringNotContainsString('1988-06-23', $json, 'birth_date do utilizador saiu nas props');
        $this->assertStringNotContainsString('2031-02-11', $json, 'validade do CC saiu nas props');
    }

    // ---- LF-100409: listas de turmas ------------------------------------

    public static function readOnlyAndDirectorRoles(): array
    {
        return [
            'OperationsDirector' => ['OperationsDirector'],
            'AcademyDirector' => ['AcademyDirector'],
        ];
    }

    /** @dataProvider readOnlyAndDirectorRoles */
    public function test_class_list_sends_only_the_trainer_name(string $role): void
    {
        $trainer = $this->trainerRecord('Rita Formadora', 't');
        $class = $this->classFor($trainer, 'Turma LF-100409');
        $this->actingAs($this->userWithRoles($role));

        $props = $this->props(route('academy.classes.index'));

        $row = collect($props['classes'])->firstWhere('id', $class->id);
        $this->assertSame('Rita Formadora', $row['trainer']['user']['name']);
        $this->assertNoPersonalData($props, ['t']);
    }

    public function test_trainer_class_list_sends_only_the_trainer_name(): void
    {
        $me = $this->trainerRecord('Rita Formadora', 't');
        $class = $this->classFor($me, 'Turma LF-100409');
        $this->actingAs($me->user);

        $props = $this->props(route('academy.trainer.classes.index'));

        $row = collect($props['classes'])->firstWhere('id', $class->id);
        $this->assertSame('Rita Formadora', $row['trainer']['user']['name']);
        $this->assertNoPersonalData($props, ['t']);
    }

    // ---- LF-100410: lista e ficha de formandos ---------------------------

    public function test_trainee_lists_send_only_name_and_email(): void
    {
        $trainer = $this->trainerRecord('Rita Formadora', 't');
        $class = $this->classFor($trainer, 'Turma LF-100410');
        $trainee = $this->trainee('Duarte Formando', 'd', $class);

        foreach ([
            [$this->userWithRoles('OperationsDirector'), route('academy.trainees.index')],
            [$trainer->user, route('academy.trainer.trainees.index')],
        ] as [$viewer, $url]) {
            $this->actingAs($viewer);
            $props = $this->props($url);

            $row = collect($props['trainees'])->firstWhere('id', $trainee->id);
            $this->assertIsArray($row, "o formando tem de aparecer em {$url}");
            $this->assertSame('Duarte Formando', $row['user']['name']);
            $this->assertSame('formando.d@invalid.example', $row['user']['email']);
            $this->assertSame('Duarte Formando Candidatura', $row['candidate']['nome_completo']);
            $this->assertSame('candidatura.d@invalid.example', $row['candidate']['email']);
            $this->assertNoPersonalData($props, ['d', 't']);
        }
    }

    public function test_trainee_page_sends_only_the_fields_it_shows(): void
    {
        $trainer = $this->trainerRecord('Rita Formadora', 't');
        $class = $this->classFor($trainer, 'Turma LF-100410');
        $trainee = $this->trainee('Duarte Formando', 'd', $class);

        foreach ([
            [$this->userWithRoles('AcademyDirector'), route('academy.trainees.show', $trainee->id)],
            [$trainer->user, route('academy.trainer.trainees.show', $trainee->id)],
        ] as [$viewer, $url]) {
            $this->actingAs($viewer);
            $props = $this->props($url);

            $shown = $props['trainee'];
            $this->assertSame($trainee->id, $shown['id']);
            $this->assertSame($trainee->user_id, $shown['user_id']);
            $this->assertSame('Duarte Formando', $shown['user']['name']);
            $this->assertSame('formando.d@invalid.example', $shown['user']['email']);
            $this->assertSame('71001', $shown['user']['agent_code']);
            $this->assertSame($trainee->candidate_id, $shown['candidate']['id']);
            $this->assertSame('Duarte Formando Candidatura', $shown['candidate']['nome_completo']);
            $this->assertSame('candidatura.d@invalid.example', $shown['candidate']['email']);
            $this->assertSame('Consultor', $shown['candidate']['cargo_pretendido']);
            $this->assertSame('Turma LF-100410', $shown['enrollments'][0]['academy_class']['nome']);
            $this->assertNoPersonalData($props, ['d', 't']);
        }
    }

    public function test_trainer_with_another_role_first_only_sees_trainees_of_own_classes(): void
    {
        // roles->first() deste utilizador é OperationsDirector (id de papel menor).
        $viewer = $this->userWithRoles('OperationsDirector', 'Trainer');
        $this->assertSame('OperationsDirector', $viewer->roles->first()->name);

        $me = $this->trainerRecord('Rita Formadora', 't', $viewer);
        $other = $this->trainerRecord('Outro Formador', 'o');
        $mine = $this->trainee('Duarte Formando', 'd', $this->classFor($me, 'Minha'));
        $theirs = $this->trainee('Beatriz Alheia', 'b', $this->classFor($other, 'Alheia'));

        $this->actingAs($viewer->fresh());

        // Âncora positiva: o formando da própria turma abre.
        $this->get(route('academy.trainer.trainees.show', $mine->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Academy/Trainees/Show')->where('trainee.id', $mine->id));

        // O de outra turma é recusado, como para um formador só com esse papel.
        $this->get(route('academy.trainer.trainees.show', $theirs->id))
            ->assertRedirect(route('academy.trainer.trainees.index'))
            ->assertSessionHas('error', 'Não tem permissão para ver este formando.');
    }

    public function test_directors_still_open_any_trainee(): void
    {
        $other = $this->trainerRecord('Outro Formador', 'o');
        $theirs = $this->trainee('Beatriz Alheia', 'b', $this->classFor($other, 'Alheia'));

        foreach (['AcademyDirector', 'CEO', 'SuperAdmin'] as $role) {
            // Com Trainer também: o papel de diretor continua a mandar.
            $viewer = $this->userWithRoles($role, 'Trainer');
            AcademyTrainer::firstOrCreate(['user_id' => $viewer->id], ['is_active' => true]);
            $this->actingAs($viewer);

            $this->get(route('academy.trainer.trainees.show', $theirs->id))
                ->assertOk()
                ->assertInertia(fn ($page) => $page->component('Academy/Trainees/Show')->where('trainee.id', $theirs->id));
        }
    }
}
