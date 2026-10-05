<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\UserRoleChangedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-336 — archiving a user now routes through applyRoleChange(), so it inherits the
 * user_role_changed email. The email itself is wanted, but its call to action is not:
 * someone who has just been archived (typically, someone who has left) must not be
 * invited to log in.
 *
 * The distinction cannot live in the blade alone: UserRoleChangedNotification rewrites
 * new_role to the display name ("Inativo(a)") in its constructor, so the template can no
 * longer recognise "Inactive" on its own.
 */
class UserRoleChangedEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['TeamDirector', 'Coordinator', 'Inactive'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
    }

    private function render(string $oldRole, string $newRole): string
    {
        $user = User::factory()->create(['name' => 'Arlindo Teste']);

        $notification = new UserRoleChangedNotification([
            'user_id' => $user->id,
            'user_name' => $user->name,
            'user_email' => $user->email,
            'old_role' => $oldRole,
            'new_role' => $newRole,
        ], $user);

        return $notification->toMail($user)->render();
    }

    public function test_a_promotion_still_invites_the_user_in(): void
    {
        $html = $this->render('TeamDirector', 'Coordinator');

        $this->assertStringContainsString('Entrar na Plataforma', $html);
        $this->assertStringContainsString('o menu já reflete a nova função', $html);
    }

    public function test_being_archived_does_not_invite_the_user_in(): void
    {
        $html = $this->render('TeamDirector', 'Inactive');

        $this->assertStringNotContainsString('Entrar na Plataforma', $html);
        $this->assertStringNotContainsString('o menu já reflete a nova função', $html);

        // The email still says what happened — it is the invitation that goes, not the news.
        $this->assertStringContainsString('Arlindo Teste', $html);
        $this->assertStringContainsString('O acesso à plataforma foi desativado', $html);
    }
}
