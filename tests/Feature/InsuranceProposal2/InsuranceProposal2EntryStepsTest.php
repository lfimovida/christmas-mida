<?php

namespace Tests\Feature\InsuranceProposal2;

use App\Http\Controllers\InsuranceProposal2Controller;
use App\Http\Middleware\EnsureInsuranceStepPrerequisites;
use App\Models\Simulation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1694 PR-1 — proposta de seguro 2.0: a entrada (S0), o passo 1 «Tipo de
 * seguro» e o passo 2 «Tomador». Com INSURANCE_PROPOSAL_2_ENABLED desligada
 * as rotas novas são 404; ligada, escrevem as mesmas chaves da sessão que o
 * assistente clássico, e a guarda dos passos (LF-100707) manda cada página
 * nova para a página 2.0 do primeiro passo que falta.
 */
class InsuranceProposal2EntryStepsTest extends TestCase
{
    use RefreshDatabase;

    private const FULL_LIFE = 4;

    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['features.insurance_proposal_2' => true]);

        // The issuer list reads every role the classic emission page reads
        // (Spatie throws on a role that does not exist), so seed them all.
        foreach (['Consultant', 'TeamDirector', 'JuniorDistrictDirector', ...\App\Http\Controllers\InsuranceProposal2Controller::COORDINATOR_ROLES] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->consultant = User::factory()->create();
        $this->consultant->assignRole('Consultant');

        DB::table('business_sectors')->insertOrIgnore([
            ['id' => 1, 'name' => 'Seguros', 'slug' => 'seguros'],
            ['id' => 2, 'name' => 'Financiamentos', 'slug' => 'financiamentos'],
        ]);
        DB::table('insurance_types')->insertOrIgnore([
            'id' => self::FULL_LIFE, 'business_sector_id' => 1, 'name' => 'Seguro de Vida Pleno', 'slug' => 'full-life', 'rv_code' => '08',
        ]);
        DB::table('genders')->insertOrIgnore([['id' => 1, 'name' => 'Masculino'], ['id' => 2, 'name' => 'Feminino']]);
    }

    private function withSteps(array $steps, ?User $user = null, array $extra = []): static
    {
        $user ??= $this->consultant;

        return $this->actingAs($user)->withSession(['proposal' => $extra + [
            'steps' => $steps,
            'current_route' => 'proposal.business-sector',
            'previous_route' => null,
            'creator_id' => $user->id,
        ]]);
    }

    private static function sector(int $sector = 1): array
    {
        return ['proposal.business-sector' => ['business_sector' => $sector]];
    }

    private static function withType(): array
    {
        return self::sector() + ['proposal.insurance-type' => ['insurance' => self::FULL_LIFE]];
    }

    private function holder(array $over = []): array
    {
        return $over + [
            'entity_type' => 'singular',
            'name' => 'Maria da Silva Sintética',
            'taxpayer_number' => '123456789',
            'email' => 'maria.sintetica@example.invalid',
            'phone_number' => '910000000',
            'address' => 'Rua de Teste 1',
            'zip_code' => '1000-001',
            'resides_in_portugal' => true,
            'identity_document_type' => 'cc',
            'citizen_card' => '123456780ZZ4',
            'citizen_card_expiration' => now()->addYears(4)->format('Y-m-d'),
            'birth_date' => '1985-03-02',
            'place_of_birth' => 'Lisboa',
            'citizenship' => 'Portuguesa',
            'gender' => 2,
            'marital_status' => 'Solteira',
            'profession' => 'Teste',
        ];
    }

    private function simulation(array $over = []): Simulation
    {
        return Simulation::create($over + [
            'simulation_type' => 'vp',
            'is_public' => false,
            'user_id' => $this->consultant->id,
            'form_data' => ['capital' => '150000', 'birthDate' => '1985-03-02', 'secret' => 'never-in-session'],
            'capital' => '150000',
            'deadline' => '20',
            'premium_total' => 412.00,
            'premium_fractioned' => 34.33,
        ]);
    }

    public static function newRoutes(): array
    {
        return [
            'start' => ['get', 'proposal.insurance.start'],
            'type' => ['get', 'proposal.insurance.type'],
            'type post' => ['post', 'proposal.insurance.type-post'],
            'holder' => ['get', 'proposal.insurance.holder'],
            'holder post' => ['post', 'proposal.insurance.holder-post'],
        ];
    }

    #[DataProvider('newRoutes')]
    public function test_flag_off_every_new_route_is_404(string $method, string $route): void
    {
        config(['features.insurance_proposal_2' => false]);

        $this->withSteps(self::withType())->{$method}(route($route))->assertNotFound();
    }

    public function test_flag_off_the_new_get_routes_are_404_without_a_redirect_and_leave_the_classic_session_alone(): void
    {
        config(['features.insurance_proposal_2' => false]);

        $later = self::withType() + [
            'proposal.policyholder-question' => ['is_first_insured' => false],
            'proposal.policyholder' => ['name' => 'Maria da Silva Sintética'],
            'proposal.first-insured-person' => ['name' => 'X'],
            'proposal.full-life-insurance-step-1' => ['capital' => '150000'],
        ];

        foreach (['proposal.insurance.type', 'proposal.insurance.holder'] as $route) {
            // Sessão clássica adiantada: o GET não pode limpar os passos seguintes.
            $this->withSteps($later)->get(route($route))->assertNotFound();
            $this->assertSame($later, session('proposal.steps'), $route);

            // Sessão sem o passo anterior (ou de financiamento): 404 direto, sem redirect.
            $this->withSteps([])->get(route($route))->assertNotFound();
            $this->withSteps(self::sector(2))->get(route($route))->assertNotFound();

            // Sem sessão `proposal` nenhuma: 404, não o redirect «sessão expirou».
            $this->flushSession();
            $this->actingAs($this->consultant)->get(route($route))->assertNotFound();
            $this->assertNull(session('proposal'));
        }
    }

    public function test_flag_off_the_classic_wizard_is_unchanged_and_the_shared_prop_is_false(): void
    {
        config(['features.insurance_proposal_2' => false]);

        $page = $this->withSteps(self::sector())->get(route('proposal.insurance-type'))->assertOk()->viewData('page');
        $this->assertSame('Proposal/Insurances/InsuranceType', $page['component']);
        $this->assertFalse($page['props']['features']['insuranceProposal2']);
    }

    public function test_start_seeds_the_insurance_sector_and_goes_to_the_type(): void
    {
        $this->actingAs($this->consultant)->get(route('proposal.insurance.start'))
            ->assertRedirect(route('proposal.insurance.type'));

        $proposal = session('proposal');
        $this->assertSame(['business_sector' => 1], $proposal['steps']['proposal.business-sector']);
        $this->assertSame($this->consultant->id, $proposal['creator_id']);
        $this->assertArrayNotHasKey('proposal.insurance-type', $proposal['steps']);
        $this->assertArrayNotHasKey('simulation', $proposal);
    }

    public function test_start_replaces_a_funding_session(): void
    {
        $this->withSteps(self::sector(2) + ['proposal.first-holder' => ['name' => 'X']])
            ->get(route('proposal.insurance.start'))
            ->assertRedirect(route('proposal.insurance.type'));

        $this->assertSame(self::sector(), session('proposal.steps'));
    }

    public function test_start_refuses_an_account_without_insurance_access(): void
    {
        $this->consultant->forceFill(['can_access_insurance' => false])->save();

        $this->actingAs($this->consultant)->get(route('proposal.insurance.start'))->assertNotFound();
        $this->assertNull(session('proposal'));
    }

    public function test_own_simulation_seeds_the_type_and_a_summary_only(): void
    {
        $simulation = $this->simulation();

        $this->actingAs($this->consultant)->get(route('proposal.insurance.start', ['simulacao' => $simulation->id]))
            ->assertRedirect(route('proposal.insurance.holder'));

        $proposal = session('proposal');
        $this->assertSame(['insurance' => self::FULL_LIFE], $proposal['steps']['proposal.insurance-type']);
        $this->assertSame($simulation->id, $proposal['simulation']['id']);
        $this->assertSame('vp', $proposal['simulation']['type']);
        $this->assertSame('150000', $proposal['simulation']['seeded']['capital']);
        $this->assertStringNotContainsString('never-in-session', json_encode($proposal));
        $this->assertArrayNotHasKey('form_data', $proposal['simulation']);
    }

    public static function unusableSimulations(): array
    {
        return [
            'another consultant' => ['other'],
            'public, no owner' => ['public'],
            'missing id' => ['missing'],
            'not a number' => ['junk'],
        ];
    }

    #[DataProvider('unusableSimulations')]
    public function test_a_simulation_that_is_not_the_consultants_own_staff_one_seeds_nothing(string $case): void
    {
        $other = User::factory()->create();
        $id = match ($case) {
            'other' => $this->simulation(['user_id' => $other->id])->id,
            'public' => $this->simulation(['user_id' => null, 'is_public' => true])->id,
            'missing' => 999999,
            'junk' => '1 OR 1=1',
        };

        $this->actingAs($this->consultant)->get(route('proposal.insurance.start', ['simulacao' => $id]))
            ->assertRedirect(route('proposal.insurance.type'))
            ->assertSessionHas('warning', InsuranceProposal2Controller::SIMULATION_UNUSABLE);

        $proposal = session('proposal');
        $this->assertArrayNotHasKey('simulation', $proposal);
        $this->assertArrayNotHasKey('proposal.insurance-type', $proposal['steps']);
    }

    public function test_type_page_renders_and_the_post_writes_the_classic_key_and_drops_later_steps(): void
    {
        $page = $this->withSteps(self::sector())->get(route('proposal.insurance.type'))->assertOk()->viewData('page');
        $this->assertSame('Proposal/Insurances2/Type', $page['component']);
        $this->assertNull($page['props']['issuers']);

        $this->withSteps(self::withType() + ['proposal.policyholder-question' => ['is_first_insured' => true]])
            ->post(route('proposal.insurance.type-post'), ['insurance' => self::FULL_LIFE])
            ->assertRedirect(route('proposal.insurance.holder'));

        $this->assertSame(self::withType(), session('proposal.steps'));
    }

    public function test_type_get_drops_the_steps_after_the_type_like_the_classic_page(): void
    {
        $this->withSteps(self::withType() + [
            'proposal.policyholder-question' => ['is_first_insured' => true],
            'proposal.first-insured-person' => ['name' => 'X'],
        ])->get(route('proposal.insurance.type'))->assertOk();

        $this->assertSame(self::withType(), session('proposal.steps'));
    }

    public function test_a_consultant_cannot_issue_on_behalf_of_someone_else(): void
    {
        $other = User::factory()->create();

        $this->withSteps(self::sector())
            ->post(route('proposal.insurance.type-post'), ['insurance' => self::FULL_LIFE, 'creator_id' => $other->id])
            ->assertSessionHasErrors('creator_id');

        $this->assertSame($this->consultant->id, session('proposal.creator_id'));
        $this->assertArrayNotHasKey('proposal.insurance-type', session('proposal.steps'));
    }

    public function test_a_coordinator_issues_on_behalf_of_a_consultant(): void
    {
        $coordinator = User::factory()->create();
        $coordinator->assignRole('Coordinator');

        $page = $this->withSteps(self::sector(), $coordinator)->get(route('proposal.insurance.type'))->assertOk()->viewData('page');
        $this->assertContains($this->consultant->id, array_column($page['props']['issuers'], 'id'));

        $this->withSteps(self::sector(), $coordinator)
            ->post(route('proposal.insurance.type-post'), ['insurance' => self::FULL_LIFE, 'creator_id' => $this->consultant->id])
            ->assertRedirect(route('proposal.insurance.holder'));

        $this->assertSame($this->consultant->id, session('proposal.creator_id'));
    }

    public function test_holder_same_person_writes_the_question_and_no_holder(): void
    {
        $this->withSteps(self::withType() + ['proposal.policyholder' => $this->holder()])
            ->post(route('proposal.insurance.holder-post'), ['is_first_insured' => true])
            ->assertRedirect(route('proposal.first-insured-person'));

        $this->assertSame(self::withType() + ['proposal.policyholder-question' => ['is_first_insured' => true]], session('proposal.steps'));
    }

    public function test_holder_other_person_writes_the_question_and_the_holder_with_todays_rules(): void
    {
        $this->withSteps(self::withType())
            ->post(route('proposal.insurance.holder-post'), $this->holder(['is_first_insured' => false]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('proposal.first-insured-person'));

        $steps = session('proposal.steps');
        $this->assertSame(['is_first_insured' => false], $steps['proposal.policyholder-question']);
        $this->assertSame('Maria da Silva Sintética', $steps['proposal.policyholder']['name']);
        $this->assertSame('singular', $steps['proposal.policyholder']['entity_type']);
        // Peso/altura são opcionais para o tomador, como no clássico.
        $this->assertSame(
            ['proposal.business-sector', 'proposal.insurance-type', 'proposal.policyholder-question', 'proposal.policyholder'],
            array_keys($steps),
        );
    }

    public function test_holder_other_person_with_an_invalid_form_writes_nothing(): void
    {
        $this->withSteps(self::withType())
            ->post(route('proposal.insurance.holder-post'), $this->holder(['is_first_insured' => false, 'taxpayer_number' => 'x']))
            ->assertSessionHasErrors('taxpayer_number');

        $this->assertArrayNotHasKey('proposal.policyholder-question', session('proposal.steps'));
    }

    public function test_holder_a_company_needs_a_company_nif_like_the_classic_page(): void
    {
        $this->withSteps(self::withType())
            ->post(route('proposal.insurance.holder-post'), $this->holder(['is_first_insured' => false, 'entity_type' => 'company']))
            ->assertSessionHasErrors('taxpayer_number');
    }

    public function test_holder_page_renders_the_stored_holder_and_keeps_it_on_get(): void
    {
        $steps = self::withType() + [
            'proposal.policyholder-question' => ['is_first_insured' => false],
            'proposal.policyholder' => $this->holder(),
            'proposal.first-insured-person' => ['name' => 'Y'],
        ];

        $page = $this->withSteps($steps)->get(route('proposal.insurance.holder'))->assertOk()->viewData('page');

        $this->assertSame('Proposal/Insurances2/Holder', $page['component']);
        $this->assertSame(['is_first_insured' => false], $page['props']['question']);
        $this->assertSame('Maria da Silva Sintética', $page['props']['stepData']['name']);
        $this->assertSame('proposal.policyholder', $page['props']['ccFirst']['step']);
        // As pessoas e o produto saem, como no GET da pergunta clássica; o tomador fica.
        $this->assertSame(
            ['proposal.business-sector', 'proposal.insurance-type', 'proposal.policyholder-question', 'proposal.policyholder'],
            array_keys(session('proposal.steps')),
        );
        $this->assertSame('proposal.policyholder', session('proposal.current_route'));
    }

    public function test_holder_asks_the_whatsapp_consent_like_the_classic_page_only_with_the_switch(): void
    {
        // LF-1773 (main): the classic «Dados do tomador» asks it; PersonRequest requires it on this post too.
        config(['services.insurance_contact_consent.enabled' => true]);

        $page = $this->withSteps(self::withType())->get(route('proposal.insurance.holder'))->assertOk()->viewData('page');
        $this->assertTrue($page['props']['asksContactConsent']);

        $this->withSteps(self::withType())
            ->post(route('proposal.insurance.holder-post'), $this->holder(['is_first_insured' => false]))
            ->assertSessionHasErrors('contact_consent_whatsapp');

        $this->withSteps(self::withType())
            ->post(route('proposal.insurance.holder-post'), $this->holder(['is_first_insured' => false, 'contact_consent_whatsapp' => false]))
            ->assertSessionHasNoErrors();
        $this->assertArrayHasKey('contact_consent_whatsapp', session('proposal.steps')['proposal.policyholder']);
        $this->assertFalse((bool) session('proposal.steps')['proposal.policyholder']['contact_consent_whatsapp']);

        config(['services.insurance_contact_consent.enabled' => false]);
        $page = $this->withSteps(self::withType())->get(route('proposal.insurance.holder'))->assertOk()->viewData('page');
        $this->assertFalse($page['props']['asksContactConsent']);
    }

    public function test_holder_page_offers_the_lead_contacts_when_no_holder_is_stored(): void
    {
        $prefill = ['name' => 'Lead Sintética', 'email' => 'lead@example.invalid'];

        $page = $this->withSteps(self::withType(), null, ['lead_prefill' => $prefill])
            ->get(route('proposal.insurance.holder'))->assertOk()->viewData('page');

        $this->assertSame($prefill, $page['props']['stepData']);
    }

    public function test_guard_sends_the_holder_page_without_a_type_to_the_2_0_type_page(): void
    {
        foreach (['get' => 'proposal.insurance.holder', 'post' => 'proposal.insurance.holder-post'] as $method => $route) {
            $this->withSteps(self::sector())->{$method}(route($route), ['is_first_insured' => true])
                ->assertRedirect(route('proposal.insurance.type'))
                ->assertSessionHas('warning', EnsureInsuranceStepPrerequisites::MESSAGE);
        }

        $this->assertArrayNotHasKey('proposal.policyholder-question', session('proposal.steps'));
    }

    public function test_guard_sends_a_session_without_a_sector_to_the_2_0_start(): void
    {
        $this->withSteps([])->get(route('proposal.insurance.type'))
            ->assertRedirect(route('proposal.insurance.start'))
            ->assertSessionHas('warning', EnsureInsuranceStepPrerequisites::MESSAGE);
    }

    public function test_guard_sends_a_funding_session_to_the_sector_chooser(): void
    {
        $this->withSteps(self::sector(2))->get(route('proposal.insurance.type'))
            ->assertRedirect(route('proposal.business-sector'))
            ->assertSessionHas('warning', EnsureInsuranceStepPrerequisites::MESSAGE_OTHER_SECTOR);
    }

    public function test_guard_still_sends_classic_pages_to_classic_pages(): void
    {
        $this->withSteps(self::sector())->get(route('proposal.policyholder-question'))
            ->assertRedirect(route('proposal.insurance-type'));
    }

    public function test_no_session_on_a_new_step_goes_to_the_sector_chooser_as_today(): void
    {
        $this->actingAs($this->consultant)->get(route('proposal.insurance.type'))
            ->assertRedirect(route('proposal.business-sector'));
    }
}
