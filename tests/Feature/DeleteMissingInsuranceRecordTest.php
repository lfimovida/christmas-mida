<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-100206 — apagar uma apólice ou uma proposta de seguro que não existe
 * devolvia HTTP 500 (pedido JSON) ou um redirect com «Erro ao eliminar…» e a
 * mensagem crua da exceção (pedido Inertia). O findOrFail() e o abort(404) do
 * sector estavam dentro do try { } catch (\Exception), que os engolia.
 */
class DeleteMissingInsuranceRecordTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);

        $this->ceo = User::factory()->create(['can_access_insurance' => true]);
        $this->ceo->assignRole('CEO');
    }

    private const MISSING_ID = 987654321;

    public function test_deleting_a_missing_policy_is_a_404(): void
    {
        $this->actingAs($this->ceo)
            ->deleteJson(route('policy.delete', self::MISSING_ID))
            ->assertNotFound();

        // Revisão E2: o ecrã de revisão apaga por Inertia. Um 404 é renderizado como
        // PÁGINA (Errors/Private404) e trocava o ecrã todo, sem correr o onError —
        // por isso, para o Inertia, volta-se atrás com a mensagem em pt-PT.
        $this->actingAs($this->ceo)
            ->from(route('policies'))
            ->delete(route('policy.delete', self::MISSING_ID), [], ['X-Inertia' => 'true'])
            ->assertRedirect(route('proposal.review'))
            ->assertSessionHas('error')
            ->assertSessionHasErrors(['message', 'error']);
    }

    public function test_deleting_a_missing_insurance_proposal_is_a_404(): void
    {
        $this->actingAs($this->ceo)
            ->deleteJson(route('proposal.delete-insurance', self::MISSING_ID))
            ->assertNotFound();

        // O referer que o browser manda MESMO: o único chamador é a própria página
        // do detalhe. Pôr aqui a lista era construir a precondição que faz o
        // código parecer certo — com back(), o utilizador era mandado para o
        // detalhe do registo apagado e apanhava um 404 mudo.
        $this->actingAs($this->ceo)
            ->from(route('proposal.review-insurance-specific', self::MISSING_ID))
            ->delete(route('proposal.delete-insurance', self::MISSING_ID), [], ['X-Inertia' => 'true'])
            ->assertRedirect(route('proposal.review'))
            ->assertSessionHas('error')
            ->assertSessionHasErrors(['message', 'error']);
    }

    /** O abort(404) de «não é uma proposta de seguro» também era engolido. */
    public function test_deleting_a_credit_process_through_the_insurance_route_is_a_404_and_keeps_it(): void
    {
        $status = new ProposalStatus();
        $status->forceFill([
            'slug'               => 'funding-pending-validation',
            'name'               => 'Pendente de Validação',
            'business_sector_id' => 2,
        ])->save();

        $process = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->ceo->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
        ]);

        $this->actingAs($this->ceo)
            ->deleteJson(route('proposal.delete-insurance', $process->id))
            ->assertNotFound();

        $this->assertDatabaseHas('proposals', ['id' => $process->id]);
    }
}
