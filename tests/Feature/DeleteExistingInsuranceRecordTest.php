<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\InsuranceProposal;
use App\Models\InsuranceType;
use App\Models\PaymentSplitting;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-100214 — apagar uma apólice/proposta que EXISTE continua a funcionar, e já
 * não deixa um registo de debug para trás.
 *
 * Os dois caminhos de apagar traziam `file_put_contents('c:\Repos\...\debug.log')`
 * de uma sessão de debug antiga. Em Linux o caminho do Windows é um nome de
 * ficheiro literal, criado no diretório de trabalho do PHP — que em produção é
 * o `public/`, a raiz do site. No staging o ficheiro ficou a ser servido por
 * HTTP sem autenticação (200, com ids de apólice lá dentro) e a crescer a cada
 * apagar. Este teste fixa as duas metades: apagar funciona, e nenhum ficheiro
 * desses nasce.
 */
class DeleteExistingInsuranceRecordTest extends TestCase
{
    use RefreshDatabase;

    private const DEBUG_LOG = 'c:\Repos\lf-seguros-web\.cursor\debug.log';

    private User $ceo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);

        $this->ceo = User::factory()->create(['can_access_insurance' => true]);
        $this->ceo->assignRole('CEO');

        // Um ficheiro deixado por outra corrida tornaria a asserção inútil.
        foreach ($this->debugLogPaths() as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /** Onde o nome literal do Windows pode cair, conforme o cwd do processo. */
    private function debugLogPaths(): array
    {
        return array_unique([
            self::DEBUG_LOG,
            getcwd() . DIRECTORY_SEPARATOR . self::DEBUG_LOG,
            base_path(self::DEBUG_LOG),
            public_path(self::DEBUG_LOG),
        ]);
    }

    private function assertNoDebugLogWasWritten(): void
    {
        foreach ($this->debugLogPaths() as $path) {
            $this->assertFileDoesNotExist($path, 'Um apagar não pode deixar um registo de debug em disco.');
        }

        foreach ([getcwd(), base_path(), public_path()] as $dir) {
            $this->assertSame([], glob($dir . DIRECTORY_SEPARATOR . 'c:*') ?: [], "Nada com nome de caminho do Windows pode nascer em {$dir}.");
        }
    }

    private function makeInsuranceType(): InsuranceType
    {
        return InsuranceType::firstWhere('slug', 'home-life') ?? InsuranceType::forceCreate([
            'business_sector_id' => 1,
            'name' => 'Vida Habitação',
            'slug' => 'home-life',
            'rv_code' => 'VH',
            'acronym' => 'VH',
        ]);
    }

    private function makePolicy(?Proposal $proposal = null): Policy
    {
        $status = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);

        $policy = new Policy();
        $policy->forceFill([
            'number' => '07/' . fake()->unique()->numberBetween(100000, 999999),
            'start_date' => '2026-04-10',
            'is_reactivated' => false,
            'base_api' => 1000,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $this->makeInsuranceType()->id,
            'policy_status_id' => $status->id,
            'user_id' => $this->ceo->id,
            'proposal_id' => $proposal?->id,
        ])->save();

        return $policy->fresh();
    }

    private function makeInsuranceProposal(): Proposal
    {
        $status = ProposalStatus::where('business_sector_id', 1)->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill(['name' => 'Em análise', 'slug' => 'insurance-in-analysis', 'business_sector_id' => 1])->save();
        }

        $splitting = PaymentSplitting::first()
            ?? PaymentSplitting::forceCreate(['name' => 'Anual', 'order' => 1]);

        $proposal = new Proposal();
        $proposal->forceFill([
            'business_sector_id' => 1,
            'proposal_status_id' => $status->id,
            'creator_id' => $this->ceo->id,
        ])->save();

        $details = new InsuranceProposal();
        $details->forceFill([
            'proposal_id' => $proposal->id,
            'insurance_type_id' => $this->makeInsuranceType()->id,
            'iban' => 'PT50000000000000000000000',
            'payment_splitting_id' => $splitting->id,
        ])->save();

        return $proposal->fresh();
    }

    public function test_the_ceo_deletes_an_existing_policy(): void
    {
        $policy = $this->makePolicy();

        $this->actingAs($this->ceo)
            ->deleteJson(route('policy.delete', $policy->id))
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseMissing('policies', ['id' => $policy->id]);
        $this->assertNoDebugLogWasWritten();
    }

    public function test_the_ceo_deletes_an_existing_insurance_proposal_with_its_policy(): void
    {
        $proposal = $this->makeInsuranceProposal();
        $policy = $this->makePolicy($proposal);

        $this->actingAs($this->ceo)
            ->deleteJson(route('proposal.delete-insurance', $proposal->id))
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseMissing('proposals', ['id' => $proposal->id]);
        $this->assertDatabaseMissing('policies', ['id' => $policy->id]);
        $this->assertDatabaseMissing('insurance_proposals', ['proposal_id' => $proposal->id]);
        $this->assertNoDebugLogWasWritten();
    }

    /**
     * Revisão do merge-train (F3): quem não é CEO leva 403 ANTES de se procurar
     * o registo — o mesmo para um id que existe e para um que não existe, senão
     * o 404 do LF-100206 dizia a qualquer um se uma apólice/proposta existe.
     */
    public function test_a_non_ceo_gets_the_same_403_for_an_existing_and_a_missing_record(): void
    {
        $consultant = User::factory()->create(['can_access_insurance' => true]);
        $consultant->assignRole('Consultant');

        $proposal = $this->makeInsuranceProposal();
        $policy = $this->makePolicy($proposal);

        foreach ([
            ['policy.delete', $policy->id],
            ['policy.delete', 987654321],
            ['proposal.delete-insurance', $proposal->id],
            ['proposal.delete-insurance', 987654321],
        ] as [$route, $id]) {
            $this->actingAs($consultant)->deleteJson(route($route, $id))->assertForbidden();
        }

        $this->assertDatabaseHas('policies', ['id' => $policy->id]);
        $this->assertDatabaseHas('proposals', ['id' => $proposal->id]);
    }
}
