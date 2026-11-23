<?php

namespace Tests\Feature\NeedsYou;

use App\Models\BusinessSector;
use App\Models\Lead;
use App\Support\Features;
use Database\Seeders\PolicyStatusSeeder;
use Database\Seeders\ProposalStatusSeeder;
use Database\Seeders\RolesSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * §6 — com a flag desligada nada muda para ninguém: o serviço não corre
 * fornecedor nenhum (0 consultas), a página inicial não tem a prop e a prop
 * partilhada features.needsYou é false. (A parte /tarefas é do PR-2.)
 */
class NeedsYouFlagOffParityTest extends NeedsYouTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['features.needs_you' => false]);
    }

    public function test_the_flag_is_off_by_default(): void
    {
        $this->assertFalse(Features::needsYou());
    }

    public function test_off_means_no_provider_runs_even_with_matching_rows(): void
    {
        $consultant = $this->user('Consultant');
        Lead::create(['name' => 'Pool', 'status' => 'novo', 'source' => 'centro_lf', 'pool_state' => 'pool']);
        $this->creditProcess(['creator_id' => $consultant->id, 'stage' => 'Novo'], 'Ana');
        $consultant->getRoleNames();

        $queries = $this->countQueries(fn () => $result = $this->needsYou($consultant));
        $this->assertSame(0, $queries, 'Desligado, o motor não toca na base de dados.');
        $this->assertSame([], $this->needsYou($consultant)->keys());
        $this->assertSame(0, $this->needsYou($consultant)->total());
    }

    public function test_the_consultant_home_has_no_needs_you_prop_and_the_shared_flag_is_false(): void
    {
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
        $this->seed(PolicyStatusSeeder::class);
        $this->seed(ProposalStatusSeeder::class);

        $consultant = $this->user('Consultant', ['email_verified_at' => now()]);
        Lead::create(['name' => 'Pool', 'status' => 'novo', 'source' => 'centro_lf', 'pool_state' => 'pool']);

        $this->actingAs($consultant)->get(route('homepage'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('needsYou')
                ->where('features.needsYou', false));
    }

    public function test_on_the_shared_flag_is_true(): void
    {
        config(['features.needs_you' => true]);
        $this->assertTrue(Features::needsYou());
    }
}
