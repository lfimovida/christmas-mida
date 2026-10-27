<?php

namespace Tests\Feature;

use App\Http\Controllers\PerformanceAnalysisController;
use App\Models\PerformanceAnalysis;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PerformancePodiumStableOrderTest extends TestCase
{
    use RefreshDatabase;

    public static function roles(): array
    {
        return [
            'OperationsDirector' => ['OperationsDirector'],
            'Coordinator' => ['Coordinator'],
            'JuniorDistrictDirector' => ['JuniorDistrictDirector'],
            'TeamDirector' => ['TeamDirector'],
            'Consultant' => ['Consultant'],
        ];
    }

    #[DataProvider('roles')]
    public function test_api_ties_are_ordered_by_user_id(string $role): void
    {
        Role::findOrCreate($role, 'web');
        $users = [];

        // Os nomes não seguem os IDs: o desempate deve ser por ID.
        foreach (['Zelia', 'Ana', 'Carlos', 'Bruno', 'Lider'] as $index => $name) {
            $user = User::factory()->create([
                'name' => $name,
                'supervisor_id' => null,
            ]);
            $user->assignRole($role);
            $users[] = $user;

            PerformanceAnalysis::create([
                'user_id' => $user->id,
                'year' => 2026,
                'month' => 10,
                'api' => $index === 4 ? 2000 : 1000,
                'credits' => 0,
                'rgpds' => 0,
                'recruitment' => 0,
                'personal' => true,
            ]);
        }

        // O maior API vence; os quatro empatados seguem por ID crescente.
        $expected = [
            $users[4]->id,
            $users[0]->id,
            $users[1]->id,
            $users[2]->id,
            $users[3]->id,
        ];

        $controller = new PerformanceAnalysisController();
        $method = new ReflectionMethod(
            PerformanceAnalysisController::class,
            'getTopPerformersForRole'
        );

        $originalScopes = User::getAllGlobalScopes();

        try {
            // Simula a BD a devolver utilizadores por ordens diferentes.
            foreach (['desc', 'asc', 'desc'] as $direction) {
                User::addGlobalScope(
                    'podium_test_order',
                    fn (Builder $query) => $query->reorder('users.id', $direction)
                );

                $all = $method->invoke($controller, $role, 2026, 10, 5);

                $this->assertSame(
                    $expected,
                    $all->pluck('id')->all()
                );

                $podium = $method->invoke($controller, $role, 2026, 10);

                $this->assertSame(
                    array_slice($expected, 0, 3),
                    $podium->pluck('id')->all()
                );
            }
        } finally {
            User::setAllGlobalScopes($originalScopes);
        }
    }
}