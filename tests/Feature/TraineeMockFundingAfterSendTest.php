<?php

namespace Tests\Feature;

use App\Models\GeneralSetting;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * LF-1756 — um Formando envia uma proposta de crédito fictícia (modo de
 * treino) e o ecrã seguinte, «Processos de Crédito → RGPD enviado», mostrava
 * «A sessão da proposta expirou. Por favor, recomece.» e uma lista vazia.
 */
class TraineeMockFundingAfterSendTest extends TestCase
{
    use RefreshDatabase;

    private const EXPIRED = 'A sessão da proposta expirou. Por favor, recomece.';

    private User $trainee;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('private');
        Mail::fake();
        $this->seed(RolesSeeder::class);
        DB::table('business_sectors')->insertOrIgnore(['id' => 2, 'name' => 'Financiamentos', 'slug' => 'financiamentos']);
        DB::table('proposal_statuses')->insert([
            'name' => 'Pendente de validação', 'slug' => 'funding-pending-validation', 'business_sector_id' => 2,
        ]);
        GeneralSetting::setValue('cc_upload_mandatory_funding', false);

        $this->trainee = User::factory()->create(['name' => 'Formando Teste']);
        $this->trainee->syncRoles(['Trainee']);
    }

    /** The CC-upload page, the last wizard step, sends «Enviar Proposta» (Inertia POST). */
    private function sendFromCcUpload()
    {
        $this->actingAs($this->trainee)->withSession(['proposal' => [
            'steps' => [
                'proposal.business-sector' => ['business_sector' => 2],
                'proposal.first-holder' => [
                    'name' => 'Rita Fictícia',
                    'birth_date' => '1980-01-01',
                    'email' => 'rita@example.invalid',
                    'phone_number' => '910000001',
                ],
                'proposal.funding-details' => [
                    'requested_capital' => 120000,
                    'down_payment' => 30000,
                    'financing_type' => 'habitacao',
                ],
            ],
            'current_route' => 'proposal.funding-cc-upload',
            'previous_route' => 'proposal.funding-details',
        ]]);

        return $this->from(route('proposal.funding-cc-upload'))
            ->withHeaders(['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])
            ->post(route('proposal.funding-emit-post'), ['is_draft' => false]);
    }

    public function test_a_trainee_send_lands_on_the_rgpd_stage_without_the_expired_session_message(): void
    {
        $response = $this->sendFromCcUpload();
        $this->flushHeaders();

        // Not back() to the CC-upload page: the wizard session is gone by then,
        // so that page answers «A sessão da proposta expirou» and LF-1622's
        // global toast shows it instead of the success.
        $response->assertRedirect(route('process.stage', ['stage' => 'RGPD enviado']));
        $response->assertSessionHas('success', 'Proposta de financiamento (Modo de Treino) emitida com sucesso!');
        $response->assertSessionMissing('error');

        $this->get($response->headers->get('Location'))->assertOk();
        $this->assertNull(session('error'));

        // Training mode writes nothing real: the E2E no longer checks this
        // (the trainee now sees its fictitious card), so the guard lives here.
        $this->assertSame(0, \App\Models\Proposal::query()->count());
        $this->assertSame(0, \App\Models\FundingProposal::query()->count());
    }

    public function test_the_rgpd_stage_lists_the_fictitious_process_the_counter_counts(): void
    {
        $this->sendFromCcUpload();
        $this->flushHeaders();

        $this->get(route('process.stage', ['stage' => 'RGPD enviado']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ProcessManagement/Stage')
                ->where('proposals.0.clientName', 'Rita Fictícia')
                ->where('proposals.0.stage', 'RGPD enviado')
                ->where('proposals.0.is_mock', true));

        // …and it is no longer counted under «Novo», where nobody looked.
        $this->get(route('process.stage', ['stage' => 'Novo']))
            ->assertInertia(fn (Assert $page) => $page->where('proposals', []));
    }

    public function test_a_consultant_send_lands_on_the_stage_of_the_new_process_without_the_expired_session_message(): void
    {
        DB::table('proposal_statuses')->insert(['name' => 'Novo', 'slug' => 'funding-new', 'business_sector_id' => 2]);
        $this->trainee->syncRoles(['Consultant']);

        $response = $this->sendFromCcUpload();
        $this->flushHeaders();

        $proposal = \App\Models\Proposal::query()->latest('id')->firstOrFail();
        $response->assertRedirect(route('process.stage', ['stage' => $proposal->stage]));
        $response->assertSessionHas('success', 'Proposta de financiamento emitida com sucesso!');
        $response->assertSessionMissing('error');
    }

    public function test_a_plain_form_post_still_goes_back_to_the_start(): void
    {
        $this->actingAs($this->trainee)->withSession(['proposal' => [
            'steps' => [
                'proposal.business-sector' => ['business_sector' => 2],
                'proposal.first-holder' => ['name' => 'Rita Fictícia', 'birth_date' => '1980-01-01', 'email' => 'rita@example.invalid', 'phone_number' => '910000001'],
                'proposal.funding-details' => ['requested_capital' => 1000, 'financing_type' => 'habitacao'],
            ],
            'current_route' => 'proposal.funding-cc-upload',
        ]]);

        $this->post(route('proposal.funding-emit-post'))->assertRedirect(route('proposal.business-sector'));
    }
}
