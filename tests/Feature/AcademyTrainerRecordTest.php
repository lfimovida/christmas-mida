<?php

namespace Tests\Feature;

use App\Http\Controllers\StaffController;
use App\Models\AcademyTrainer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100413 — o registo AcademyTrainer nasce quando o papel Formador é
 * atribuído, não num GET das páginas do formador.
 *
 * - Registo e edição de colaborador com o papel Trainer criam o registo; o
 *   formador aparece logo no seletor de formadores sem abrir página nenhuma.
 * - Atribuir o papel outra vez não duplica nem mexe no registo existente.
 * - O backfill cria o registo a quem é Formador e não o tem, só a esses, e
 *   pode correr duas vezes.
 * - As páginas do formador já não criam registos: sem registo, «Não é
 *   formador.» como antes para os outros papéis.
 */
class AcademyTrainerRecordTest extends TestCase
{
    use RefreshDatabase;

    private const BACKFILL = 'database/migrations/2026_09_30_010000_backfill_academy_trainers_for_trainer_role.php';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (array_keys(StaffController::ROLE_RANKS) as $role) {
            Role::findOrCreate($role, 'web');
        }
        Role::findOrCreate('AcademyDirector', 'web');

        Mail::fake();
        Notification::fake();
    }

    private function ceo(): User
    {
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        return $ceo;
    }

    private function roleId(string $name): string
    {
        return (string) Role::where('name', $name)->value('id');
    }

    /** Papel gravado directamente, sem passar por assignRole (dados antigos). */
    private function legacyUserWithRole(string $role): User
    {
        $user = User::factory()->create();
        DB::table('model_has_roles')->insert([
            'role_id' => Role::where('name', $role)->value('id'),
            'model_type' => User::class,
            'model_id' => $user->id,
        ]);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->fresh();
    }

    /** Campos obrigatórios da ficha de colaborador (registo e edição pelo CEO). */
    private function staffFields(string $name, string $email, string $role): array
    {
        return [
            'name' => $name,
            'email' => $email,
            'role' => $this->roleId($role),
            'birth_date' => '1990-01-01',
            'iban' => 'PT50000201231234567890154',
            'taxpayer_number' => '123456789',
            'phone_number' => '912345678',
            'register_date' => now()->toDateString(),
        ];
    }

    private function selectableUserIds(): array
    {
        return AcademyTrainer::selectableInstructors()->pluck('user_id')->all();
    }

    public function test_registering_a_trainer_creates_the_record_and_lists_them_without_opening_a_page(): void
    {
        $email = 'formadora-nova-lf100413@invalid.example';

        $this->actingAs($this->ceo())
            ->post(route('staff.store'), $this->staffFields('Formadora Nova', $email, 'Trainer'))
            ->assertSessionHasNoErrors();

        $trainer = User::where('email', $email)->firstOrFail();
        $record = AcademyTrainer::where('user_id', $trainer->id)->first();
        $this->assertNotNull($record, 'o registo de formador devia nascer com o registo do colaborador');
        $this->assertTrue($record->is_active);

        // O registo já existia antes de qualquer página (o POST redirecciona sem
        // seguir). O seletor lista por papel e já o listava em main; isto só
        // confirma que continua a listar o formador com o registo criado.
        $this->assertContains($trainer->id, $this->selectableUserIds());
        $this->assertSame(1, AcademyTrainer::where('user_id', $trainer->id)->count());
    }

    public function test_changing_a_role_to_trainer_creates_the_record_and_other_roles_do_not(): void
    {
        $ceo = $this->ceo();
        $becomesTrainer = User::factory()->create();
        $becomesTrainer->assignRole('Consultant');
        $staysConsultant = User::factory()->create();
        $staysConsultant->assignRole('Consultant');

        $this->actingAs($ceo)
            ->put(route('staff.update', $becomesTrainer->id), $this->staffFields($becomesTrainer->name, $becomesTrainer->email, 'Trainer'))
            ->assertSessionHasNoErrors();
        $this->actingAs($ceo)
            ->put(route('staff.update', $staysConsultant->id), $this->staffFields($staysConsultant->name, $staysConsultant->email, 'TeamDirector'))
            ->assertSessionHasNoErrors();

        $this->assertSame(['Trainer'], $becomesTrainer->fresh()->getRoleNames()->all());
        $this->assertTrue(AcademyTrainer::where('user_id', $becomesTrainer->id)->exists(), 'passar a Formador devia criar o registo');
        $this->assertSame(['TeamDirector'], $staysConsultant->fresh()->getRoleNames()->all());
        $this->assertFalse(AcademyTrainer::where('user_id', $staysConsultant->id)->exists(), 'um Diretor de Equipa não é formador');
    }

    public function test_trainer_as_a_second_role_also_gets_the_record(): void
    {
        // Um papel que vem antes do Trainer na lista de papéis do utilizador
        // (ordenada pelo id do papel): o Trainer fica em segundo.
        $firstRole = Role::where('id', '<', Role::where('name', 'Trainer')->value('id'))->orderBy('id')->value('name');
        $user = User::factory()->create();
        $user->assignRole($firstRole);
        $this->assertFalse(AcademyTrainer::where('user_id', $user->id)->exists(), "{$firstRole} não é formador");

        // O gancho pergunta pelo papel, não pelo primeiro papel.
        $user->assignRole('Trainer');

        $this->assertSame([$firstRole, 'Trainer'], $user->fresh()->getRoleNames()->all());
        $this->assertTrue(AcademyTrainer::where('user_id', $user->id)->exists(), 'Formador como segundo papel devia ter o registo');
    }

    public function test_assigning_the_role_again_neither_duplicates_nor_touches_the_record(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Trainer');
        $record = AcademyTrainer::where('user_id', $user->id)->firstOrFail();
        $record->update(['specialization' => 'Crédito habitação', 'is_active' => false]);

        $user->syncRoles(['Trainer']);
        $user->assignRole('Trainer');

        $this->assertSame(1, AcademyTrainer::where('user_id', $user->id)->count());
        $fresh = $record->fresh();
        $this->assertSame('Crédito habitação', $fresh->specialization);
        $this->assertFalse($fresh->is_active, 'um registo existente não pode ser reactivado');
    }

    public function test_backfill_creates_records_only_for_trainers_without_one_and_is_idempotent(): void
    {
        $missing = $this->legacyUserWithRole('Trainer');
        $existing = $this->legacyUserWithRole('Trainer');
        $existingRecord = AcademyTrainer::create(['user_id' => $existing->id, 'is_active' => false, 'specialization' => 'Seguros']);
        $consultant = $this->legacyUserWithRole('Consultant');

        // Pré-condição: o papel entrou sem o gancho, portanto sem registo.
        $this->assertFalse(AcademyTrainer::where('user_id', $missing->id)->exists());

        $migration = require base_path(self::BACKFILL);
        $migration->up();
        $migration->up();

        $created = AcademyTrainer::where('user_id', $missing->id)->get();
        $this->assertCount(1, $created, 'o Formador sem registo devia ter exactamente um');
        $this->assertTrue($created->first()->is_active);

        $this->assertSame(1, AcademyTrainer::where('user_id', $existing->id)->count());
        $this->assertSame('Seguros', $existingRecord->fresh()->specialization);
        $this->assertFalse($existingRecord->fresh()->is_active);

        $this->assertFalse(AcademyTrainer::where('user_id', $consultant->id)->exists(), 'o backfill só cria registos a Formadores');
    }

    public static function trainerPages(): array
    {
        return [
            'painel do formador' => ['academy.trainer.dashboard'],
            'as minhas turmas' => ['academy.trainer.classes.index'],
            'criar turma' => ['academy.trainer.classes.create'],
            'os meus formandos' => ['academy.trainer.trainees.index'],
        ];
    }

    /** @dataProvider trainerPages */
    public function test_trainer_pages_read_the_record_and_never_create_it(string $route): void
    {
        // Âncora positiva: com registo, a página abre.
        $withRecord = User::factory()->create();
        $withRecord->assignRole('Trainer');
        $this->actingAs($withRecord)->get(route($route))->assertOk();

        // Formador sem registo (dado antigo, antes do backfill): a página
        // recusa e não escreve nada.
        $withoutRecord = $this->legacyUserWithRole('Trainer');
        $before = AcademyTrainer::count();

        $this->actingAs($withoutRecord)
            ->get(route($route))
            ->assertRedirect(route('homepage'))
            ->assertSessionHas('error', 'Não é formador.');

        $this->assertSame($before, AcademyTrainer::count(), "{$route} criou um registo de formador num GET");
        $this->assertFalse(AcademyTrainer::where('user_id', $withoutRecord->id)->exists());
    }
}
