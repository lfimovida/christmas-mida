<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-278 — the staff Edit form must let an email be changed.
 *
 * The field was previously frozen on update ("name and email are not editable
 * on update"). Per André's decision, email is editable within the EXISTING
 * staff-edit permission (no new special gate) — i.e. whoever can already edit
 * the staff form, which includes the CEO. These tests exercise the full CEO
 * update path (staff.update) and prove the new value persists, and that the
 * unique-email rule still rejects a collision with another user.
 */
class StaffEmailUpdateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'Consultant', 'AdministrativeCoordinator'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
    }

    private function makeUser(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role);

        return $user;
    }

    private function consultantRoleId(): string
    {
        return (string) Role::where('name', 'Consultant')->value('id');
    }

    /**
     * The full-profile payload the CEO edit form submits. Callers override the
     * pieces that matter to the assertion (chiefly `email`).
     */
    private function updatePayload(array $overrides = []): array
    {
        return array_merge([
            'email' => 'new.address@example.com',
            'role' => $this->consultantRoleId(),
            'birth_date' => '1990-01-01',
            'register_date' => '2020-01-01',
            'iban' => 'PT50000000000000000000000',
            'taxpayer_number' => '123456789',
            'phone_number' => '912345678',
        ], $overrides);
    }

    public function test_ceo_can_change_a_staff_members_email(): void
    {
        $ceo = $this->makeUser('CEO');
        $target = $this->makeUser('Consultant', ['email' => 'old.address@example.com']);

        $response = $this->actingAs($ceo)->put(
            "/equipa/{$target->id}",
            $this->updatePayload(['email' => 'Changed.Address@Example.com'])
        );

        $response->assertSessionHasNoErrors();

        // Persisted and lower-cased (Str::lower on write).
        $this->assertSame('changed.address@example.com', $target->fresh()->email);
    }

    public function test_duplicate_email_is_rejected(): void
    {
        $ceo = $this->makeUser('CEO');
        $other = $this->makeUser('Consultant', ['email' => 'taken@example.com']);
        $target = $this->makeUser('Consultant', ['email' => 'original@example.com']);

        $response = $this->actingAs($ceo)->put(
            "/equipa/{$target->id}",
            $this->updatePayload(['email' => 'taken@example.com'])
        );

        $response->assertSessionHasErrors('email');

        // Unchanged — the collision was rejected before the write.
        $this->assertSame('original@example.com', $target->fresh()->email);
    }

    /**
     * Revisão do merge train (28/09): a linha mais perigosa é o ignore(self) —
     * sem ele TODA a gravação do CEO falhava com «email já usado». Guardar com o
     * próprio email (em maiúsculas, que é como o formulário o pode trazer) passa
     * e grava os outros campos.
     */
    public function test_ceo_can_save_a_profile_keeping_the_same_email(): void
    {
        $ceo = $this->makeUser('CEO');
        $target = $this->makeUser('Consultant', ['email' => 'same.address@example.com', 'phone_number' => '910000000']);

        $this->actingAs($ceo)->put(
            "/equipa/{$target->id}",
            $this->updatePayload(['email' => 'SAME.Address@example.com', 'phone_number' => '919999999'])
        )->assertSessionHasNoErrors();

        $this->assertSame('919999999', $target->fresh()->phone_number, 'âncora: a gravação passou');
        $this->assertSame('same.address@example.com', $target->fresh()->email);
    }

    /** Um pedido do caminho completo sem o campo mantém o email (clientes parciais). */
    public function test_a_full_update_without_the_email_field_keeps_it(): void
    {
        $ceo = $this->makeUser('CEO');
        $target = $this->makeUser('Consultant', ['email' => 'kept@example.com', 'phone_number' => '910000000']);

        $payload = $this->updatePayload(['phone_number' => '918888888']);
        unset($payload['email']);
        $this->actingAs($ceo)->put("/equipa/{$target->id}", $payload)->assertSessionHasNoErrors();

        $this->assertSame('918888888', $target->fresh()->phone_number, 'âncora: a gravação passou');
        $this->assertSame('kept@example.com', $target->fresh()->email);
    }

    /**
     * Só a edição completa (CEO) muda o email: a Coordenação Administrativa
     * abre o formulário e grava o código de agente, mas o email fica.
     */
    public function test_an_administrative_coordinator_cannot_change_the_email(): void
    {
        $coordinator = $this->makeUser('AdministrativeCoordinator');
        $target = $this->makeUser('Consultant', ['email' => 'untouched@example.com', 'agent_code' => 'OLD1']);

        $this->actingAs($coordinator)->put("/equipa/{$target->id}", [
            'agent_code' => 'NEW2',
            'role'       => $this->consultantRoleId(),
            'email'      => 'hijack@example.com',
        ])->assertSessionHasNoErrors();

        $this->assertSame('NEW2', $target->fresh()->agent_code, 'âncora: o pedido chegou ao ramo da coordenação');
        $this->assertSame('untouched@example.com', $target->fresh()->email);
    }
}
