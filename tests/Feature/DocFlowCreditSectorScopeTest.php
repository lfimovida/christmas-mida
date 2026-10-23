<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * LF-100194 — as ações do fluxo de documentos (e do imóvel) do crédito
 * carregavam a proposta com um findOrFail seco: com o id de uma proposta de
 * SEGUROS entravam no fluxo de crédito em vez de devolverem 404 como o resto
 * do controlador. Agora filtram por business_sector_id = 2.
 */
class DocFlowCreditSectorScopeTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->ceo = User::factory()->create();
        $this->ceo->assignRole('CEO');

        Mail::fake();
        Notification::fake();
        Queue::fake();
        Http::fake();
    }

    private function proposal(int $sector): Proposal
    {
        $status = ProposalStatus::forceCreate(['slug' => 'doc-flow-scope-' . $sector . '-' . uniqid(), 'name' => 'Estado', 'business_sector_id' => $sector]);

        return Proposal::create(['business_sector_id' => $sector, 'proposal_status_id' => $status->id,
            'creator_id' => $this->ceo->id, 'stage' => 'Documentos requisitados', 'priority' => 'media']);
    }

    /** @return array<string, array{0: string, 1: array}> */
    public static function routes(): array
    {
        return [
            'resendRgpdForHolder' => ['process.holder.rgpd-resend', ['holderId' => 1]],
            'resendDocsRequest' => ['process.docs-request.resend', []],
            'finalizeDocsValidation' => ['process.docs.finalize', []],
            'resendDocsRejection' => ['process.docs.resend-rejection', []],
            'sendDocsReminder' => ['process.docs.reminder', []],
            'approveSelectedDocs' => ['process.docs.approve-selected', []],
            'rejectSelectedDocs' => ['process.docs.reject-selected', []],
            'sendPropertyDocsRequest' => ['process.property-docs.request', []],
            'sendPropertyDocsReminder' => ['process.property-docs.reminder', []],
            'markPropertyValuation' => ['process.property-docs.valuation', []],
            'uploadPropertyDocument' => ['process.property-docs.upload', []],
        ];
    }

    /** @dataProvider routes */
    public function test_an_insurance_proposal_id_is_not_found(string $route, array $params): void
    {
        $insurance = $this->proposal(1);

        $this->actingAs($this->ceo)
            ->post(route($route, ['proposalId' => $insurance->id] + $params))
            ->assertNotFound();
    }

    /**
     * Âncora: a mesma pessoa, na mesma rota, com um processo de crédito passa
     * do carregamento da proposta (o 404 acima não vem do acesso nem da rota).
     *
     * @dataProvider routes
     */
    public function test_a_credit_proposal_id_still_reaches_the_action(string $route, array $params): void
    {
        $credit = $this->proposal(2);

        $status = $this->actingAs($this->ceo)
            ->post(route($route, ['proposalId' => $credit->id] + $params))
            ->getStatusCode();

        $this->assertNotSame(404, $status, $route);
    }
}
