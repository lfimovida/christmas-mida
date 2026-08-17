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

        foreach (['CEO', 'Consultant'] as $roleName) {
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
}
