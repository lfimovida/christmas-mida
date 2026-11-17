<?php

namespace Tests\Feature\Mida;

use App\Models\AcademyTrainer;
use App\Models\User;
use App\Services\Mida\MidaToolEvidence;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MidaAdversarialToolPermissionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function staff(string $role, bool $insurance = true): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create(['can_access_insurance' => $insurance]);
        $user->assignRole($role);

        return $user;
    }

    public static function pageOffers(): array
    {
        return [
            ['Trainee', 'get_academy_progress', true],
            ['Trainee', 'list_upcoming_trainings', true],
            ['Trainer', 'get_academy_progress', false],
            ['Trainer', 'list_upcoming_trainings', true],
            ['CEO', 'get_academy_progress', false],
            ['CEO', 'list_upcoming_trainings', true],
            ['Consultant', 'get_academy_progress', false],
            ['Consultant', 'list_upcoming_trainings', false],
            ['AcademyDirector', 'get_production_summary', false],
            ['MarketingDirector', 'get_production_summary', false],
            ['Consultant', 'get_production_summary', true],
            ['CreditTeamManager', 'get_production_summary', true],
            ['Coordinator', 'list_team_members', true],
            ['CreditTeamManager', 'list_team_members', true],
            ['Consultant', 'list_team_members', false],
            ['Trainee', 'list_notifications', true],
            ['3D Designer', 'list_notifications', false],
            ['NorthCoordinator', 'create_credit_process', true],
            ['SouthCoordinator', 'create_credit_process', true],
            ['Inactive', 'search_dre', false],
            ['Consultant', 'search_product_docs', true],
            ['CreditTeamManager', 'search_dre', true],
            ['3D Designer', 'search_product_docs', false],
            ['3D Designer', 'search_user_manual', true],
        ];
    }

    #[DataProvider('pageOffers')]
    public function test_offer_and_execution_match_the_available_feature(string $role, string $tool, bool $allowed): void
    {
        $user = $this->staff($role);
        $registry = app(MidaToolRegistry::class);
        $this->assertSame($allowed, $registry->mayUseTool($tool, $user));
        $names = array_column(array_column($registry->definitionsForUser($user), 'function'), 'name');
        $this->assertSame($allowed, in_array($tool, $names, true));
        if (! $allowed) {
            $this->assertFalse($registry->execute($tool, [], $user)['ok']);
        }
    }

    public function test_credit_only_production_excludes_insurance_and_invalidates_old_receipts(): void
    {
        $user = $this->staff('CreditTeamManager');
        $other = $this->staff('Consultant');
        DB::table('fundings')->insert([
            ['number' => 'SYNTHETIC-OWN', 'deed_date' => now()->toDateString(), 'deed_amount' => 12345, 'user_id' => $user->id],
            ['number' => 'SYNTHETIC-FOREIGN', 'deed_date' => now()->toDateString(), 'deed_amount' => 99999, 'user_id' => $other->id],
        ]);
        $registry = app(MidaToolRegistry::class);
        $original = $registry->executeForChat('get_production_summary', [], $user);
        $this->assertTrue($original['ok']);
        $this->assertArrayHasKey('insurance', json_decode($original['content'], true));
        $receipt = $original['tool_evidence'];
        $this->assertTrue(app(MidaToolEvidence::class)->valid([$receipt], $user));

        $user->forceFill(['can_access_insurance' => false])->save();
        $result = $registry->execute('get_production_summary', [], $user);
        $this->assertTrue($result['ok']);
        $data = json_decode($result['content'], true);
        $this->assertArrayNotHasKey('insurance', $data);
        $this->assertSame(12345, $data['funding']['amount']);
        $this->assertSame(1, $data['funding']['deeds']);
        $this->assertFalse(app(MidaToolEvidence::class)->valid([$receipt], $user));
    }

    public function test_historical_trainee_row_does_not_grant_access_after_role_change(): void
    {
        $user = $this->staff('Trainee');
        $candidate = DB::table('academy_candidates')->insertGetId([
            'nome_completo' => 'Synthetic Candidate', 'email' => 'candidate@synthetic.test', 'contacto' => '910000000',
        ]);
        $trainee = DB::table('academy_trainees')->insertGetId([
            'candidate_id' => $candidate, 'user_id' => $user->id, 'registration_date' => now()->toDateString(),
        ]);
        DB::table('academy_schedules')->insert([
            'trainee_id' => $trainee, 'title' => 'PRIVATE_TRAINEE_SESSION', 'start_time' => now()->addDay(),
        ]);
        $registry = app(MidaToolRegistry::class);
        $allowed = $registry->execute('list_upcoming_trainings', [], $user);
        $this->assertTrue($allowed['ok']);
        $this->assertStringContainsString('PRIVATE_TRAINEE_SESSION', $allowed['content']);

        Role::findOrCreate('Consultant', 'web');
        $user->syncRoles(['Consultant']);
        $this->assertFalse($registry->execute('list_upcoming_trainings', [], $user)['ok']);
        $this->assertFalse($registry->execute('get_academy_progress', [], $user)['ok']);

        Role::findOrCreate('Trainer', 'web');
        $user->syncRoles(['Trainer']);
        $trainer = AcademyTrainer::firstOrCreate(['user_id' => $user->id])->id;
        DB::table('academy_schedules')->insert([
            'formador_id' => $trainer, 'title' => 'AUTHORIZED_TRAINER_SESSION', 'start_time' => now()->addDay(),
        ]);
        $trainerResult = $registry->execute('list_upcoming_trainings', [], $user);
        $this->assertTrue($trainerResult['ok']);
        $this->assertStringNotContainsString('PRIVATE_TRAINEE_SESSION', $trainerResult['content']);
        $this->assertStringContainsString('AUTHORIZED_TRAINER_SESSION', $trainerResult['content']);
    }

    public function test_a_new_tool_requires_an_explicit_page_or_general_feature_mapping(): void
    {
        $guard = new \ReflectionMethod(MidaToolRegistry::class, 'userMayUse');
        $this->assertFalse($guard->invoke(app(MidaToolRegistry::class), 'future_unclassified_reader', ['roles' => '*'], $this->staff('CEO')));
    }
}
