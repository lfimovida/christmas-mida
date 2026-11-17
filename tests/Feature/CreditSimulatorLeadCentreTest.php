<?php

namespace Tests\Feature;

use App\Models\CreditSimulatorSetting;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadCreditSimulation;
use App\Models\LeadDeletion;
use App\Models\LeadPerson;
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
 *
 * Visibilidade (LF-100251, 17/09, mais tarde): sem responsável, uma lead do
 * simulador segue a regra geral do pool do Centro de Leads — visível a
 * qualquer utilizador, que a pode apanhar — como qualquer outra origem.
 * Substitui a decisão do André (05/09) de "só a direção vê e atribui", que
 * era um carve-out específico desta origem.
 *
 * Decisão do André (05/09, tarde) mantida: «leads separadas, ligadas a uma
 * pessoa»:
 * uma pessoa que volta a simular com a lead ABERTA acrescenta-lhe a
 * simulação; com todas as leads dela FECHADAS ganha uma lead NOVA ligada à
 * mesma pessoa (LeadPerson) — a antiga, e o consultor que a tinha, não se
 * tocam. Não há reabertura.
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

    /** LF-100637 — o mesmo trust do /financiamento: um contacto só não altera a lead. */
    public function test_a_submission_with_only_someone_elses_email_leaves_the_open_lead_alone(): void
    {
        Notification::fake();
        $ceo = $this->userWithRole('CEO');
        $lead = $this->makeSimulatorLead([], ['loan_amount' => 180000, 'request_call' => false]);
        $person = $lead->person;

        $this->simulate(['loan_amount' => 90000]);
        $this->requestContact([
            'client_name' => 'Outra Pessoa',
            'client_email' => 'ana@example.com',
            'client_phone' => '922222222',
        ]);

        $lead->refresh();
        $this->assertSame(1, Lead::count());
        $this->assertSame('Ana Silva', $lead->name);
        $this->assertSame('911111111', $lead->phone_normalized);
        $simulation = $lead->creditSimulation;
        $this->assertSame(180000.0, (float) $simulation->loan_amount);
        $this->assertFalse((bool) $simulation->request_call);
        $this->assertSame(1, (int) $simulation->submission_count);
        $this->assertSame('911111111', $person->fresh()->phone_normalized);
        // Fica na cronologia, marcado, e a equipa é avisada com a marca.
        $this->assertTrue($lead->activities()->where('note', 'like', '%Contactos não confirmados%')
            ->where('note', 'like', '%922%')->exists());
        Notification::assertSentTo($ceo, NewCreditSimulationLeadNotification::class,
            fn ($n) => ($n->toArray($ceo)['data']['contacts_unconfirmed'] ?? null) === true);
    }

    /** LF-100637 — pedir o email e depois a chamada na mesma página é a mesma pessoa. */
    public function test_the_same_session_can_add_the_call_and_the_phone_to_its_own_lead(): void
    {
        Notification::fake();
        $this->simulate();
        $this->requestContact(['client_phone' => '', 'request_email' => true, 'request_call' => false])->assertSessionHasNoErrors();
        $lead = Lead::sole();
        $this->assertNull($lead->phone_normalized);

        $this->requestContact(['request_email' => false, 'request_call' => true])->assertSessionHasNoErrors();

        $lead->refresh();
        $this->assertSame(1, Lead::count());
        $this->assertSame('912345678', $lead->phone_normalized);
        $this->assertTrue($lead->creditSimulation->request_call);
        $this->assertSame(2, $lead->creditSimulation->submission_count);
    }

    /** LF-100637 — a mesma submissão, noutra sessão, não tem a chave: nada muda na lead. */
    public function test_another_session_with_the_same_contacts_as_a_one_contact_lead_changes_nothing(): void
    {
        Notification::fake();
        $this->simulate();
        $this->requestContact(['client_phone' => '', 'request_email' => true, 'request_call' => false])->assertSessionHasNoErrors();
        $lead = Lead::sole();

        $this->flushSession();
        $this->simulate();
        $response = $this->requestContact(['request_email' => false, 'request_call' => true])->assertSessionHasNoErrors();

        // A página diz o mesmo a quem caiu numa lead alheia, e o que diz é verdade.
        $response->assertSessionHas('success', 'Registámos o seu pedido de contacto.');
        $this->assertArrayNotHasKey('lead_id', session('credit_simulator_public'));

        $lead->refresh();
        $this->assertNull($lead->phone_normalized);
        $this->assertFalse($lead->creditSimulation->request_call);
        $this->assertTrue($lead->activities()->where('note', 'like', '%Contactos não confirmados%')->exists());
    }

    /** LF-100637 — um aviso por lead por hora; a cronologia guarda todas as submissões. */
    public function test_unconfirmed_submissions_do_not_flood_the_team(): void
    {
        Notification::fake();
        $ceo = $this->userWithRole('CEO');
        $lead = $this->makeSimulatorLead();
        $submit = function () {
            $this->flushSession();
            $this->simulate();
            $this->requestContact(['client_email' => 'ana@example.com', 'client_phone' => '922222222']);
        };

        $submit();
        $submit();
        Notification::assertSentToTimes($ceo, NewCreditSimulationLeadNotification::class, 1);
        Notification::assertSentTo($ceo, NewCreditSimulationLeadNotification::class,
            fn ($n) => ! str_contains($n->toArray($ceo)['title'], 'Nova Lead'));
        $this->assertSame(2, $lead->activities()->where('note', 'like', '%Contactos não confirmados%')->count());

        $this->travel(61)->minutes();
        $submit();
        Notification::assertSentToTimes($ceo, NewCreditSimulationLeadNotification::class, 2);

        $html = view('emails.notifications.new-credit-simulation-lead', ['data' => ['contacts_unconfirmed' => true]])->render();
        $this->assertStringContainsString('contactos não confirmados', $html);
        $this->assertStringNotContainsString('sem os restantes', $html);
        Notification::assertSentTo($ceo, NewCreditSimulationLeadNotification::class,
            fn ($n) => in_array('922222222', array_map(fn ($c) => substr($c, -9), $n->toArray($ceo)['data']['submitted_contacts'] ?? []), true));
        $html = view('emails.notifications.new-credit-simulation-lead', ['data' => [
            'contacts_unconfirmed' => true, 'submitted_contacts' => ['ana@example.com', '+351922222222'],
        ]])->render();
        $this->assertStringContainsString('Contactos indicados (não confirmados):', $html);
        $this->assertStringContainsString('+351922222222', $html);
        $this->assertStringNotContainsString('Nova Lead', $html);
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
     * centro (pool), visível à direção que a atribui, com a simulação, os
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

    /**
     * O cartão aparece no quadro da direção, arrastável como os outros depois
     * de atribuído. Desde 24/09 («update leads», Ivo) o sub-menu «Origem da
     * Lead» só tem Todas / Centro LF / Microsite: o simulador já não é um
     * separador, a lead vive em «Todas» e a origem vê-se no próprio cartão.
     */
    public function test_the_lead_shows_up_on_the_board_under_its_origin(): void
    {
        $this->simulate();
        $this->requestContact();
        $lead = Lead::firstOrFail();

        $ceo = $this->userWithRole('CEO');
        $consultant = $this->userWithRole('Consultant');

        $this->actingAs($ceo)
            ->get(route('leads.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Leads/Index')
                ->where('filters.origin', 'todas')
                ->has('leads', 1)
                ->where('leads.0.id', $lead->id)
                ->where('leads.0.origin', 'simulador')
                ->where('leads.0.origin_label', 'Simulador de Crédito')
                ->where('leads.0.in_pool', true)
                ->where('leads.0.credit_simulation.term_years', 30)
                ->where('origins', fn ($origins) => collect($origins)->pluck('id')->all() === ['todas', 'centro_lf', 'microsite']
                    && collect($origins)->firstWhere('id', 'todas')['count'] === 1));

        // A direção atribui; a partir daí é arrastável entre estados como qualquer outra lead.
        $this->actingAs($ceo)->patch(route('leads.assign', $lead->id), ['assigned_consultant_id' => $consultant->id])->assertSessionHasNoErrors();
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

        // Cada simulação fica na cronologia como entrada própria — nada se perde.
        $entries = LeadActivity::where('lead_id', $lead->id)->where('event', 'simulation')->orderBy('id')->get();
        $this->assertCount(2, $entries);
        $this->assertSame(30, $entries[0]->meta['term_years']);
        $this->assertSame(1, $entries[0]->meta['submission']);
        $this->assertSame('Email', $entries[0]->meta['request_label']);
        $this->assertSame(20, $entries[1]->meta['term_years']);
        $this->assertSame(2, $entries[1]->meta['submission']);
        $this->assertSame('Chamada', $entries[1]->meta['request_label']);
        $this->assertSame('1990-05-10', $entries[1]->meta['birth_date_1']);
        $this->assertNull($entries[1]->meta['submitted_contacts']);
        $this->assertSame(1, LeadPerson::count());
    }

    // ------------------------------------- visibilidade: pool geral (LF-100251)

    /**
     * Sem responsável, uma lead do simulador segue a regra geral do pool:
     * visível a qualquer utilizador, na listagem («Todas») e no detalhe, e
     * qualquer um a pode apanhar do centro.
     *
     * @dataProvider everyRole
     */
    public function test_an_unassigned_simulator_lead_is_visible_to_everyone(string $roleName): void
    {
        $lead = $this->makeSimulatorLead();
        $user = $this->userWithRole($roleName);

        $this->actingAs($user)
            ->get(route('leads.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.origin', 'todas')
                ->has('leads', 1)
                ->where('leads.0.id', $lead->id)
                ->where('leads.0.in_pool', true)
                ->where('origins', fn ($origins) => collect($origins)->firstWhere('id', 'todas')['count'] === 1));

        $this->actingAs($user)->get(route('leads.show', $lead->id))->assertOk();
    }

    public static function everyRole(): array
    {
        return [
            // LF-100640: sem o Formando, que já não vê leads reais.
            ['Consultant'], ['TeamDirector'], ['JuniorDistrictDirector'], ['CreditTeamManager'], ['RealEstateAgent'],
            ['CEO'], ['SuperAdmin'], ['CreditManager'], ['MarketingDirector'], ['OperationsDirector'],
            ['FinancialDirector'], ['NationalCoordinator'], ['Coordinator'], ['AdministrativeCoordinator'],
        ];
    }

    public function test_a_consultant_can_claim_the_unassigned_simulator_lead_directly(): void
    {
        $lead = $this->makeSimulatorLead();
        $consultant = $this->userWithRole('Consultant');

        $this->actingAs($consultant)->post(route('leads.claim', $lead->id))->assertSessionHasNoErrors();

        $lead->refresh();
        $this->assertSame($consultant->id, $lead->assigned_consultant_id);
        $this->assertSame('distributed', $lead->pool_state);
    }

    /** Depois de a direção atribuir, quem a recebeu vê-a e trabalha-a como qualquer lead; mais ninguém. */
    public function test_once_assigned_the_assignee_sees_the_simulator_lead_and_nobody_else_does(): void
    {
        Notification::fake();
        $lead = $this->makeSimulatorLead();
        $ceo = $this->userWithRole('CEO');
        $consultant = $this->userWithRole('Consultant');
        $other = $this->userWithRole('Consultant');

        $this->actingAs($ceo)
            ->patch(route('leads.assign', $lead->id), ['assigned_consultant_id' => $consultant->id])
            ->assertSessionHasNoErrors();

        $lead->refresh();
        $this->assertSame($consultant->id, $lead->assigned_consultant_id);
        $this->assertSame('distributed', $lead->pool_state);
        Notification::assertSentTo($consultant, CreditSimulationLeadAssignedNotification::class);

        $this->actingAs($consultant)
            ->get(route('leads.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('leads', 1)->where('leads.0.id', $lead->id));
        $this->actingAs($consultant)->get(route('leads.show', $lead->id))->assertOk();
        $this->actingAs($consultant)->patch(route('leads.move', $lead->id), ['status' => 'contactado'])->assertSessionHasNoErrors();
        $this->assertSame('contactado', $lead->fresh()->status);

        $this->actingAs($other)
            ->get(route('leads.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('leads', 0));
        $this->actingAs($other)->get(route('leads.show', $lead->id))->assertForbidden();
    }

    /** A exportação segue o mesmo âmbito geral (LF-100251): pool/sem dono + a própria estrutura, como qualquer origem. */
    public function test_the_simulator_export_follows_the_general_pool_scope(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $this->makeSimulatorLead(['name' => 'Ana Silva', 'email' => 'ana@example.com', 'phone' => '911111111']);
        $assigned = $this->makeSimulatorLead(['name' => 'Bruno Costa', 'email' => 'bruno@example.com', 'phone' => '922222222']);
        $assigned->forceFill(['assigned_consultant_id' => $consultant->id, 'pool_state' => 'distributed'])->save();

        // LF-100491: o SuperAdmin já não exporta (conta técnica); quem exporta
        // (CEO / CreditManager) tem âmbito da empresa e leva as duas.
        $csv = $this->actingAs($this->userWithRole('CreditManager'))
            ->get(route('leads.export', ['origin' => 'simulador']))
            ->assertOk()
            ->streamedContent();

        $this->assertCount(3, $this->csvLines($csv));
        $this->assertStringContainsString('Ana Silva', $csv);
        $this->assertStringContainsString('Bruno Costa', $csv);

        // The consultant's own manager exports the assigned lead too.
        $csv = $this->actingAs($this->userWithRole('CEO'))
            ->get(route('leads.export', ['origin' => 'simulador']))
            ->assertOk()
            ->streamedContent();

        $this->assertCount(3, $this->csvLines($csv));
        $this->assertStringContainsString('Bruno Costa', $csv);
    }

    // ------------------------------------------- reabertura (André, 05/09)

    /**
     * Decisão do André (05/09, tarde): «leads separadas, ligadas a uma
     * pessoa». Lead fechada (ganha OU perdida) + nova simulação = lead NOVA
     * ligada à mesma pessoa. A antiga não se toca — estado, responsável,
     * simulação, cronologia, tudo igual (uma lead ganha fica ganha, com quem
     * a ganhou). A nova nasce em «Novo», no centro (pool geral), com
     * os contactos submetidos agora. A cronologia e o aviso interno dizem
     * «pessoa já conhecida» (quantas leads, a última, o estado, o
     * responsável) — nunca «reaberta». O detalhe de cada uma lista a outra
     * em «Outras leads desta pessoa», respeitando o âmbito de quem vê.
     *
     * @dataProvider closedStatuses
     */
    public function test_a_new_simulation_on_a_closed_lead_creates_a_separate_lead_for_the_same_person(string $closedStatus): void
    {
        Notification::fake();
        $ceo = $this->userWithRole('CEO');
        $consultant = $this->userWithRole('Consultant');

        $this->simulate();
        $this->requestContact(['request_email' => true, 'request_call' => false]);
        $old = Lead::firstOrFail();
        Notification::assertSentToTimes($ceo, NewCreditSimulationLeadNotification::class, 1);

        $this->actingAs($ceo)->patch(route('leads.assign', $old->id), ['assigned_consultant_id' => $consultant->id])->assertSessionHasNoErrors();
        $this->actingAs($consultant)->post(route('leads.note', $old->id), ['note' => 'Não quer avançar este ano.'])->assertSessionHasNoErrors();
        $this->actingAs($consultant)->patch(route('leads.move', $old->id), ['status' => $closedStatus])->assertSessionHasNoErrors();

        $old->refresh();
        $activitiesBefore = LeadActivity::where('lead_id', $old->id)->pluck('id')->all();
        $snapshotKeys = ['status', 'assigned_consultant_id', 'pool_state', 'email', 'phone', 'name', 'person_id', 'attempt_count'];
        $oldSnapshot = $old->only($snapshotKeys);
        $this->assertSame($closedStatus, $oldSnapshot['status']);
        $this->assertNotNull($oldSnapshot['person_id']);

        // Dois meses depois, a mesma pessoa volta a simular (pelo telefone, escrito de outra forma, sem email).
        Lead::query()->update(['updated_at' => now()->subMonths(2)]);
        LeadCreditSimulation::query()->update(['last_submitted_at' => now()->subMonths(2)]);
        $this->flushSession();
        $this->simulate(['loan_amount' => 150000, 'term_years' => 20]);
        $this->requestContact(['client_email' => '', 'client_phone' => '+351 912 345 678', 'request_email' => false, 'request_call' => true])
            ->assertSessionHasNoErrors();

        // Duas leads, UMA pessoa.
        $this->assertSame(2, Lead::count());
        $this->assertSame(1, LeadPerson::count());
        $new = Lead::where('id', '!=', $old->id)->with('creditSimulation')->firstOrFail();
        $this->assertSame($old->person_id, $new->person_id);

        // A antiga NÃO se toca: nem o estado, nem o consultor, nem a simulação, nem a cronologia.
        $old->refresh()->load('creditSimulation');
        $this->assertSame($oldSnapshot, $old->only($snapshotKeys));
        $this->assertSame($consultant->id, $old->assigned_consultant_id);
        $this->assertSame(1, $old->creditSimulation->submission_count);
        $this->assertSame(30, $old->creditSimulation->term_years);
        $this->assertTrue($old->creditSimulation->request_email);
        $this->assertFalse($old->creditSimulation->request_call);
        $this->assertEqualsCanonicalizing($activitiesBefore, LeadActivity::where('lead_id', $old->id)->pluck('id')->all());

        // A nova: novo, no centro, sem responsável, com a sua própria simulação e só os contactos de agora.
        $this->assertSame('novo', $new->status);
        $this->assertNull($new->assigned_consultant_id);
        $this->assertSame('pool', $new->pool_state);
        $this->assertSame(Lead::SOURCE_CREDIT_SIMULATOR, $new->source);
        $this->assertNull($new->email);
        $this->assertSame('912345678', $new->phone_normalized);
        $this->assertSame(150000.0, (float) $new->creditSimulation->loan_amount);
        $this->assertSame(20, $new->creditSimulation->term_years);
        $this->assertSame(1, $new->creditSimulation->submission_count);
        $this->assertFalse($new->creditSimulation->request_email);
        $this->assertTrue($new->creditSimulation->request_call);

        // A pessoa mantém o email da primeira lead (nada se perdeu).
        $person = LeadPerson::firstOrFail();
        $this->assertSame('maria@example.com', $person->email);
        $this->assertSame('912345678', $person->phone_normalized);

        // A cronologia da nova diz que a pessoa já era conhecida — e o quê.
        $created = LeadActivity::where('lead_id', $new->id)->where('event', 'created')->firstOrFail();
        $this->assertStringContainsString('Pessoa já conhecida', $created->note);
        $this->assertStringContainsString($old->reference(), $created->note);
        $this->assertStringContainsString(Lead::statusLabel($closedStatus), $created->note);
        $this->assertStringContainsString($consultant->name, $created->note);
        $this->assertStringNotContainsString('reaberta', $created->note);
        $this->assertTrue($created->meta['known_person']);
        $this->assertSame(1, $created->meta['previous_leads_count']);
        $this->assertSame($old->id, $created->meta['previous_lead_id']);
        $this->assertSame($closedStatus, $created->meta['previous_status']);
        $this->assertSame($consultant->id, $created->meta['previous_assignee_id']);
        $this->assertSame(1, LeadActivity::where('lead_id', $new->id)->where('event', 'simulation')->count());
        $this->assertDatabaseMissing('lead_activities', ['event' => 'reopened']);

        // A equipa é avisada, e o aviso diz «pessoa já conhecida», nunca «reaberta».
        Notification::assertSentToTimes($ceo, NewCreditSimulationLeadNotification::class, 2);
        Notification::assertSentTo($ceo, NewCreditSimulationLeadNotification::class, function ($notification) use ($old, $new, $consultant, $closedStatus) {
            $data = $notification->logData();

            return ($data['known_person'] ?? false) === true
                && ! array_key_exists('reopened', $data)
                && $data['previous_leads_count'] === 1
                && $data['previous_lead_reference'] === $old->reference()
                && $data['previous_status_label'] === Lead::statusLabel($closedStatus)
                && $data['previous_assignee_name'] === $consultant->name
                && $data['detail_url'] === route('leads.show', $new->id);
        });

        // A nova é uma lead comum do pool geral (LF-100251): o consultor
        // também a vê, além da sua (fechada) — e a lista «Outras leads desta
        // pessoa» liga as duas.
        $this->actingAs($consultant)->get(route('leads.show', $new->id))->assertOk();
        $this->actingAs($consultant)
            ->get(route('leads.show', $old->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('lead.status', $closedStatus)
                ->where('lead.assigned_consultant.id', $consultant->id)
                ->where('personLeadsTotal', 1)
                ->has('personLeads', 1)
                ->where('personLeads.0.id', $new->id)
                ->where('person.email', 'maria@example.com')
                ->where('person.phone', '+351912345678'));

        // A direção vê a nova com a antiga listada (ref, estado, responsável, fecho) — e vice-versa.
        $this->actingAs($ceo)
            ->get(route('leads.show', $new->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('lead.status', 'novo')
                ->where('lead.assigned_consultant', null)
                ->where('lead.in_pool', true)
                ->where('lead.credit_simulation.submission_count', 1)
                ->where('personLeadsTotal', 1)
                ->has('personLeads', 1)
                ->where('personLeads.0.id', $old->id)
                ->where('personLeads.0.reference', $old->reference())
                ->where('personLeads.0.status', $closedStatus)
                ->where('personLeads.0.is_closed', true)
                ->where('personLeads.0.assigned_consultant.name', $consultant->name)
                ->where('personLeads.0.closed_at', fn ($closedAt) => $closedAt !== null)
                ->where('person.email_from', $old->reference())
                ->where('person.phone_from', $old->reference())
                ->where('person.leads_count', 2));
        $this->actingAs($ceo)
            ->get(route('leads.show', $old->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('personLeads', 1)
                ->where('personLeads.0.id', $new->id)
                ->where('personLeads.0.status', 'novo')
                ->where('personLeads.0.is_closed', false)
                ->where('personLeads.0.closed_at', null));
    }

    public static function closedStatuses(): array
    {
        return [['perdido'], ['ganho']];
    }

    /** Lead ainda aberta + nova simulação = só se acrescenta: estado e responsável ficam, a cronologia cresce. */
    public function test_a_new_simulation_on_an_open_lead_only_appends(): void
    {
        Notification::fake();
        $ceo = $this->userWithRole('CEO');
        $consultant = $this->userWithRole('Consultant');

        $this->simulate();
        $this->requestContact();
        $lead = Lead::firstOrFail();
        $this->actingAs($ceo)->patch(route('leads.assign', $lead->id), ['assigned_consultant_id' => $consultant->id])->assertSessionHasNoErrors();
        $this->actingAs($consultant)->patch(route('leads.move', $lead->id), ['status' => 'contactado'])->assertSessionHasNoErrors();

        Lead::query()->update(['updated_at' => now()->subMonths(2)]);
        LeadCreditSimulation::query()->update(['last_submitted_at' => now()->subMonths(2)]);
        $this->simulate(['term_years' => 20]);
        $this->requestContact()->assertSessionHasNoErrors();

        $this->assertSame(1, Lead::count());
        $lead->refresh()->load('creditSimulation');
        $this->assertSame('contactado', $lead->status);
        $this->assertSame($consultant->id, $lead->assigned_consultant_id);
        $this->assertSame('distributed', $lead->pool_state);
        $this->assertSame(20, $lead->creditSimulation->term_years);
        $this->assertSame(2, $lead->creditSimulation->submission_count);

        $this->assertSame(2, LeadActivity::where('lead_id', $lead->id)->where('event', 'simulation')->count());
        $this->assertSame(1, LeadPerson::count());

        // Quem a tem continua a vê-la; o aviso de regresso NÃO diz «pessoa já conhecida» (é a mesma lead).
        $this->actingAs($consultant)->get(route('leads.show', $lead->id))->assertOk();
        Notification::assertSentTo($ceo, NewCreditSimulationLeadNotification::class, function ($notification) {
            $data = $notification->logData();

            return ($data['returning'] ?? false) === true && ($data['known_person'] ?? null) === false;
        });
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

    /**
     * LF-100180 — uma lead só com telefone que marcou a caixa de marketing não
     * tem email para o duplo opt-in: o «Pendente de confirmação» nunca se
     * resolvia. O ecrã e o CSV dizem «Sem email para confirmar» — nunca
     * «Sim (confirmado)» — e nada no registo canónico a conta como ativa.
     */
    public function test_a_phone_only_marketing_yes_reads_as_no_email_to_confirm_on_screen_and_in_the_export(): void
    {
        $this->simulate();
        $this->requestContact(['client_email' => '', 'client_phone' => '912345678', 'marketing_consent' => true, 'request_email' => false, 'request_call' => true])
            ->assertSessionHasNoErrors();

        $lead = Lead::with('creditSimulation')->firstOrFail();
        $this->assertNull($lead->email);
        $this->assertTrue($lead->creditSimulation->marketing_consent);
        $this->assertSame('no_email', $lead->marketingState());

        $ceo = $this->userWithRole('CEO');
        $this->actingAs($ceo)
            ->get(route('leads.show', $lead->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('lead.marketing_state', 'no_email')
                ->where('lead.marketing_state_label', 'Sem email para confirmar'));

        $response = $this->actingAs($ceo)->get(route('leads.export', ['origin' => 'simulador']));
        $response->assertOk();
        $lines = $this->csvLines($response->streamedContent());
        $this->assertCount(2, $lines);
        $header = str_getcsv($lines[0], ';');
        $row = str_getcsv($lines[1], ';');
        $this->assertSame('Sem email para confirmar', $row[array_search('Marketing', $header, true)]);

        // Nenhum envio pode tratá-la como confirmada: não há linha no registo.
        $this->assertSame(0, MarketingConsent::query()->active()->count());
        $this->assertSame(0, MarketingConsent::query()->count());
    }

    /** Uma lead só com telefone que respondeu «não» continua a ler-se «Não». */
    public function test_a_phone_only_marketing_no_still_reads_as_declined(): void
    {
        $lead = $this->makeSimulatorLead(['email' => null, 'phone' => '912345678'], ['marketing_consent' => false]);

        $this->assertSame('declined', $lead->marketingState());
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
            ->assertRedirect(route('leads.index', ['origin' => 'todas']));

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
            ->assertRedirect(route('leads.index', ['origin' => 'todas']));
    }

    // ----------------------------------------------------------- exportação

    /**
     * Desde 24/09 («update leads», Ivo) `origin` só aceita Todas / Centro LF /
     * Microsite (a exportação aceita ainda `simulador`, só exportação: teste seguinte). Um `?origin=resgatadas` (separador removido) cai em «Todas». O que
     * este teste guarda é só que a origem removida não abre nada a mais: a
     * exportação continua reservada a LEAD_ADMIN_ROLES e ao âmbito do utilizador.
     * (As colunas da simulação: ver o teste seguinte, LF-100481.)
     */
    public function test_a_removed_origin_export_stays_scoped_to_admin_roles_and_the_users_scope(): void
    {
        $this->makeSimulatorLead(['name' => 'Ana Silva']);
        Lead::create(['source' => 'pessoal', 'name' => 'Carla Pessoal', 'phone' => '933333333', 'interest' => 'seguro']);

        // Sem papel de gestão de leads: recusado, com ou sem a origem antiga.
        foreach (['Consultant', 'Trainee'] as $role) {
            $this->actingAs($this->userWithRole($role))
                ->get(route('leads.export', ['origin' => 'resgatadas']))
                ->assertForbidden();
        }

        // Papel de gestão: sai a exportação de «Todas» (colunas comuns), sem
        // nada que só a origem antiga abrisse.
        foreach (['CEO', 'CreditManager'] as $role) {
            $response = $this->actingAs($this->userWithRole($role))
                ->get(route('leads.export', ['origin' => 'resgatadas']));

            $response->assertOk();
            $csv = $response->streamedContent();
            $lines = $this->csvLines($csv);
            $this->assertSame(['ID', 'Data de Submissão', 'Nome', 'Email', 'Telefone', 'Origem', 'Interesse', 'Estado', 'Responsável'], str_getcsv($lines[0], ';'));
            $this->assertCount(3, $lines);
            $this->assertStringContainsString('Ana Silva', $csv);
            $this->assertStringContainsString('Carla Pessoal', $csv);
        }
    }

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
            // LF-100235 — o tipo de financiamento escolhido pelo cliente. Sem
            // ele, o montante e o prazo exportados não dizem que impostos de
            // escritura o cliente viu.
            'Tipo de Financiamento',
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
        // LF-100235 — a coluna nova. As simulações gravadas ANTES dela não
        // sabem o que foi escolhido: lêem-se como aquisição, dito como
        // suposição (ver LeadCreditSimulation::financingTypeLabel()).
        $this->assertSame('Aquisição (não registado)', $ana[8]);
        $this->assertSame('1990-05-10', $ana[9]);
        $this->assertSame('Sim', $ana[11]);
        $this->assertSame('Sim', $ana[12]);
        $this->assertSame('Não', $ana[13]);
        $this->assertSame('Chamada', $ana[14]);
        $this->assertSame('Novo', $ana[15]);

        $this->assertSame('Email + Chamada', $rows['Bruno Costa'][14]);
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
        return [['Consultant'], ['CreditTeamManager'], ['MarketingDirector'], ['FinancialDirector'], ['SuperAdmin']];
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
        return [['CEO'], ['CreditManager']];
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
            ->assertRedirect(route('leads.index', ['origin' => 'todas']));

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

    // ------------------------------------------- revisão adversarial (#286)

    /**
     * Revisão #286 — uma lead PESSOAL de um consultor com o mesmo telefone é
     * outro cartão: a submissão pública nunca a reaproveita nem a reabre
     * (senão qualquer pessoa com o número de um cliente tirava a lead ao
     * consultor). É a prova da regra «só leads de origem simulador» do
     * existingLeadFor() — sem ela, a reabertura despia a lead do consultor.
     */
    public function test_a_personal_lead_with_the_same_contact_is_never_merged_or_reopened(): void
    {
        Notification::fake();
        $consultant = $this->userWithRole('Consultant');
        $personal = Lead::create(['source' => 'pessoal', 'name' => 'Cliente do Consultor', 'phone' => '912345678', 'interest' => 'seguro', 'owner_id' => $consultant->id]);
        $personal->forceFill(['status' => 'perdido', 'assigned_consultant_id' => $consultant->id])->save();

        $this->simulate();
        $this->requestContact(['client_email' => '', 'client_phone' => '+351 912 345 678'])->assertSessionHasNoErrors();

        $this->assertSame(2, Lead::count());
        $personal->refresh();
        $this->assertSame('perdido', $personal->status);
        $this->assertSame($consultant->id, $personal->assigned_consultant_id);
        $this->assertSame('pessoal', $personal->source);
        $this->assertNull($personal->creditSimulation);

        $simulator = Lead::where('source', Lead::SOURCE_CREDIT_SIMULATOR)->firstOrFail();
        $this->assertSame('912345678', $simulator->phone_normalized);
        $this->assertNull($simulator->assigned_consultant_id);

        // … mas é a MESMA pessoa: as duas leads ficam ligadas, cada uma no seu cartão.
        $this->assertSame(1, LeadPerson::count());
        $this->assertNotNull($personal->person_id);
        $this->assertSame($personal->person_id, $simulator->person_id);
    }

    /**
     * Revisão v2 do #286 — uma lead pessoal ABERTA de um consultor com o
     * mesmo telefone: a submissão pública nunca lhe acrescenta a simulação
     * (é a prova do filtro «só leads do simulador» nas leads da pessoa —
     * sem ele a simulação anónima caía no cartão do consultor e não havia
     * lead do simulador). E não é «pessoa já conhecida»: isso é só para
     * leads do simulador anteriores.
     */
    public function test_an_open_personal_lead_with_the_same_contact_is_never_touched_by_a_public_simulation(): void
    {
        Notification::fake();
        $ceo = $this->userWithRole('CEO');
        $consultant = $this->userWithRole('Consultant');
        $personal = Lead::create(['source' => 'pessoal', 'name' => 'Cliente do Consultor', 'phone' => '912345678', 'interest' => 'seguro', 'owner_id' => $consultant->id, 'assigned_consultant_id' => $consultant->id]);
        $personal->forceFill(['status' => 'contactado'])->save();
        $personal->logActivity('note', $consultant->id, 'Reunião marcada.');
        $activitiesBefore = LeadActivity::where('lead_id', $personal->id)->pluck('id')->all();

        $this->simulate();
        $this->requestContact(['client_email' => '', 'client_phone' => '+351 912 345 678'])->assertSessionHasNoErrors();

        $this->assertSame(2, Lead::count());
        $personal->refresh();
        $this->assertSame('contactado', $personal->status);
        $this->assertSame($consultant->id, $personal->assigned_consultant_id);
        $this->assertNull($personal->creditSimulation);
        $this->assertEqualsCanonicalizing($activitiesBefore, LeadActivity::where('lead_id', $personal->id)->pluck('id')->all());

        $simulator = Lead::where('source', Lead::SOURCE_CREDIT_SIMULATOR)->with('creditSimulation')->firstOrFail();
        $this->assertSame($personal->person_id, $simulator->person_id);
        $this->assertSame(1, $simulator->creditSimulation->submission_count);
        $created = LeadActivity::where('lead_id', $simulator->id)->where('event', 'created')->firstOrFail();
        $this->assertStringNotContainsString('Pessoa já conhecida', $created->note);
        $this->assertArrayNotHasKey('known_person', $created->meta ?? []);

        Notification::assertSentTo($ceo, NewCreditSimulationLeadNotification::class, function ($notification) use ($simulator) {
            $data = $notification->logData();

            return ($data['known_person'] ?? null) === false
                && ($data['returning'] ?? null) === false
                && $data['detail_url'] === route('leads.show', $simulator->id);
        });
    }

    /**
     * Revisão #286 / decisão da tarde — uma lead fechada há MINUTOS (a GC
     * marcou «perdido» e a pessoa voltou a simular dentro da janela de
     * dedupe): a janela não manda — é lead NOVA na mesma, e a equipa é
     * avisada («pessoa já conhecida»). A janela só decide o re-aviso numa
     * lead ABERTA.
     */
    public function test_a_closed_lead_inside_the_dedupe_window_still_gets_a_separate_lead_and_the_team_is_told(): void
    {
        Notification::fake();
        $ceo = $this->userWithRole('CEO');

        $this->simulate();
        $this->requestContact();
        $old = Lead::firstOrFail();
        Notification::assertSentToTimes($ceo, NewCreditSimulationLeadNotification::class, 1);

        $this->actingAs($ceo)->patch(route('leads.move', $old->id), ['status' => 'perdido'])->assertSessionHasNoErrors();
        $this->assertSame('perdido', $old->fresh()->status);

        // Minutos depois, noutra sessão: a mesma pessoa volta.
        $this->flushSession();
        $this->simulate(['term_years' => 25]);
        $this->requestContact()->assertSessionHasNoErrors();

        $this->assertSame(2, Lead::count());
        $this->assertSame(1, LeadPerson::count());
        $this->assertSame('perdido', $old->fresh()->status);
        $new = Lead::where('id', '!=', $old->id)->firstOrFail();
        $this->assertSame('novo', $new->status);
        $this->assertSame($old->person_id, $new->person_id);
        Notification::assertSentToTimes($ceo, NewCreditSimulationLeadNotification::class, 2);
        Notification::assertSentTo($ceo, NewCreditSimulationLeadNotification::class, function ($notification) use ($new) {
            $data = $notification->logData();

            return ($data['known_person'] ?? false) === true
                && $data['previous_status_label'] === 'Perdido'
                && $data['detail_url'] === route('leads.show', $new->id);
        });
    }

    /**
     * Revisão #286 / LF-100491 — a exportação de «Todas» deixou de ser do
     * SuperAdmin (403, mesmo com leads sem dono); o CEO (âmbito da empresa)
     * leva todas, incluindo a lead pessoal de um consultor.
     */
    public function test_the_export_of_all_leads_is_closed_to_super_admin_and_company_wide_for_admins(): void
    {
        $consultant = $this->userWithRole('Consultant');
        Lead::create(['source' => 'pessoal', 'name' => 'Lead Alheia', 'phone' => '933333333', 'interest' => 'seguro', 'owner_id' => $consultant->id])
            ->forceFill(['assigned_consultant_id' => $consultant->id])->save();
        $this->makeSimulatorLead(['name' => 'Ana Simulador', 'email' => 'ana@example.com', 'phone' => '911111111']);

        $this->actingAs($this->userWithRole('SuperAdmin'))->get(route('leads.export'))->assertForbidden();

        $csv = $this->actingAs($this->userWithRole('CEO'))->get(route('leads.export'))->assertOk()->streamedContent();
        $this->assertCount(3, $this->csvLines($csv));
        $this->assertStringContainsString('Lead Alheia', $csv);
        $this->assertStringContainsString('Ana Simulador', $csv);
    }

    /** LF-100491 — nem uma lead do pool se apaga como SuperAdmin; e a página não lhe oferece as acções. */
    public function test_super_admin_cannot_delete_a_pool_lead_and_the_page_does_not_offer_the_actions(): void
    {
        $pool = $this->makeSimulatorLead();
        $superAdmin = $this->userWithRole('SuperAdmin');

        $this->actingAs($superAdmin)->delete(route('leads.destroy', $pool->id))->assertForbidden();
        $this->assertDatabaseHas('leads', ['id' => $pool->id]);

        $this->actingAs($superAdmin)->get(route('leads.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.export', false)->where('can.delete', false));
        $this->actingAs($superAdmin)->get(route('leads.show', $pool->id))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.delete', false));

        // Os papéis que ficam continuam a poder apagar a mesma lead.
        $this->actingAs($this->userWithRole('CreditManager'))->delete(route('leads.destroy', $pool->id), ['reason' => 'Pedido do titular'])->assertRedirect();
        $this->assertDatabaseMissing('leads', ['id' => $pool->id]);
    }

    /**
     * Revisão #286 — a página de resultados nunca revela o que uma lead JÁ
     * TINHA pedido: quem submete só um telefone e pede uma chamada vê «vai
     * ser contactado», não o «registámos o pedido de email» que outra sessão
     * (ou outra pessoa com o mesmo número) tinha deixado. Sem isto o
     * formulário público era um oráculo de «este número já é vosso cliente?».
     */
    public function test_the_results_page_never_reveals_what_an_existing_lead_had_asked_for(): void
    {
        $this->simulate();
        $this->requestContact(['request_email' => true, 'request_call' => false])->assertSessionHasNoErrors();
        $this->assertTrue(Lead::firstOrFail()->creditSimulation->request_email);

        // Outra sessão, só com o telefone, só chamada.
        $this->flushSession();
        $this->simulate(['term_years' => 25]);
        $this->requestContact(['client_email' => '', 'request_email' => false, 'request_call' => true])->assertSessionHasNoErrors();

        $this->assertSame(1, Lead::count());
        $this->get(route('credit-simulator.public.results'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('contactRequest.submitted', true)
                ->where('contactRequest.requestCall', true)
                ->where('contactRequest.requestEmail', false));
    }

    /**
     * Revisão #286 — a origem «Simulador de Crédito» é um facto, não uma
     * escolha: quem tem a lead atribuída não a muda para «Pessoais» (tirava-a
     * do separador da direção e do dedupe — a simulação seguinte era um
     * segundo cartão), e uma lead criada à mão não nasce com essa origem.
     */
    public function test_the_simulator_origin_cannot_be_edited_away_nor_chosen_by_hand(): void
    {
        Notification::fake();
        $ceo = $this->userWithRole('CEO');
        $consultant = $this->userWithRole('Consultant');
        $lead = $this->makeSimulatorLead();
        $this->actingAs($ceo)->patch(route('leads.assign', $lead->id), ['assigned_consultant_id' => $consultant->id])->assertSessionHasNoErrors();

        $this->actingAs($consultant)
            ->put(route('leads.update', $lead->id), [
                'name' => 'Ana Silva', 'email' => 'ana@example.com', 'phone' => '911111111',
                'source' => 'pessoal', 'interest' => 'financiamento', 'status' => 'contactado',
            ])
            ->assertSessionHasNoErrors();

        $lead->refresh();
        $this->assertSame(Lead::SOURCE_CREDIT_SIMULATOR, $lead->source);
        $this->assertSame('contactado', $lead->status);

        // A direção continua a vê-la no separador do simulador.
        $this->actingAs($ceo)
            ->get(route('leads.index', ['origin' => 'simulador']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('leads', 1)->where('leads.0.id', $lead->id));

        // Criar à mão com a origem do simulador não passa, e o seletor não a oferece.
        $this->actingAs($ceo)
            ->post(route('leads.store'), ['name' => 'Manual', 'phone' => '955555555', 'source' => Lead::SOURCE_CREDIT_SIMULATOR, 'interest' => 'financiamento'])
            ->assertSessionHasErrors('source');
        $this->actingAs($ceo)
            ->get(route('leads.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('sources', fn ($s) => ! collect($s)->contains('id', Lead::SOURCE_CREDIT_SIMULATOR)));
    }

    // ------------------------------------------------ #286 validation 17/09

    /** A1 — a credit-simulator lead is a website request: Super GC fallback and the simulated amount. */
    public function test_converting_a_simulator_lead_follows_the_website_gc_rule_and_carries_the_simulated_amount(): void
    {
        \App\Models\BusinessSector::insert([
            ['id' => 1, 'name' => 'Seguros', 'slug' => 'insurances'],
            ['id' => 2, 'name' => 'Financiamentos', 'slug' => 'fundings'],
        ]);
        $this->seed(\Database\Seeders\ProposalStatusSeeder::class);

        $superGc = $this->userWithRole('CreditManager');
        $consultant = $this->userWithRole('Consultant');
        $lead = $this->makeSimulatorLead([], ['loan_amount' => 175000]);

        $this->actingAs($superGc)
            ->post(route('leads.distribute', $lead->id), ['assigned_consultant_id' => $consultant->id])
            ->assertSessionHasNoErrors();
        $this->actingAs($consultant)->post(route('leads.convert', $lead->id))->assertRedirect();

        $proposal = \App\Models\Proposal::findOrFail($lead->fresh()->proposal_id);
        $this->assertSame($superGc->id, (int) $proposal->credit_manager_id);

        $funding = \App\Models\FundingProposal::where('proposal_id', $proposal->id)->firstOrFail();
        $this->assertEquals(175000, (float) $funding->requested_capital);
        $this->assertEquals(175000, (float) $funding->loan_capital);
    }

    /** A9 — the Lead Centre shows the GDPR deletion log to lead admins only. */
    public function test_the_deletion_log_is_shown_to_lead_admins_only(): void
    {
        $ceo = $this->userWithRole('CEO');
        $consultant = $this->userWithRole('Consultant');
        $lead = $this->makeSimulatorLead();

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id), ['reason' => 'Pedido do titular'])->assertRedirect();

        $this->actingAs($ceo)
            ->get(route('leads.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('deletionLog', 1)
                ->where('deletionLog.0.lead_email_masked', 'a***a@example.com')
                ->where('deletionLog.0.deleted_by_name', $ceo->name)
                ->where('deletionLog.0.reason', 'Pedido do titular'));

        $this->actingAs($consultant)
            ->get(route('leads.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('deletionLog', 0));
    }

    /** A8 — a nameless lead asks for the name instead of failing the conversion. */
    public function test_converting_a_nameless_simulator_lead_asks_for_the_name_first(): void
    {
        \App\Models\BusinessSector::insert([
            ['id' => 1, 'name' => 'Seguros', 'slug' => 'insurances'],
            ['id' => 2, 'name' => 'Financiamentos', 'slug' => 'fundings'],
        ]);
        $this->seed(\Database\Seeders\ProposalStatusSeeder::class);

        $ceo = $this->userWithRole('CEO');
        $lead = $this->makeSimulatorLead(['name' => null]);

        $this->actingAs($ceo)
            ->post(route('leads.convert', $lead->id))
            ->assertSessionHasErrors(['convert' => 'Indique o nome do cliente (em Editar) antes de converter em proposta.']);
        $this->assertNull($lead->fresh()->proposal_id);
        $this->assertSame(0, \App\Models\Proposal::count());

        $lead->forceFill(['name' => 'Ana Silva'])->save();
        $this->actingAs($ceo)->post(route('leads.convert', $lead->id))->assertSessionHasNoErrors();
        $this->assertNotNull($lead->fresh()->proposal_id);
    }

    /** A2 — erasing a lead also erases the public insurance simulations linked to it (LF-100249) and their notices. */
    public function test_deleting_a_lead_also_erases_its_linked_insurance_simulations_and_their_notifications(): void
    {
        $ceo = $this->userWithRole('CEO');
        $lead = $this->makeSimulatorLead();

        $linked = \App\Models\Simulation::create([
            'simulation_type' => 'personal-accidents', 'is_public' => true,
            'email' => 'ana@example.com', 'phone' => '911111111',
            'form_data' => json_encode(['policyHolderNIF' => '123456789', 'email' => 'ana@example.com']),
            'lead_id' => $lead->id,
        ]);
        $other = \App\Models\Simulation::create([
            'simulation_type' => 'health', 'is_public' => true, 'email' => 'outra@example.com',
            'form_data' => json_encode(['email' => 'outra@example.com']),
        ]);

        $notice = fn (string $id, int $simulationId) => [
            'id' => $id,
            'type' => \App\Notifications\NewLeadCreatedNotification::class,
            'notifiable_type' => User::class,
            'notifiable_id' => $ceo->id,
            'data' => json_encode([
                'type' => 'new_lead_created',
                'data' => ['email' => 'ana@example.com'],
                'related_model_type' => \App\Models\Simulation::class,
                'related_model_id' => $simulationId,
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ];
        $keep = (string) Str::uuid();
        DB::table('notifications')->insert([$notice((string) Str::uuid(), $linked->id), $notice($keep, $other->id)]);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        $this->assertDatabaseMissing('simulations', ['id' => $linked->id]);
        $this->assertDatabaseHas('simulations', ['id' => $other->id]);
        $this->assertSame(1, DB::table('notifications')->count());
        $this->assertDatabaseHas('notifications', ['id' => $keep]);
    }

    /** A3 — a submission matched by phone never writes marketing consent on the email stored on the lead. */
    public function test_a_submission_matched_by_phone_never_touches_the_marketing_record_of_the_leads_email(): void
    {
        $this->simulate();
        $this->requestContact(['marketing_consent' => true]);
        $this->assertSame(1, MarketingConsent::where('email', 'maria@example.com')->count());

        // Same phone, no email, box left unticked: nothing may be recorded for maria@.
        $this->simulate();
        $this->requestContact(['client_name' => null, 'client_email' => '', 'marketing_consent' => false]);
        // Same phone, someone else's email, box ticked: only the typed address is recorded.
        $this->simulate();
        $this->requestContact(['client_name' => 'Intruso', 'client_email' => 'intruso@example.com', 'marketing_consent' => true]);

        $this->assertSame(1, Lead::count());
        $this->assertSame(1, MarketingConsent::where('email', 'maria@example.com')->count());
        $this->assertTrue((bool) MarketingConsent::where('email', 'maria@example.com')->value('consented'));
        $this->assertSame(1, MarketingConsent::where('email', 'intruso@example.com')->count());
    }

    /** A4 — erasing one lead keeps the marketing record another lead with the same email relies on. */
    public function test_deleting_one_lead_keeps_the_marketing_record_another_lead_with_the_same_email_relies_on(): void
    {
        $ceo = $this->userWithRole('CEO');
        $old = $this->makeSimulatorLead(['status' => 'perdido']);
        $current = $this->makeSimulatorLead();

        MarketingConsent::create([
            'email' => 'ana@example.com', 'name' => 'Ana Silva', 'source' => MarketingConsent::SOURCE_CONTACT,
            'consented' => true, 'consented_at' => now(), 'consent_text' => 'x',
            'consentable_type' => $current->getMorphClass(), 'consentable_id' => $current->id,
        ]);

        $this->actingAs($ceo)->delete(route('leads.destroy', $old->id))->assertRedirect();

        $this->assertDatabaseMissing('leads', ['id' => $old->id]);
        $this->assertSame(1, MarketingConsent::where('email', 'ana@example.com')->count());

        // With the last lead gone the address's record goes too.
        $this->actingAs($ceo)->delete(route('leads.destroy', $current->id))->assertRedirect();
        $this->assertSame(0, MarketingConsent::where('email', 'ana@example.com')->count());
    }

    /** A5 — a simulator lead without a name can be saved from the edit form. */
    public function test_a_nameless_simulator_lead_can_be_edited(): void
    {
        $ceo = $this->userWithRole('CEO');
        $lead = $this->makeSimulatorLead(['name' => null]);

        $this->actingAs($ceo)
            ->put(route('leads.update', $lead->id), [
                'name' => '', 'email' => 'ana@example.com', 'phone' => '911111111',
                'interest' => 'financiamento', 'status' => 'contactado',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('contactado', $lead->fresh()->status);
    }

    /** A6 — a text search never matches every lead that has a phone (index and export). */
    public function test_a_text_search_does_not_match_every_lead_with_a_phone(): void
    {
        $ceo = $this->userWithRole('CEO');
        $ana = $this->makeSimulatorLead();
        $this->makeSimulatorLead(['name' => 'Bruno Costa', 'email' => 'bruno@example.com', 'phone' => '922222222']);

        $this->actingAs($ceo)
            ->get(route('leads.index', ['search' => 'Ana', 'view' => 'list']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('leads', 1)->where('leads.0.id', $ana->id));

        $csv = $this->actingAs($ceo)->get(route('leads.export', ['search' => 'Ana']))->streamedContent();
        $this->assertCount(2, $this->csvLines($csv));

        // A numeric term still searches the normalised phone.
        $csv = $this->actingAs($ceo)->get(route('leads.export', ['search' => '+351 922 222 222']))->streamedContent();
        $this->assertCount(2, $this->csvLines($csv));
    }
}
