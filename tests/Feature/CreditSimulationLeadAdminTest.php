<?php

namespace Tests\Feature;

use App\Models\CreditSimulationLead;
use App\Models\CreditSimulationLeadDeletion;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\User;
use App\Notifications\NewCreditSimulationLeadNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1131 — a leitura das leads do simulador de crédito.
 *
 * A tabela credit_simulation_leads era write-only: sem listagem, exportação ou
 * apagamento, um pedido de acesso/apagamento (RGPD) não era servível e a
 * captação de leads não gerava valor nenhum. Estes testes fixam as três coisas
 * que não podem regredir: QUEM vê, o que SAI no payload, e que apagar deixa
 * rasto.
 */
class CreditSimulationLeadAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function userWithRole(string $roleName): User
    {
        Role::findOrCreate($roleName, 'web');
        $user = User::factory()->create();
        $user->assignRole($roleName);

        return $user;
    }

    private function makeLead(array $overrides = []): CreditSimulationLead
    {
        // created_at não é fillable (e não deve ser) — quando o teste precisa de
        // uma lead antiga, força-se a data depois de criar.
        $createdAt = $overrides['created_at'] ?? null;
        unset($overrides['created_at']);

        $lead = CreditSimulationLead::create(array_merge([
            'name' => 'Maria Exemplo',
            'email' => 'maria@example.com',
            'phone' => '912345678',
            'data_consent' => true,
            'privacy_consent' => true,
            'marketing_consent' => false,
            'loan_amount' => 180000,
            'acquisition_value' => 200000,
            'term_years' => 30,
            'birth_date_1' => '1990-05-10',
            'birth_date_2' => null,
        ], $overrides));

        if ($createdAt) {
            $lead->forceFill(['created_at' => $createdAt])->save();
            $lead->refresh();
        }

        return $lead;
    }

    private function validPublicPayload(array $overrides = []): array
    {
        return array_merge([
            'client_name' => 'João Novo',
            'client_email' => 'joao@example.com',
            'client_phone' => '913333333',
            'data_consent' => true,
            'privacy_consent' => true,
            'marketing_consent' => true,
            'loan_amount' => 150000,
            'acquisition_value' => 175000,
            'term_years' => 25,
            'birth_date_1' => '1988-01-15',
            'birth_date_2' => null,
        ], $overrides);
    }

    // ------------------------------------------------------------- permissões

    /**
     * A lista de papéis vive no CreditLeadsManagementAccess. Estes são os que
     * lá estão hoje — CEO e SuperAdmin.
     */
    public static function allowedRoles(): array
    {
        return [['CEO'], ['SuperAdmin']];
    }

    /**
     * Papéis que HOJE não veem as leads. A Gestora de Crédito e o Diretor de
     * Marketing estão aqui de propósito: enquanto a decisão não for tomada,
     * não veem — e este teste é o que dá por isso se alguém os deixar entrar
     * sem querer.
     */
    public static function deniedRoles(): array
    {
        return [
            ['CreditManager'],
            ['CreditTeamManager'],
            ['MarketingDirector'],
            ['FinancialDirector'],
            ['Consultant'],
            ['AdministrativeCoordinator'],
        ];
    }

    /** @dataProvider allowedRoles */
    public function test_allowed_roles_can_open_the_listing(string $roleName): void
    {
        $this->makeLead();

        $this->actingAs($this->userWithRole($roleName))
            ->get(route('admin.credit-leads.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Admin/CreditLeads/Index'));
    }

    /** @dataProvider deniedRoles */
    public function test_other_roles_cannot_open_the_listing(string $roleName): void
    {
        $this->actingAs($this->userWithRole($roleName))
            ->get(route('admin.credit-leads.index'))
            ->assertRedirect(route('homepage'));
    }

    /** @dataProvider deniedRoles */
    public function test_other_roles_cannot_export_or_delete(string $roleName): void
    {
        $lead = $this->makeLead();
        $user = $this->userWithRole($roleName);

        $this->actingAs($user)
            ->get(route('admin.credit-leads.export'))
            ->assertRedirect(route('homepage'));

        $this->actingAs($user)
            ->get(route('admin.credit-leads.show', $lead->id))
            ->assertRedirect(route('homepage'));

        $this->actingAs($user)
            ->delete(route('admin.credit-leads.destroy', $lead->id))
            ->assertRedirect(route('homepage'));

        $this->assertDatabaseHas('credit_simulation_leads', ['id' => $lead->id]);
    }

    public function test_guests_are_sent_to_the_login_page(): void
    {
        $lead = $this->makeLead();

        $this->get(route('admin.credit-leads.index'))->assertRedirect(route('login'));
        $this->get(route('admin.credit-leads.export'))->assertRedirect(route('login'));
        $this->get(route('admin.credit-leads.show', $lead->id))->assertRedirect(route('login'));
        $this->delete(route('admin.credit-leads.destroy', $lead->id))->assertRedirect(route('login'));
    }

    // -------------------------------------------------------------- listagem

    public function test_the_listing_shows_the_newest_lead_first(): void
    {
        $older = $this->makeLead(['email' => 'antiga@example.com', 'created_at' => now()->subDays(3)]);
        $newer = $this->makeLead(['email' => 'recente@example.com', 'created_at' => now()->subHour()]);

        $this->actingAs($this->userWithRole('CEO'))
            ->get(route('admin.credit-leads.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/CreditLeads/Index')
                ->where('leads.data.0.id', $newer->id)
                ->where('leads.data.1.id', $older->id));
    }

    public function test_the_search_matches_name_email_and_phone(): void
    {
        $ana = $this->makeLead(['name' => 'Ana Silva', 'email' => 'ana@example.com', 'phone' => '911111111']);
        $bruno = $this->makeLead(['name' => 'Bruno Costa', 'email' => 'bruno@outro.pt', 'phone' => '922222222']);
        $ceo = $this->userWithRole('CEO');

        foreach (['Ana', 'ana@example', '911111'] as $term) {
            $this->actingAs($ceo)
                ->get(route('admin.credit-leads.index', ['search' => $term]))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->has('leads.data', 1)
                    ->where('leads.data.0.id', $ana->id)
                    ->where('filters.search', $term));
        }

        $this->actingAs($ceo)
            ->get(route('admin.credit-leads.index', ['search' => 'Bruno']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('leads.data', 1)
                ->where('leads.data.0.id', $bruno->id));

        $this->actingAs($ceo)
            ->get(route('admin.credit-leads.index', ['search' => 'ninguem']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('leads.data', 0));
    }

    public function test_the_detail_page_carries_the_simulation_inputs_and_consents(): void
    {
        $lead = $this->makeLead(['marketing_consent' => true]);

        $this->actingAs($this->userWithRole('CEO'))
            ->get(route('admin.credit-leads.show', $lead->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/CreditLeads/Show')
                ->where('lead.name', 'Maria Exemplo')
                ->where('lead.loan_amount', fn ($value) => (float) $value === 180000.0)
                ->where('lead.term_years', 30)
                ->where('lead.birth_date_1', '1990-05-10')
                ->where('lead.data_consent', true)
                ->where('lead.privacy_consent', true)
                ->where('lead.marketing_consent', true));
    }

    /**
     * LF-1130 — nada de colunas a mais no payload. O conjunto de chaves é
     * EXATO de propósito: se um dia se acrescentar ip_address, user_agent ou
     * outra coluna técnica à tabela, este teste falha antes de ela sair para
     * um ecrã ou um CSV.
     */
    public function test_the_payload_carries_no_extra_columns(): void
    {
        $lead = $this->makeLead();

        $expected = [
            'id', 'name', 'email', 'phone',
            'data_consent', 'privacy_consent', 'marketing_consent',
            'loan_amount', 'acquisition_value', 'term_years',
            'birth_date_1', 'birth_date_2',
            'created_at', 'updated_at',
        ];

        sort($expected);
        $actual = array_keys($lead->toAdminPayload());
        sort($actual);

        $this->assertSame($expected, $actual);
    }

    // ------------------------------------------------------------- exportação

    public function test_the_export_returns_a_csv_with_the_expected_columns(): void
    {
        $this->makeLead(['name' => 'Ana Silva', 'email' => 'ana@example.com', 'phone' => '911111111']);

        $response = $this->actingAs($this->userWithRole('CEO'))
            ->get(route('admin.credit-leads.export'));

        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));

        $csv = $response->streamedContent();
        // BOM para o Excel em PT abrir o ficheiro em UTF-8.
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);

        $lines = explode("\n", trim(substr($csv, 3)));
        $header = str_getcsv($lines[0], ';');

        $this->assertSame([
            'ID',
            'Data de Submissão',
            'Nome',
            'Email',
            'Telefone',
            'Montante do Crédito (€)',
            'Valor de Aquisição (€)',
            'Prazo (anos)',
            'Data de Nascimento 1.º Titular',
            'Data de Nascimento 2.º Titular',
            'Consentimento de Dados',
            'Política de Privacidade',
            'Marketing',
        ], $header);

        $row = str_getcsv($lines[1], ';');
        $this->assertSame('Ana Silva', $row[2]);
        $this->assertSame('ana@example.com', $row[3]);
        $this->assertSame('911111111', $row[4]);
        $this->assertSame('180000,00', $row[5]);
        $this->assertSame('30', $row[7]);
        $this->assertSame('Não', $row[12]);
    }

    public function test_the_export_respects_the_search(): void
    {
        $this->makeLead(['name' => 'Ana Silva', 'email' => 'ana@example.com']);
        $this->makeLead(['name' => 'Bruno Costa', 'email' => 'bruno@example.com']);

        $csv = $this->actingAs($this->userWithRole('CEO'))
            ->get(route('admin.credit-leads.export', ['search' => 'Bruno']))
            ->streamedContent();

        $this->assertStringContainsString('Bruno Costa', $csv);
        $this->assertStringNotContainsString('Ana Silva', $csv);
    }

    // ------------------------------------------------------------ apagamento

    public function test_deleting_a_lead_removes_the_row_and_writes_the_audit_line(): void
    {
        $lead = $this->makeLead(['created_at' => now()->subDay()]);
        $ceo = $this->userWithRole('CEO');

        $this->actingAs($ceo)
            ->delete(route('admin.credit-leads.destroy', $lead->id), ['reason' => 'Pedido de apagamento RGPD'])
            ->assertRedirect(route('admin.credit-leads.index'));

        $this->assertDatabaseMissing('credit_simulation_leads', ['id' => $lead->id]);

        $audit = CreditSimulationLeadDeletion::where('lead_id', $lead->id)->firstOrFail();
        $this->assertSame($ceo->id, $audit->deleted_by);
        $this->assertSame($ceo->name, $audit->deleted_by_name);
        $this->assertSame('Pedido de apagamento RGPD', $audit->reason);
        $this->assertNotNull($audit->created_at);
        $this->assertNotNull($audit->lead_created_at);
    }

    /**
     * Um "registo de apagamento" que reescrevesse o email em claro noutra
     * tabela seria um apagamento a fingir.
     */
    public function test_the_audit_line_does_not_keep_the_personal_data(): void
    {
        $lead = $this->makeLead(['email' => 'maria@example.com', 'name' => 'Maria Exemplo', 'phone' => '912345678']);

        $this->actingAs($this->userWithRole('CEO'))
            ->delete(route('admin.credit-leads.destroy', $lead->id));

        $audit = CreditSimulationLeadDeletion::where('lead_id', $lead->id)->firstOrFail();
        $this->assertSame('m***a@example.com', $audit->lead_email_masked);

        $stored = json_encode($audit->getAttributes(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('maria@example.com', $stored);
        $this->assertStringNotContainsString('Maria Exemplo', $stored);
        $this->assertStringNotContainsString('912345678', $stored);
    }

    // ------------------------------------------------------------------ email

    public function test_a_new_public_lead_notifies_the_configured_recipients(): void
    {
        Notification::fake();
        // Destinatários por defeito da key new_credit_simulation_lead.
        $ceo = $this->userWithRole('CEO');
        $gc = $this->userWithRole('CreditManager');
        $consultant = $this->userWithRole('Consultant');

        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload())
            ->assertRedirect(route('credit-simulator.public.results'));

        Notification::assertSentTo($ceo, NewCreditSimulationLeadNotification::class);
        Notification::assertSentTo($gc, NewCreditSimulationLeadNotification::class);
        Notification::assertNotSentTo($consultant, NewCreditSimulationLeadNotification::class);
    }

    /**
     * Regra da casa: nenhum email escapa às Definições de Email. Com o tipo
     * desligado no painel, não sai nada.
     */
    public function test_no_email_goes_out_when_the_setting_is_disabled(): void
    {
        Notification::fake();
        $this->userWithRole('CEO');
        $this->userWithRole('CreditManager');

        $type = EmailNotificationType::where('key', 'new_credit_simulation_lead')->firstOrFail();
        EmailNotificationSetting::where('email_notification_type_id', $type->id)
            ->update(['is_enabled' => false]);

        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload())
            ->assertRedirect(route('credit-simulator.public.results'));

        Notification::assertNothingSent();
        // A lead continua a ser guardada: o email é best effort, a captura não.
        $this->assertDatabaseHas('credit_simulation_leads', ['email' => 'joao@example.com']);
    }

    /**
     * Dentro da janela de dedupe é a MESMA pessoa a corrigir a simulação —
     * um email por cada carregar do botão treinava a equipa a ignorá-los.
     */
    public function test_an_updated_lead_within_the_dedupe_window_does_not_notify_again(): void
    {
        Notification::fake();
        $ceo = $this->userWithRole('CEO');
        $this->userWithRole('CreditManager');

        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload());
        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload(['term_years' => 30]));

        $this->assertSame(1, CreditSimulationLead::count());
        Notification::assertSentToTimes($ceo, NewCreditSimulationLeadNotification::class, 1);
    }

    // -------------------------------------------------------- retenção (hook)

    /**
     * LF-100135 — o gancho de retenção existe mas está desligado: sem prazo
     * configurado, o scope não devolve NADA, para que nenhuma rotina construída
     * sobre ele possa apagar leads por engano.
     */
    public function test_the_retention_scope_is_inert_until_a_policy_is_configured(): void
    {
        $this->makeLead(['created_at' => now()->subYears(5)]);

        config(['credit_simulator.lead_retention_months' => null]);
        $this->assertSame(0, CreditSimulationLead::retentionDue()->count());

        config(['credit_simulator.lead_retention_months' => 24]);
        $this->assertSame(1, CreditSimulationLead::retentionDue()->count());

        $this->makeLead(['email' => 'nova@example.com', 'created_at' => now()->subMonth()]);
        $this->assertSame(1, CreditSimulationLead::retentionDue()->count());
    }
}
