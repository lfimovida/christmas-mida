<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Notifications\FundingApprovedClientNotification;
use App\Services\Mida\MidaToolRegistry;
use Database\Seeders\ProposalStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100462 — decisão do André (03/10, opção A): as etapas do banco
 * («Simulação banco», «Simulação de Bancos Enviada», «Crédito Aprovado»,
 * «Escrituras Agendada») só se põem à mão pela gestão de crédito: CEO,
 * Super Gestor(a) (CreditManager) e Gestor(a) de Crédito (CreditTeamManager).
 *
 * Medido em main eaeb627d7 (e antes em 11241cb6c, campanha creditqa): o
 * TeamDirector, o JDD e os quatro Coordenadores recebiam 200 nas quatro, e
 * «Crédito Aprovado» enviava ao cliente «Boas notícias: o teu crédito foi
 * aprovado». Esta classe é a matriz cargo × etapa nas DUAS rotas de escrita
 * (kanban: /stage, detalhe: /stage-detail) e na ferramenta da Mida, que passa
 * por updateStage.
 *
 * O email é verificado no TRANSPORTE (MAIL_MAILER=array) e não com
 * Notification::fake(): «nenhum email saiu» tem de apanhar também um
 * Mail::raw() que contorne o serviço (ver FundingApprovedClientEmailTest).
 */
class CreditBankStagesRoleGuardTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_EMAIL = 'cliente.lf100462@example.invalid';

    private const BANK_STAGES = [
        'Simulação banco',
        'Simulação de Bancos Enviada',
        'Crédito Aprovado',
        'Escrituras Agendada',
    ];

    private const REFUSED_ROLES = [
        'TeamDirector',
        'JuniorDistrictDirector',
        'Coordinator',
        'NationalCoordinator',
        'NorthCoordinator',
        'SouthCoordinator',
    ];

    private const ALLOWED_ROLES = ['CEO', 'CreditManager', 'CreditTeamManager'];

    private const ROUTES = ['process.update-stage', 'process.update-stage-detail'];

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([...self::REFUSED_ROLES, ...self::ALLOWED_ROLES, 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        // Ids fixos: o controlador escreve business_sector_id = 2 e o
        // ProposalStatusSeeder resolve o setor pelo nome (ver MidaToolScopingTest).
        \App\Models\BusinessSector::insert([
            ['id' => 1, 'name' => 'Seguros', 'slug' => 'insurances'],
            ['id' => 2, 'name' => 'Financiamentos', 'slug' => 'fundings'],
        ]);
        $this->seed(ProposalStatusSeeder::class);

        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'funding_approved_client'],
            ['name' => 'Crédito Aprovado (Cliente)', 'description' => 'teste', 'category' => 'financing', 'is_active' => true]
        );
        EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled' => true, 'recipient_type' => 'user_related', 'recipient_roles' => [],
                'recipient_emails' => [], 'user_related_field' => 'form_email',
                'include_supervisor' => false, 'include_assigned' => false,
            ]
        );
    }

    private function user(string $role, array $attrs = []): User
    {
        $u = User::factory()->create(array_merge(['is_interno' => true], $attrs));
        $u->assignRole($role);

        return $u;
    }

    /**
     * Um processo que o $actor pode editar: o consultor que o criou está na
     * equipa dele (supervisor_id), e a Gestor(a) de Crédito é o próprio actor
     * quando é CreditTeamManager — exatamente o caso medido no creditqa.
     */
    private function processFor(User $actor, string $stage = 'Banco Selecionado'): Proposal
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
            'number' => 'LF100462.' . Str::random(5),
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

    /** @return list<string> subjects of every message addressed to the client */
    private function clientMailSubjects(): array
    {
        $subjects = [];
        foreach ($this->transport()->messages() as $sent) {
            $email = $sent->getOriginalMessage();
            foreach ($email->getTo() as $to) {
                if ($to->getAddress() === self::CLIENT_EMAIL) {
                    $subjects[] = (string) $email->getSubject();
                }
            }
        }

        return $subjects;
    }

    public function test_the_network_roles_get_403_and_nothing_moves_or_is_sent(): void
    {
        foreach (self::REFUSED_ROLES as $role) {
            $actor = $this->user($role);
            foreach (self::ROUTES as $route) {
                foreach (self::BANK_STAGES as $stage) {
                    $proposal = $this->processFor($actor);
                    $this->transport()->flush();

                    $res = $this->actingAs($actor)->patchJson(route($route, ['id' => $proposal->id]), ['stage' => $stage]);

                    $where = "{$role} → {$stage} via {$route}";
                    $res->assertStatus(403);
                    $this->assertStringContainsString(
                        'Apenas o CEO, a Super Gestor(a) de Crédito e a Gestor(a) de Crédito',
                        (string) $res->json('message'),
                        "{$where}: a recusa tem de chegar em pt-PT, não a frase genérica"
                    );
                    $this->assertSame('Banco Selecionado', $proposal->fresh()->stage, "{$where}: a etapa mudou");
                    $this->assertSame([], $this->clientMailSubjects(), "{$where}: saiu email ao cliente");
                    $this->assertCount(0, $this->transport()->messages(), "{$where}: saiu algum email");
                }
            }
        }
    }

    public function test_the_credit_roles_still_set_every_bank_stage_and_the_client_is_told_on_approval(): void
    {
        foreach (self::ALLOWED_ROLES as $role) {
            $actor = $this->user($role);
            foreach (self::ROUTES as $route) {
                foreach (self::BANK_STAGES as $stage) {
                    $proposal = $this->processFor($actor);
                    Notification::fake();

                    $res = $this->actingAs($actor)->patchJson(route($route, ['id' => $proposal->id]), ['stage' => $stage]);

                    $where = "{$role} → {$stage} via {$route}";
                    $this->assertLessThan(400, $res->getStatusCode(), "{$where}: recusado ({$res->getStatusCode()})");
                    $this->assertSame($stage, $proposal->fresh()->stage, "{$where}: a etapa não mudou");

                    if ($stage === 'Crédito Aprovado') {
                        Notification::assertSentOnDemand(
                            FundingApprovedClientNotification::class,
                            fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === self::CLIENT_EMAIL
                        );
                    } else {
                        Notification::assertNotSentTo(
                            Notification::route('mail', self::CLIENT_EMAIL),
                            FundingApprovedClientNotification::class
                        );
                    }
                }
            }
        }
    }

    /** Âncora: o guard é das etapas do banco, não do PATCH inteiro. */
    public function test_the_network_roles_keep_the_stages_that_are_not_the_banks(): void
    {
        $actor = $this->user('TeamDirector');
        $proposal = $this->processFor($actor);

        $this->actingAs($actor)
            ->patchJson(route('process.update-stage', ['id' => $proposal->id]), ['stage' => 'Novo'])
            ->assertSuccessful();

        $this->assertSame('Novo', $proposal->fresh()->stage);
    }

    /** Re-gravar a etapa que o processo já tem não muda nada nem envia nada (LF-100416). */
    public function test_resaving_the_current_bank_stage_is_not_refused(): void
    {
        $actor = $this->user('Coordinator');
        $proposal = $this->processFor($actor, 'Crédito Aprovado');
        $this->transport()->flush();

        // A rota do detalhe responde com redirect (302) e a do kanban com JSON.
        $res = $this->actingAs($actor)
            ->patchJson(route('process.update-stage-detail', ['id' => $proposal->id]), ['stage' => 'Crédito Aprovado']);
        $this->assertLessThan(400, $res->getStatusCode());

        $this->assertSame('Crédito Aprovado', $proposal->fresh()->stage);
        $this->assertSame([], $this->clientMailSubjects());
    }

    /** A Mida passa por updateStage: a mesma recusa, a mesma ausência de email. */
    public function test_mida_cannot_approve_the_credit_for_a_network_role(): void
    {
        $actor = $this->user('TeamDirector');
        $proposal = $this->processFor($actor);
        $this->actingAs($actor);
        $this->transport()->flush();

        $result = app(MidaToolRegistry::class)->execute(
            'update_process_stage',
            ['process_id' => $proposal->id, 'stage' => 'Crédito Aprovado', 'dry_run' => false],
            $actor
        );

        $this->assertFalse($result['ok'], 'a Mida conseguiu: ' . $result['content']);
        $this->assertStringContainsString('Apenas o CEO', $result['content']);
        $this->assertSame('Banco Selecionado', $proposal->fresh()->stage);
        $this->assertSame([], $this->clientMailSubjects());
    }

    /** A página de detalhe diz ao cartão de etapa o que o servidor aceita. */
    public function test_the_detail_page_tells_the_stage_card_who_may_set_bank_stages(): void
    {
        foreach (['TeamDirector' => false, 'NorthCoordinator' => false, 'CEO' => true, 'CreditManager' => true, 'CreditTeamManager' => true] as $role => $expected) {
            $actor = $this->user($role);
            $proposal = $this->processFor($actor);

            $this->actingAs($actor)
                ->get(route('process.detail', ['processId' => $proposal->id]))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('permissions.canSetBankStages', $expected)
                    ->where('permissions.canSetFinalStage', $expected)
                    ->etc());
        }
    }
}
