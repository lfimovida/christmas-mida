<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-101112 — pedido de financiamento: o 2.º titular não pode usar o email do 1.º
 * (o pedido de consentimento RGPD segue para o email de cada titular). A regra
 * lia a sessão com data_get e o ponto na chave «proposal.first-holder» fazia-a
 * ler sempre null, por isso nunca recusava.
 */
class FundingSecondHolderEmailTest extends TestCase
{
    use RefreshDatabase;

    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        Role::findOrCreate('Consultant', 'web');
        $this->consultant = User::factory()->create();
        $this->consultant->assignRole('Consultant');

        DB::table('business_sectors')->insertOrIgnore([
            ['id' => 1, 'name' => 'Seguros', 'slug' => 'seguros'],
            ['id' => 2, 'name' => 'Financiamentos', 'slug' => 'financiamentos'],
        ]);
    }

    private static function holder(array $over = []): array
    {
        return $over + ['name' => 'Rui Tavares', 'birth_date' => '1992-02-14', 'email' => 'rui@example.invalid', 'phone_number' => '912000104'];
    }

    private function withFirstHolder(): static
    {
        return $this->actingAs($this->consultant)->withSession(['proposal' => [
            'steps' => [
                'proposal.business-sector' => ['business_sector' => 2],
                'proposal.first-holder' => self::holder(['add_next_holder' => true]),
            ],
            'current_route' => 'proposal.second-holder',
            'previous_route' => 'proposal.first-holder',
            'creator_id' => $this->consultant->id,
        ]]);
    }

    public function test_the_2nd_holder_cannot_use_the_1st_holders_email_in_any_case(): void
    {
        $this->withFirstHolder()
            ->post(route('proposal.second-holder-post'), self::holder(['name' => 'Marta Tavares', 'email' => 'Rui@Example.invalid']))
            ->assertSessionHasErrors(['email' => 'O email do 2º titular deve ser diferente do 1º titular.']);
        $this->assertArrayNotHasKey('proposal.second-holder', session('proposal.steps'));
    }

    public function test_a_different_email_for_the_2nd_holder_is_accepted(): void
    {
        $this->withFirstHolder()
            ->post(route('proposal.second-holder-post'), self::holder(['name' => 'Marta Tavares', 'email' => 'marta@example.invalid']))
            ->assertSessionDoesntHaveErrors('email');
        $this->assertSame('marta@example.invalid', session('proposal.steps')['proposal.second-holder']['email'] ?? null);
    }
}
