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

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'email' => 'pessoa.lf1397@example.com',
            'role' => (string) Role::where('name', 'Consultant')->value('id'),
            'birth_date' => '1990-01-01',
            'register_date' => '2020-01-01',
            'iban' => 'PT50000000000000000000000',
            'taxpayer_number' => '123456789',
            'phone_number' => '912345678',
        ], $overrides);
    }

    private function supervisedPerson(): array
    {
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $supervisor = User::factory()->create();
        $supervisor->assignRole('TeamDirector');
        $person = User::factory()->create(['email' => 'pessoa.lf1397@example.com']);
        $person->assignRole('Consultant');
        $person->forceFill(['supervisor_id' => $supervisor->id])->save();
        Supervision::create([
            'user_id' => $person->id,
            'supervisor_id' => $supervisor->id,
            'start_date' => now()->subMonths(3),
        ]);

        return [$ceo, $supervisor, $person];
    }

    public function test_clearing_the_supervisor_closes_the_open_supervision(): void
    {
        [$ceo, , $person] = $this->supervisedPerson();

        $this->actingAs($ceo)
            ->put("/equipa/{$person->id}", $this->payload(['supervisor' => '']))
            ->assertSessionHasNoErrors();

        $this->assertNull($person->fresh()->supervisor_id);
        $this->assertSame(0, Supervision::where('user_id', $person->id)->whereNull('end_date')->count());
        $this->assertSame(1, Supervision::where('user_id', $person->id)->count());
    }

    public function test_saving_the_same_supervisor_adds_no_row(): void
    {
        [$ceo, $supervisor, $person] = $this->supervisedPerson();

        $this->actingAs($ceo)
            ->put("/equipa/{$person->id}", $this->payload(['supervisor' => (string) $supervisor->id]))
            ->assertSessionHasNoErrors();

        $this->assertSame($supervisor->id, (int) $person->fresh()->supervisor_id);
        $this->assertSame(1, Supervision::where('user_id', $person->id)->count());
        $this->assertSame(1, Supervision::where('user_id', $person->id)->whereNull('end_date')->count());
    }

    public function test_saving_without_supervisor_when_none_touches_nothing(): void
    {
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $person = User::factory()->create(['email' => 'pessoa.lf1397@example.com']);
        $person->assignRole('Consultant');

        $this->actingAs($ceo)
            ->put("/equipa/{$person->id}", $this->payload(['supervisor' => '']))
            ->assertSessionHasNoErrors();

        $this->assertSame(0, Supervision::where('user_id', $person->id)->count());
    }
}
