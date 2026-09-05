<?php

namespace Tests\Feature;

use App\Models\CreditSimulationLead;
use App\Models\CreditSimulationLeadAssignment;
use App\Models\CreditSimulationLeadDeletion;
use App\Models\CreditSimulatorSetting;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\MarketingConsent;
use App\Models\User;
use App\Notifications\CreditSimulationLeadAssignedNotification;
use App\Notifications\NewCreditSimulationLeadNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

        // Opção A (01/09) — the public simulator now ships switched OFF, and
        // publicStore() short-circuits to /simular-credito before writing
        // anything. Every test here that goes through the public form needs the
        // switch on, or it asserts against a submission that never happened:
        // the end-to-end CSV formula-injection test was passing vacuously.
        // Same line as CreditSimulatorMarketingConsentTest::setUp, and it lives
        // inside the test transaction, so it is rolled back with everything else.
        CreditSimulatorSetting::updateOrCreate(
            ['key' => 'simulador_publico_ativo'],
            ['value' => true]
        );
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

    /**
     * LF-100171 — o fluxo público em dois passos: a simulação (só inputs, sem
     * lead) e o passo opcional de contacto, que é o que grava a lead. O payload
     * leva as duas metades; cada rota valida a sua e ignora a outra. Devolve a
     * resposta do passo de contacto, que é onde a lead (e o consentimento)
     * nascem.
     */
    private function submitPublic(array $payload)
    {
        $this->post(route('credit-simulator.public.store'), $payload);

        return $this->post(route('credit-simulator.public.contact'), $payload + ['request_call' => true]);
    }

    // ------------------------------------------------------------- permissões

    /**
     * Acesso TOTAL — a lista vive no CreditLeadsManagementAccess::ALLOWED_ROLES.
     * Decisão do Francisco (29/08): junta-se ao CEO e ao SuperAdmin a Super
     * Gestor(a) de Crédito, que é `CreditManager` (ver RolesSeeder: "Super
     * Gestor(a) de Crédito"), e NÃO `CreditTeamManager`, que é a Gestor(a) de
     * Crédito e continua a depender de lhe atribuírem a lead.
     */
    public static function allowedRoles(): array
    {
        return [['CEO'], ['SuperAdmin'], ['CreditManager']];
    }

    /**
     * Papéis SEM acesso por papel. Sem uma lead atribuída não veem nada — nem
     * a Gestora de Crédito (CreditTeamManager) nem o consultor. É este teste
     * que dá por isso se alguém os deixar entrar sem querer, e é a razão de o
     * caminho do atribuído ser um scope e não mais um nome na lista.
     */
    public static function deniedRoles(): array
    {
        return [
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
            // Não é uma coluna da tabela: é o estado do registo canónico de
            // marketing (#209), acrescentado de propósito porque a flag acima
            // congela a submissão e não acompanha nem a confirmação por email
            // nem a retirada. Não é dado novo sobre a pessoa — é a leitura
            // correta de um consentimento que ela já deu ou já retirou.
            'marketing_state',
            // LF-100171 — o que a pessoa pediu no passo de contacto (receber a
            // simulação por email / contacto de um gestor). É a razão de a
            // lead existir, não é dado técnico.
            'request_email', 'request_call',
            'loan_amount', 'acquisition_value', 'term_years',
            'birth_date_1', 'birth_date_2',
            'assigned_user_id', 'assigned_user_name', 'assigned_by_name', 'assigned_at',
            'created_at', 'updated_at',
        ];

        sort($expected);
        $actual = array_keys($lead->toAdminPayload());
        sort($actual);

        $this->assertSame($expected, $actual);
    }

    /**
     * O estado de marketing vem do registo canónico, não da caixa carregada.
     *
     * Desde o duplo opt-in (#209) a permissão exige `confirmed_at` e ausência
     * de `withdrawn_at`. Antes disto o ecrã e o CSV liam a flag da lead, que
     * congela a submissão: diziam "Sim" a quem nunca respondeu ao email de
     * confirmação e continuavam a dizer "Sim" depois de a pessoa se descartar
     * pelo link de cancelamento, que nunca toca nessa flag. E a exportação é
     * precisamente a lista de onde alguém prepararia um envio.
     */
    public function test_the_marketing_state_comes_from_the_canonical_register(): void
    {
        $lead = $this->makeLead(['email' => 'maria@example.com', 'marketing_consent' => true]);

        $consent = MarketingConsent::create([
            'email' => 'maria@example.com',
            'source' => 'simulator',
            'consented' => true,
            'consented_at' => now(),
            'consent_text' => MarketingConsent::CONSENT_TEXT,
        ]);

        // Carregou na caixa, mas o duplo opt-in ainda não fechou.
        $this->assertSame('pending', $lead->fresh()->marketingState());

        $consent->forceFill(['confirmed_at' => now()])->save();
        $this->assertSame('confirmed', $lead->fresh()->marketingState());

        $consent->forceFill(['withdrawn_at' => now()])->save();
        $this->assertSame(
            'withdrawn',
            $lead->fresh()->marketingState(),
            'uma retirada não mexe na flag da lead — é por isso que o estado não pode vir dela'
        );
    }

    /**
     * Sem linha no registo — uma lead anterior ao #209 — a flag da lead é a
     * única prova, e uma recusa continua a ser uma recusa.
     */
    public function test_without_a_canonical_row_the_lead_flag_is_the_only_evidence(): void
    {
        $this->assertSame(
            'declined',
            $this->makeLead(['email' => 'a@example.com', 'marketing_consent' => false])->marketingState()
        );

        $this->assertSame(
            'pending',
            $this->makeLead(['email' => 'b@example.com', 'marketing_consent' => true])->marketingState(),
            'sem registo não há confirmação nem forma de cancelar: nunca pode valer como permissão'
        );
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
            'Pedido',
        ], $header);

        $row = str_getcsv($lines[1], ';');
        $this->assertSame('Ana Silva', $row[2]);
        $this->assertSame('ana@example.com', $row[3]);
        $this->assertSame('911111111', $row[4]);
        $this->assertSame('180000,00', $row[5]);
        $this->assertSame('30', $row[7]);
        $this->assertSame('Não', $row[12]);
        // Lead anterior ao #267 (sem pedido): coluna vazia, não "—" nem null.
        $this->assertSame('', $row[13]);
    }

    /**
     * LF-100171 (revisão #267) — o que a pessoa pediu tem de sair no CSV: é
     * daí que a GC trabalha a lista de quem está à espera de uma chamada.
     */
    public function test_the_export_says_what_each_lead_asked_for(): void
    {
        $this->makeLead(['email' => 'a@example.com', 'phone' => '911111111', 'request_call' => true, 'request_email' => false]);
        $this->makeLead(['email' => 'b@example.com', 'phone' => '922222222', 'request_call' => false, 'request_email' => true]);
        $this->makeLead(['email' => 'c@example.com', 'phone' => '933333333', 'request_call' => true, 'request_email' => true]);

        $csv = $this->actingAs($this->userWithRole('CEO'))
            ->get(route('admin.credit-leads.export'))
            ->streamedContent();

        $rows = collect(explode("\n", trim(substr($csv, 3))))
            ->skip(1)
            ->map(fn ($line) => str_getcsv($line, ';'))
            ->keyBy(fn ($row) => $row[3]);

        $this->assertSame('Chamada', $rows['a@example.com'][13]);
        $this->assertSame('Email', $rows['b@example.com'][13]);
        $this->assertSame('Email + Chamada', $rows['c@example.com'][13]);
    }

    /**
     * CSV / Formula Injection (CWE-1236) — o teste que fecha o par de pontas.
     *
     * O nome entra pelo formulário PÚBLICO e ANÓNIMO (validado apenas como
     * `string|max:255`) e sai num `.csv` com BOM UTF-8 que o CEO abre no
     * Excel. Sem escape, a célula `=cmd|' /C calc'!A1` é uma fórmula DDE que o
     * Excel executa. Este teste percorre o caminho inteiro — POST anónimo,
     * exportação autenticada — porque é a LIGAÇÃO entre os dois que é a
     * vulnerabilidade; testar só o helper não provaria que ele está ligado.
     */
    public function test_a_formula_submitted_through_the_public_form_is_neutralised_in_the_export(): void
    {
        $payload = "=cmd|' /C calc'!A1";

        $this->submitPublic($this->validPublicPayload([
            'client_name' => $payload,
            // O telefone com indicativo é o caso legítimo que o escape não
            // pode estragar (também ele começa por um caracter "perigoso").
            'client_phone' => '+351912345678',
        ]))->assertRedirect(route('credit-simulator.public.results'));

        $csv = $this->actingAs($this->userWithRole('CEO'))
            ->get(route('admin.credit-leads.export'))
            ->streamedContent();

        // A célula crua NUNCA pode chegar ao ficheiro.
        $this->assertStringNotContainsString(';' . $payload, $csv);
        $this->assertStringContainsString("'" . $payload, $csv);

        $row = str_getcsv(explode("\n", trim(substr($csv, 3)))[1], ';');

        // Neutralizada, mas legível: a plica é um marcador de texto do Excel,
        // não é mostrada na célula, e o valor por baixo é o original.
        $this->assertSame("'" . $payload, $row[2]);
        $this->assertSame($payload, substr($row[2], 1));

        $this->assertSame("'+351912345678", $row[4]);
        $this->assertSame('+351912345678', substr($row[4], 1));
    }

    /**
     * A regra vale para a LINHA inteira, e não só para o nome: uma coluna nova
     * não pode reabrir o buraco. Aqui o vetor entra pelo email.
     */
    public function test_every_exported_column_is_escaped_not_just_the_name(): void
    {
        $this->makeLead([
            'name' => '@SUM(1+1)',
            'email' => '-2+3+cmd|" /C calc"!A0',
            'phone' => '+351912345678',
        ]);

        $csv = $this->actingAs($this->userWithRole('CEO'))
            ->get(route('admin.credit-leads.export'))
            ->streamedContent();

        $row = str_getcsv(explode("\n", trim(substr($csv, 3)))[1], ';');

        $this->assertSame("'@SUM(1+1)", $row[2]);
        $this->assertSame("'-2+3+cmd|\" /C calc\"!A0", $row[3]);
        $this->assertSame("'+351912345678", $row[4]);
        // Uma lead normal continua a sair sem plica nenhuma.
        $this->assertSame('180000,00', $row[5]);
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

    /**
     * The export must survive MORE THAN ONE lead — which is the only shape that
     * ever reaches a real user, and the one no test had.
     *
     * toAdminPayload() reads assignedUser/assignedBy, and AppServiceProvider
     * turns on Model::preventLazyLoading outside production. Laravel arms that
     * guard on models hydrated by a query returning more than one row, so with
     * two leads the stream threw LazyLoadingViolationException and the download
     * died — while every existing export test exported exactly one row and
     * stayed green. In production it did not throw, it just ran two extra
     * queries per lead.
     */
    public function test_the_export_survives_more_than_one_lead(): void
    {
        $consultant = $this->userWithRole('Consultant');

        $assigned = $this->makeLead(['name' => 'Ana Silva', 'email' => 'ana@example.com']);
        $assigned->forceFill([
            'assigned_user_id' => $consultant->id,
            'assigned_by' => $consultant->id,
            'assigned_at' => now(),
        ])->save();

        $this->makeLead(['name' => 'Bruno Costa', 'email' => 'bruno@example.com']);

        $response = $this->actingAs($this->userWithRole('CEO'))
            ->get(route('admin.credit-leads.export'));

        $response->assertOk();
        $csv = $response->streamedContent();

        // As duas leads saíram, e a relação atribuída foi resolvida sem estourar.
        $this->assertStringContainsString('Ana Silva', $csv);
        $this->assertStringContainsString('Bruno Costa', $csv);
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

    /**
     * Apagar a lead tem de apagar TODAS as cópias, não só a linha da tabela.
     *
     * Uma submissão pública escreve a pessoa em três sítios: a lead, o registo
     * canónico de marketing (nome, email, IP, user-agent) e — por cada
     * destinatário do aviso interno — uma linha em `notifications`, onde o
     * BaseNotification guarda o payload inteiro, telefone incluído.
     *
     * Antes desta correção o destroy() apagava um dos três, e a caixa de
     * confirmação prometia à pessoa que apaga «sem guardar os dados pessoais».
     * O nome continuava no ecrã /notificacoes de quem tinha sido avisado, e o
     * email no painel de Consentimentos de Marketing — que é visível ao Diretor
     * de Marketing, a quem esta área não dá acesso nenhum.
     */
    public function test_deleting_a_lead_also_erases_the_marketing_consent_row(): void
    {
        $lead = $this->makeLead(['email' => 'maria@example.com', 'name' => 'Maria Exemplo']);

        MarketingConsent::create([
            'email' => 'maria@example.com',
            'name' => 'Maria Exemplo',
            'source' => 'simulator',
            'consented' => true,
            'consented_at' => now(),
            'consent_text' => MarketingConsent::CONSENT_TEXT,
            'consentable_type' => $lead->getMorphClass(),
            'consentable_id' => $lead->id,
        ]);

        $this->actingAs($this->userWithRole('CEO'))
            ->delete(route('admin.credit-leads.destroy', $lead->id));

        $this->assertDatabaseMissing('marketing_consents', ['email' => 'maria@example.com']);
    }

    /** O morph apanha a linha mesmo que o endereço já não coincida. */
    public function test_the_erasure_reaches_the_consent_row_even_when_the_email_changed(): void
    {
        $lead = $this->makeLead(['email' => 'novo@example.com']);

        MarketingConsent::create([
            'email' => 'antigo@example.com',
            'source' => 'simulator',
            'consented' => true,
            'consent_text' => MarketingConsent::CONSENT_TEXT,
            'consentable_type' => $lead->getMorphClass(),
            'consentable_id' => $lead->id,
        ]);

        $this->actingAs($this->userWithRole('CEO'))
            ->delete(route('admin.credit-leads.destroy', $lead->id));

        $this->assertDatabaseMissing('marketing_consents', ['email' => 'antigo@example.com']);
    }

    /** E não pode levar à frente o consentimento de mais ninguém. */
    public function test_the_erasure_does_not_touch_another_persons_consent(): void
    {
        $lead = $this->makeLead(['email' => 'maria@example.com']);

        MarketingConsent::create([
            'email' => 'outra.pessoa@example.com',
            'source' => 'financiamento',
            'consented' => true,
            'consent_text' => MarketingConsent::CONSENT_TEXT,
        ]);

        $this->actingAs($this->userWithRole('CEO'))
            ->delete(route('admin.credit-leads.destroy', $lead->id));

        $this->assertDatabaseHas('marketing_consents', ['email' => 'outra.pessoa@example.com']);
    }

    public function test_deleting_a_lead_also_erases_the_staff_notifications(): void
    {
        $lead = $this->makeLead(['name' => 'Maria Exemplo', 'email' => 'maria@example.com']);
        $ceo = $this->userWithRole('CEO');

        // Uma notificação desta lead, no formato que o BaseNotification grava.
        $keep = (string) \Illuminate\Support\Str::uuid();
        DB::table('notifications')->insert([
            [
                'id' => (string) \Illuminate\Support\Str::uuid(),
                'type' => NewCreditSimulationLeadNotification::class,
                'notifiable_type' => User::class,
                'notifiable_id' => $ceo->id,
                'data' => json_encode([
                    'type' => 'new_credit_simulation_lead',
                    'title' => 'Nova Lead do Simulador de Crédito — Maria Exemplo',
                    'data' => [
                        'lead_id' => $lead->id,
                        'lead_name' => 'Maria Exemplo',
                        'lead_email' => 'maria@example.com',
                        'lead_phone' => '912345678',
                    ],
                    'related_model_type' => $lead->getMorphClass(),
                    'related_model_id' => $lead->id,
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            // E uma de outra coisa qualquer, que tem de sobreviver.
            [
                'id' => $keep,
                'type' => NewCreditSimulationLeadNotification::class,
                'notifiable_type' => User::class,
                'notifiable_id' => $ceo->id,
                'data' => json_encode([
                    'type' => 'new_credit_simulation_lead',
                    'data' => ['lead_id' => $lead->id + 999],
                    'related_model_type' => $lead->getMorphClass(),
                    'related_model_id' => $lead->id + 999,
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->actingAs($ceo)->delete(route('admin.credit-leads.destroy', $lead->id));

        $survivors = DB::table('notifications')->pluck('data')->implode(' ');
        $this->assertStringNotContainsString('maria@example.com', $survivors);
        $this->assertStringNotContainsString('Maria Exemplo', $survivors);
        $this->assertStringNotContainsString('912345678', $survivors);
        $this->assertDatabaseHas('notifications', ['id' => $keep]);
    }

    /**
     * O que NÃO se apaga: as duas auditorias. Não têm dados do titular, e são
     * elas que provam que o apagamento aconteceu.
     */
    public function test_the_audit_trails_survive_the_erasure(): void
    {
        $lead = $this->makeLead();
        $ceo = $this->userWithRole('CEO');

        CreditSimulationLeadAssignment::create([
            'lead_id' => $lead->id,
            'to_user_id' => $ceo->id,
            'to_user_name' => $ceo->name,
            'assigned_by' => $ceo->id,
            'assigned_by_name' => $ceo->name,
            'created_at' => now(),
        ]);

        $this->actingAs($ceo)->delete(route('admin.credit-leads.destroy', $lead->id));

        $this->assertDatabaseHas('credit_simulation_lead_deletions', ['lead_id' => $lead->id]);
        $this->assertDatabaseHas('credit_simulation_lead_assignments', ['lead_id' => $lead->id]);
    }

    // ------------------------------------------------------------------ email

    public function test_a_new_public_lead_notifies_the_configured_recipients(): void
    {
        Notification::fake();
        // Destinatários por defeito da key new_credit_simulation_lead.
        $ceo = $this->userWithRole('CEO');
        $gc = $this->userWithRole('CreditManager');
        $consultant = $this->userWithRole('Consultant');

        $this->submitPublic($this->validPublicPayload())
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

        $this->submitPublic($this->validPublicPayload())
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

        $this->submitPublic($this->validPublicPayload());
        $this->submitPublic($this->validPublicPayload(['term_years' => 30]));

        $this->assertSame(1, CreditSimulationLead::count());
        Notification::assertSentToTimes($ceo, NewCreditSimulationLeadNotification::class, 1);
    }


    // ----------------------------------------------------------- atribuição

    /**
     * A Super Gestor(a) de Crédito distribui: escolhe alguém, e fica registado.
     */
    public function test_a_super_credit_manager_can_assign_a_lead(): void
    {
        Notification::fake();
        $lead = $this->makeLead();
        $superGc = $this->userWithRole('CreditManager');
        $consultant = $this->userWithRole('Consultant');

        $this->actingAs($superGc)
            ->patch(route('admin.credit-leads.assign', $lead->id), ['assigned_user_id' => $consultant->id])
            ->assertRedirect();

        $lead->refresh();
        $this->assertSame($consultant->id, $lead->assigned_user_id);
        $this->assertSame($superGc->id, $lead->assigned_by);
        $this->assertNotNull($lead->assigned_at);
    }

    /**
     * Auditoria: de quem para quem, por quem, quando — no mesmo estilo do
     * registo de apagamento e sem os dados pessoais do titular da lead.
     */
    public function test_assigning_writes_the_audit_line_without_the_lead_personal_data(): void
    {
        Notification::fake();
        $lead = $this->makeLead(['name' => 'Maria Exemplo', 'email' => 'maria@example.com', 'phone' => '912345678']);
        $ceo = $this->userWithRole('CEO');
        $first = $this->userWithRole('Consultant');
        $second = $this->userWithRole('CreditTeamManager');

        $this->actingAs($ceo)->patch(route('admin.credit-leads.assign', $lead->id), ['assigned_user_id' => $first->id]);
        $this->actingAs($ceo)->patch(route('admin.credit-leads.assign', $lead->id), ['assigned_user_id' => $second->id]);

        $rows = CreditSimulationLeadAssignment::where('lead_id', $lead->id)->orderBy('id')->get();
        $this->assertCount(2, $rows);

        $this->assertNull($rows[0]->from_user_id);
        $this->assertSame($first->id, $rows[0]->to_user_id);
        $this->assertSame($first->name, $rows[0]->to_user_name);
        $this->assertSame($ceo->id, $rows[0]->assigned_by);
        $this->assertSame($ceo->name, $rows[0]->assigned_by_name);
        $this->assertNotNull($rows[0]->created_at);

        $this->assertSame($first->id, $rows[1]->from_user_id);
        $this->assertSame($second->id, $rows[1]->to_user_id);

        // O rasto da atribuição não pode reintroduzir os dados que o
        // apagamento existe para tirar.
        foreach ($rows as $row) {
            $stored = json_encode($row->getAttributes(), JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('maria@example.com', $stored);
            $this->assertStringNotContainsString('Maria Exemplo', $stored);
            $this->assertStringNotContainsString('912345678', $stored);
        }
    }

    public function test_a_lead_can_be_handed_back_to_unassigned(): void
    {
        Notification::fake();
        $lead = $this->makeLead();
        $superGc = $this->userWithRole('CreditManager');
        $consultant = $this->userWithRole('Consultant');

        $this->actingAs($superGc)->patch(route('admin.credit-leads.assign', $lead->id), ['assigned_user_id' => $consultant->id]);
        $this->actingAs($superGc)->patch(route('admin.credit-leads.assign', $lead->id), ['assigned_user_id' => null]);

        $lead->refresh();
        $this->assertNull($lead->assigned_user_id);
        $this->assertNull($lead->assigned_at);
        $this->assertSame(2, CreditSimulationLeadAssignment::where('lead_id', $lead->id)->count());
    }

    /**
     * Atribuir é dar acesso a dados pessoais: o destinatário tem de estar no
     * conjunto de candidatos. Um id fora dele é recusado — senão um pedido
     * forjado dava acesso a uma lead a qualquer conta da casa.
     */
    public function test_a_lead_cannot_be_assigned_to_someone_outside_the_candidate_set(): void
    {
        Notification::fake();
        $lead = $this->makeLead();
        $superGc = $this->userWithRole('CreditManager');
        $marketing = $this->userWithRole('MarketingDirector');

        $this->actingAs($superGc)
            ->patch(route('admin.credit-leads.assign', $lead->id), ['assigned_user_id' => $marketing->id])
            ->assertSessionHasErrors('assigned_user_id');

        $this->assertNull($lead->fresh()->assigned_user_id);
        $this->assertSame(0, CreditSimulationLeadAssignment::where('lead_id', $lead->id)->count());
    }

    /**
     * Os candidatos são consultores + Gestor(a)es de Crédito + a Super
     * Gestor(a) — quem consegue mesmo trabalhar uma lead de crédito.
     */
    public function test_the_assignable_candidates_are_the_credit_facing_roles(): void
    {
        $this->makeLead();
        $superGc = $this->userWithRole('CreditManager');
        $consultant = $this->userWithRole('Consultant');
        $gc = $this->userWithRole('CreditTeamManager');
        $marketing = $this->userWithRole('MarketingDirector');

        $this->actingAs($superGc)
            ->get(route('admin.credit-leads.index'))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($consultant, $gc, $superGc, $marketing) {
                $ids = array_column($page->toArray()['props']['assignableUsers'], 'id');
                $this->assertContains($consultant->id, $ids);
                $this->assertContains($gc->id, $ids);
                $this->assertContains($superGc->id, $ids);
                $this->assertNotContains($marketing->id, $ids);
            });
    }

    // --------------------------------------------- acesso restrito (atribuído)

    /**
     * O ponto todo do caminho restrito: a pessoa a quem a lead foi atribuída
     * vê a SUA lead — e só a sua. Nunca a listagem inteira.
     */
    public function test_the_assignee_sees_only_their_own_leads(): void
    {
        Notification::fake();
        $mine = $this->makeLead(['name' => 'Lead Minha', 'email' => 'minha@example.com']);
        $theirs = $this->makeLead(['name' => 'Lead Alheia', 'email' => 'alheia@example.com']);
        $unassigned = $this->makeLead(['name' => 'Lead Sem Dono', 'email' => 'semdono@example.com']);

        $superGc = $this->userWithRole('CreditManager');
        $consultant = $this->userWithRole('Consultant');
        $other = $this->userWithRole('CreditTeamManager');

        $this->actingAs($superGc)->patch(route('admin.credit-leads.assign', $mine->id), ['assigned_user_id' => $consultant->id]);
        $this->actingAs($superGc)->patch(route('admin.credit-leads.assign', $theirs->id), ['assigned_user_id' => $other->id]);

        $this->actingAs($consultant)
            ->get(route('admin.credit-leads.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/CreditLeads/Index')
                ->has('leads.data', 1)
                ->where('leads.data.0.id', $mine->id)
                // Sem acesso total: nem exporta, nem apaga, nem atribui.
                ->where('canManage', false)
                ->where('assignableUsers', []));

        // Nem sequer com a pesquisa: o scope é aplicado antes dela.
        $this->actingAs($consultant)
            ->get(route('admin.credit-leads.index', ['search' => 'Lead']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('leads.data', 1)
                ->where('leads.data.0.id', $mine->id));

        $this->assertSame(3, CreditSimulationLead::count());
        $this->assertDatabaseHas('credit_simulation_leads', ['id' => $unassigned->id]);
    }

    public function test_the_assignee_can_open_their_own_lead_but_not_another(): void
    {
        Notification::fake();
        $mine = $this->makeLead(['email' => 'minha@example.com']);
        $theirs = $this->makeLead(['email' => 'alheia@example.com']);

        $superGc = $this->userWithRole('CreditManager');
        $consultant = $this->userWithRole('Consultant');
        $other = $this->userWithRole('CreditTeamManager');

        $this->actingAs($superGc)->patch(route('admin.credit-leads.assign', $mine->id), ['assigned_user_id' => $consultant->id]);
        $this->actingAs($superGc)->patch(route('admin.credit-leads.assign', $theirs->id), ['assigned_user_id' => $other->id]);

        $this->actingAs($consultant)
            ->get(route('admin.credit-leads.show', $mine->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Admin/CreditLeads/Show'));

        // Ter uma lead atribuída não é uma chave para as outras.
        $this->actingAs($consultant)
            ->get(route('admin.credit-leads.show', $theirs->id))
            ->assertForbidden();
    }

    /**
     * O caminho restrito é só de LEITURA das suas: exportar, apagar e atribuir
     * continuam a exigir acesso total.
     */
    public function test_the_assignee_cannot_export_delete_or_reassign(): void
    {
        Notification::fake();
        $lead = $this->makeLead();
        $superGc = $this->userWithRole('CreditManager');
        $consultant = $this->userWithRole('Consultant');
        $another = $this->userWithRole('CreditTeamManager');

        $this->actingAs($superGc)->patch(route('admin.credit-leads.assign', $lead->id), ['assigned_user_id' => $consultant->id]);

        $this->actingAs($consultant)->get(route('admin.credit-leads.export'))->assertForbidden();
        $this->actingAs($consultant)->delete(route('admin.credit-leads.destroy', $lead->id))->assertForbidden();
        $this->actingAs($consultant)
            ->patch(route('admin.credit-leads.assign', $lead->id), ['assigned_user_id' => $another->id])
            ->assertForbidden();

        $this->assertDatabaseHas('credit_simulation_leads', ['id' => $lead->id]);
        $this->assertSame($consultant->id, $lead->fresh()->assigned_user_id);
    }

    /**
     * Sem papel e sem lead atribuída não há sequer porta: continua o redirect
     * da homepage do middleware (o 403 é para quem JÁ está lá dentro e pede
     * uma coisa que não é sua).
     */
    public function test_a_non_privileged_user_without_assignments_never_gets_in(): void
    {
        $lead = $this->makeLead();
        $nobody = $this->userWithRole('Consultant');

        $this->actingAs($nobody)->get(route('admin.credit-leads.index'))->assertRedirect(route('homepage'));
        $this->actingAs($nobody)->get(route('admin.credit-leads.show', $lead->id))->assertRedirect(route('homepage'));
        $this->actingAs($nobody)->get(route('admin.credit-leads.export'))->assertRedirect(route('homepage'));
        $this->actingAs($nobody)
            ->patch(route('admin.credit-leads.assign', $lead->id), ['assigned_user_id' => $nobody->id])
            ->assertRedirect(route('homepage'));

        $this->assertNull($lead->fresh()->assigned_user_id);
    }

    public function test_guests_cannot_assign(): void
    {
        $lead = $this->makeLead();

        $this->patch(route('admin.credit-leads.assign', $lead->id), ['assigned_user_id' => 1])
            ->assertRedirect(route('login'));
    }

    /**
     * O detalhe leva a atribuição e o seu histórico — sem isso a auditoria
     * existiria mas ninguém a veria.
     */
    public function test_the_detail_page_shows_the_assignment_and_its_history(): void
    {
        Notification::fake();
        $lead = $this->makeLead();
        $superGc = $this->userWithRole('CreditManager');
        $consultant = $this->userWithRole('Consultant');

        $this->actingAs($superGc)->patch(route('admin.credit-leads.assign', $lead->id), ['assigned_user_id' => $consultant->id]);

        $this->actingAs($superGc)
            ->get(route('admin.credit-leads.show', $lead->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('lead.assigned_user_id', $consultant->id)
                ->where('lead.assigned_user_name', $consultant->name)
                ->where('lead.assigned_by_name', $superGc->name)
                ->where('canManage', true)
                ->has('assignmentHistory', 1)
                ->where('assignmentHistory.0.to_user_name', $consultant->name)
                ->where('assignmentHistory.0.assigned_by_name', $superGc->name));
    }

    // ---------------------------------------------- email de atribuição (gated)

    public function test_the_assignee_is_notified_and_the_actor_is_not(): void
    {
        Notification::fake();
        $lead = $this->makeLead();
        $superGc = $this->userWithRole('CreditManager');
        $consultant = $this->userWithRole('Consultant');

        $this->actingAs($superGc)->patch(route('admin.credit-leads.assign', $lead->id), ['assigned_user_id' => $consultant->id]);

        Notification::assertSentTo($consultant, CreditSimulationLeadAssignedNotification::class);
        Notification::assertNotSentTo($superGc, CreditSimulationLeadAssignedNotification::class);
    }

    /**
     * Regra da casa: nenhum email escapa às Definições de Email. Desligado o
     * tipo, a atribuição acontece na mesma — o email é best effort.
     */
    public function test_no_assignment_email_goes_out_when_the_setting_is_disabled(): void
    {
        Notification::fake();
        $lead = $this->makeLead();
        $superGc = $this->userWithRole('CreditManager');
        $consultant = $this->userWithRole('Consultant');

        $type = EmailNotificationType::where('key', 'credit_simulation_lead_assigned')->firstOrFail();
        EmailNotificationSetting::where('email_notification_type_id', $type->id)
            ->update(['is_enabled' => false]);

        $this->actingAs($superGc)->patch(route('admin.credit-leads.assign', $lead->id), ['assigned_user_id' => $consultant->id]);

        Notification::assertNothingSent();
        $this->assertSame($consultant->id, $lead->fresh()->assigned_user_id);
    }

    public function test_unassigning_notifies_nobody(): void
    {
        Notification::fake();
        $lead = $this->makeLead();
        $superGc = $this->userWithRole('CreditManager');
        $consultant = $this->userWithRole('Consultant');

        $this->actingAs($superGc)->patch(route('admin.credit-leads.assign', $lead->id), ['assigned_user_id' => $consultant->id]);
        Notification::assertSentToTimes($consultant, CreditSimulationLeadAssignedNotification::class, 1);

        $this->actingAs($superGc)->patch(route('admin.credit-leads.assign', $lead->id), ['assigned_user_id' => null]);
        Notification::assertSentToTimes($consultant, CreditSimulationLeadAssignedNotification::class, 1);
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
