<?php

namespace Tests\Feature;

use App\Models\CreditSimulatorSetting;
use App\Models\Lead;
use App\Models\LeadCreditSimulation;
use App\Models\LeadDeletion;
use App\Models\MarketingConsent;
use App\Models\User;
use App\Notifications\CreditSimulationLeadAssignedNotification;
use App\Notifications\NewCreditSimulationLeadNotification;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1137 — as leads do simulador de crédito público vivem no Centro de Leads
 * (reunião de 03/09: «não há lista separada»).
 *
 * Fixa as quatro coisas que não podem regredir: uma submissão pública é um
 * cartão no Centro de Leads com a origem e a simulação; a mesma pessoa não
 * dá dois cartões; a listagem antiga (/admin/leads-simulador) foi retirada
 * sem partir os links já enviados; e a exportação CSV e o apagamento RGPD do
 * LF-1131 continuam a existir — agora no Centro de Leads, com o apagamento a
 * levar a simulação, o consentimento de marketing e as notificações internas.
 */
class CreditSimulatorLeadCentreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        CreditSimulatorSetting::updateOrCreate(['key' => 'simulador_publico_ativo'], ['value' => true]);

        foreach ([
            'CEO', 'SuperAdmin', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator',
            'OperationsDirector', 'NationalCoordinator', 'FinancialDirector',
            'AdministrativeCoordinator', 'MarketingDirector', 'AcademyDirector',
            'CreditManager', 'CreditTeamManager', 'NorthCoordinator', 'SouthCoordinator',
            'Trainer', 'Trainee', 'RealEstateManager', 'RealEstateAgent', 'Inactive',
        ] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) {
            $mock->shouldReceive('quoteMonthly')->andReturn(['monthly' => 23.45, 'annual' => 281.4, 'raw' => []]);
        });
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $user->assignRole($roleName);

        return $user;
    }

    private function simulate(array $overrides = [])
    {
        return $this->post(route('credit-simulator.public.store'), array_merge([
            'loan_amount' => 180000,
            'acquisition_value' => 200000,
            'term_years' => 30,
            'birth_date_1' => '1990-05-10',
            'birth_date_2' => null,
        ], $overrides));
    }

    private function requestContact(array $overrides = [])
    {
        return $this->post(route('credit-simulator.public.contact'), array_merge([
            'client_name' => 'Maria Exemplo',
            'client_email' => 'maria@example.com',
            'client_phone' => '912345678',
            'request_email' => false,
            'request_call' => true,
            'data_consent' => true,
            'privacy_consent' => true,
            'marketing_consent' => false,
        ], $overrides));
    }

    /** Uma lead do simulador já no Centro de Leads, sem passar pelo formulário. */
    private function makeSimulatorLead(array $lead = [], array $simulation = []): Lead
    {
        $model = new Lead(array_merge([
            'source' => Lead::SOURCE_CREDIT_SIMULATOR,
            'name' => 'Ana Silva',
            'email' => 'ana@example.com',
            'interest' => 'financiamento',
            'status' => 'novo',
        ], $lead));
        $model->pool_state = 'pool';
        $model->phone = $lead['phone'] ?? '911111111';
        $model->save();

        $model->creditSimulation()->create(array_merge([
            'loan_amount' => 180000,
            'acquisition_value' => 200000,
            'term_years' => 30,
            'birth_date_1' => '1990-05-10',
            'data_consent' => true,
            'privacy_consent' => true,
            'marketing_consent' => false,
            'request_email' => false,
            'request_call' => false,
        ], $simulation));

        return $model->fresh(['creditSimulation']);
    }

    private function csvLines(string $csv): array
    {
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);

        return explode("\n", trim(substr($csv, 3)));
    }

    // ------------------------------------------------------------ submissão

    /**
     * Uma simulação pública com pedido de contacto é um cartão do Centro de
     * Leads: origem «Simulador de Crédito», interesse financiamento, no
     * centro (pool) para qualquer consultor apanhar, com a simulação, os
     * consentimentos e o pedido visíveis no detalhe.
     */
    public function test_a_public_submission_becomes_a_lead_in_the_lead_centre(): void
    {
        $this->simulate(['term_years' => 25]);
        $this->requestContact(['request_email' => true])->assertSessionHasNoErrors();

        $lead = Lead::with('creditSimulation')->firstOrFail();
        $this->assertSame('simulador_credito', $lead->source);
        $this->assertSame('financiamento', $lead->interest);
        $this->assertSame('pool', $lead->pool_state);
        $this->assertNull($lead->owner_id);
        $this->assertSame('simulador', $lead->origin());
        $this->assertSame('Simulador de Crédito', Lead::sourceLabel($lead->source));
        $this->assertStringStartsWith('SIM ', $lead->reference());

        $simulation = $lead->creditSimulation;
        $this->assertSame(180000.0, (float) $simulation->loan_amount);
        $this->assertSame(200000.0, (float) $simulation->acquisition_value);
        $this->assertSame(25, $simulation->term_years);
        $this->assertSame('1990-05-10', $simulation->birth_date_1->format('Y-m-d'));
        $this->assertTrue($simulation->data_consent);
        $this->assertTrue($simulation->privacy_consent);
        $this->assertTrue($simulation->request_email);
        $this->assertTrue($simulation->request_call);
        $this->assertSame(1, $simulation->submission_count);

        $this->assertDatabaseHas('lead_activities', ['lead_id' => $lead->id, 'event' => 'created']);

        // O detalhe do Centro de Leads mostra a simulação, os consentimentos e o pedido.
        $this->actingAs($this->userWithRole('CEO'))
            ->get(route('leads.show', $lead->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Leads/Show')
                ->where('lead.source', 'simulador_credito')
                ->where('lead.origin', 'simulador')
                ->where('lead.credit_simulation.loan_amount', 180000)
                ->where('lead.credit_simulation.acquisition_value', 200000)
                ->where('lead.credit_simulation.term_years', 25)
                ->where('lead.credit_simulation.birth_date_1', '1990-05-10')
                ->where('lead.credit_simulation.data_consent', true)
                ->where('lead.credit_simulation.privacy_consent', true)
                ->where('lead.credit_simulation.request_email', true)
                ->where('lead.credit_simulation.request_call', true)
                ->where('lead.credit_simulation.request_label', 'Email + Chamada')
                ->where('lead.marketing_state', 'declined'));
    }

    /** O cartão aparece no quadro, no separador da origem, arrastável como os outros. */
    public function test_the_lead_shows_up_on_the_board_under_its_origin(): void
    {
        $this->simulate();
        $this->requestContact();
        $lead = Lead::firstOrFail();

        $consultant = $this->userWithRole('Consultant');

        $this->actingAs($consultant)
            ->get(route('leads.index', ['origin' => 'simulador']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Leads/Index')
                ->where('filters.origin', 'simulador')
                ->has('leads', 1)
                ->where('leads.0.id', $lead->id)
                ->where('leads.0.in_pool', true)
                ->where('leads.0.credit_simulation.term_years', 30)
                ->where('origins.4.id', 'simulador')
                ->where('origins.4.count', 1));

        // Arrastável entre estados como qualquer outra lead (depois de apanhada).
        $this->actingAs($consultant)->post(route('leads.claim', $lead->id))->assertSessionHasNoErrors();
        $this->actingAs($consultant)->patch(route('leads.move', $lead->id), ['status' => 'contactado'])->assertSessionHasNoErrors();
        $this->assertSame('contactado', $lead->fresh()->status);
    }

    /** Uma lead do simulador pode não ter nome: o ecrã mostra o contacto, nunca um nome inventado. */
    public function test_a_lead_without_a_name_is_shown_by_its_contact(): void
    {
        $this->simulate();
        $this->requestContact(['client_name' => '', 'client_email' => '', 'client_phone' => '912345678']);

        $lead = Lead::firstOrFail();
        $this->assertNull($lead->name);
        $this->assertSame('+351912345678', $lead->displayName());

        $this->actingAs($this->userWithRole('CEO'))
            ->get(route('leads.show', $lead->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('lead.name', null)
                ->where('lead.display_name', '+351912345678'));
    }

    /** A mesma pessoa a simular outra vez NÃO cria segundo cartão; a simulação atualiza-se e os pedidos acumulam-se. */
    public function test_a_second_simulation_by_the_same_person_does_not_create_a_second_card(): void
    {
        $this->simulate();
        $this->requestContact(['request_email' => true, 'request_call' => false]);
        $this->simulate(['term_years' => 20]);
        $this->requestContact(['client_email' => '', 'client_phone' => '+351 912 345 678', 'request_email' => false, 'request_call' => true]);

        $this->assertSame(1, Lead::count());
        $this->assertSame(1, LeadCreditSimulation::count());

        $lead = Lead::with('creditSimulation')->firstOrFail();
        $this->assertSame('maria@example.com', $lead->email);
        $this->assertSame(20, $lead->creditSimulation->term_years);
        $this->assertTrue($lead->creditSimulation->request_email);
        $this->assertTrue($lead->creditSimulation->request_call);
        $this->assertSame(2, $lead->creditSimulation->submission_count);

        // A segunda simulação fica na cronologia — nada se perde.
        $this->assertDatabaseHas('lead_activities', ['lead_id' => $lead->id, 'event' => 'note']);
    }

    /** Quem volta depois da janela é a MESMA lead, mas a equipa é avisada outra vez. */
    public function test_a_returning_person_reuses_the_card_and_the_team_is_told(): void
    {
        Notification::fake();
        $ceo = $this->userWithRole('CEO');

        $this->simulate();
        $this->requestContact();
        Notification::assertSentToTimes($ceo, NewCreditSimulationLeadNotification::class, 1);

        // Dentro da janela: silêncio.
        $this->simulate(['term_years' => 25]);
        $this->requestContact();
        Notification::assertSentToTimes($ceo, NewCreditSimulationLeadNotification::class, 1);

        // Dois meses depois, a mesma pessoa volta.
        Lead::query()->update(['updated_at' => now()->subMonths(2)]);
        LeadCreditSimulation::query()->update(['last_submitted_at' => now()->subMonths(2)]);

        $this->simulate(['term_years' => 15]);
        $this->requestContact();

        $this->assertSame(1, Lead::count());
        Notification::assertSentToTimes($ceo, NewCreditSimulationLeadNotification::class, 2);
        Notification::assertSentTo($ceo, NewCreditSimulationLeadNotification::class, function ($notification) {
            $data = $notification->logData();

            return ($data['returning'] ?? false) === true
                && $data['detail_url'] === route('leads.show', Lead::first()->id);
        });
    }

    /** O aviso interno aponta para o detalhe no Centro de Leads. */
    public function test_the_internal_notice_links_to_the_lead_centre(): void
    {
        Notification::fake();
        $ceo = $this->userWithRole('CEO');

        $this->simulate();
        $this->requestContact();

        Notification::assertSentTo($ceo, NewCreditSimulationLeadNotification::class, function ($notification) {
            $data = $notification->logData();

            return $data['detail_url'] === route('leads.show', Lead::first()->id)
                && $data['request_call'] === true
                && ($data['returning'] ?? null) === false;
        });
    }

    /** O consentimento de marketing do simulador aponta para a Lead do Centro de Leads. */
    public function test_the_marketing_consent_points_at_the_lead(): void
    {
        $this->simulate();
        $this->requestContact(['marketing_consent' => true]);

        $lead = Lead::firstOrFail();
        $row = DB::table('marketing_consents')->first();
        $this->assertNotNull($row);
        $this->assertSame(Lead::class, $row->consentable_type);
        $this->assertSame($lead->id, (int) $row->consentable_id);
        $this->assertSame('pending', $lead->marketingState());
    }

    // -------------------------------------------------------- rotas antigas

    /**
     * /admin/leads-simulador foi retirado. Decisão: REDIRECIONAMENTO e não
     * 404 — há emails internos já enviados com o link «Ver Lead» do detalhe
     * antigo, e um link morto num email de lead é uma lead perdida.
     */
    public function test_the_old_listing_redirects_to_the_lead_centre(): void
    {
        $ceo = $this->userWithRole('CEO');

        $this->actingAs($ceo)
            ->get('/admin/leads-simulador')
            ->assertRedirect(route('leads.index', ['origin' => 'simulador']));

        $this->assertNull(app('router')->getRoutes()->getByName('admin.credit-leads.index'));
        $this->assertNull(app('router')->getRoutes()->getByName('admin.credit-leads.export'));
        $this->assertNull(app('router')->getRoutes()->getByName('admin.credit-leads.destroy'));
    }

    public function test_an_old_detail_link_lands_on_the_migrated_lead(): void
    {
        $ceo = $this->userWithRole('CEO');
        $lead = $this->makeSimulatorLead();
        $lead->creditSimulation->forceFill(['legacy_id' => 4321])->save();

        // Quem não tem sessão vai para o login, como antes (a rota antiga
        // continua dentro do grupo autenticado).
        $this->get('/admin/leads-simulador/4321')->assertRedirect(route('login'));

        $this->actingAs($ceo)
            ->get('/admin/leads-simulador/4321')
            ->assertRedirect(route('leads.show', $lead->id));

        // Um id antigo desconhecido (lead apagada antes da migração) cai na listagem.
        $this->actingAs($ceo)
            ->get('/admin/leads-simulador/99999')
            ->assertRedirect(route('leads.index', ['origin' => 'simulador']));
    }

    // ----------------------------------------------------------- exportação

    /** A exportação do LF-1131, filtrada pela origem: as colunas de sempre, incluindo o «Pedido» do #267. */
    public function test_the_export_by_origin_carries_the_simulation_columns(): void
    {
        $this->makeSimulatorLead(
            ['name' => 'Ana Silva', 'email' => 'ana@example.com', 'phone' => '911111111'],
            ['request_call' => true, 'request_email' => false]
        );
        $this->makeSimulatorLead(
            ['name' => 'Bruno Costa', 'email' => 'bruno@example.com', 'phone' => '922222222'],
            ['request_call' => true, 'request_email' => true]
        );
        // Uma lead de outra origem não entra na exportação do simulador.
        Lead::create(['source' => 'pessoal', 'name' => 'Carla Pessoal', 'phone' => '933333333', 'interest' => 'seguro']);

        $response = $this->actingAs($this->userWithRole('CEO'))
            ->get(route('leads.export', ['origin' => 'simulador']));

        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('leads-simulador-credito-', $response->headers->get('Content-Disposition'));

        $lines = $this->csvLines($response->streamedContent());
        $this->assertCount(3, $lines);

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
            'Estado',
            'Responsável',
        ], str_getcsv($lines[0], ';'));

        $rows = collect([str_getcsv($lines[1], ';'), str_getcsv($lines[2], ';')])->keyBy(2);

        $ana = $rows['Ana Silva'];
        $this->assertSame('ana@example.com', $ana[3]);
        $this->assertSame("'+351911111111", $ana[4]);
        $this->assertSame('180000,00', $ana[5]);
        $this->assertSame('200000,00', $ana[6]);
        $this->assertSame('30', $ana[7]);
        $this->assertSame('1990-05-10', $ana[8]);
        $this->assertSame('Sim', $ana[10]);
        $this->assertSame('Sim', $ana[11]);
        $this->assertSame('Não', $ana[12]);
        $this->assertSame('Chamada', $ana[13]);
        $this->assertSame('Novo', $ana[14]);

        $this->assertSame('Email + Chamada', $rows['Bruno Costa'][13]);
        $this->assertStringNotContainsString('Carla Pessoal', $response->streamedContent());
    }

    /** Sem a origem do simulador saem os campos comuns — e a lead pessoal aparece. */
    public function test_the_export_of_all_leads_has_the_common_columns(): void
    {
        $this->makeSimulatorLead();
        Lead::create(['source' => 'pessoal', 'name' => 'Carla Pessoal', 'phone' => '933333333', 'interest' => 'seguro']);

        $csv = $this->actingAs($this->userWithRole('CEO'))
            ->get(route('leads.export'))
            ->streamedContent();

        $lines = $this->csvLines($csv);
        $this->assertSame(['ID', 'Data de Submissão', 'Nome', 'Email', 'Telefone', 'Origem', 'Interesse', 'Estado', 'Responsável'], str_getcsv($lines[0], ';'));
        $this->assertCount(3, $lines);
        $this->assertStringContainsString('Carla Pessoal', $csv);
        $this->assertStringContainsString('Simulador de Crédito', $csv);
    }

    /** Uma fórmula vinda do formulário PÚBLICO nunca chega crua ao ficheiro (ver CsvValue). */
    public function test_a_formula_submitted_through_the_public_form_is_neutralised_in_the_export(): void
    {
        $payload = "=cmd|' /C calc'!A1";

        $this->simulate();
        $this->requestContact(['client_name' => $payload, 'client_phone' => '+351912345678'])
            ->assertRedirect(route('credit-simulator.public.results'));

        $csv = $this->actingAs($this->userWithRole('CEO'))
            ->get(route('leads.export', ['origin' => 'simulador']))
            ->streamedContent();

        $this->assertStringNotContainsString(';' . $payload, $csv);
        $this->assertStringContainsString("'" . $payload, $csv);

        $row = str_getcsv($this->csvLines($csv)[1], ';');
        $this->assertSame("'" . $payload, $row[2]);
        $this->assertSame("'+351912345678", $row[4]);
    }

    /** @dataProvider nonAdminRoles */
    public function test_only_lead_admins_can_export_or_delete(string $roleName): void
    {
        $lead = $this->makeSimulatorLead();
        $user = $this->userWithRole($roleName);

        $this->actingAs($user)->get(route('leads.export', ['origin' => 'simulador']))->assertForbidden();
        $this->actingAs($user)->delete(route('leads.destroy', $lead->id))->assertForbidden();

        $this->assertDatabaseHas('leads', ['id' => $lead->id]);
    }

    public static function nonAdminRoles(): array
    {
        return [['Consultant'], ['CreditTeamManager'], ['MarketingDirector'], ['FinancialDirector']];
    }

    /** @dataProvider adminRoles */
    public function test_lead_admins_see_the_export_and_delete_actions(string $roleName): void
    {
        $lead = $this->makeSimulatorLead();

        $this->actingAs($this->userWithRole($roleName))
            ->get(route('leads.show', $lead->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.delete', true));

        $this->actingAs($this->userWithRole($roleName))
            ->get(route('leads.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.export', true)->where('can.delete', true));
    }

    public static function adminRoles(): array
    {
        return [['CEO'], ['SuperAdmin'], ['CreditManager']];
    }

    // ----------------------------------------------------------- apagamento

    /**
     * Apagar a lead serve o direito ao esquecimento e leva TUDO o que a
     * submissão escreveu sobre a pessoa: a lead, a simulação (FK em cascata),
     * a cronologia, o consentimento de marketing e as notificações internas.
     * Fica só a linha de auditoria, sem dados pessoais.
     */
    public function test_deleting_a_lead_erases_the_simulation_the_consent_and_the_notifications(): void
    {
        $ceo = $this->userWithRole('CEO');

        $this->simulate();
        $this->requestContact(['marketing_consent' => true]);
        $lead = Lead::with('creditSimulation')->firstOrFail();
        $this->assertSame(1, MarketingConsent::where('email', 'maria@example.com')->count());

        // Uma notificação desta lead, no formato que o BaseNotification grava —
        // e uma de outra coisa qualquer, que tem de sobreviver.
        $keep = (string) Str::uuid();
        DB::table('notifications')->insert([
            [
                'id' => (string) Str::uuid(),
                'type' => NewCreditSimulationLeadNotification::class,
                'notifiable_type' => User::class,
                'notifiable_id' => $ceo->id,
                'data' => json_encode([
                    'type' => 'new_credit_simulation_lead',
                    'data' => ['lead_id' => $lead->id, 'lead_name' => 'Maria Exemplo', 'lead_email' => 'maria@example.com', 'lead_phone' => '+351912345678'],
                    'related_model_type' => Lead::class,
                    'related_model_id' => $lead->id,
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => $keep,
                'type' => NewCreditSimulationLeadNotification::class,
                'notifiable_type' => User::class,
                'notifiable_id' => $ceo->id,
                'data' => json_encode([
                    'type' => 'new_credit_simulation_lead',
                    'data' => ['lead_id' => $lead->id + 999],
                    'related_model_type' => Lead::class,
                    'related_model_id' => $lead->id + 999,
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->actingAs($ceo)
            ->delete(route('leads.destroy', $lead->id), ['reason' => 'Pedido do titular'])
            ->assertRedirect(route('leads.index', ['origin' => 'simulador']));

        $this->assertDatabaseMissing('leads', ['id' => $lead->id]);
        $this->assertDatabaseMissing('lead_credit_simulations', ['lead_id' => $lead->id]);
        $this->assertDatabaseMissing('lead_activities', ['lead_id' => $lead->id]);
        $this->assertSame(0, MarketingConsent::where('email', 'maria@example.com')->count());

        $survivors = DB::table('notifications')->pluck('data')->implode(' ');
        $this->assertStringNotContainsString('maria@example.com', $survivors);
        $this->assertStringNotContainsString('Maria Exemplo', $survivors);
        $this->assertDatabaseHas('notifications', ['id' => $keep]);

        // A auditoria: quem, o quê, quando — sem os dados pessoais.
        $audit = LeadDeletion::where('lead_id', $lead->id)->firstOrFail();
        $this->assertSame('m***a@example.com', $audit->lead_email_masked);
        $this->assertSame($ceo->name, $audit->deleted_by_name);
        $this->assertSame('Pedido do titular', $audit->reason);
        $this->assertStringNotContainsString('maria@example.com', json_encode($audit->toArray()));
        $this->assertStringNotContainsString('Maria Exemplo', json_encode($audit->toArray()));
    }

    /** O apagamento de uma pessoa nunca toca no consentimento de outra. */
    public function test_the_erasure_does_not_touch_another_persons_consent(): void
    {
        $ceo = $this->userWithRole('CEO');

        $this->simulate();
        $this->requestContact(['marketing_consent' => true]);
        $this->requestContact(['client_name' => 'João', 'client_email' => 'joao@example.com', 'client_phone' => '939999999', 'marketing_consent' => true]);

        $maria = Lead::where('email', 'maria@example.com')->firstOrFail();
        $this->actingAs($ceo)->delete(route('leads.destroy', $maria->id));

        $this->assertSame(0, MarketingConsent::where('email', 'maria@example.com')->count());
        $this->assertSame(1, MarketingConsent::where('email', 'joao@example.com')->count());
        $this->assertDatabaseHas('leads', ['email' => 'joao@example.com']);
    }

    // ------------------------------------------------------------ atribuição

    /** Quem recebe uma lead do simulador é avisado (LF-1131), agora a partir do Centro de Leads. */
    public function test_assigning_a_simulator_lead_notifies_the_assignee_and_not_the_actor(): void
    {
        Notification::fake();
        $lead = $this->makeSimulatorLead();
        $superGc = $this->userWithRole('CreditManager');
        $consultant = $this->userWithRole('Consultant');

        $this->actingAs($superGc)
            ->patch(route('leads.assign', $lead->id), ['assigned_consultant_id' => $consultant->id])
            ->assertSessionHasNoErrors();

        $this->assertSame($consultant->id, $lead->fresh()->assigned_consultant_id);
        Notification::assertSentTo($consultant, CreditSimulationLeadAssignedNotification::class, function ($notification) use ($lead) {
            return $notification->logData()['detail_url'] === route('leads.show', $lead->id);
        });
        Notification::assertNotSentTo($superGc, CreditSimulationLeadAssignedNotification::class);
    }

    /** As outras origens nunca tiveram este aviso — e continuam sem ele. */
    public function test_assigning_a_personal_lead_sends_no_simulator_notice(): void
    {
        Notification::fake();
        $ceo = $this->userWithRole('CEO');
        $consultant = $this->userWithRole('Consultant');
        $lead = Lead::create(['source' => 'pessoal', 'name' => 'Carla', 'phone' => '933333333', 'interest' => 'seguro', 'owner_id' => $ceo->id]);

        $this->actingAs($ceo)->patch(route('leads.assign', $lead->id), ['assigned_consultant_id' => $consultant->id]);

        Notification::assertNotSentTo($consultant, CreditSimulationLeadAssignedNotification::class);
    }

    /** O gancho de retenção (LF-100135) continua inerte até haver política. */
    public function test_the_retention_scope_is_inert_until_a_policy_is_configured(): void
    {
        $lead = $this->makeSimulatorLead();
        $lead->forceFill(['created_at' => now()->subYears(3)])->save();

        config(['credit_simulator.lead_retention_months' => null]);
        $this->assertSame(0, Lead::creditSimulatorRetentionDue()->count());

        config(['credit_simulator.lead_retention_months' => 24]);
        $this->assertSame(1, Lead::creditSimulatorRetentionDue()->count());
        $this->assertDatabaseHas('leads', ['id' => $lead->id]);
    }
}
