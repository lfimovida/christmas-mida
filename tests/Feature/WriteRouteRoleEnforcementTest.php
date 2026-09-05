<?php

namespace Tests\Feature;

use App\Models\BankContact;
use App\Models\BankFine;
use App\Models\BusinessSector;
use App\Models\Commission;
use App\Models\CommissionStatus;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * LF-100159 — o lado do comportamento.
 *
 * WriteRouteAuthorizationTest garante que cada rota que escreve DECLARA a sua
 * autorização. Este garante que a declaração serve para alguma coisa: para cada
 * grupo de rotas em que o middleware foi subido para a rota, um cargo errado é
 * recusado e o cargo certo não é.
 *
 * Sem o par, o primeiro teste seria satisfeito por um middleware que deixa
 * passar toda a gente.
 *
 * Nota sobre a forma da recusa: RoleMiddleware devolve 403 quando o pedido
 * espera JSON (ou é `api/*`) e, caso contrário, redireciona para a homepage com
 * uma mensagem de erro. As duas são recusas; assertDenied() aceita as duas de
 * propósito, porque o que está a ser testado é o acesso, não o formato.
 */
class WriteRouteRoleEnforcementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
        Storage::fake('private');
        Storage::fake('public');
    }

    // ——— Definições gerais (role:CEO|SuperAdmin) ———

    public function test_general_settings_write_is_denied_to_the_wrong_role(): void
    {
        $this->assertDenied(
            $this->actingAs($this->userWithRole('Consultant'))
                ->put('/admin/definicoes-gerais', ['dashboards_available' => true])
        );
    }

    public function test_general_settings_write_is_not_denied_to_the_ceo(): void
    {
        $this->assertNotDenied(
            $this->actingAs($this->userWithRole('CEO'))
                ->put('/admin/definicoes-gerais', ['dashboards_available' => true])
        );
    }

    // ——— Definições de comissões (role:CEO|SuperAdmin|FinancialDirector) ———

    public function test_commission_settings_write_is_denied_to_the_wrong_role(): void
    {
        $this->assertDenied(
            $this->actingAs($this->userWithRole('Consultant'))
                ->post('/admin/definicoes-comissoes', [])
        );
    }

    public function test_commission_settings_write_is_not_denied_to_the_financial_director(): void
    {
        $this->assertNotDenied(
            $this->actingAs($this->userWithRole('FinancialDirector'))
                ->post('/admin/definicoes-comissoes', [])
        );
    }

    // ——— Conteúdo da homepage (role:CEO|SuperAdmin|MarketingDirector) ———

    public function test_homepage_content_write_is_denied_to_the_wrong_role(): void
    {
        $this->assertDenied(
            $this->actingAs($this->userWithRole('Consultant'))
                ->put('/admin/conteudo-homepage', [])
        );
    }

    public function test_homepage_content_write_is_not_denied_to_the_marketing_director(): void
    {
        $this->assertNotDenied(
            $this->actingAs($this->userWithRole('MarketingDirector'))
                ->put('/admin/conteudo-homepage', [])
        );
    }

    // ——— Comissões: web-api (role:CEO|FinancialDirector) ———

    public function test_commission_month_publish_is_denied_to_the_wrong_role(): void
    {
        $this->actingAs($this->userWithRole('Consultant'))
            ->postJson('/web-api/commission-publish/2026/9')
            ->assertStatus(403);
    }

    public function test_commission_month_publish_is_not_denied_to_the_financial_director(): void
    {
        $this->assertNotDenied(
            $this->actingAs($this->userWithRole('FinancialDirector'))
                ->postJson('/web-api/commission-publish/2026/9')
        );
    }

    // ——— Recibos de comissões (role:CEO|FinancialDirector), api/* → 403 JSON ———

    public function test_marking_a_commission_paid_is_denied_to_the_wrong_role(): void
    {
        $commission = $this->makeCommission($this->userWithRole('Consultant'));

        $this->actingAs($this->userWithRole('TeamDirector'))
            ->post("/api/commissions/{$commission->id}/mark-paid")
            ->assertStatus(403);
    }

    /**
     * O oráculo de existência: antes desta alteração o `findOrFail` corria
     * ANTES da verificação de cargo, por isso um id inexistente devolvia 404 e
     * um existente 403 — e a diferença dizia a quem não podia ver se a comissão
     * existe. Agora as duas respostas são 403.
     */
    public function test_marking_an_unknown_commission_paid_does_not_leak_whether_it_exists(): void
    {
        $existing = $this->makeCommission($this->userWithRole('Consultant'));
        $intruder = $this->userWithRole('TeamDirector');

        $onExisting = $this->actingAs($intruder)->post("/api/commissions/{$existing->id}/mark-paid");
        $onMissing = $this->actingAs($intruder)->post('/api/commissions/999999/mark-paid');

        $onExisting->assertStatus(403);
        $onMissing->assertStatus(403);
    }

    public function test_marking_a_commission_paid_is_not_denied_to_the_financial_director(): void
    {
        $commission = $this->makeCommission($this->userWithRole('Consultant'));

        $this->assertNotDenied(
            $this->actingAs($this->userWithRole('FinancialDirector'))
                ->post("/api/commissions/{$commission->id}/mark-paid")
        );
    }

    // ——— Criar processo de crédito (role: lista da gestão + coordenação) ———

    public function test_creating_a_credit_process_is_denied_to_the_wrong_role(): void
    {
        $this->assertDenied(
            $this->actingAs($this->userWithRole('MarketingDirector'))->post('/processos/criar', [])
        );
    }

    public function test_creating_a_credit_process_is_not_denied_to_a_team_director(): void
    {
        $this->assertNotDenied(
            $this->actingAs($this->userWithRole('TeamDirector'))->post('/processos/criar', [])
        );
    }

    // ——— Apagar processo de crédito (role:CEO|CreditManager) ———

    public function test_deleting_a_credit_process_is_denied_to_a_gestora_de_credito(): void
    {
        $proposal = $this->makeCreditProposal();

        $this->assertDenied(
            $this->actingAs($this->userWithRole('CreditTeamManager'))->delete("/processos/{$proposal->id}")
        );
    }

    public function test_deleting_a_credit_process_is_not_denied_to_the_credit_manager(): void
    {
        $proposal = $this->makeCreditProposal();

        $this->assertNotDenied(
            $this->actingAs($this->userWithRole('CreditManager'))->delete("/processos/{$proposal->id}")
        );
    }

    // ——— Organograma (role: EDIT_ROLES) ———

    public function test_reassigning_a_supervisor_is_denied_to_the_wrong_role(): void
    {
        $target = $this->userWithRole('Consultant');

        $this->assertDenied(
            $this->actingAs($this->userWithRole('TeamDirector'))
                ->patch("/organograma/{$target->id}/supervisor", ['supervisor_id' => null])
        );
    }

    public function test_reassigning_a_supervisor_is_not_denied_to_the_ceo(): void
    {
        $target = $this->userWithRole('Consultant');

        $this->assertNotDenied(
            $this->actingAs($this->userWithRole('CEO'))
                ->patch("/organograma/{$target->id}/supervisor", ['supervisor_id' => null])
        );
    }

    // ——— Simulador de lembretes (LF-100159: não tinha portão nenhum) ———

    public function test_the_reminder_simulator_is_denied_to_a_consultant(): void
    {
        $proposal = $this->makeCreditProposal();

        $this->assertDenied(
            $this->actingAs($this->userWithRole('Consultant'))
                ->postJson("/processos/{$proposal->id}/dev/simulate-reminder-day", [
                    'window' => 'rgpd',
                    'day' => 10,
                ])
        );
    }

    public function test_the_reminder_simulator_is_denied_to_a_gestora_de_credito_from_another_process(): void
    {
        $ownerGc = $this->userWithRole('CreditTeamManager');
        $otherGc = $this->userWithRole('CreditTeamManager');
        $proposal = $this->makeCreditProposal($ownerGc);

        $this->actingAs($otherGc)
            ->postJson("/processos/{$proposal->id}/dev/simulate-reminder-day", [
                'window' => 'rgpd',
                'day' => 10,
            ])
            ->assertStatus(403);
    }

    public function test_the_reminder_simulator_is_not_denied_to_the_gestora_who_owns_the_process(): void
    {
        $ownerGc = $this->userWithRole('CreditTeamManager');
        $proposal = $this->makeCreditProposal($ownerGc);

        $this->assertNotDenied(
            $this->actingAs($ownerGc)
                ->postJson("/processos/{$proposal->id}/dev/simulate-reminder-day", [
                    'window' => 'rgpd',
                    'day' => 10,
                ])
        );
    }

    // ——— assignFineBank: o âmbito por processo que faltava ———

    public function test_assigning_a_fine_bank_is_denied_to_a_gestora_from_another_process(): void
    {
        $ownerGc = $this->userWithRole('CreditTeamManager');
        $otherGc = $this->userWithRole('CreditTeamManager');
        $proposal = $this->makeCreditProposal($ownerGc);
        $fine = $this->makeFine($proposal);
        $bank = $this->makeBankContact();

        $this->actingAs($otherGc)
            ->patchJson("/processos/{$proposal->id}/fines/{$fine->id}/banco", [
                'bank_contact_id' => $bank->id,
            ])
            ->assertStatus(403);

        $this->assertNull($fine->fresh()->bank_contact_id);
    }

    public function test_assigning_a_fine_bank_is_not_denied_to_the_gestora_who_owns_the_process(): void
    {
        $ownerGc = $this->userWithRole('CreditTeamManager');
        $proposal = $this->makeCreditProposal($ownerGc);
        $fine = $this->makeFine($proposal);
        $bank = $this->makeBankContact();

        $this->assertNotDenied(
            $this->actingAs($ownerGc)
                ->patchJson("/processos/{$proposal->id}/fines/{$fine->id}/banco", [
                    'bank_contact_id' => $bank->id,
                ])
        );

        $this->assertSame($bank->id, $fine->fresh()->bank_contact_id);
    }

    public function test_assigning_a_fine_bank_is_not_denied_to_the_credit_manager(): void
    {
        $proposal = $this->makeCreditProposal($this->userWithRole('CreditTeamManager'));
        $fine = $this->makeFine($proposal);
        $bank = $this->makeBankContact();

        $this->assertNotDenied(
            $this->actingAs($this->userWithRole('CreditManager'))
                ->patchJson("/processos/{$proposal->id}/fines/{$fine->id}/banco", [
                    'bank_contact_id' => $bank->id,
                ])
        );
    }

    // ——— helpers ———

    /**
     * Recusa, seja qual for a forma: 403 quando o pedido espera JSON, ou o
     * redirecionamento para a homepage que RoleMiddleware faz nos pedidos web.
     */
    private function assertDenied(TestResponse $response): void
    {
        if ($response->status() === 403) {
            $this->assertTrue(true);

            return;
        }

        $this->assertTrue(
            $response->isRedirect(route('homepage')),
            'Esperava uma recusa (403 ou redirecionamento para a homepage), recebi ' . $response->status() . '.'
        );
    }

    /**
     * O oposto: qualquer resposta serve EXCETO uma recusa. Uma validação
     * falhada (302 de volta, ou 422) conta como "passou o portão", que é o que
     * este par de testes está a medir.
     */
    private function assertNotDenied(TestResponse $response): void
    {
        $this->assertNotSame(403, $response->status(), 'O cargo certo foi recusado com 403.');

        if ($response->isRedirect()) {
            $this->assertNotSame(
                route('homepage'),
                $response->headers->get('Location'),
                'O cargo certo foi redirecionado para a homepage pelo RoleMiddleware.'
            );
        }
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create([
            'is_interno' => true,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function makeCreditProposal(?User $gc = null): Proposal
    {
        $status = ProposalStatus::where('business_sector_id', 2)->orderBy('id')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug' => 'funding-pending-validation',
                'name' => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => $this->userWithRole('Consultant')->id,
            'credit_manager_id' => $gc?->id,
            'stage' => 'Documentos em validação',
            'priority' => 'media',
        ]);
    }

    private function makeFine(Proposal $proposal): BankFine
    {
        $path = 'fines/' . $proposal->id . '/' . uniqid() . '.pdf';
        Storage::disk('private')->put($path, '%PDF-1.4 teste');

        return BankFine::create([
            'proposal_id' => $proposal->id,
            'bank_name' => 'Banco de teste',
            'path' => $path,
        ]);
    }

    private function makeBankContact(): BankContact
    {
        return BankContact::create([
            'bank_name' => 'Banco Alfa',
            'email' => 'alfa@banco.test',
        ]);
    }

    private function makeCommission(User $owner): Commission
    {
        $status = CommissionStatus::where('slug', 'pending-payment')->first();
        if (!$status) {
            $status = new CommissionStatus();
            $status->forceFill(['slug' => 'pending-payment', 'name' => 'Pendente de Pagamento'])->save();
        }

        return Commission::create([
            'user_id' => $owner->id,
            'commission_status_id' => $status->id,
            'month' => 9,
            'year' => 2026,
            'gross_commission' => 100,
            'net_amount' => 100,
        ]);
    }
}
