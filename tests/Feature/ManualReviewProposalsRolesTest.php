<?php

namespace Tests\Feature;

use App\Models\ManualArticle;
use App\Support\ReviewProposalsAccess;
use Database\Seeders\ManualArticlesSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-100416 — o artigo do manual «Rever Propostas» dizia ser para o
 * SuperAdmin, o Coordenador Nacional e o Diretor de Operações, três papéis que
 * a rota recusa (ReviewProposalsAccess::ROLES; André, 29/09: o NC não entra).
 * O manual (e a Mida, que o lê) mandava-os para um 404.
 *
 * Os papéis do artigo chegam a produção pelo ManualArticlesSeeder, que o
 * entrypoint corre em cada arranque e que volta a sincronizar os papéis de
 * todos os artigos — por isso é aqui, no seeder, que a lista tem de estar
 * certa.
 */
class ManualReviewProposalsRolesTest extends TestCase
{
    use RefreshDatabase;

    public function test_o_artigo_rever_propostas_so_e_servido_a_quem_a_rota_deixa_entrar(): void
    {
        // Os três papéis recusados existem na base de dados: se o seeder os
        // listasse, ficavam mesmo associados ao artigo.
        $this->seed(RolesSeeder::class);
        $this->seed(ManualArticlesSeeder::class);

        $roles = ManualArticle::where('slug', 'rever-propostas')->firstOrFail()->roles->pluck('name')->all();

        // Âncora positiva: o artigo continua a chegar a quem entra.
        $this->assertContains('Consultant', $roles);
        $this->assertContains('CEO', $roles);

        $this->assertSame(
            [],
            array_values(array_diff($roles, ReviewProposalsAccess::ROLES)),
            'O artigo «Rever Propostas» é servido a papéis que levam 404 em /proposta/revisao.'
        );
    }
}
