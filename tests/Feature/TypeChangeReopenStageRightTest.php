<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * LF-100475 (seguimento do LF-100450 / #514): mudar o tipo de financiamento
 * reabre a documentação e devolve o processo a «Documentos requisitados» — uma
 * mudança de etapa. Tem de exigir o mesmo direito que mudar a etapa à mão
 * (canEditProposal('stage')): o Consultor dono do processo não o tem.
 * «Reenviar e devolver» a partir de uma etapa com aprovação tem de limpar
 * docs_approved_at, como a mudança de tipo e a invalidação já fazem.
 */
class TypeChangeReopenStageRightTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        foreach (['funding_documents_request', 'funding_stage_changed'] as $key) {
            $type = EmailNotificationType::where('key', $key)->first();
            if ($type) {
                EmailNotificationSetting::updateOrCreate(
                    ['email_notification_type_id' => $type->id],
                    ['is_enabled' => true, 'channel' => 'both', 'recipient_type' => 'user_related', 'user_related_field' => 'form_email']
                );
            }
        }
    }

    /** @return array{0: Proposal, 1: User} */
    private function makeProcess(string $stage, string $creatorRole = 'CreditManager', bool $approved = true): array
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first()
            ?? tap((new ProposalStatus())->forceFill([
                'slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2,
            ]))->save();
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();

        $creator = tap(User::factory()->create(['name' => 'Dono Teste']))->assignRole($creatorRole);

        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $status->id,
            'creator_id' => $creator->id, 'stage' => $stage,
            'priority' => 'media', 'number' => '9475',
        ]);
        $proposal->forceFill([
            'docs_request_token'   => \Illuminate\Support\Str::random(64),
            'docs_request_sent_at' => '2026-09-01 10:00:00',
            'docs_submitted_at'    => $approved ? now() : null,
            'docs_approved_at'     => $approved ? now() : null,
        ])->save();

        $details = FundingProposal::create([
            'proposal_id' => $proposal->id, 'financing_type' => 'Nova Aquisição', 'requested_capital' => 100000,
        ]);
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id, 'name' => 'Joana Martins',
            'email' => 'joana@teste.pt', 'phone_number' => '912345678', 'nif' => '245678913',
            'first_holder' => true,
        ]);
        $holder->save();
        ProposalRgpdConsent::create([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
            'client_name' => $holder->name, 'client_email' => $holder->email,
            'sent_at' => now(), 'signed_at' => now(),
        ]);

        return [$proposal->fresh(), $creator];
    }

    private function typeChange(Proposal $proposal, User $by)
    {
        return $this->actingAs($by)->post(
            route('process.docs-request.resend-type-change', ['proposalId' => $proposal->id]),
            ['old_financing_type' => 'Crédito Pessoal']
        );
    }

    // ---- (a) Consultor dono ---------------------------------------------------

    public function test_a_consultant_owner_cannot_pull_a_process_back_with_a_type_change(): void
    {
        [$proposal, $consultant] = $this->makeProcess('Simulação banco', 'Consultant');

        $this->typeChange($proposal, $consultant)->assertSessionHasErrors('docs_resend');

        $fresh = $proposal->fresh();
        $this->assertSame('Simulação banco', $fresh->stage);
        $this->assertNotNull($fresh->docs_approved_at, 'recusado: nada foi reaberto');
        $this->assertNotNull($fresh->docs_submitted_at);
    }

    public function test_the_refusal_tells_who_can_do_it(): void
    {
        [$proposal, $consultant] = $this->makeProcess('Simulação banco', 'Consultant');

        $this->typeChange($proposal, $consultant)->assertSessionHasErrors('docs_resend');

        $this->assertStringContainsString('gestão de crédito', session('errors')->first('docs_resend'));
    }

    public function test_a_consultant_owner_can_still_change_the_type_when_nothing_moves_the_stage(): void
    {
        // Documentos requisitados com documentos já submetidos: reabre, mas a etapa é a mesma.
        [$proposal, $consultant] = $this->makeProcess('Documentos requisitados', 'Consultant');
        $this->typeChange($proposal, $consultant)->assertSessionHasNoErrors();
        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);
        $this->assertNull($proposal->fresh()->docs_submitted_at);

        // Nada submetido: reenvio simples, a etapa fica onde está.
        [$other, $consultant2] = $this->makeProcess('Simulação banco', 'Consultant', approved: false);
        $this->typeChange($other, $consultant2)->assertSessionHasNoErrors();
        $this->assertSame('Simulação banco', $other->fresh()->stage);
    }

    // ---- (b) GC atribuída ------------------------------------------------------

    public function test_the_assigned_gc_can_still_reopen_and_move_the_stage_back(): void
    {
        [$proposal] = $this->makeProcess('Simulação banco');
        $gc = tap(User::factory()->create())->assignRole('CreditTeamManager');
        $proposal->forceFill(['assigned_id' => $gc->id])->save();

        $this->typeChange($proposal, $gc)->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertSame('Documentos requisitados', $fresh->stage);
        $this->assertNull($fresh->docs_approved_at);
        $this->assertNull($fresh->docs_submitted_at);
    }

    public function test_the_credit_manager_can_still_reopen(): void
    {
        [$proposal, $manager] = $this->makeProcess('Simulação banco');

        $this->typeChange($proposal, $manager)->assertSessionHasNoErrors();

        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);
    }

    // ---- (c) «Reenviar e devolver» ----------------------------------------------

    public static function approvedStages(): array
    {
        return [
            'Documentos Aprovados' => ['Documentos Aprovados'],
            'Simulação banco'      => ['Simulação banco'],
            'Crédito Aprovado'     => ['Crédito Aprovado'],
        ];
    }

    /** @dataProvider approvedStages */
    public function test_the_deliberate_return_from_an_approved_stage_clears_the_approval(string $stage): void
    {
        [$proposal, $manager] = $this->makeProcess($stage, 'CreditManager', approved: false);
        $proposal->forceFill(['docs_approved_at' => now()])->save();

        $this->actingAs($manager)->post(
            route('process.docs-request.resend', ['proposalId' => $proposal->id]),
            ['return_to_docs_requested' => true]
        )->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertSame('Documentos requisitados', $fresh->stage);
        $this->assertNull($fresh->docs_approved_at, 'o ciclo reaberto não pode continuar «aprovado»');
    }
}
