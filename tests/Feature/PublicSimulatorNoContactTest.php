<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\MarketingConsent;
use App\Models\Simulation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100257 — public insurance simulators quote without contact.
 *
 * Email/phone left the step-1 form (only the «contacte-me» box after the
 * results asks for them). Server side:
 *  - a contactless quote stores the simulation with null contact and
 *    creates NO lead and NO consent row;
 *  - attaching contact on update-contact creates the lead + records the
 *    consent (mirroring what the old step-1 flow did);
 *  - «yes, contact me» with no contact anywhere is a 422;
 *  - legacy simulations (contact from step 1) keep working with the bare
 *    boolean flip and gain neither a duplicate lead nor a fresh consent row.
 */
class PublicSimulatorNoContactTest extends TestCase
{
    use RefreshDatabase;

    private const VH_SOAP_OK = '<?xml version="1.0" encoding="utf-8"?>'
        . '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
        . '<ObterResultadosSimulacaoRVHObjJsonResponse xmlns="http://tempuri.org/">'
        . '<ObterResultadosSimulacaoRVHObjJsonResult>'
        . '<Sucesso>true</Sucesso><PremioTotalAnual>123.45</PremioTotalAnual><PremioTotalFracionado>10.29</PremioTotalFracionado>'
        . '</ObterResultadosSimulacaoRVHObjJsonResult>'
        . '</ObterResultadosSimulacaoRVHObjJsonResponse></soap:Body></soap:Envelope>';

    private const EMAIL = 'sem.contacto@exemplo.pt';
    private const PHONE = '+351 912 000 007';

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

        Notification::fake();

        // Real Vida is never called: authentication and every quote are faked.
        // The VH quote is SOAP: since LF-1153 an answer the XML parser cannot
        // read is a failure (503), not a quote, so it gets a real envelope.
        Http::fake([
            '*authentication/authenticate*' => Http::response(['token' => 'fake-token'], 200),
            '*apiSimuladorRH*' => Http::response(self::VH_SOAP_OK, 200, ['Content-Type' => 'text/xml']),
            '*' => Http::response([
                'sucesso' => true,
                'premioTotalAnual' => 123.45,
                'premiumTotal' => 123.45,
            ], 200),
        ]);
    }

    public static function publicInsuranceSimulators(): array
    {
        return [
            'Vida Pleno' => ['simulate-vp-public', 'vp', [
                'numberOfInsurances' => 1, 'birthDay1Insurance' => '1980-05-01', 'capital' => 150000, 'deadLine' => 30,
            ]],
            'Vida Habitação' => ['simulate-vh-public', 'vh', [
                'numberOfInsurances' => 1, 'birthDay1Insurance' => '1980-05-01', 'capital' => 150000, 'deadLine' => 30,
            ]],
            'Saúde' => ['simulate-health-public', 'health', [
                'birthDate' => '1980-05-01', 'policyHolderAge' => 46, 'amount' => 25000,
            ]],
            'Saúde RVS' => ['simulate-health-rvs-public', 'health', [
                'birthDate' => '1980-05-01', 'policyHolderAge' => 46, 'amount' => 25000,
            ]],
            'Acidentes Pessoais' => ['simulate-personal-accidents-public', 'personal-accidents', [
                'birthday' => '1980-05-01', 'professionCode' => 42, 'payment' => 65, 'version' => 29,
            ]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('publicInsuranceSimulators')]
    public function test_contactless_quote_stores_no_contact_and_creates_no_lead(string $route, string $type, array $payload): void
    {
        $this->postJson(route($route), array_merge($payload, [
            'email' => '', 'phone' => '', 'marketing_consent' => false,
        ]))->assertOk();

        $simulation = Simulation::sole();
        $this->assertSame($type, $simulation->simulation_type);
        $this->assertTrue((bool) $simulation->is_public);
        $this->assertTrue($simulation->email === null || $simulation->email === '');
        $this->assertTrue($simulation->phone === null || $simulation->phone === '');
        $this->assertNull($simulation->lead_id);

        $this->assertSame(0, Lead::count());
        $this->assertSame(0, MarketingConsent::where('source', MarketingConsent::SOURCE_SIMULATOR)->count());
    }

    public function test_attaching_contact_on_update_contact_creates_lead_and_consent(): void
    {
        $token = $this->postJson(route('simulate-vp-public'), [
            'numberOfInsurances' => 1, 'birthDay1Insurance' => '1980-05-01', 'capital' => 150000, 'deadLine' => 30,
            'email' => '', 'phone' => '',
        ])->assertOk()->json('simulation_token');

        $this->assertSame(0, Lead::count());

        $this->postJson(route('simulations.update-contact', $token), [
            'wants_contact' => true,
            'email' => self::EMAIL,
            'phone' => self::PHONE,
            'marketing_consent' => true,
        ])->assertOk();

        $simulation = Simulation::sole();
        $this->assertTrue((bool) $simulation->wants_contact);
        $this->assertSame(self::EMAIL, $simulation->email);

        $lead = Lead::sole();
        $this->assertSame($lead->id, (int) $simulation->lead_id);
        $this->assertSame(Lead::CHANNEL_SITE_INSURANCE_SIMULATOR, $lead->capture_channel);

        $this->assertSame(1, MarketingConsent::where('source', MarketingConsent::SOURCE_SIMULATOR)->count());
    }

    public function test_wants_contact_without_any_contact_is_rejected(): void
    {
        $token = $this->postJson(route('simulate-vp-public'), [
            'numberOfInsurances' => 1, 'birthDay1Insurance' => '1980-05-01', 'capital' => 150000, 'deadLine' => 30,
            'email' => '', 'phone' => '',
        ])->assertOk()->json('simulation_token');

        $this->postJson(route('simulations.update-contact', $token), [
            'wants_contact' => true,
        ])->assertStatus(422);

        $this->assertSame(0, Lead::count());
    }

    public function test_legacy_simulation_with_step1_contact_keeps_old_behavior(): void
    {
        $token = $this->postJson(route('simulate-vp-public'), [
            'numberOfInsurances' => 1, 'birthDay1Insurance' => '1980-05-01', 'capital' => 150000, 'deadLine' => 30,
            'email' => self::EMAIL, 'phone' => self::PHONE, 'marketing_consent' => true,
        ])->assertOk()->json('simulation_token');

        $this->assertSame(1, Lead::count());
        $this->assertSame(1, MarketingConsent::where('source', MarketingConsent::SOURCE_SIMULATOR)->count());

        // Bare boolean flip: works, no duplicate lead, no fresh consent row.
        $this->postJson(route('simulations.update-contact', $token), [
            'wants_contact' => true,
        ])->assertOk();

        $this->assertSame(1, Lead::count());
        $this->assertSame(1, MarketingConsent::where('source', MarketingConsent::SOURCE_SIMULATOR)->count());
        $this->assertTrue((bool) Simulation::sole()->wants_contact);
    }

    public function test_invalid_contact_on_update_contact_is_rejected(): void
    {
        $token = $this->postJson(route('simulate-vp-public'), [
            'numberOfInsurances' => 1, 'birthDay1Insurance' => '1980-05-01', 'capital' => 150000, 'deadLine' => 30,
            'email' => '', 'phone' => '',
        ])->assertOk()->json('simulation_token');

        $this->postJson(route('simulations.update-contact', $token), [
            'wants_contact' => true,
            'email' => 'not-an-email',
        ])->assertStatus(422);
    }
}
