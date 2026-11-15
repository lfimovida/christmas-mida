<?php

namespace Tests\Feature;

use App\Http\Controllers\MicrositeController;
use App\Models\Lead;
use App\Models\Simulation;
use App\Models\User;
use App\Notifications\NewLeadCreatedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100313 — o microsite fala com o consultor e simula para o cesto dele.
 *
 *  (a) O botão WhatsApp do microsite abre o número do perfil do dono
 *      (users.phone_number), normalizado para o wa.me, com o número da
 *      empresa como recurso.
 *  (b) Os quatro simuladores públicos aceitam ?consultor={slug}: resolvido no
 *      servidor com a guarda do microsite (slug + papel MICROSITE_ROLES), a
 *      lead nasce source=microsite, com owner e consultor = o agente; slug
 *      inválido ou de quem já não vende → Centro de Leads, sem erro.
 */
class MicrositeSimulatorLeadTest extends TestCase
{
    use RefreshDatabase;

    private const VH_SOAP_OK = '<?xml version="1.0" encoding="utf-8"?>'
        . '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
        . '<ObterResultadosSimulacaoRVHObjJsonResponse xmlns="http://tempuri.org/">'
        . '<ObterResultadosSimulacaoRVHObjJsonResult>'
        . '<Sucesso>true</Sucesso><PremioTotalAnual>123.45</PremioTotalAnual><PremioTotalFracionado>10.29</PremioTotalFracionado>'
        . '</ObterResultadosSimulacaoRVHObjJsonResult>'
        . '</ObterResultadosSimulacaoRVHObjJsonResponse></soap:Body></soap:Envelope>';

    private const EMAIL = 'visitante.microsite@exemplo.pt';
    private const PHONE = '913 456 789';

    private const VP_PAYLOAD = [
        'numberOfInsurances' => 1, 'birthDay1Insurance' => '1980-05-01', 'capital' => 150000, 'deadLine' => 30,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'Consultant', 'TeamDirector', 'Inactive', 'MarketingDirector'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        // A Real Vida nunca é chamada.
        Http::fake([
            '*authentication/authenticate*' => Http::response(['token' => 'fake-token'], 200),
            '*apiSimuladorRH*' => Http::response(self::VH_SOAP_OK, 200, ['Content-Type' => 'text/xml']),
            '*' => Http::response(['sucesso' => true, 'premioTotalAnual' => 123.45, 'premiumTotal' => 123.45], 200),
        ]);
    }

    private function makeAgent(string $name, string $role = 'Consultant', ?string $phone = null): User
    {
        $agent = User::factory()->create(['name' => $name, 'phone_number' => $phone]);
        $agent->assignRole($role);
        if (! $agent->microsite_slug) {
            // Papéis fora da estrutura comercial não ganham slug sozinhos: é o
            // caso de um slug antigo de quem passou para o back-office.
            $agent->forceFill(['microsite_slug' => User::generateUniqueMicrositeSlug($agent->name, $agent->id)])->save();
        }

        return $agent->fresh();
    }

    // --- (b) GET: a página do simulador recebe o consultor ------------------

    public function test_get_with_a_valid_slug_gives_the_page_the_consultant(): void
    {
        // Dois slugs que só diferem no último carácter: um match por prefixo
        // devolveria o agente errado.
        $this->makeAgent('Ana Costas');
        $agent = $this->makeAgent('Ana Costa');
        $this->assertSame('ana-costa', $agent->microsite_slug);

        $page = $this->get(route('simulate.vp.public', ['consultor' => 'ana-costa']))
            ->assertOk()
            ->viewData('page');

        $this->assertSame(['slug' => 'ana-costa', 'name' => 'Ana Costa'], $page['props']['consultor']);
    }

    public function test_get_with_a_slug_of_someone_no_longer_selling_gives_no_consultant(): void
    {
        $former = $this->makeAgent('Rui Back Office', 'MarketingDirector');
        $this->assertNotEmpty($former->microsite_slug);

        $page = $this->get(route('simulate.health.public', ['consultor' => $former->microsite_slug]))
            ->assertOk()
            ->viewData('page');

        $this->assertSame('health', $page['props']['type']);
        $this->assertArrayHasKey('consultor', $page['props']);
        $this->assertNull($page['props']['consultor']);
    }

    // --- (b) POST: a lead fica no cesto do consultor ------------------------

    public function test_post_with_a_valid_slug_creates_a_microsite_lead_owned_by_the_agent(): void
    {
        $this->makeAgent('Ana Costas');
        $agent = $this->makeAgent('Ana Costa');

        $this->postJson(
            route('simulate-vp-public', ['consultor' => 'ana-costa']),
            self::VP_PAYLOAD + ['email' => self::EMAIL, 'phone' => self::PHONE],
        )->assertOk()->assertJson(['success' => true]);

        $lead = Lead::sole();
        $this->assertSame((int) Simulation::sole()->lead_id, $lead->id);
        $this->assertSame('microsite', $lead->source);
        $this->assertSame($agent->id, (int) $lead->owner_id);
        $this->assertSame($agent->id, (int) $lead->assigned_consultant_id);
        $this->assertSame('none', $lead->pool_state);
        $this->assertSame(self::EMAIL, $lead->email);
    }

    public function test_post_with_a_slug_of_someone_without_a_microsite_role_goes_to_the_central_pool(): void
    {
        // O slug existe e aponta para um utilizador real: só a guarda de papel
        // o separa de uma lead com dono.
        $former = $this->makeAgent('Rui Back Office', 'MarketingDirector');

        $this->postJson(
            route('simulate-vp-public', ['consultor' => $former->microsite_slug]),
            self::VP_PAYLOAD + ['email' => self::EMAIL, 'phone' => self::PHONE],
        )->assertOk()->assertJson(['success' => true]);

        $lead = Lead::sole();
        $this->assertSame((int) Simulation::sole()->lead_id, $lead->id);
        $this->assertSame('centro_lf', $lead->source);
        $this->assertSame(Lead::CHANNEL_SITE_INSURANCE_SIMULATOR, $lead->capture_channel);
        $this->assertSame('pool', $lead->pool_state);
        $this->assertNull($lead->owner_id);
        $this->assertNull($lead->assigned_consultant_id);
    }

    public function test_post_with_an_unknown_slug_goes_to_the_central_pool(): void
    {
        $this->makeAgent('Ana Costa');

        $this->postJson(
            route('simulate-vp-public', ['consultor' => 'ana-cost']),
            self::VP_PAYLOAD + ['email' => self::EMAIL, 'phone' => self::PHONE],
        )->assertOk()->assertJson(['success' => true]);

        $lead = Lead::sole();
        $this->assertSame('centro_lf', $lead->source);
        $this->assertSame('pool', $lead->pool_state);
        $this->assertNull($lead->owner_id);
        $this->assertNull($lead->assigned_consultant_id);
    }

    public function test_an_id_sent_by_the_client_is_never_trusted(): void
    {
        $agent = $this->makeAgent('Ana Costa');

        $this->postJson(
            route('simulate-vp-public', ['consultor' => ['id' => $agent->id]]),
            self::VP_PAYLOAD + ['email' => self::EMAIL, 'phone' => self::PHONE, 'owner_id' => $agent->id],
        )->assertOk();

        $lead = Lead::sole();
        $this->assertSame('centro_lf', $lead->source);
        $this->assertNull($lead->owner_id);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('publicInsuranceSimulators')]
    public function test_every_public_simulator_carries_the_consultant(string $route, string $type, array $payload): void
    {
        $agent = $this->makeAgent('Ana Costa');

        $this->postJson(
            route($route, ['consultor' => $agent->microsite_slug]),
            $payload + ['email' => self::EMAIL, 'phone' => self::PHONE],
        )->assertOk();

        $this->assertSame($type, Simulation::sole()->simulation_type);
        $lead = Lead::sole();
        $this->assertSame('microsite', $lead->source);
        $this->assertSame($agent->id, (int) $lead->owner_id);
        $this->assertSame($agent->id, (int) $lead->assigned_consultant_id);
    }

    public static function publicInsuranceSimulators(): array
    {
        return [
            'Vida Pleno' => ['simulate-vp-public', 'vp', self::VP_PAYLOAD],
            'Vida Habitação' => ['simulate-vh-public', 'vh', self::VP_PAYLOAD],
            'Saúde' => ['simulate-health-public', 'health', [
                'birthDate' => '1980-05-01', 'policyHolderAge' => 46, 'amount' => 25000,
            ]],
            'Acidentes Pessoais' => ['simulate-personal-accidents-public', 'personal-accidents', [
                'birthday' => '1980-05-01', 'professionCode' => 42, 'payment' => 65, 'version' => 29,
            ]],
        ];
    }

    public function test_the_contact_preference_modal_creates_the_lead_for_the_consultant(): void
    {
        // Fluxo actual (LF-100257): o quote corre sem contacto e a lead nasce
        // na caixa «contacte-me», que só manda o token da simulação.
        $agent = $this->makeAgent('Ana Costa');
        Notification::fake();

        $token = $this->postJson(
            route('simulate-vp-public', ['consultor' => $agent->microsite_slug]),
            self::VP_PAYLOAD + ['email' => '', 'phone' => ''],
        )->assertOk()->json('simulation_token');
        $this->assertSame(0, Lead::count());

        $this->postJson(route('simulations.update-contact', $token), [
            'wants_contact' => true,
            'email' => self::EMAIL,
            'phone' => self::PHONE,
            'marketing_consent' => false,
        ])->assertOk();

        $lead = Lead::sole();
        $this->assertSame((int) Simulation::sole()->lead_id, $lead->id);
        $this->assertSame('microsite', $lead->source);
        $this->assertSame($agent->id, (int) $lead->owner_id);
        $this->assertSame($agent->id, (int) $lead->assigned_consultant_id);
        // O dono é avisado. LF-100369 D13: uma só notificação por pessoa e por
        // pedido — o «quer ser contactado» deste mesmo pedido já o avisa, por
        // isso o «Nova Lead» não se soma.
        Notification::assertSentToTimes($agent, \App\Notifications\LeadWantsContactNotification::class, 1);
        Notification::assertNotSentTo($agent, NewLeadCreatedNotification::class);
    }

    // --- (a) + cartões: a página do microsite -------------------------------

    public function test_microsite_whatsapp_opens_the_agent_phone_normalised_for_wa_me(): void
    {
        $agent = $this->makeAgent('Ana Costa', 'Consultant', '912 345 678');

        $page = $this->get(route('microsite.show', $agent->microsite_slug))->assertOk()->viewData('page');

        $this->assertSame('351912345678', $page['props']['agent']['whatsapp']);
        // LF-1594: o papel sai como rótulo (nunca o nome interno do papel).
        $this->assertSame('Consultor Exclusivo', $page['props']['agent']['roleLabel']);
        // Nenhum outro campo do utilizador sai para a página pública.
        $this->assertSame(['name', 'photo', 'slug', 'roleLabel', 'whatsapp'], array_keys($page['props']['agent']));
    }

    public function test_microsite_whatsapp_keeps_an_international_number_and_drops_the_00(): void
    {
        $agent = $this->makeAgent('Ana Costa', 'Consultant', '0034 612 345 678');

        $page = $this->get(route('microsite.show', $agent->microsite_slug))->assertOk()->viewData('page');

        $this->assertSame('34612345678', $page['props']['agent']['whatsapp']);
    }

    public function test_microsite_whatsapp_falls_back_to_the_company_number(): void
    {
        $withPhone = $this->makeAgent('Ana Costa', 'Consultant', '912 345 678');
        $withoutPhone = $this->makeAgent('Rita Lopes', 'Consultant', null);
        $junkPhone = $this->makeAgent('Rita Lopez', 'Consultant', '123');

        $whatsapp = fn (User $u) => $this->get(route('microsite.show', $u->microsite_slug))
            ->assertOk()->viewData('page')['props']['agent']['whatsapp'];

        $this->assertSame('351912345678', $whatsapp($withPhone));
        $this->assertSame(MicrositeController::COMPANY_WHATSAPP, $whatsapp($withoutPhone));
        $this->assertSame(MicrositeController::COMPANY_WHATSAPP, $whatsapp($junkPhone));
    }

    public function test_microsite_product_cards_link_to_the_simulator_with_the_owner_slug(): void
    {
        $agent = $this->makeAgent('Ana Costa');

        $urls = $this->get(route('microsite.show', $agent->microsite_slug))
            ->assertOk()->viewData('page')['props']['simulatorUrls'];

        $this->assertSame(route('simulate.vp.public', ['consultor' => 'ana-costa']), $urls['vida_pleno']);
        $this->assertSame(route('simulate.vh.public', ['consultor' => 'ana-costa']), $urls['seguro_credito_habitacao']);
        $this->assertSame(route('simulate.health.public', ['consultor' => 'ana-costa']), $urls['saude']);
        $this->assertSame(route('simulate.personal-accidents.public', ['consultor' => 'ana-costa']), $urls['acidentes_pessoais']);
        // Sem simulador público: o cartão continua a levar ao formulário.
        $this->assertArrayNotHasKey('intermediacao_credito', $urls);
    }

    // --- Revisão do #381 ----------------------------------------------------

    private function emailType(string $key, bool $enabled): void
    {
        $type = \App\Models\EmailNotificationType::firstOrCreate(
            ['key' => $key],
            ['name' => $key, 'category' => 'leads', 'is_active' => true],
        );
        \App\Models\EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled' => $enabled,
                'recipient_type' => 'roles',
                'recipient_roles' => [],
                'recipient_emails' => [],
                'include_supervisor' => false,
                'include_assigned' => false,
            ],
        );
    }

    /**
     * Contacto no passo 1 (a lead nasce com o quote) e depois o «sim» na caixa
     * «contacte-me». É o caminho em que a nota «Pediu para ser contactado» e o
     * aviso lead_wants_contact chegam à lead: no fluxo só-caixa, o
     * updateContactPreference lê $simulation->lead antes de o lead_id existir
     * (defeito de main, fora deste PR — ver o comentário da revisão no #381).
     */
    private function simulateWithContactThenSayYes(User $agent, string $email): void
    {
        $token = $this->postJson(
            route('simulate-vp-public', ['consultor' => $agent->microsite_slug]),
            self::VP_PAYLOAD + ['email' => $email, 'phone' => ''],
        )->assertOk()->json('simulation_token');

        $this->postJson(route('simulations.update-contact', $token), [
            'wants_contact' => true,
        ])->assertOk();
    }

    public function test_an_inactive_agent_keeps_no_microsite_and_gets_no_lead_even_with_a_selling_role(): void
    {
        $agent = $this->makeAgent('Ana Costa');

        // Âncora: activo, a página abre e o simulador reconhece-o.
        $this->get(route('microsite.show', 'ana-costa'))->assertOk();
        $this->assertSame('ana-costa', $this->get(route('simulate.vp.public', ['consultor' => 'ana-costa']))
            ->viewData('page')['props']['consultor']['slug']);

        // Inactive ao lado do papel comercial (assignRole não tira o outro):
        // o login já o recusa; o microsite e as leads também.
        $agent->assignRole('Inactive');
        $this->assertTrue($agent->fresh()->hasAnyRole(User::MICROSITE_ROLES));

        $this->get(route('microsite.show', 'ana-costa'))->assertNotFound();
        $this->assertNull($this->get(route('simulate.vp.public', ['consultor' => 'ana-costa']))
            ->viewData('page')['props']['consultor']);

        $this->postJson(
            route('simulate-vp-public', ['consultor' => 'ana-costa']),
            self::VP_PAYLOAD + ['email' => self::EMAIL, 'phone' => self::PHONE],
        )->assertOk();

        $lead = Lead::sole();
        $this->assertSame('centro_lf', $lead->source);
        $this->assertNull($lead->owner_id);
    }

    public function test_an_archived_agent_slug_sends_the_simulation_to_the_centre(): void
    {
        // O arquivo real (StaffController::archive) é syncRoles(['Inactive']):
        // o slug fica na coluna, mas deixa de ser de alguém que vende.
        $agent = $this->makeAgent('Ana Costa');
        $agent->syncRoles(['Inactive']);
        $this->assertSame('ana-costa', $agent->fresh()->microsite_slug);

        $this->get(route('microsite.show', 'ana-costa'))->assertNotFound();
        $this->postJson(
            route('simulate-vp-public', ['consultor' => 'ana-costa']),
            self::VP_PAYLOAD + ['email' => self::EMAIL, 'phone' => self::PHONE],
        )->assertOk();

        $this->assertSame('centro_lf', Lead::sole()->source);
    }

    public function test_the_same_visitor_keeps_one_lead_per_consultant_and_the_centre_never_takes_it(): void
    {
        $agent = $this->makeAgent('Ana Costa');

        foreach ([1, 2] as $i) {
            $this->postJson(
                route('simulate-vp-public', ['consultor' => 'ana-costa']),
                self::VP_PAYLOAD + ['email' => self::EMAIL, 'phone' => self::PHONE],
            )->assertOk();
        }

        // Âncora: as duas simulações ficaram na MESMA lead do consultor (dedupe
        // por dono, #370), não em duas.
        $mine = Lead::sole();
        $this->assertSame('microsite', $mine->source);
        $this->assertSame($agent->id, (int) $mine->owner_id);
        $this->assertSame([$mine->id, $mine->id], Simulation::orderBy('id')->pluck('lead_id')->map(fn ($v) => (int) $v)->all());

        // Sem consultor, a mesma pessoa vai para o centro numa lead nova: o
        // dedupe do centro (LF-100248) nunca reaproveita a lead de um consultor.
        $this->postJson(route('simulate-vp-public'), self::VP_PAYLOAD + ['email' => self::EMAIL, 'phone' => self::PHONE])
            ->assertOk();

        $this->assertSame(2, Lead::count());
        $centre = Lead::where('id', '!=', $mine->id)->sole();
        $this->assertSame('centro_lf', $centre->source);
        $this->assertNull($centre->owner_id);
        $this->assertSame($agent->id, (int) $mine->fresh()->owner_id);
    }

    public function test_the_contact_request_note_lands_on_the_consultant_lead_as_microsite(): void
    {
        $agent = $this->makeAgent('Ana Costa');

        $this->simulateWithContactThenSayYes($agent, self::EMAIL);

        $lead = Lead::sole();
        $this->assertSame($agent->id, (int) $lead->owner_id);
        $note = $lead->activities()->where('event', 'note')->where('note', 'like', 'Pediu para ser contactado%')->sole();
        $this->assertSame('microsite', $note->meta['source']);
        $this->assertSame(Simulation::sole()->id, $note->meta['simulation_id']);
    }

    public function test_the_consultant_email_obeys_the_email_settings_but_the_bell_stays(): void
    {
        $agent = $this->makeAgent('Ana Costa');
        Notification::fake();

        // Âncora: com os dois tipos ligados, o consultor recebe email e sino.
        $this->emailType('new_lead_created', true);
        $this->emailType('lead_wants_contact', true);
        $this->simulateWithContactThenSayYes($agent, 'primeiro.visitante@exemplo.pt');

        foreach ([NewLeadCreatedNotification::class, \App\Notifications\LeadWantsContactNotification::class] as $class) {
            Notification::assertSentTo($agent, $class, fn ($n, array $channels) => in_array('mail', $channels, true)
                && in_array('database', $channels, true));
        }

        // Desligados nas Definições de Email: nenhum email ao consultor, o
        // sino continua.
        Notification::fake();
        $this->emailType('new_lead_created', false);
        $this->emailType('lead_wants_contact', false);
        $this->simulateWithContactThenSayYes($agent, 'segundo.visitante@exemplo.pt');

        foreach ([NewLeadCreatedNotification::class, \App\Notifications\LeadWantsContactNotification::class] as $class) {
            Notification::assertSentTo($agent, $class, fn ($n, array $channels) => $channels === ['database']);
            Notification::assertNotSentTo($agent, $class, fn ($n, array $channels) => in_array('mail', $channels, true));
        }
    }
}
