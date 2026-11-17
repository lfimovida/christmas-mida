<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureInsuranceStepPrerequisites;
use App\Models\ProposalDraft;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100707 — a step of the insurance emission wizard opened with a session
 * that does not reach it (a link or bookmark, a funding session, a stale tab)
 * gave HTTP 500 («Undefined array key»: DEV log 09/11, 33 errors). It now goes
 * back to the first missing step with a pt-PT warning, and a POST never writes
 * an answer into a session that does not reach that step.
 */
class InsuranceEmissionStepPrerequisitesTest extends TestCase
{
    use RefreshDatabase;

    private const FULL_LIFE = 4;

    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        Role::findOrCreate('Consultant', 'web');
        $this->consultant = User::factory()->create();
        $this->consultant->assignRole('Consultant');

        DB::table('business_sectors')->insertOrIgnore(['id' => 1, 'name' => 'Seguros', 'slug' => 'seguros']);
        DB::table('insurance_types')->insertOrIgnore([
            'id' => self::FULL_LIFE, 'business_sector_id' => 1, 'name' => 'Seguro de Vida Pleno', 'slug' => 'full-life', 'rv_code' => '08',
        ]);
        DB::table('genders')->insertOrIgnore([['id' => 1, 'name' => 'Masculino'], ['id' => 2, 'name' => 'Feminino']]);
    }

    private function withSteps(array $steps, string $currentRoute = 'proposal.business-sector'): static
    {
        return $this->actingAs($this->consultant)->withSession(['proposal' => [
            'steps' => $steps,
            'current_route' => $currentRoute,
            'previous_route' => null,
            'creator_id' => $this->consultant->id,
        ]]);
    }

    private static function sector(): array
    {
        return ['proposal.business-sector' => ['business_sector' => 1]];
    }

    private static function upToQuestion(bool $policyholderIsFirstInsured = true): array
    {
        return self::sector() + [
            'proposal.insurance-type' => ['insurance' => self::FULL_LIFE],
            'proposal.policyholder-question' => ['is_first_insured' => $policyholderIsFirstInsured],
        ];
    }

    private static function person(string $name): array
    {
        return ['name' => $name, 'email' => strtolower($name) . '@invalid.example'];
    }

    public static function stepsAfterTheType(): array
    {
        return [
            'pergunta-tomador' => ['proposal.policyholder-question'],
            'tomador' => ['proposal.policyholder'],
            '1.ª pessoa' => ['proposal.first-insured-person'],
            '2.ª pessoa' => ['proposal.second-insured-person'],
            '3.ª pessoa' => ['proposal.third-insured-person'],
            '4.ª pessoa' => ['proposal.fourth-insured-person'],
            'saúde 1' => ['proposal.health-hospitalization-insurance-step-1'],
            'saúde 2' => ['proposal.health-hospitalization-insurance-step-2'],
            'vida habitação' => ['proposal.home-life-insurance-step-1'],
            'acidentes pessoais' => ['proposal.personal-accidents-insurance-step-1'],
            'vida pleno' => ['proposal.full-life-insurance-step-1'],
        ];
    }

    #[DataProvider('stepsAfterTheType')]
    public function test_a_step_opened_with_only_the_sector_goes_back_to_the_insurance_type(string $route): void
    {
        $this->withSteps(self::sector())
            ->get(route($route))
            ->assertRedirect(route('proposal.insurance-type'))
            ->assertSessionHas('warning', EnsureInsuranceStepPrerequisites::MESSAGE);
    }

    public function test_a_session_without_steps_goes_back_to_the_sector(): void
    {
        $this->actingAs($this->consultant)
            ->withSession(['proposal' => ['creator_id' => $this->consultant->id]])
            ->get(route('proposal.policyholder'))
            ->assertRedirect(route('proposal.business-sector'));
    }

    public function test_the_policyholder_needs_the_question(): void
    {
        $steps = self::sector() + ['proposal.insurance-type' => ['insurance' => self::FULL_LIFE]];

        $this->withSteps($steps)
            ->get(route('proposal.policyholder'))
            ->assertRedirect(route('proposal.policyholder-question'));
    }

    public function test_the_first_person_needs_the_policyholder_only_when_the_policyholder_is_someone_else(): void
    {
        $this->withSteps(self::upToQuestion(false))
            ->get(route('proposal.first-insured-person'))
            ->assertRedirect(route('proposal.policyholder'));

        $this->withSteps(self::upToQuestion(true))
            ->get(route('proposal.first-insured-person'))
            ->assertOk();
    }

    public function test_a_restored_draft_with_an_unanswered_policyholder_question_goes_back_to_the_question(): void
    {
        $steps = self::sector() + ['proposal.insurance-type' => ['insurance' => self::FULL_LIFE]];
        $draft = $this->withSteps($steps, 'proposal.policyholder-question')
            ->postJson(route('proposal.drafts.store'), [
                'step_key' => 'proposal.policyholder-question',
                'form_data' => ['is_first_insured' => ''],
            ])->assertOk();

        $this->post(route('proposal.restore-draft', $draft->json('id')))
            ->assertRedirect(route('proposal.policyholder-question'));
        $this->get(route('proposal.policyholder-question'))->assertOk();

        $this->get(route('proposal.first-insured-person'))
            ->assertRedirect(route('proposal.policyholder-question'))
            ->assertSessionHas('warning', EnsureInsuranceStepPrerequisites::MESSAGE);
    }

    public function test_a_later_person_goes_back_to_the_first_missing_person_and_keeps_what_was_filled(): void
    {
        $steps = self::upToQuestion() + ['proposal.first-insured-person' => self::person('Primeira')];

        $this->withSteps($steps)
            ->get(route('proposal.third-insured-person'))
            ->assertRedirect(route('proposal.second-insured-person'));

        $this->assertSame('Primeira', session('proposal.steps')['proposal.first-insured-person']['name']);
    }

    public function test_health_step_2_needs_step_1(): void
    {
        $steps = self::upToQuestion() + ['proposal.first-insured-person' => self::person('Primeira')];

        $this->withSteps($steps)
            ->get(route('proposal.health-hospitalization-insurance-step-2'))
            ->assertRedirect(route('proposal.health-hospitalization-insurance-step-1'));
    }

    public function test_health_step_2_needs_a_plan_chosen_in_step_1(): void
    {
        // A draft can carry the unsubmitted step-1 form (storeDraft).
        $steps = self::upToQuestion() + [
            'proposal.first-insured-person' => self::person('Primeira'),
            'proposal.health-hospitalization-insurance-step-1' => ['iban' => ''],
        ];

        $this->withSteps($steps)
            ->get(route('proposal.health-hospitalization-insurance-step-2'))
            ->assertRedirect(route('proposal.health-hospitalization-insurance-step-1'));
    }

    public function test_a_funding_session_opening_an_insurance_link_goes_to_the_sector_chooser_and_keeps_its_answers(): void
    {
        $steps = ['proposal.business-sector' => ['business_sector' => '2'], 'proposal.first-holder' => self::person('Titular')];

        $this->withSteps($steps, 'proposal.first-holder')
            ->get(route('proposal.policyholder'))
            ->assertRedirect(route('proposal.business-sector'))
            ->assertSessionHas('warning', EnsureInsuranceStepPrerequisites::MESSAGE_OTHER_SECTOR);

        $this->assertSame('Titular', session('proposal.steps')['proposal.first-holder']['name']);
    }

    public function test_the_sector_chooser_keeps_funding_attachments_until_the_sector_changes(): void
    {
        $steps = ['proposal.business-sector' => ['business_sector' => '2'], 'proposal.first-holder' => self::person('Titular')];
        $identityDocuments = ['account_holder_0_cc_front' => ['original_name' => 'frente.pdf']];
        $importantDocument = ['original_name' => 'importante.pdf'];
        $draftKey = 'proposal.'.ProposalDraft::SESSION_KEY;

        $this->withSteps($steps, 'proposal.funding-cc-upload')
            ->withSession([
                'proposal.cc_documents' => $identityDocuments,
                'proposal.important_document' => $importantDocument,
                $draftKey => 42,
            ])
            ->get(route('proposal.policyholder'))
            ->assertRedirect(route('proposal.business-sector'));

        $this->get(route('proposal.business-sector'))->assertOk();
        $this->get(route('proposal.business-sector'))
            ->assertOk()
            ->assertSessionHas('proposal.steps', $steps)
            ->assertSessionHas('proposal.cc_documents', $identityDocuments)
            ->assertSessionHas('proposal.important_document', $importantDocument)
            ->assertSessionHas($draftKey, 42);

        $this->post(route('proposal.business-sector-post'), ['business_sector' => 1])
            ->assertRedirect(route('proposal.insurance-type'))
            ->assertSessionMissing('proposal.cc_documents')
            ->assertSessionMissing('proposal.important_document')
            ->assertSessionMissing($draftKey);
    }

    public function test_going_back_from_the_first_holder_keeps_funding_attachments(): void
    {
        $steps = ['proposal.business-sector' => ['business_sector' => 2], 'proposal.first-holder' => self::person('Titular')];
        $identityDocuments = ['account_holder_0_cc_front' => ['original_name' => 'frente.pdf']];
        $importantDocument = ['original_name' => 'importante.pdf'];
        $draftKey = 'proposal.'.ProposalDraft::SESSION_KEY;

        $this->withSteps($steps, 'proposal.first-holder')
            ->withSession([
                'proposal.cc_documents' => $identityDocuments,
                'proposal.important_document' => $importantDocument,
                $draftKey => 42,
            ])
            ->get(route('proposal.business-sector'), ['Referer' => route('proposal.first-holder')])
            ->assertOk()
            ->assertSessionHas('proposal.cc_documents', $identityDocuments)
            ->assertSessionHas('proposal.important_document', $importantDocument);

        $this->get(route('proposal.business-sector'), ['Referer' => route('proposal.business-sector')])
            ->assertOk()
            ->assertSessionHas('proposal.steps', $steps)
            ->assertSessionHas('proposal.cc_documents', $identityDocuments)
            ->assertSessionHas('proposal.important_document', $importantDocument)
            ->assertSessionHas($draftKey, 42);
    }

    public function test_starting_a_new_proposal_from_home_drops_previous_funding_attachments_even_after_going_back(): void
    {
        $steps = ['proposal.business-sector' => ['business_sector' => 2], 'proposal.first-holder' => self::person('Titular')];
        $draftKey = 'proposal.'.ProposalDraft::SESSION_KEY;
        $resumeKey = EnsureInsuranceStepPrerequisites::RESUME_FUNDING_AT_SECTOR_CHOOSER;

        $this->withSteps($steps, 'proposal.first-holder')
            ->withSession([
                'proposal.cc_documents' => ['account_holder_0_cc_front' => ['original_name' => 'frente.pdf']],
                'proposal.important_document' => ['original_name' => 'importante.pdf'],
                $draftKey => 42,
            ])
            ->get(route('proposal.business-sector'), ['Referer' => route('proposal.first-holder')])
            ->assertOk()
            ->assertSessionHas($resumeKey, true);

        $this->get(route('proposal.reset-and-redirect'), ['Referer' => route('homepage')])
            ->assertRedirect(route('proposal.business-sector'))
            ->assertSessionMissing('proposal')
            ->assertSessionMissing($resumeKey);

        $this->get(route('proposal.business-sector'))
            ->assertOk()
            ->assertSessionHas('proposal.steps', [])
            ->assertSessionMissing('proposal.cc_documents')
            ->assertSessionMissing('proposal.important_document')
            ->assertSessionMissing($draftKey);
    }

    public function test_starting_a_new_proposal_without_a_session_opens_the_chooser_without_an_expiry_error(): void
    {
        $this->actingAs($this->consultant)
            ->get(route('proposal.reset-and-redirect'))
            ->assertRedirect(route('proposal.business-sector'))
            ->assertSessionMissing('error');
    }

    public function test_a_post_without_its_earlier_steps_writes_nothing(): void
    {
        $this->withSteps(self::sector())
            ->post(route('proposal.policyholder-question-post'), ['is_first_insured' => true])
            ->assertRedirect(route('proposal.insurance-type'));

        // Before: the answer landed under `current_route` — here the sector step.
        $this->assertSame(['business_sector' => 1], session('proposal.steps')['proposal.business-sector']);
        $this->assertArrayNotHasKey('proposal.policyholder-question', session('proposal.steps'));
    }

    public function test_the_cc_upload_keeps_its_own_handling_of_a_partial_session(): void
    {
        // It reads every step with `?? []` and never gave a 500: not guarded.
        $this->withSteps(self::sector())
            ->get(route('proposal.insurance-cc-upload'))
            ->assertOk();
    }

    public function test_the_cc_upload_after_a_submission_still_reaches_its_own_success_page(): void
    {
        // insuranceSubmit leaves no steps behind and flags the success popup.
        $this->actingAs($this->consultant)
            ->withSession(['proposal' => ['creator_id' => $this->consultant->id], 'proposal_submitted' => true])
            ->get(route('proposal.insurance-cc-upload'))
            ->assertOk();
    }

    public function test_steps_in_order_still_open(): void
    {
        $this->withSteps(self::sector())->get(route('proposal.insurance-type'))->assertOk();

        $this->withSteps(self::sector() + ['proposal.insurance-type' => ['insurance' => self::FULL_LIFE]])
            ->get(route('proposal.policyholder-question'))->assertOk();

        $this->withSteps(self::upToQuestion(false))->get(route('proposal.policyholder'))->assertOk();

        $steps = self::upToQuestion() + ['proposal.first-insured-person' => self::person('Primeira')];
        $this->withSteps($steps)->get(route('proposal.second-insured-person'))->assertOk();
        $this->withSteps($steps)->get(route('proposal.full-life-insurance-step-1'))->assertOk();
    }
}
