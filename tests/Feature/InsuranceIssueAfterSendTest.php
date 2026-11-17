<?php

namespace Tests\Feature;

use App\Models\GeneralSetting;
use App\Models\User;
use App\Support\ReviewProposalsAccess;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * LF-1756 (seguros) — the same trap as the credit proposal: after a
 * successful send the server answered back() to «carregar-cc», whose wizard
 * session had just been cleared, so the `proposal` middleware redirected with
 * «A sessão da proposta expirou» and LF-1622's global toast showed that
 * instead of the success. The server now sends the user where the page used
 * to navigate on its own: «Rever Propostas» when the role may open it, else
 * the home page (LF-1503).
 */
class InsuranceIssueAfterSendTest extends TestCase
{
    use RefreshDatabase;

    private const EXPIRED = 'A sessão da proposta expirou. Por favor, recomece.';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('private');
        Mail::fake();
        $this->seed(RolesSeeder::class);
        GeneralSetting::setValue('cc_upload_mandatory', false);

        DB::table('business_sectors')->insertOrIgnore(['id' => 1, 'name' => 'Seguros', 'slug' => 'seguros']);
        DB::table('proposal_statuses')->insert([
            'name' => 'Pendente de validação', 'slug' => 'insurance-pending-validation', 'business_sector_id' => 1,
        ]);
        DB::table('insurance_types')->insertOrIgnore([
            'id' => 4, 'business_sector_id' => 1, 'name' => 'Seguro de Vida Pleno', 'slug' => 'vida-pleno-lf1756', 'rv_code' => 'RV04',
        ]);
        DB::table('genders')->insertOrIgnore(['id' => 1, 'name' => 'Feminino']);
        DB::table('family_relationships')->insertOrIgnore(['id' => 1, 'name' => 'O próprio', 'rv_code' => 'P']);
    }

    private function person(): array
    {
        return [
            'name' => 'Ana Tomadora', 'taxpayer_number' => '100000001', 'email' => 'ana@example.invalid',
            'phone_number' => '910000000', 'address' => 'Rua de Teste 1', 'zip_code' => '1000-001',
            'identity_document_type' => 'cc', 'citizen_card' => '1100000001', 'citizen_card_expiration' => '2030-01-01',
            'birth_date' => '1980-01-01', 'place_of_birth' => 'Lisboa', 'citizenship' => 'Portuguesa',
            'gender' => 1, 'marital_status' => 'Solteiro', 'profession' => 'Teste',
        ];
    }

    private function user(string $role): User
    {
        $user = User::factory()->create(['name' => "{$role} Teste"]);
        $user->syncRoles([$role]);

        return $user;
    }

    private function send(User $user, bool $inertia = true)
    {
        $this->actingAs($user)->withSession(['proposal' => [
            'steps' => [
                'proposal.business-sector' => ['business_sector' => 1],
                'proposal.insurance-type' => ['insurance' => 4],
                'proposal.policyholder-question' => ['is_first_insured' => true],
                'proposal.first-insured-person' => $this->person(),
                'proposal.full-life-insurance-step-1' => [
                    'iban' => 'PT50000000000000000000000', 'payment_splitting' => 1,
                    'start_date' => '2026-11-01', 'insured_amount' => 50000, 'selected_coverages' => [],
                ],
            ],
            'current_route' => 'proposal.insurance-cc-upload',
            'previous_route' => 'proposal.full-life-insurance-step-1',
        ]]);

        $request = $this->from(route('proposal.insurance-cc-upload'));
        if ($inertia) {
            $request = $request->withHeaders(['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest']);
        }

        return $request->post(route('proposal.insurance-submit'), ['is_draft' => false]);
    }

    private function assertLandsAfterIssue($response, User $user, string $success): void
    {
        $this->flushHeaders();
        $expected = route(ReviewProposalsAccess::allows($user) ? 'proposal.review' : 'homepage');

        $response->assertRedirect($expected);
        $response->assertSessionHas('success', $success);
        $response->assertSessionMissing('error');

        $this->get($expected)->assertOk();
        $this->assertNotSame(self::EXPIRED, session('error'));
    }

    public function test_a_consultant_send_lands_after_issue_without_the_expired_session_message(): void
    {
        $consultant = $this->user('Consultant');

        $this->assertLandsAfterIssue($this->send($consultant), $consultant, 'Proposta de seguro emitida com sucesso!');
        $this->assertSame(1, DB::table('proposals')->count());
    }

    public function test_a_trainee_send_lands_after_issue_without_the_expired_session_message(): void
    {
        $trainee = $this->user('Trainee');

        $this->assertLandsAfterIssue($this->send($trainee), $trainee, 'Proposta de seguro (Modo de Treino) emitida com sucesso!');
        $this->assertSame(0, DB::table('proposals')->count(), 'training mode never writes a real proposal');
    }

    public function test_a_plain_form_post_still_goes_back_to_the_start(): void
    {
        $this->send($this->user('Consultant'), inertia: false)->assertRedirect(route('proposal.business-sector'));
    }
}
