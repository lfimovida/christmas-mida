<?php

namespace Tests\Feature;

use App\Models\CreditSimulatorSetting;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadDeletion;
use App\Models\LeadPerson;
use App\Models\User;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use App\Services\LeadCaptureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1137 (decisão do André, 05/09, tarde) — «better to treat leads as
 * separate entities but they can be linked to a single person».
 *
 * A PESSOA (LeadPerson) encontra-se por email OU telefone, em qualquer
 * origem; só ganha contactos, nunca os perde; toda a lead nova nasce ligada
 * a ela; o detalhe de uma lead lista as outras leads da mesma pessoa
 * (respeitando o âmbito de quem vê); o apagamento RGPD só leva a pessoa com
 * a última lead dela; e a migração liga as leads já existentes uma só vez,
 * sem fundir pessoas quando o email e o telefone apontam para duas.
 */
class LeadPersonTest extends TestCase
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
        $model->phone = array_key_exists('phone', $lead) ? $lead['phone'] : '911111111';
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
            'request_call' => true,
        ], $simulation));

        return $model->fresh(['creditSimulation']);
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_09_05_120000_create_lead_people_table.php');
    }

    /** Uma lead inserida à mão, SEM pessoa (como as que existiam antes da migração). */
    private function insertLegacyLead(array $overrides = []): int
    {
        $phone = array_key_exists('phone', $overrides) ? $overrides['phone'] : '912345678';

        return DB::table('leads')->insertGetId(array_merge([
            'source' => 'pessoal',
            'name' => 'Lead Antiga',
            'email' => 'a@example.com',
            'phone' => $phone !== null ? (Lead::normaliseE164($phone) ?? $phone) : null,
            'phone_normalized' => Lead::normalisePhone($phone),
            'interest' => 'seguro',
            'status' => 'novo',
            'pool_state' => 'none',
            'person_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides, ['phone' => $phone !== null ? (Lead::normaliseE164($phone) ?? $phone) : null]));
    }

    // ------------------------------------------------------------- pessoa

    /** A primeira lead cria a pessoa; a partir daí encontra-se por email OU por telefone, escritos de qualquer maneira. */
    public function test_a_person_is_created_with_the_first_lead_and_found_by_email_or_phone(): void
    {
        $this->simulate();
        $this->requestContact()->assertSessionHasNoErrors();

        $lead = Lead::firstOrFail();
        $person = LeadPerson::firstOrFail();
        $this->assertSame(1, LeadPerson::count());
        $this->assertSame($person->id, $lead->person_id);
        $this->assertSame('Maria Exemplo', $person->name);
        $this->assertSame('maria@example.com', $person->email);
        $this->assertSame('+351912345678', $person->phone);
        $this->assertSame('912345678', $person->phone_normalized);

        // Só o email (noutra grafia) → a mesma pessoa; só o telefone (com indicativo) → a mesma.
        $this->assertSame($person->id, LeadPerson::resolveFor(' MARIA@Example.com ', null)->id);
        $this->assertSame($person->id, LeadPerson::resolveFor(null, '+351 912 345 678')->id);
        $this->assertSame($person->id, LeadPerson::resolveFor('outro@example.com', '00351912345678')->id);
        $this->assertSame(1, LeadPerson::count());

        // Sem contacto em comum → outra pessoa. Sem contacto nenhum → ninguém.
        $other = LeadPerson::resolveFor('joao@example.com', '966000111');
        $this->assertNotSame($person->id, $other->id);
        $this->assertSame(2, LeadPerson::count());
        $this->assertNull(LeadPerson::resolveFor(null, null));
        $this->assertNull(LeadPerson::resolveFor('', '   '));
        $this->assertSame(2, LeadPerson::count());
    }

    /** Toda a lead nova — manual, captura pública, simulador — nasce ligada à pessoa; os mesmos contactos são a mesma pessoa. */
    public function test_every_origin_links_its_new_lead_to_the_same_person(): void
    {
        $consultant = $this->userWithRole('Consultant');

        // Criação manual no Centro de Leads (email + telefone).
        $this->actingAs($consultant)->post(route('leads.store'), [
            'name' => 'Maria Exemplo',
            'email' => 'Maria@Example.com',
            'phone' => '912 345 678',
            'source' => 'pessoal',
            'interest' => 'seguro',
        ])->assertSessionHasNoErrors();
        $manual = Lead::firstOrFail();
        $this->assertNotNull($manual->person_id);
        $person = LeadPerson::findOrFail($manual->person_id);
        $this->assertSame('maria@example.com', $person->email);

        // Captura pública (microsite, com dono diferente → outra lead) só com o email.
        $captured = LeadCaptureService::capture([
            'source' => 'microsite',
            'interest' => 'seguro',
            'name' => 'M. Exemplo',
            'email' => 'maria@example.com',
            'phone' => null,
            'owner_id' => $this->userWithRole('Consultant')->id,
        ]);
        $this->assertNotNull($captured);
        $this->assertNotSame($manual->id, $captured->id);
        $this->assertSame($person->id, $captured->person_id);

        // Simulador público só com o telefone.
        $this->simulate();
        $this->requestContact(['client_email' => '', 'client_name' => ''])->assertSessionHasNoErrors();
        $simulator = Lead::where('source', Lead::SOURCE_CREDIT_SIMULATOR)->firstOrFail();
        $this->assertSame($person->id, $simulator->person_id);

        $this->assertSame(3, Lead::count());
        $this->assertSame(1, LeadPerson::count());
        $this->assertSame(3, $person->leads()->count());

        // Uma lead sem contacto nenhum não tem por onde ser encontrada: fica sem pessoa.
        $contactless = Lead::create(['source' => 'pessoal', 'name' => 'Sem contacto', 'interest' => 'seguro', 'owner_id' => $consultant->id]);
        $this->assertNull($contactless->person_id);
        $this->assertSame(1, LeadPerson::count());
    }

    /**
     * Um contacto novo (o email de quem só tinha telefone) é ACRESCENTADO à
     * pessoa; o que ela já tem nunca é reescrito por uma submissão — nem na
     * pessoa, nem na lead aberta, que só preenche o que lhe falta e anota na
     * cronologia o contacto diferente que veio nesta submissão.
     */
    public function test_a_new_contact_detail_is_added_to_the_person_but_nothing_is_overwritten(): void
    {
        // 1.ª: só telefone, sem nome.
        $this->simulate();
        $this->requestContact(['client_email' => '', 'client_name' => ''])->assertSessionHasNoErrors();
        $person = LeadPerson::firstOrFail();
        $lead = Lead::firstOrFail();
        $this->assertNull($person->email);
        $this->assertNull($person->name);
        $this->assertSame('912345678', $person->phone_normalized);
        $this->assertNull($lead->email);

        // 2.ª: mesmo telefone + email + nome → a pessoa ganha o email e o nome; a lead aberta preenche o que lhe faltava.
        $this->simulate(['term_years' => 25]);
        $this->requestContact(['client_name' => 'Maria Exemplo', 'request_email' => true])->assertSessionHasNoErrors();
        $this->assertSame(1, Lead::count());
        $this->assertSame(1, LeadPerson::count());
        $person->refresh();
        $lead->refresh();
        $this->assertSame('maria@example.com', $person->email);
        $this->assertSame('Maria Exemplo', $person->name);
        $this->assertSame('maria@example.com', $lead->email);
        $this->assertSame('Maria Exemplo', $lead->name);

        // 3.ª: mesmo email, OUTRO telefone e outro nome → nada é reescrito; fica anotado na entrada da simulação.
        $this->simulate(['term_years' => 20]);
        $this->requestContact(['client_name' => 'Outra Grafia', 'client_phone' => '966 000 111'])->assertSessionHasNoErrors();
        $this->assertSame(1, Lead::count());
        $this->assertSame(1, LeadPerson::count());
        $person->refresh();
        $lead->refresh();
        $this->assertSame('912345678', $person->phone_normalized);
        $this->assertSame('+351912345678', $person->phone);
        $this->assertSame('Maria Exemplo', $person->name);
        $this->assertSame('+351912345678', $lead->phone);
        $this->assertSame('Maria Exemplo', $lead->name);

        $entry = LeadActivity::where('lead_id', $lead->id)->where('event', 'simulation')->latest('id')->firstOrFail();
        $this->assertSame(3, $entry->meta['submission']);
        $this->assertSame(['+351966000111'], $entry->meta['submitted_contacts']);
        $this->assertStringContainsString('+351966000111', $entry->note);
        $this->assertStringContainsString('a lead mantém os contactos que já tinha', $entry->note);
    }

    /** Email de uma pessoa + telefone de OUTRA: fica a do email, com aviso; ninguém é fundido nem perde nada. */
    public function test_an_email_and_a_phone_that_belong_to_different_people_are_never_merged(): void
    {
        $ana = LeadPerson::resolveFor('ana@example.com', '911111111', 'Ana');
        $bruno = LeadPerson::resolveFor('bruno@example.com', '922222222', 'Bruno');
        $this->assertSame(2, LeadPerson::count());

        Log::spy();
        $resolved = LeadPerson::resolveFor('ana@example.com', '922222222', 'Alguém');

        $this->assertSame($ana->id, $resolved->id);
        $this->assertSame(2, LeadPerson::count());
        $this->assertSame('911111111', $ana->fresh()->phone_normalized);
        $this->assertSame('Ana', $ana->fresh()->name);
        $this->assertSame('922222222', $bruno->fresh()->phone_normalized);
        $this->assertSame('bruno@example.com', $bruno->fresh()->email);
        Log::shouldHaveReceived('warning')->once()->withArgs(function ($message, $context) use ($ana, $bruno) {
            return str_contains($message, 'pessoas diferentes')
                && $context['person_by_email'] === $ana->id
                && $context['person_by_phone'] === $bruno->id;
        });

        // Um contacto que já é de outra pessoa nunca é copiado para esta (seria fundir as duas por uma porta lateral).
        $carla = LeadPerson::resolveFor(null, '933333333', 'Carla');
        $this->assertFalse($carla->addContacts('ana@example.com', null));
        $this->assertNull($carla->fresh()->email);
        $this->assertTrue($carla->addContacts('carla@example.com', '944444444'));
        $this->assertSame('carla@example.com', $carla->fresh()->email);
        $this->assertSame('933333333', $carla->fresh()->phone_normalized, 'o telefone que já tinha fica');
    }

    // ---------------------------------------------------------- detalhe

    /**
     * «Outras leads desta pessoa»: da mais recente para a mais antiga, com
     * link só para o que quem vê pode abrir; o total conta sempre. O bloco
     * da pessoa mostra o que ela tem e qual das leads trouxe cada contacto.
     */
    public function test_the_lead_page_lists_the_persons_other_leads_and_respects_the_viewers_scope(): void
    {
        Notification::fake();
        $ceo = $this->userWithRole('CEO');
        $mara = $this->userWithRole('Consultant');
        $rui = $this->userWithRole('Consultant');

        // 1) Lead pessoal do Rui (só telefone).
        $personal = Lead::create(['source' => 'pessoal', 'name' => 'Cliente do Rui', 'phone' => '912 345 678', 'interest' => 'seguro', 'owner_id' => $rui->id, 'assigned_consultant_id' => $rui->id]);

        // 2) Lead do simulador com telefone + email, atribuída à Mara e fechada por ela.
        $closed = $this->makeSimulatorLead(['name' => null, 'email' => 'maria@example.com', 'phone' => '+351912345678']);
        $this->actingAs($ceo)->patch(route('leads.assign', $closed->id), ['assigned_consultant_id' => $mara->id])->assertSessionHasNoErrors();
        $this->actingAs($mara)->patch(route('leads.move', $closed->id), ['status' => 'perdido'])->assertSessionHasNoErrors();

        // 3) Lead nova do simulador, no centro, só com o email.
        $fresh = $this->makeSimulatorLead(['name' => 'Maria Exemplo', 'email' => 'maria@example.com', 'phone' => null]);

        $this->assertSame(1, LeadPerson::count());
        $person = LeadPerson::firstOrFail();
        $this->assertSame($person->id, $personal->fresh()->person_id);
        $this->assertSame($person->id, $closed->fresh()->person_id);
        $this->assertSame($person->id, $fresh->person_id);

        // A direção vê tudo, da mais recente para a mais antiga.
        $this->actingAs($ceo)
            ->get(route('leads.show', $fresh->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('personLeadsTotal', 2)
                ->has('personLeads', 2)
                ->where('personLeads.0.id', $closed->id)
                ->where('personLeads.0.status', 'perdido')
                ->where('personLeads.0.is_closed', true)
                ->where('personLeads.0.assigned_consultant.name', $mara->name)
                ->where('personLeads.0.origin_label', 'Simulador de Crédito')
                ->where('personLeads.0.closed_at', fn ($closedAt) => $closedAt !== null)
                ->where('personLeads.1.id', $personal->id)
                ->where('personLeads.1.status', 'novo')
                ->where('personLeads.1.origin_label', 'Leads Pessoais')
                ->where('personLeads.1.assigned_consultant.name', $rui->name)
                ->where('personLeads.1.closed_at', null)
                ->where('person.id', $person->id)
                ->where('person.name', 'Cliente do Rui')
                ->where('person.email', 'maria@example.com')
                ->where('person.phone', '+351912345678')
                ->where('person.email_from', $closed->reference())
                ->where('person.phone_from', $personal->reference())
                ->where('person.leads_count', 3));

        // A Mara vê a sua (fechada) e a nova (pool geral, LF-100251), mas não
        // a pessoal do Rui (dona de outro consultor).
        $this->actingAs($mara)
            ->get(route('leads.show', $closed->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('personLeadsTotal', 2)
                ->has('personLeads', 1)
                ->where('personLeads.0.id', $fresh->id)
                ->where('person.email', 'maria@example.com'));
        $this->actingAs($mara)->get(route('leads.show', $fresh->id))->assertOk();
        $this->actingAs($mara)->get(route('leads.show', $personal->id))->assertForbidden();

        // O Rui não vê a fechada da Mara (owned por outro consultor), mas vê a
        // nova (pool geral, LF-100251).
        $this->actingAs($rui)
            ->get(route('leads.show', $personal->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('personLeadsTotal', 2)
                ->has('personLeads', 1)
                ->where('personLeads.0.id', $fresh->id));

        // Depois de a direção atribuir a nova à Mara, ela passa a ver a nova a partir da fechada (e vice-versa).
        $this->actingAs($ceo)->patch(route('leads.assign', $fresh->id), ['assigned_consultant_id' => $mara->id])->assertSessionHasNoErrors();
        $this->actingAs($mara)
            ->get(route('leads.show', $closed->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('personLeadsTotal', 2)
                ->has('personLeads', 1)
                ->where('personLeads.0.id', $fresh->id));

        // Uma lead sem pessoa não tem bloco nenhum.
        $contactless = Lead::create(['source' => 'pessoal', 'name' => 'Sem contacto', 'interest' => 'seguro', 'owner_id' => $rui->id]);
        $this->actingAs($ceo)
            ->get(route('leads.show', $contactless->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('person', null)
                ->where('personLeadsTotal', 0)
                ->has('personLeads', 0));
    }

    // --------------------------------------------------------------- RGPD

    /** Apagar uma lead só leva a pessoa quando era a ÚLTIMA lead dela; a auditoria fica como sempre. */
    public function test_deleting_a_lead_deletes_the_person_only_when_no_other_lead_remains(): void
    {
        $ceo = $this->userWithRole('CEO');
        $first = $this->makeSimulatorLead(['email' => 'ana@example.com', 'phone' => '911111111']);
        $second = $this->makeSimulatorLead(['email' => null, 'phone' => '+351 911 111 111']);
        $stranger = $this->makeSimulatorLead(['email' => 'bruno@example.com', 'phone' => '922222222']);

        $this->assertSame(2, LeadPerson::count());
        $personId = $first->person_id;
        $this->assertSame($personId, $second->person_id);

        $this->actingAs($ceo)->delete(route('leads.destroy', $first->id), ['reason' => 'Pedido RGPD'])->assertRedirect();
        $this->assertDatabaseMissing('leads', ['id' => $first->id]);
        // A pessoa fica: ainda tem outra lead.
        $this->assertDatabaseHas('lead_people', ['id' => $personId]);
        $this->assertSame(1, LeadDeletion::where('lead_id', $first->id)->count());

        $this->actingAs($ceo)->delete(route('leads.destroy', $second->id))->assertRedirect();
        $this->assertDatabaseMissing('leads', ['id' => $second->id]);
        $this->assertDatabaseMissing('lead_people', ['id' => $personId]);
        $this->assertSame(1, LeadDeletion::where('lead_id', $second->id)->count());

        // A outra pessoa não foi tocada.
        $this->assertSame(1, LeadPerson::count());
        $this->assertDatabaseHas('lead_people', ['id' => $stranger->person_id, 'email' => 'bruno@example.com']);
        $this->assertSame(2, LeadDeletion::count());
    }

    // ----------------------------------------------------------- migração

    /**
     * O backfill liga as leads sem pessoa às suas pessoas, agrupando por
     * email OU telefone, uma só vez (idempotente). Uma lead cujo email casa
     * com uma pessoa e o telefone com OUTRA fica com a do email, com aviso
     * — as duas pessoas não se fundem e nenhuma perde o que tinha. Uma lead
     * sem contactos fica sem pessoa.
     */
    public function test_the_backfill_links_existing_leads_to_people_once_and_keeps_conflicting_matches_apart(): void
    {
        $l1 = $this->insertLegacyLead(['email' => 'a@example.com', 'phone' => '911111111']);
        $l2 = $this->insertLegacyLead(['email' => 'A@Example.com', 'phone' => null, 'name' => null]);
        $l3 = $this->insertLegacyLead(['email' => null, 'phone' => '+351 911 111 111']);
        $l4 = $this->insertLegacyLead(['email' => 'b@example.com', 'phone' => '922222222', 'name' => 'Bruno']);
        $l5 = $this->insertLegacyLead(['email' => 'a@example.com', 'phone' => '922222222']);
        $l6 = $this->insertLegacyLead(['email' => null, 'phone' => null, 'name' => 'Sem contacto']);
        $this->assertSame(0, LeadPerson::count());

        Log::spy();
        $stats = $this->migration()->backfill();

        $this->assertSame(['attached' => 5, 'created' => 2, 'conflicts' => 1, 'skipped' => 1], $stats);
        $this->assertSame(2, LeadPerson::count());

        $ana = LeadPerson::where('email', 'a@example.com')->firstOrFail();
        $bruno = LeadPerson::where('email', 'b@example.com')->firstOrFail();
        $this->assertSame('911111111', $ana->phone_normalized);
        $this->assertSame('+351911111111', $ana->phone);
        $this->assertSame('Lead Antiga', $ana->name);
        $this->assertSame('922222222', $bruno->phone_normalized);
        $this->assertSame('Bruno', $bruno->name);

        foreach ([$l1, $l2, $l3, $l5] as $id) {
            $this->assertSame($ana->id, (int) DB::table('leads')->where('id', $id)->value('person_id'), "lead {$id}");
        }
        $this->assertSame($bruno->id, (int) DB::table('leads')->where('id', $l4)->value('person_id'));
        $this->assertNull(DB::table('leads')->where('id', $l6)->value('person_id'));

        Log::shouldHaveReceived('warning')->once()->withArgs(function ($message, $context) use ($l5, $ana, $bruno) {
            return str_contains($message, 'pessoas diferentes')
                && $context['lead_id'] === $l5
                && $context['person_by_email'] === $ana->id
                && $context['person_by_phone'] === $bruno->id;
        });

        // Idempotente: correr outra vez (o backfill e o up() inteiro) não muda nada.
        $this->assertSame(['attached' => 0, 'created' => 0, 'conflicts' => 0, 'skipped' => 1], $this->migration()->backfill());
        $this->migration()->up();
        $this->assertSame(2, LeadPerson::count());
        $this->assertSame($ana->id, (int) DB::table('leads')->where('id', $l5)->value('person_id'));
        $this->assertSame('911111111', $ana->fresh()->phone_normalized);

        // Uma lead nova depois da migração já nasce ligada (pelo modelo) — e à pessoa certa.
        $later = Lead::create(['source' => 'pessoal', 'name' => 'Depois', 'email' => 'b@example.com', 'interest' => 'seguro']);
        $this->assertSame($bruno->id, $later->person_id);
        $this->assertSame(2, LeadPerson::count());
    }

    // ------------------------------------------------ revisão v2 (05/09)

    /**
     * Revisão v2 do #286 — o LeadCaptureService grava «Sem nome» numa
     * captura pública sem nome. Isso é um marcador da LEAD: a pessoa não
     * pode nascer batizada «Sem nome» (o nome só se acrescenta quando falta,
     * por isso ficava assim para sempre — e a migração fazia o mesmo).
     */
    public function test_a_public_capture_without_a_name_never_brands_the_person_sem_nome(): void
    {
        $captured = LeadCaptureService::capture([
            'source' => 'microsite',
            'interest' => 'seguro',
            'name' => '',
            'email' => 'maria@example.com',
            'phone' => '912345678',
            'owner_id' => null,
        ]);
        $this->assertSame(Lead::PLACEHOLDER_NAME, $captured->name, 'a lead mantém o marcador de sempre');
        $person = LeadPerson::findOrFail($captured->person_id);
        $this->assertNull($person->name, 'a pessoa não é «Sem nome»');
        $this->assertSame('maria@example.com', $person->displayName());

        // A pessoa volta pelo simulador, agora com nome: fica com ele.
        $this->simulate();
        $this->requestContact(['client_name' => 'Maria Exemplo'])->assertSessionHasNoErrors();
        $this->assertSame(1, LeadPerson::count());
        $this->assertSame('Maria Exemplo', $person->fresh()->name);

        // Idem no backfill: uma lead antiga «Sem nome» não dá nome à pessoa; a seguinte com nome dá.
        $this->insertLegacyLead(['email' => 'b@example.com', 'phone' => '922222222', 'name' => 'Sem nome']);
        $this->insertLegacyLead(['email' => 'b@example.com', 'phone' => null, 'name' => 'Bruno']);
        $this->migration()->backfill();
        $bruno = LeadPerson::where('email', 'b@example.com')->firstOrFail();
        $this->assertSame('Bruno', $bruno->name);
    }

    /**
     * Revisão v2 do #286 — o bloco «Pessoa» só mostra os contactos que vêm
     * de leads que quem vê pode ABRIR. Um telefone partilhado (casal,
     * escritório) junta duas pessoas reais numa só: sem isto, a consultora
     * de uma estrutura via o email e o nome do cliente de OUTRA estrutura
     * (a lead do Rui), que o Centro de Leads lhe esconde. O que fica de fora
     * conta em `hidden_contacts`; a direção vê tudo.
     */
    public function test_the_person_card_only_shows_contacts_carried_by_leads_the_viewer_can_open(): void
    {
        $ceo = $this->userWithRole('CEO');
        $rui = $this->userWithRole('Consultant');
        $mara = $this->userWithRole('Consultant');

        $ruis = Lead::create(['source' => 'pessoal', 'name' => 'João Silva', 'email' => 'joao@example.com', 'phone' => '912 345 678', 'interest' => 'seguro', 'owner_id' => $rui->id, 'assigned_consultant_id' => $rui->id]);
        $maras = $this->makeSimulatorLead(['name' => null, 'email' => null, 'phone' => '+351912345678']);
        $this->actingAs($ceo)->patch(route('leads.assign', $maras->id), ['assigned_consultant_id' => $mara->id])->assertSessionHasNoErrors();

        $this->assertSame(1, LeadPerson::count());
        $person = LeadPerson::firstOrFail();
        $this->assertSame('joao@example.com', $person->email);
        $this->assertSame('João Silva', $person->name);

        // A Mara só pode abrir a sua: vê o telefone (que a sua lead tem), nem o email nem o nome do cliente do Rui.
        $this->actingAs($mara)
            ->get(route('leads.show', $maras->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('person.id', $person->id)
                ->where('person.name', null)
                ->where('person.email', null)
                ->where('person.email_from', null)
                ->where('person.phone', '+351912345678')
                ->where('person.phone_from', $maras->reference())
                ->where('person.display_name', '+351912345678')
                ->where('person.hidden_contacts', 1)
                ->where('person.leads_count', 2)
                ->where('personLeadsTotal', 1)
                ->has('personLeads', 0));

        // O Rui, a partir da sua, vê os seus três dados (a lead dele trouxe-os todos).
        $this->actingAs($rui)
            ->get(route('leads.show', $ruis->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('person.name', 'João Silva')
                ->where('person.email', 'joao@example.com')
                ->where('person.email_from', $ruis->reference())
                ->where('person.phone_from', $ruis->reference())
                ->where('person.hidden_contacts', 0));

        // A direção abre tudo: vê tudo, com a origem de cada contacto.
        $this->actingAs($ceo)
            ->get(route('leads.show', $maras->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('person.name', 'João Silva')
                ->where('person.email', 'joao@example.com')
                ->where('person.email_from', $ruis->reference())
                ->where('person.phone_from', $ruis->reference())
                ->where('person.hidden_contacts', 0)
                ->has('personLeads', 1));
    }

    /**
     * Revisão v2 do #286 — RGPD: apagar uma lead tira da pessoa o que só
     * essa lead lhe tinha trazido. Sem isto o email da lead apagada ficava
     * vivo em lead_people enquanto a pessoa tivesse outra lead (só com
     * telefone) — um apagamento a fingir.
     */
    public function test_deleting_a_lead_strips_from_the_person_the_contacts_only_that_lead_supplied(): void
    {
        $ceo = $this->userWithRole('CEO');
        $withEmail = $this->makeSimulatorLead(['name' => 'Ana Silva', 'email' => 'ana@example.com', 'phone' => '911111111']);
        $phoneOnly = $this->makeSimulatorLead(['name' => 'A. Silva', 'email' => null, 'phone' => '+351 911 111 111']);

        $person = LeadPerson::firstOrFail();
        $this->assertSame(1, LeadPerson::count());
        $this->assertSame('ana@example.com', $person->email);
        $this->assertSame('Ana Silva', $person->name);

        $this->actingAs($ceo)->delete(route('leads.destroy', $withEmail->id), ['reason' => 'Pedido RGPD'])->assertRedirect();

        $person->refresh();
        $this->assertNull($person->email, 'o email só existia na lead apagada');
        $this->assertSame('911111111', $person->phone_normalized, 'o telefone continua na outra lead');
        $this->assertSame('A. Silva', $person->name, 'o nome passa a ser o da lead que resta');
        $this->assertSame(0, LeadPerson::where('email', 'ana@example.com')->count());
        $this->assertSame($person->id, $phoneOnly->fresh()->person_id);

        // O email apagado não volta a ligar ninguém a esta pessoa: uma lead só com ele é uma pessoa NOVA.
        $again = $this->makeSimulatorLead(['name' => null, 'email' => 'ana@example.com', 'phone' => null]);
        $this->assertNotSame($person->id, $again->person_id);
        $this->assertSame(2, LeadPerson::count());
        $this->assertNull($person->fresh()->email);
    }

    /**
     * Revisão v2 do #286 — duas primeiras submissões da mesma pessoa em
     * simultâneo: a segunda não vê a pessoa da primeira e tenta criar outra.
     * O índice único recusa, e resolveFor() devolve a que já existe. A
     * corrida simula-se inserindo a «outra» pessoa mesmo antes do INSERT.
     */
    public function test_two_simultaneous_first_submissions_end_up_with_one_person(): void
    {
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasIndex('lead_people', ['email'], 'unique'));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasIndex('lead_people', ['phone_normalized'], 'unique'));

        $raced = false;
        LeadPerson::creating(function (LeadPerson $person) use (&$raced) {
            if ($person->email === 'race@example.com' && ! $raced) {
                $raced = true;
                DB::table('lead_people')->insert([
                    'name' => 'Primeira', 'email' => 'race@example.com', 'phone' => '+351933333333',
                    'phone_normalized' => '933333333', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        $person = LeadPerson::resolveFor('race@example.com', '933333333', 'Segunda');

        $this->assertTrue($raced);
        $this->assertSame(1, LeadPerson::count());
        $this->assertSame('Primeira', $person->name);
        $this->assertSame('race@example.com', $person->email);

        // Pelo telefone, idem — e uma inserção direta duplicada é recusada pela base.
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('lead_people')->insert(['phone_normalized' => '933333333', 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Revisão v2 do #286 — a migração do índice único funde primeiro o que
     * já estivesse duplicado (só possível pela corrida que o índice passa a
     * impedir): as leads passam para a pessoa mais antiga e a outra sai.
     */
    public function test_the_unique_index_migration_collapses_duplicated_people_first(): void
    {
        $migration = require database_path('migrations/2026_09_05_120100_add_unique_contacts_to_lead_people.php');
        $migration->down();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasIndex('lead_people', ['email'], 'unique'));

        $keep = DB::table('lead_people')->insertGetId(['name' => 'Ana', 'email' => 'ana@example.com', 'phone' => '+351911111111', 'phone_normalized' => '911111111', 'created_at' => now(), 'updated_at' => now()]);
        $dupe = DB::table('lead_people')->insertGetId(['name' => 'Ana 2', 'email' => 'ana@example.com', 'phone' => null, 'phone_normalized' => null, 'created_at' => now(), 'updated_at' => now()]);
        $other = DB::table('lead_people')->insertGetId(['name' => 'Bruno', 'email' => 'bruno@example.com', 'phone' => null, 'phone_normalized' => null, 'created_at' => now(), 'updated_at' => now()]);
        $leadOfDupe = $this->insertLegacyLead(['email' => 'ana@example.com', 'phone' => null, 'person_id' => $dupe]);
        $leadOfOther = $this->insertLegacyLead(['email' => 'bruno@example.com', 'phone' => null, 'person_id' => $other]);

        Log::spy();
        $migration->up();

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasIndex('lead_people', ['email'], 'unique'));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasIndex('lead_people', ['phone_normalized'], 'unique'));
        $this->assertSame(2, LeadPerson::count());
        $this->assertDatabaseHas('lead_people', ['id' => $keep, 'email' => 'ana@example.com']);
        $this->assertDatabaseMissing('lead_people', ['id' => $dupe]);
        $this->assertSame($keep, (int) DB::table('leads')->where('id', $leadOfDupe)->value('person_id'));
        $this->assertSame($other, (int) DB::table('leads')->where('id', $leadOfOther)->value('person_id'));
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context) => str_contains($message, 'duplicadas') && $context['kept'] === $keep && $context['removed'] === [$dupe]);

        // Idempotente: correr outra vez não muda nada.
        $migration->up();
        $this->assertSame(2, LeadPerson::count());
    }
}
