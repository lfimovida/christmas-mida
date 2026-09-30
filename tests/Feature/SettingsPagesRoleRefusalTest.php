<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * LF-100414: as três páginas de definições têm `role:` na rota (LF-100159).
 * Quem não tem o cargo vai para a página inicial COM o erro de permissão no
 * flash. O E2E prova o destino, mas não consegue ler o flash de forma fiável
 * (a sessão do papel é partilhada entre testes paralelos); aqui cada pedido
 * tem a sua sessão, e o erro afirma-se.
 *
 * Mutações: tirar o `role:` de um dos grupos (o abort(403) do controlador
 * responde → assertRedirect vermelho); tirar o `->with('error', …)` do
 * RoleMiddleware (→ assertSessionHas vermelho).
 */
class SettingsPagesRoleRefusalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
    }

    public static function settingsPages(): array
    {
        return [
            'definições gerais'    => ['/admin/definicoes-gerais'],
            'definições comissões' => ['/admin/definicoes-comissoes'],
            'conteúdo homepage'    => ['/admin/conteudo-homepage'],
        ];
    }

    #[DataProvider('settingsPages')]
    public function test_the_ceo_is_let_in(string $path): void
    {
        // Âncora: o cargo certo passa a guarda — senão a recusa abaixo não
        // distingue uma guarda de uma página partida.
        $this->actingAs($this->userWithRole('CEO'))->get($path)->assertOk();
    }

    #[DataProvider('settingsPages')]
    public function test_a_consultant_goes_home_with_the_permission_error(string $path): void
    {
        $this->actingAs($this->userWithRole('Consultant'))
            ->get($path)
            ->assertRedirect(route('homepage'))
            ->assertSessionHas('error', 'Não tem permissão para aceder a esta página.');
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create([
            'is_interno' => true,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);

        return $user;
    }
}
