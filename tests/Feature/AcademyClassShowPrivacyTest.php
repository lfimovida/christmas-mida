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
 * LF-100398 — a página da turma (Academia → Turmas → ver) mandava nas props o
 * registo inteiro de candidato e de utilizador de todos os formandos
 * disponíveis e dos inscritos (NIF, Cartão de Cidadão, morada, IBAN…), e a
 * rota do Formador abria turmas de outros formadores.
 *
 * Os valores sensíveis são únicos e procurados no JSON inteiro das props: um
 * campo novo que volte a levar o registo inteiro fica vermelho aqui, seja qual
 * for a chave em que venha.
 */
class AcademyClassShowPrivacyTest extends TestCase
{
    use RefreshDatabase;

    /** Valores que não podem sair em nenhuma prop da página. */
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

        foreach (['AcademyDirector', 'CEO', 'SuperAdmin', 'Trainer', 'OperationsDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function trainerRecord(): AcademyTrainer
    {
        $user = $this->userWithRole('Trainer');

        return AcademyTrainer::create(['user_id' => $user->id, 'is_active' => true]);
    }

    private function makeClass(?int $formadorId): AcademyClass
    {
        return AcademyClass::create([
            'nome' => 'Turma LF-100398',
            'tipo' => 'consultor',
            'formador_id' => $formadorId,
            'status' => 'scheduled',
        ]);
    }

    /** Formando com candidatura e utilizador cheios de dados pessoais. */
    private function trainee(string $name, string $suffix): AcademyTrainee
    {
        $user = User::factory()->create([
            'name' => $name,
            'email' => "formando.{$suffix}@invalid.example",
        ]);
        $user->forceFill([
            'iban' => self::SECRETS['iban'].$suffix,
            'taxpayer_number' => self::SECRETS['taxpayer_number'].$suffix,
            'phone_number' => self::SECRETS['phone_number'].$suffix,
        ])->save();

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
            'status' => 'registered',
        ]);

        return AcademyTrainee::create([
            'candidate_id' => $candidate->id,
            'user_id' => $user->id,
            'status' => 'registered',
            'registration_date' => now()->toDateString(),
        ]);
    }

    /**
     * Turma com um formando inscrito e outro disponível; devolve
     * [turma, inscrito, disponível].
     */
    private function classWithTrainees(?int $formadorId): array
    {
        $class = $this->makeClass($formadorId);
        $enrolled = $this->trainee('Beatriz Inscrita', 'i');
        $available = $this->trainee('Duarte Disponivel', 'd');

        AcademyClassEnrollment::create([
            'class_id' => $class->id,
            'trainee_id' => $enrolled->id,
            'enrollment_date' => now(),
            'attendance_count' => 0,
            'absences_count' => 0,
            'status' => 'enrolled',
        ]);

        return [$class, $enrolled, $available];
    }

    private function assertPropsCarryOnlyTheNeededFields(array $props, AcademyTrainee $enrolled, AcademyTrainee $available): void
    {
        // Âncora positiva: o seletor recebe o formando disponível com o que mostra.
        $picker = collect($props['availableTrainees'])->firstWhere('id', $available->id);
        $this->assertIsArray($picker, 'o formando disponível tem de aparecer no seletor');
        $this->assertSame(['id', 'user', 'candidate'], array_keys($picker));
        $this->assertSame(['name' => 'Duarte Disponivel', 'email' => 'formando.d@invalid.example'], $picker['user']);
        $this->assertSame([
            'nome_completo' => 'Duarte Disponivel Candidatura',
            'email' => 'candidatura.d@invalid.example',
        ], $picker['candidate']);

        // Âncora positiva: a tabela de inscritos continua com nome e email.
        $row = collect($props['class']['enrollments'])->firstWhere('trainee_id', $enrolled->id);
        $this->assertSame('Beatriz Inscrita', $row['trainee']['user']['name']);
        $this->assertSame('formando.i@invalid.example', $row['trainee']['user']['email']);
        $this->assertSame('Beatriz Inscrita Candidatura', $row['trainee']['candidate']['nome_completo']);
        $this->assertSame('candidatura.i@invalid.example', $row['trainee']['candidate']['email']);

        // Nenhum dado pessoal de nenhum dos dois, em nenhuma chave.
        $json = json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (['i', 'd'] as $suffix) {
            foreach (self::SECRETS as $field => $value) {
                $this->assertStringNotContainsString($value.$suffix, $json, "{$field} ({$suffix}) saiu nas props");
            }
            $this->assertStringNotContainsString('1991-04-17', $json, 'data de nascimento saiu nas props');
            $this->assertStringNotContainsString('2031-02-11', $json, 'validade do CC saiu nas props');
        }
    }

    public static function directorRoles(): array
    {
        return [
            'AcademyDirector' => ['AcademyDirector'],
            'CEO' => ['CEO'],
            'SuperAdmin' => ['SuperAdmin'],
            // Papel só de leitura: a rota de ver é a mesma e recebe as mesmas props.
            'OperationsDirector' => ['OperationsDirector'],
        ];
    }

    /** @dataProvider directorRoles */
    public function test_class_page_sends_only_name_and_email_of_trainees(string $role): void
    {
        [$class, $enrolled, $available] = $this->classWithTrainees(null);
        $this->actingAs($this->userWithRole($role));

        $props = $this->get(route('academy.classes.show', $class->id))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertPropsCarryOnlyTheNeededFields($props, $enrolled, $available);
    }

    public function test_trainer_page_sends_only_name_and_email_of_trainees(): void
    {
        $trainer = $this->trainerRecord();
        [$class, $enrolled, $available] = $this->classWithTrainees($trainer->id);
        $this->actingAs($trainer->user);

        $props = $this->get(route('academy.trainer.classes.show', $class->id))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertPropsCarryOnlyTheNeededFields($props, $enrolled, $available);
    }

    public function test_trainer_opens_own_additional_and_global_classes_but_not_another_trainers(): void
    {
        $me = $this->trainerRecord();
        $other = $this->trainerRecord();

        $own = $this->makeClass($me->id);
        $asAdditional = $this->makeClass($other->id);
        $asAdditional->additionalTrainers()->sync([$me->id]);
        $global = $this->makeClass(null);
        $othersClass = $this->makeClass($other->id);

        $this->actingAs($me->user);

        // Âncoras positivas: as turmas em que dá formação e as globais abrem.
        foreach ([$own, $asAdditional, $global] as $class) {
            $this->get(route('academy.trainer.classes.show', $class->id))
                ->assertOk()
                ->assertInertia(fn ($page) => $page->component('Academy/Classes/Show')->where('class.id', $class->id));
        }

        // A turma de outro formador é recusada como no editar.
        $this->get(route('academy.trainer.classes.show', $othersClass->id))
            ->assertRedirect(route('academy.trainer.classes.index'))
            ->assertSessionHas('error', 'Não tem acesso a esta turma.');
    }

    public function test_user_without_trainer_record_is_refused_on_the_trainer_route(): void
    {
        $other = $this->trainerRecord();
        $class = $this->makeClass($other->id);

        // Papel Trainer sem registo de formador: não é formador de turma nenhuma.
        $this->actingAs($this->userWithRole('Trainer'));

        $this->get(route('academy.trainer.classes.show', $class->id))
            ->assertRedirect(route('academy.trainer.classes.index'))
            ->assertSessionHas('error', 'Não tem acesso a esta turma.');
    }

    public static function trainerRouteDirectorRoles(): array
    {
        return [
            'AcademyDirector' => ['AcademyDirector'],
            'CEO' => ['CEO'],
            'SuperAdmin' => ['SuperAdmin'],
        ];
    }

    /** @dataProvider trainerRouteDirectorRoles */
    public function test_directors_keep_access_to_any_class_on_the_trainer_route(string $role): void
    {
        $other = $this->trainerRecord();
        $class = $this->makeClass($other->id);
        $this->actingAs($this->userWithRole($role));

        $this->get(route('academy.trainer.classes.show', $class->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Academy/Classes/Show')->where('class.id', $class->id));
    }
}
