<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100287 — o separador de equipa devolvia as mesmas pessoas por ordens
 * diferentes em pedidos idênticos. As pessoas do carrossel saem de uma
 * consulta ordenada só por nome, e duas pessoas com o MESMO nome (há três pares
 * de consultores assim no DEV) não têm ordem definida entre si: a base de dados
 * pode devolvê-las por qualquer ordem. Como `members`, `roots` e `scope_ids`
 * seguem a ordem do carrossel, o payload deixava de ser comparável byte a byte.
 *
 * A guarda é o desempate por id nas três consultas que enchem o carrossel
 * (teamMembers, subtreeMembers, networkMembers).
 */
class TeamTabStableOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;

    private User $nc;

    private User $td;

    /** @var int[] */
    private array $twins = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['NationalCoordinator', 'Consultant', 'TeamDirector', 'CEO'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);

        $this->ceo = $this->user('Direção Geral', 'CEO');
        $this->nc = $this->user('Coordenação Nacional', 'NationalCoordinator');
        $this->td = $this->user('Diretor Equipa', 'TeamDirector', $this->ceo);

        // Três consultores com o mesmo nome, debaixo do diretor (separador
        // Equipa) e, através dele, do CEO (separador C's por subárvore).
        foreach (range(1, 3) as $i) {
            $this->twins[] = $this->user('Ana Igual', 'Consultant', $this->td)->id;
        }
        $this->user('Bruno Outro', 'Consultant', $this->td);
    }

    private function user(string $name, string $role, ?User $supervisor = null): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'can_access_insurance' => true,
            'supervisor_id' => $supervisor?->id,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function team(TestResponse $response): array
    {
        $response->assertOk();

        return $response->viewData('page')['props']['resultados']['team'];
    }

    /** [viewer, route] — uma por cada consulta que enche o carrossel. */
    private function tabs(): array
    {
        return [
            'teamMembers (Equipa do DE)' => [$this->td, 'dashboard.team'],
            'subtreeMembers (C\'s do CEO)' => [$this->ceo, 'dashboard.cs'],
            'networkMembers (C\'s do CN)' => [$this->nc, 'dashboard.cs'],
        ];
    }

    public function test_every_query_that_fills_the_carousel_breaks_name_ties_by_id(): void
    {
        $byName = [];
        DB::listen(function (QueryExecuted $query) use (&$byName) {
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'from `users`') && str_contains($sql, 'order by `name` asc')) {
                $byName[] = $sql;
            }
        });

        foreach ($this->tabs() as $label => [$viewer, $route]) {
            $byName = [];
            $this->team($this->actingAs($viewer)->get(route($route)));

            $this->assertNotEmpty($byName, "{$label}: a consulta do carrossel já não ordena por nome?");
            foreach ($byName as $sql) {
                $this->assertStringContainsString('order by `name` asc, `id` asc', $sql, "{$label}: sem desempate por id: {$sql}");
            }
        }
    }

    public function test_two_identical_requests_return_byte_identical_team_payloads(): void
    {
        foreach ($this->tabs() as $label => [$viewer, $route]) {
            $first = $this->team($this->actingAs($viewer)->get(route($route)));
            $second = $this->team($this->actingAs($viewer)->get(route($route)));

            $this->assertSame(json_encode($first), json_encode($second), $label);

            // As pessoas com o mesmo nome saem por id crescente, e os ids
            // contados (scope_ids) e as raízes seguem a mesma ordem.
            $memberIds = array_column($first['members'], 'id');
            $twinsInPayload = array_values(array_intersect($memberIds, $this->twins));
            $this->assertSame($this->twins, $twinsInPayload, $label);
            $this->assertSame($memberIds, array_values(array_intersect($first['roots'], $memberIds)), $label);
        }
    }
}
