<?php

namespace Tests\Feature;

use App\Http\Controllers\ProfileController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * O perfil do utilizador vive em /perfil (routes/web.php: profile.edit /
 * profile.update / profile.destroy). Este ficheiro chegou do scaffold do Breeze
 * a bater em /profile — a rota inglesa nunca existiu nesta aplicação (regra da
 * casa: nomes de rota em inglês, segmentos de URL em português), por isso os
 * cinco casos devolviam 404 antes de chegarem às asserções.
 *
 * Os URLs foram corrigidos; nenhuma asserção foi enfraquecida. (LF-100136)
 */
class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->get('/perfil');

        $response->assertOk();
    }

    public function test_profile_information_can_be_updated(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/perfil', [
                'name' => 'Test User',
                'email' => 'test@example.com',
            ]);

        // LF-100154 — o email novo fica à espera do link (pending_email); a
        // conta continua no antigo, verificada (ver EmailVerificationEnforcementTest).
        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/perfil');

        $originalEmail = $user->email;
        $user->refresh();

        $this->assertSame('Test User', $user->name);
        $this->assertSame($originalEmail, $user->email);
        $this->assertSame('test@example.com', $user->pending_email);
        $this->assertNotNull($user->email_verified_at);
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/perfil', [
                'name' => 'Test User',
                'email' => $user->email,
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/perfil');

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    /**
     * LF-1819 — validação de 3/11: um pedido de mudança de email não se podia
     * cancelar. «Cancelar a mudança de email» limpa só o pedido (o resto do
     * formulário enviado não é gravado) e o link já enviado deixa de servir.
     */
    public function test_a_pending_email_change_can_be_cancelled_and_its_link_stops_working(): void
    {
        $user = User::factory()->create([
            'name' => 'Nome Antigo',
            'email' => 'conta-lf1819@invalid.example',
            'pending_email' => 'novo-lf1819@invalid.example',
        ]);

        $this->actingAs($user)
            ->patch('/perfil', [
                'name' => 'Nome Que Nao Grava',
                'email' => $user->email,
                'cancel_pending_email' => true,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect('/perfil')
            ->assertSessionHas('status', 'pending-email-cancelled');

        $user->refresh();
        $this->assertNull($user->pending_email);
        $this->assertSame('conta-lf1819@invalid.example', $user->email);
        $this->assertSame('Nome Antigo', $user->name, 'cancelar não grava o resto do formulário');

        $url = \Illuminate\Support\Facades\URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id, 'hash' => sha1('novo-lf1819@invalid.example'),
        ]);
        $this->actingAs($user)->get($url)->assertForbidden();
        $this->assertSame('conta-lf1819@invalid.example', $user->fresh()->email);
    }

    /** Anchor: without the flag, a save keeps the pending request (and saves the name). */
    public function test_a_normal_save_keeps_the_pending_email_request(): void
    {
        $user = User::factory()->create([
            'email' => 'conta2-lf1819@invalid.example',
            'pending_email' => 'novo2-lf1819@invalid.example',
        ]);

        $this->actingAs($user)
            ->patch('/perfil', ['name' => 'Nome Novo', 'email' => $user->email])
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('status');

        $user->refresh();
        $this->assertSame('novo2-lf1819@invalid.example', $user->pending_email);
        $this->assertSame('Nome Novo', $user->name);
    }

    /**
     * LF-100432 — decisão do André (30/09): não há apagamento de conta em
     * self-service; a equipa apaga a pedido. A página não mostra a secção e
     * a rota recusa para TODOS, com password certa, sem registos nenhuns.
     * Âncora: o mesmo pedido chega ao controlador autenticado (erro da
     * própria recusa, conta intacta, sessão mantida).
     */
    public function test_self_service_account_deletion_is_refused_for_everyone(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->from('/perfil')
            ->delete('/perfil', ['password' => 'password'])
            ->assertRedirect('/perfil')
            ->assertSessionHasErrors(['account' => ProfileController::SELF_DELETE_DISABLED_MESSAGE]);

        $this->assertNotNull($user->fresh());
        $this->assertAuthenticatedAs($user);
        $this->assertSame('Para apagar a conta, contacte a administração.', ProfileController::SELF_DELETE_DISABLED_MESSAGE);
    }

    public function test_the_profile_page_has_no_account_deletion_section(): void
    {
        $user = User::factory()->create();

        $page = $this->actingAs($user)->get('/perfil')->assertOk()->viewData('page');

        // Âncora: é a página do perfil (os outros formulários estão lá).
        $this->assertSame('Profile/Edit', $page['component']);
        $source = file_get_contents(resource_path('js/Pages/Profile/Edit.jsx'));
        $this->assertStringContainsString('UpdatePasswordForm', $source);
        $this->assertStringNotContainsString('DeleteUserForm', $source);
        $this->assertStringNotContainsString('profile.destroy', $source);
        $this->assertFileDoesNotExist(resource_path('js/Pages/Profile/Partials/DeleteUserForm.jsx'));
    }
}
