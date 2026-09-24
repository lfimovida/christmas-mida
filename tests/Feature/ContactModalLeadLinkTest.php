<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Simulation;
use App\Models\User;
use App\Notifications\LeadWantsContactNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Modal de contacto: a lead criada (ou reencontrada) a partir do modal
 * «Sim, quero ser contactado» numa simulação feita sem contacto fica ligada à
 * simulação durante o resto do pedido.
 *
 * Defeito: updateContactPreference copiava a simulação bloqueada para
 * $simulation ANTES de captureSimulationLead gravar o lead_id. A lead ficava
 * ligada na base de dados, mas $simulation->lead era null no resto do pedido:
 * a nota «Pediu para ser contactado» nunca era escrita e o consultor que já
 * tinha a lead nunca recebia o aviso lead_wants_contact. As leads do passo 1
 * não eram afectadas.
 */
class ContactModalLeadLinkTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'modal.contacto@exemplo.pt';
    private const PHONE = '+351 912 000 319';

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'SuperAdmin', 'CEO', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator',
            'OperationsDirector', 'NationalCoordinator', 'FinancialDirector',
            'AdministrativeCoordinator', 'MarketingDirector', 'AcademyDirector',
            'CreditManager', 'CreditTeamManager', 'NorthCoordinator', 'SouthCoordinator',
            'Trainer', 'Trainee', 'RealEstateManager', 'RealEstateAgent', 'Inactive',
        ] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        // A Real Vida nunca é chamada.
        Http::fake([
            '*authentication/authenticate*' => Http::response(['token' => 'fake-token'], 200),
            '*' => Http::response([
                'sucesso' => true,
                'premioTotalAnual' => 123.45,
                'premiumTotal' => 123.45,
            ], 200),
        ]);
    }

    private function simulateVp(array $contact): string
    {
        return $this->postJson(route('simulate-vp-public'), array_merge([
            'numberOfInsurances' => 1,
            'birthDay1Insurance' => '1980-05-01',
            'capital' => 150000,
            'deadLine' => 30,
        ], $contact))->assertOk()->json('simulation_token');
    }

    private function contactNotes(Lead $lead): int
    {
        return $lead->activities()->where('note', 'like', 'Pediu para ser contactado%Vida Pleno%')->count();
    }

    public function test_a_lead_created_by_the_modal_gets_the_contact_request_note(): void
    {
        Notification::fake();
        $token = $this->simulateVp(['email' => '', 'phone' => '']);
        $this->assertSame(0, Lead::count());

        $this->postJson(route('simulations.update-contact', $token), [
            'wants_contact' => true,
            'phone' => self::PHONE,
        ])->assertOk();

        $lead = Lead::sole();
        $this->assertSame($lead->id, (int) Simulation::sole()->lead_id);
        $this->assertSame(Lead::CHANNEL_SITE_INSURANCE_SIMULATOR, $lead->capture_channel);
        $this->assertSame(1, $this->contactNotes($lead));
    }

    public function test_the_consultant_holding_the_lead_the_modal_finds_is_told(): void
    {
        // Lead do formulário «Vamos falar?» já entregue a um consultor.
        config(['mail.contact.contact' => 'geral@lfimovida.pt', 'mail.default' => 'array']);
        $this->post(route('contact.store'), [
            'name' => 'Ana Silva', 'phone' => self::PHONE, 'email' => self::EMAIL,
            'message' => 'Gostaria de mais informações.',
        ])->assertSessionHasNoErrors();
        $lead = Lead::sole();
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');
        // Um segundo consultor, que não tem a lead: o aviso não é para ele.
        $bystander = User::factory()->create();
        $bystander->assignRole('Consultant');
        $lead->forceFill(['assigned_consultant_id' => $consultant->id])->save();

        $token = $this->simulateVp(['email' => '', 'phone' => '']);

        Notification::fake();
        $this->postJson(route('simulations.update-contact', $token), [
            'wants_contact' => true,
            'email' => self::EMAIL,
            'phone' => self::PHONE,
        ])->assertOk();

        $this->assertSame(1, Lead::count());
        $this->assertSame($lead->id, (int) Simulation::sole()->lead_id);
        // Ao consultor que tem a lead, uma só vez; a mais ninguém.
        Notification::assertSentToTimes($consultant, LeadWantsContactNotification::class, 1);
        Notification::assertNotSentTo($bystander, LeadWantsContactNotification::class);
        $this->assertSame(1, $this->contactNotes($lead));
    }

    public function test_a_microsite_lead_created_by_the_modal_is_noted_and_its_consultant_told(): void
    {
        // LF-100313 + LF-100319: simulação aberta a partir do microsite
        // (?consultor={slug}) e feita sem contacto; o contacto chega no modal.
        // Dois slugs que só diferem no último carácter: o aviso tem de ir ao
        // dono do slug, não ao vizinho.
        $decoy = $this->makeAgent('Ana Costas');
        $agent = $this->makeAgent('Ana Costa');
        $this->assertSame('ana-costa', $agent->microsite_slug);

        $token = $this->postJson(route('simulate-vp-public', ['consultor' => 'ana-costa']), [
            'numberOfInsurances' => 1,
            'birthDay1Insurance' => '1980-05-01',
            'capital' => 150000,
            'deadLine' => 30,
            'email' => '',
            'phone' => '',
        ])->assertOk()->json('simulation_token');
        $this->assertSame(0, Lead::count());

        Notification::fake();
        $this->postJson(route('simulations.update-contact', $token), [
            'wants_contact' => true,
            'email' => self::EMAIL,
        ])->assertOk();

        $lead = Lead::sole();
        $this->assertSame($lead->id, (int) Simulation::sole()->lead_id);
        $this->assertSame('microsite', $lead->source);
        $this->assertSame($agent->id, (int) $lead->owner_id);
        $this->assertSame($agent->id, (int) $lead->assigned_consultant_id);
        $this->assertSame(1, $this->contactNotes($lead));
        Notification::assertSentToTimes($agent, LeadWantsContactNotification::class, 1);
        Notification::assertNotSentTo($decoy, LeadWantsContactNotification::class);
    }

    private function makeAgent(string $name): User
    {
        $agent = User::factory()->create(['name' => $name]);
        $agent->assignRole('Consultant');
        if (! $agent->microsite_slug) {
            $agent->forceFill(['microsite_slug' => User::generateUniqueMicrositeSlug($agent->name, $agent->id)])->save();
        }

        return $agent->fresh();
    }

    public function test_control_a_step_one_lead_keeps_its_single_note_and_its_link(): void
    {
        Notification::fake();
        $token = $this->simulateVp(['email' => self::EMAIL, 'phone' => self::PHONE]);
        $lead = Lead::sole();
        $this->assertSame($lead->id, (int) Simulation::sole()->lead_id);

        $this->postJson(route('simulations.update-contact', $token), [
            'wants_contact' => true,
            'phone' => self::PHONE,
        ])->assertOk();

        $this->assertSame(1, Lead::count());
        $this->assertSame($lead->id, (int) Simulation::sole()->lead_id);
        $this->assertSame(1, $this->contactNotes($lead));
    }
}
