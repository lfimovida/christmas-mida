<?php

namespace Tests\Feature;

use App\Http\Controllers\StaffController;
use App\Models\Supervision;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1397 — na ficha (GET /equipa/{id}/editar) o histórico mostrava o supervisor
 * como atual mas o seletor «Supervisor» aparecia vazio: as opções só levavam os
 * cargos que podem liderar equipa, e o <select> não tinha opção para um
 * supervisor com outro cargo. O supervisor atribuído tem de vir sempre nas
 * opções, e ser o mesmo do histórico.
 */
class StaffEditAssignedSupervisorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (array_keys(StaffController::ROLE_RANKS) as $role) {
            Role::findOrCreate($role, 'web');
        }
        Role::findOrCreate('SuperAdmin', 'web');
        Mail::fake();
        Notification::fake();
    }

    public static function supervisorRoles(): array
    {
        return [
            'cargo que lidera equipa' => ['TeamDirector'],
            'cargo fora da lista de supervisores' => ['Consultant'],
        ];
    }

    #[DataProvider('supervisorRoles')]
    public function test_assigned_supervisor_is_among_the_selector_options(string $role): void
    {
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $supervisor = User::factory()->create(['name' => 'Supervisor Atribuído']);
        $supervisor->assignRole($role);
        $person = User::factory()->create();
        $person->assignRole('Consultant');
        $person->forceFill(['supervisor_id' => $supervisor->id])->save();
        Supervision::create([
            'user_id' => $person->id,
            'supervisor_id' => $supervisor->id,
            'start_date' => now()->subMonths(3),
        ]);

        $this->actingAs($ceo)
            ->get(route('staff.edit', $person->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Staff/Edit')
                ->where('user.supervisor_id', $supervisor->id)
                ->where('supervisionHistory.0.is_current', true)
                ->where('supervisionHistory.0.supervisor_name', 'Supervisor Atribuído')
                ->where('possibleSupervisors', fn ($options) => collect($options)
                    ->where('id', $supervisor->id)->count() === 1));
    }
}
