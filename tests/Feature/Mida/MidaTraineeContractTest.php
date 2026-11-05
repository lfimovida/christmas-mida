<?php

namespace Tests\Feature\Mida;

use App\Models\User;
use App\Services\Mida\MidaInternalCodes;
use App\Services\Mida\MidaNavigation;
use App\Services\Mida\MidaPageContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1592 — o formando pergunta «Onde posso ver o meu contrato?»: a Mida
 * encaminha para «O Meu Contrato» e nenhuma resposta traz nomes de rota.
 */
class MidaTraineeContractTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    public function test_trainee_is_routed_to_my_contract(): void
    {
        $result = app(MidaNavigation::class)->resolve(['destination' => 'my_contract'], $this->user('Trainee'));

        $this->assertTrue($result['ok']);
        $this->assertSame('/academia/contrato', $result['navigation']['url']);
        $this->assertSame('O Meu Contrato', $result['navigation']['label']);
    }

    public function test_ceo_without_a_contract_is_not_routed(): void
    {
        $result = app(MidaNavigation::class)->resolve(['destination' => 'my_contract'], $this->user('CEO'));

        $this->assertFalse($result['ok']);
    }

    public function test_page_context_never_shows_the_route_name_to_the_model(): void
    {
        $block = MidaPageContext::promptBlock(['route' => 'academy.trainee.contract', 'record' => null]);
        $this->assertStringNotContainsString('academy.trainee.contract', $block);
        $this->assertStringContainsString('O Meu Contrato', $block);

        $unknown = MidaPageContext::promptBlock(['route' => 'admin.houses.edit', 'record' => null]);
        $this->assertStringNotContainsString('admin.houses.edit', $unknown);
        $this->assertStringNotContainsString('rota', $unknown);
        $this->assertStringContainsString('numa página da plataforma', $unknown);
    }

    public function test_reply_guard_replaces_route_names(): void
    {
        $this->assertSame(
            'Veja a página «O Meu Contrato».',
            MidaInternalCodes::humanize('Veja a rota academy.trainee.contract.'),
        );
        $this->assertSame(
            'Abra «O Meu Contrato» no menu.',
            MidaInternalCodes::humanize('Abra `academy.trainee.contract` no menu.'),
        );
        $this->assertSame(
            'Veja a página correspondente.',
            MidaInternalCodes::humanize('Veja a rota admin.houses.edit.'),
        );
        // Texto normal com pontos fica como está.
        $text = 'Escreva para geral@lfimovida.pt, por exemplo e.g. www.lfimovida.pt ou ficheiro.pdf.';
        $this->assertSame($text, MidaInternalCodes::humanize($text));
    }

    public function test_only_first_person_contract_phrases_resolve_to_my_contract(): void
    {
        $nav = app(MidaNavigation::class);
        foreach (['Abre o meu contrato', 'Mostra o meu contrato de formação'] as $yes) {
            $this->assertSame(['destination' => 'my_contract'], $nav->explicitCommand($yes), $yes);
        }
        foreach (['Abre o contrato', 'Mostra-me o contrato de mediação desta casa', 'Abre o contrato de mediação'] as $no) {
            $this->assertNotSame(['destination' => 'my_contract'], $nav->explicitCommand($no), $no);
        }
    }
}
