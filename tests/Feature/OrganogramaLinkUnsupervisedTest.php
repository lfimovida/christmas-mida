<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * LF-1505 — a lista «Sem supervisor atribuído» do organograma arrasta-se para
 * um nó da árvore e usa o MESMO endpoint dos nós (organograma.update-supervisor).
 * Não há permissão nova: quem decide é o servidor (EDIT_ROLES e o âmbito).
 *
 * A metade do ecrã é tests/js/organogramaUnlinkedDrag.test.mjs.
 */
class OrganogramaLinkUnsupervisedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
    }

    private function user(string $role, ?User $supervisor = null): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'supervisor_id' => $supervisor?->id,
        ]);
        $user->assignRole($role);

        return $user;
    }

    /**
     * O Coordenador Nacional liga um órfão a si próprio ou a um nó da SUA
     * subárvore. Alinhado com a regra do LF-1506 (#676): lá o Nacional só
     * reestrutura dentro da sua rede, por isso este caso tem de valer com e
     * sem esse PR (ligar debaixo do CEO deixa de ser dele).
     */
    public function test_an_editing_role_links_an_unsupervised_user_under_a_tree_node(): void
    {
        $nc = $this->user('NationalCoordinator');
        $de = $this->user('TeamDirector', $nc);
        $orphan = $this->user('Consultant');
        $second = $this->user('Consultant');

        $this->actingAs($nc)->get(route('organograma.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canEdit', true)
                ->where('unlinked', fn ($unlinked) => collect($unlinked)->pluck('id')->contains($orphan->id)));

        $this->actingAs($nc)
            ->patch(route('organograma.update-supervisor', $orphan), ['supervisor_id' => $nc->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($nc->id, $orphan->fresh()->supervisor_id);

        $this->actingAs($nc)
            ->patch(route('organograma.update-supervisor', $second), ['supervisor_id' => $de->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($de->id, $second->fresh()->supervisor_id);
    }

    public function test_the_ceo_links_an_unsupervised_user_under_the_ceo(): void
    {
        $ceo = $this->user('CEO');
        $orphan = $this->user('Consultant');

        $this->actingAs($ceo)->get(route('organograma.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canEdit', true)
                ->where('unlinked', fn ($unlinked) => collect($unlinked)->pluck('id')->contains($orphan->id)));

        $this->actingAs($ceo)
            ->patch(route('organograma.update-supervisor', $orphan), ['supervisor_id' => $ceo->id])
            ->assertSessionHasNoErrors();

        $this->assertSame($ceo->id, $orphan->fresh()->supervisor_id);
    }

    public function test_a_role_without_edit_rights_cannot_link_an_unsupervised_user(): void
    {
        $ceo = $this->user('CEO');
        $consultant = $this->user('Consultant', $ceo);
        // LF-100694 — o Consultor só lê o organograma com equipa.
        $this->user('Trainee', $consultant);
        $orphan = $this->user('Consultant');

        $this->actingAs($consultant)->get(route('organograma.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canEdit', false));

        // A rota (`role:`) manda para a página inicial; o controlador daria 403.
        $status = $this->actingAs($consultant)
            ->patch(route('organograma.update-supervisor', $orphan), ['supervisor_id' => $ceo->id])
            ->status();
        $this->assertContains($status, [302, 403]);

        $this->assertNull($orphan->fresh()->supervisor_id);
    }
}
