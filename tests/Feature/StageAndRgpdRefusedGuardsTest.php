<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\ProcessNote;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\ProposalStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100479: «Banco Selecionado» é automática — só o BankChoiceController a
 * escreve (a escolha do cliente continua coberta por BankChoiceTest). À mão
 * ficava a etapa com selected_bank_name a null. Os processos legados
 * (rgpd_consent_flow_exempt) mantêm a exceção, como nas etapas de documentos.
 *
 * LF-100472: «Recusado RGPD» recusa notas ao cliente (as internas ficam) e o
 * gestor-banco, com a frase pt-PT em X-Refusal-Reason.
 */
class StageAndRgpdRefusedGuardsTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_EMAIL = 'cliente.lf100479@example.invalid';

    private const ROLES = [
        'CEO', 'CreditManager', 'CreditTeamManager', 'TeamDirector', 'JuniorDistrictDirector',
        'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator', 'Consultant',
    ];

    private const ROUTES = ['process.update-stage', 'process.update-stage-detail'];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::ROLES as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::insert([
            ['id' => 1, 'name' => 'Seguros', 'slug' => 'insurances'],
            ['id' => 2, 'name' => 'Financiamentos', 'slug' => 'fundings'],
        ]);
        $this->seed(ProposalStatusSeeder::class);
    }

    private function user(string $role, array $attrs = []): User
    {
        $u = User::factory()->create(array_merge(['is_interno' => true], $attrs));
        $u->assignRole($role);

        return $u;
    }

    private function processFor(User $actor, string $stage): Proposal
    {
        $role = $actor->getRoleNames()->first();
        $owner = $this->user('Consultant', ['supervisor_id' => $actor->id]);
        $gc = $role === 'CreditTeamManager' ? $actor : $this->user('CreditTeamManager');

        $status = ProposalStatus::where('business_sector_id', 2)->orderBy('id')->firstOrFail();
        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => $owner->id,
            'credit_manager_id' => $gc->id,
            'stage' => $stage,
            'priority' => 'media',
            'number' => 'LF100479.' . Str::random(5),
        ]);
        $details = FundingProposal::create(['proposal_id' => $proposal->id, 'requested_capital' => 100000]);
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name' => 'Cliente Teste',
            'email' => self::CLIENT_EMAIL,
            'phone_number' => '910000000',
            'first_holder' => true,
        ]);
        $holder->save();
        (new ProposalRgpdConsent())->forceFill([
            'proposal_id' => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email' => self::CLIENT_EMAIL,
            'client_name' => 'Cliente Teste',
            'token' => Str::random(48),
            'sent_at' => now()->subDays(2),
            'signed_at' => now()->subDay(),
        ])->save();

        return $proposal->fresh();
    }

    private function transport(): ArrayTransport
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport, 'MAIL_MAILER must be "array" (phpunit.xml)');

        return $transport;
    }

    public function test_banco_selecionado_cannot_be_set_by_hand_by_any_role(): void
    {
        foreach (self::ROLES as $role) {
            $actor = $this->user($role);
            foreach (self::ROUTES as $route) {
                $proposal = $this->processFor($actor, 'Documentos Aprovados');
                $res = $this->actingAs($actor)->patchJson(route($route, ['id' => $proposal->id]), ['stage' => 'Banco Selecionado']);
                $where = "{$role} via {$route}";

                $this->assertContains($res->getStatusCode(), [403, 422], "{$where}: aceite ({$res->getStatusCode()})");
                // Cargos sem acesso a esta rota recebem o 403 genérico (nunca a aceitam);
                // a gestão de crédito chega à regra e recebe a frase da etapa automática.
                if (in_array($role, ['CEO', 'CreditManager', 'CreditTeamManager'], true)) {
                    $res->assertStatus(422);
                    $this->assertStringContainsString('automaticamente quando o cliente confirma o banco', (string) json_encode($res->json('errors'), JSON_UNESCAPED_UNICODE), $where);
                }
                $this->assertSame('Documentos Aprovados', $proposal->fresh()->stage, "{$where}: a etapa mudou");
                $this->assertNull($proposal->fresh()->selected_bank_name);
            }
        }
    }

    public function test_banco_selecionado_by_hand_is_allowed_when_the_client_did_choose(): void
    {
        // (a) escolha gravada com o processo ainda em Documentos Aprovados
        $cm = $this->user('CreditManager');
        $a = $this->processFor($cm, 'Documentos Aprovados');
        $a->forceFill(['selected_bank_name' => 'CGD'])->save();
        $this->actingAs($cm)->patchJson(route('process.update-stage', ['id' => $a->id]), ['stage' => 'Banco Selecionado'])->assertSuccessful();
        $this->assertSame('Banco Selecionado', $a->fresh()->stage);

        // (b) o CEO corrige «Crédito Aprovado» de volta, com o banco definido
        $ceo = $this->user('CEO');
        $b = $this->processFor($ceo, 'Crédito Aprovado');
        $b->forceFill(['selected_bank_name' => 'CGD'])->save();
        $this->actingAs($ceo)->patchJson(route('process.update-stage', ['id' => $b->id]), ['stage' => 'Banco Selecionado'])->assertSuccessful();
        $this->assertSame('Banco Selecionado', $b->fresh()->stage);
    }

    public function test_partner_addressed_note_is_refused_in_recusado_rgpd(): void
    {
        $actor = $this->user('CreditManager');
        $proposal = $this->processFor($actor, 'Recusado RGPD');
        $this->transport()->flush();

        $this->actingAs($actor)->postJson(route('process.add-note', ['id' => $proposal->id]), [
            'note' => 'para o parceiro', 'assigned_to' => 'parceiro', 'delivery_channels' => ['email'],
        ])->assertStatus(403);
        $this->assertSame(0, ProcessNote::where('proposal_id', $proposal->id)->count());
        $this->assertCount(0, $this->transport()->messages());
    }

    public function test_banco_selecionado_by_hand_is_still_allowed_on_a_legacy_process(): void
    {
        $actor = $this->user('CreditManager');
        $proposal = $this->processFor($actor, 'Documentos Aprovados');
        $proposal->forceFill(['rgpd_consent_flow_exempt' => true])->save();

        $this->actingAs($actor)
            ->patchJson(route('process.update-stage', ['id' => $proposal->id]), ['stage' => 'Banco Selecionado'])
            ->assertSuccessful();
        $this->assertSame('Banco Selecionado', $proposal->fresh()->stage);
    }

    public function test_note_and_bank_manager_are_refused_in_recusado_rgpd(): void
    {
        foreach (['CEO', 'CreditManager', 'CreditTeamManager'] as $role) {
            $actor = $this->user($role);
            $proposal = $this->processFor($actor, 'Recusado RGPD');
            $this->transport()->flush();

            $note = $this->actingAs($actor)->postJson(route('process.add-note', ['id' => $proposal->id]), [
                'note' => 'olá', 'assigned_to' => 'cliente', 'delivery_channels' => ['email', 'site'],
            ]);
            $note->assertStatus(403);
            $this->assertStringContainsString('Recusado RGPD', (string) $note->json('message'), "{$role}: nota");
            $this->assertSame(0, ProcessNote::where('proposal_id', $proposal->id)->count(), "{$role}: a nota foi gravada");
            $this->assertCount(0, $this->transport()->messages(), "{$role}: saiu email");

            // Uma nota interna (sem o cliente) continua permitida e não envia nada ao cliente.
            $this->actingAs($actor)->postJson(route('process.add-note', ['id' => $proposal->id]), [
                'note' => 'interna', 'assigned_to' => 'consultor', 'delivery_channels' => ['site'],
            ])->assertSuccessful();
            $this->assertSame(1, ProcessNote::where('proposal_id', $proposal->id)->count(), "{$role}: nota interna");

            $bank = $this->actingAs($actor)->patchJson(route('process.update-bank-manager', ['id' => $proposal->id]), [
                'bank_name' => 'CGD', 'email' => 'gestor@cgd.example',
            ]);
            $bank->assertStatus(403);
            $this->assertStringContainsString('Recusado RGPD', (string) $bank->json('message'), "{$role}: gestor-banco");
            $this->assertDatabaseMissing('proposal_bank_managers', ['proposal_id' => $proposal->id]);
        }
    }

    public function test_note_and_bank_manager_still_work_on_an_open_process(): void
    {
        $actor = $this->user('CreditManager');
        $proposal = $this->processFor($actor, 'Documentos Aprovados');

        $this->actingAs($actor)->postJson(route('process.add-note', ['id' => $proposal->id]), ['note' => 'olá', 'delivery_channels' => ['site']])->assertSuccessful();
        $this->actingAs($actor)->patchJson(route('process.update-bank-manager', ['id' => $proposal->id]), ['bank_name' => 'CGD', 'email' => 'gestor@cgd.example'])->assertRedirect();
        $this->assertSame(1, ProcessNote::where('proposal_id', $proposal->id)->count());
        $this->assertDatabaseHas('proposal_bank_managers', ['proposal_id' => $proposal->id, 'bank_name' => 'CGD']);
    }

    /**
     * LF-100480: as cinco rotas de equipa que ainda gravavam (302, sem email)
     * num «Recusado RGPD». Cada uma: [rota, método, corpo, função que lê o que
     * a escrita teria mudado].
     */
    private function lockedWrites(Proposal $proposal, User $other): array
    {
        return [
            'parceiro-negocio' => ['process.update-business-partner', ['new_partner' => ['name' => 'Parceiro Novo', 'email' => 'parceiro.novo@example.invalid']],
                fn () => \App\Models\BusinessPartner::count() . '|' . $proposal->fresh()->business_partner_id],
            'gestora-credito' => ['process.update-credit-manager', ['credit_manager_id' => $other->id],
                fn () => (string) $proposal->fresh()->credit_manager_id],
            'bancos-responderam' => ['process.mark-banks-responded', ['responded' => true],
                fn () => (string) $proposal->fresh()->banks_responded_at],
            'banco-lembretes' => ['process.bank-reminders-mute', ['bank_name' => 'CGD', 'muted' => true],
                fn () => (string) \App\Models\ProposalBankResponse::where('proposal_id', $proposal->id)->count()],
            'lembrete-diario-bancos' => ['process.banks-daily-reminder', ['time' => '09:30'],
                fn () => (string) $proposal->fresh()->banks_daily_reminder_time],
        ];
    }

    public function test_the_five_staff_routes_are_refused_in_recusado_rgpd(): void
    {
        foreach (['CEO', 'CreditManager'] as $role) {
            $actor = $this->user($role);
            $other = $this->user('CreditTeamManager');
            $proposal = $this->processFor($actor, 'Recusado RGPD');
            $this->transport()->flush();

            foreach ($this->lockedWrites($proposal, $other) as $name => [$route, $body, $state]) {
                $before = $state();
                $res = $this->actingAs($actor)->postJson(route($route, ['id' => $proposal->id]), $body);
                $where = "{$role} {$name}";
                $res->assertStatus(403);
                $this->assertStringContainsString('Recusado RGPD', (string) $res->json('message'), $where);
                $this->assertSame($before, $state(), "{$where}: gravou");
            }
            $this->assertCount(0, $this->transport()->messages(), "{$role}: saiu email");

            // Vistas só-leitura intactas.
            $this->actingAs($actor)->get('/processos/detalhe/' . $proposal->id)->assertSuccessful();
        }
    }

    public function test_the_five_staff_routes_still_write_on_an_open_process(): void
    {
        $actor = $this->user('CEO');
        $other = $this->user('CreditTeamManager');
        $proposal = $this->processFor($actor, 'Documentos Aprovados');

        foreach ($this->lockedWrites($proposal, $other) as $name => [$route, $body, $state]) {
            $before = $state();
            $res = $this->actingAs($actor)->postJson(route($route, ['id' => $proposal->id]), $body);
            $this->assertContains($res->getStatusCode(), [200, 302], "{$name}: recusado num processo aberto");
            $this->assertNotSame($before, $state(), "{$name}: deixou de gravar num processo aberto");
        }
    }

    public function test_the_closed_stage_list_has_one_source(): void
    {
        // As etapas fechadas não mudaram…
        $this->assertSame(['Escriturado', 'Cancelado', 'Descontinuado', 'Recusado RGPD'], Proposal::COMPLETED_STAGES);
        $this->assertSame(Proposal::COMPLETED_STAGES, Proposal::CLOSED_STAGES);
        $this->assertSame(['Recusado RGPD'], Proposal::WRITE_LOCKED_STAGES);
        // …e os três leitores partem da mesma fonte: o que o modelo recusa, a
        // permissão de edição e o envio recusam também.
        $actor = $this->user('CreditManager');
        $locked = $this->processFor($actor, 'Recusado RGPD');
        $this->assertNotNull($locked->rgpdRefusedWriteRefusal());
        $this->assertNotNull($locked->outgoingSendRefusal());
        $canEdit = new \ReflectionMethod(\App\Http\Controllers\ProcessManagementController::class, 'canEditProposal');
        $canEdit->setAccessible(true);
        $this->actingAs($actor);
        $controller = app(\App\Http\Controllers\ProcessManagementController::class);
        $this->assertFalse($canEdit->invoke($controller, $locked, 'edit'));
        $this->assertTrue($canEdit->invoke($controller, $locked, 'add_note'));
        foreach (['Cancelado', 'Escriturado', 'Descontinuado'] as $closed) {
            $p = $this->processFor($actor, $closed);
            $this->assertNull($p->rgpdRefusedWriteRefusal(), "{$closed}: escritas continuam como antes");
            $this->assertNotNull($p->outgoingSendRefusal(), "{$closed}: envios continuam recusados");
        }
    }
}
