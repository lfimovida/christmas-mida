<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100470 — um processo fechado (Cancelado, Descontinuado, Escriturado,
 * Recusado RGPD) não volta à vida nem recebe emails por causa de um link antigo
 * do cliente: submissão de documentos, recusa de RGPD pendente e lembrete de
 * documentos.
 */
class ClosedProcessGuardsTest extends TestCase
{
    use RefreshDatabase;

    private const CLOSED = ['Cancelado', 'Descontinuado', 'Escriturado', 'Recusado RGPD'];

    private User $gc;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);
        // A recusa pendente precisa do estado «recusado» para fechar o processo.
        (new ProposalStatus())->forceFill(['slug' => 'funding-rgpd-rejected', 'name' => 'RGPD recusado', 'business_sector_id' => 2])->save();
        $this->flushMail();

        $this->gc = User::factory()->create();
        $this->gc->assignRole('CreditManager');
    }

    /** Um titular, consentimento assinado ($signed) ou por assinar, link de docs emitido. */
    private function process(string $stage, bool $signed = true): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $status->id, 'creator_id' => $this->gc->id,
            'credit_manager_id' => $this->gc->id, 'stage' => $stage, 'priority' => 'media',
            'number' => 'C-' . Str::random(6),
            'docs_request_token' => Str::random(64), 'docs_request_sent_at' => now()->subDay(),
        ]);
        $details = FundingProposal::create([
            'proposal_id' => $proposal->id, 'financing_type' => 'Nova Aquisição', 'requested_capital' => 100000,
        ]);
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id, 'name' => 'Joao Fechado', 'email' => 'joao.fechado@invalid.example',
            'phone_number' => '912345678', 'first_holder' => true,
        ]);
        $holder->save();
        (new ProposalRgpdConsent())->forceFill([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id, 'client_email' => $holder->email,
            'client_name' => $holder->name, 'token' => Str::random(48), 'sent_at' => now()->subDays(2),
            'signed_at' => $signed ? now()->subDay() : null,
        ])->save();

        return $proposal->fresh();
    }

    /** Documentos carregados (por submeter) para todos os espaços do titular. */
    private function uploads(Proposal $p): void
    {
        $holder = AccountHolder::join('funding_proposals', 'funding_proposals.id', '=', 'account_holders.funding_proposal_id')
            ->where('funding_proposals.proposal_id', $p->id)->select('account_holders.*')->first();
        foreach (FundingRequiredDocument::forType('Nova Aquisição')->get() as $req) {
            foreach ($req->isCcSlot() ? ['front', 'back'] : [null] as $side) {
                Document::create([
                    'name' => 'qa.pdf', 'path' => 'qa/' . uniqid() . '.pdf', 'size' => 10, 'proposal_id' => $p->id,
                    'account_holder_id' => $req->is_per_holder ? $holder->id : null, 'funding_required_document_id' => $req->id,
                    'document_type' => 'funding_required', 'document_side' => $side, 'is_sensitive' => true,
                    'encrypted' => false, 'submitted_at' => null, 'review_status' => 'pending',
                ]);
            }
        }
    }

    // -- G3: submit ---------------------------------------------------------

    public function test_a_client_submit_moves_a_live_process_to_validation(): void
    {
        $p = $this->process('Documentos requisitados');
        $this->uploads($p);

        $this->post("/publico/docs/{$p->docs_request_token}/submit")->assertSessionHasNoErrors();

        $this->assertSame('Documentos em validação', $p->fresh()->stage);
    }

    public function test_a_client_submit_does_not_resurrect_a_closed_process(): void
    {
        foreach (self::CLOSED as $stage) {
            // Âncora: o mesmo cenário num processo vivo avança.
            $live = $this->process('Documentos requisitados');
            $this->uploads($live);
            $this->post("/publico/docs/{$live->docs_request_token}/submit");
            $this->assertSame('Documentos em validação', $live->fresh()->stage);
            $this->flushMail();

            $p = $this->process($stage);
            $this->uploads($p);
            $response = $this->post("/publico/docs/{$p->docs_request_token}/submit");
            // “Recusado RGPD” já respondia 404 (link morto depois da retirada).
            $stage === 'Recusado RGPD' ? $response->assertNotFound() : $response->assertSessionHasErrors('submit');

            $this->assertSame($stage, $p->fresh()->stage);
            $this->assertSame(0, $this->mailCount());
        }
    }

    public function test_a_client_cannot_upload_to_a_closed_process(): void
    {
        $req = FundingRequiredDocument::forType('Nova Aquisição')->get()->first(fn ($r) => !$r->isCcSlot());
        $send = fn (Proposal $p) => $this->post("/publico/docs/{$p->docs_request_token}/upload", [
            'required_document_id' => $req->id,
            'account_holder_id' => AccountHolder::join('funding_proposals', 'funding_proposals.id', '=', 'account_holders.funding_proposal_id')
                ->where('funding_proposals.proposal_id', $p->id)->value('account_holders.id'),
            'file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('doc.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF"),
        ]);

        $live = $this->process('Documentos requisitados');
        $send($live)->assertSessionHasNoErrors();
        $this->assertSame(1, Document::where('proposal_id', $live->id)->count(), 'âncora: o upload entra num processo vivo');

        foreach (['Cancelado', 'Descontinuado', 'Escriturado'] as $stage) {
            $p = $this->process($stage);
            $send($p)->assertSessionHasErrors('file');
            $this->assertSame(0, Document::where('proposal_id', $p->id)->count(), $stage);
        }
    }

    // -- G4: recusa de RGPD pendente --------------------------------------

    public function test_a_pending_refusal_closes_a_live_early_process(): void
    {
        $p = $this->process('RGPD enviado', false);
        $token = ProposalRgpdConsent::where('proposal_id', $p->id)->value('token');

        $this->post("/publico/rgpd/{$token}/recusar");

        $this->assertSame('Recusado RGPD', $p->fresh()->stage);
    }

    public function test_a_pending_refusal_does_not_overwrite_a_closed_process_nor_mail(): void
    {
        foreach (self::CLOSED as $stage) {
            $p = $this->process($stage, false);
            $consent = ProposalRgpdConsent::where('proposal_id', $p->id)->first();
            $this->flushMail();

            $this->post("/publico/rgpd/{$consent->token}/recusar");

            $this->assertNotNull($consent->fresh()->rejected_at, 'a recusa fica registada');
            $this->assertSame($stage, $p->fresh()->stage);
            $this->assertSame(0, $this->mailCount());
            $this->assertTrue(
                \App\Models\ProposalStatusHistory::where('proposal_id', $p->id)->where('description', 'like', '%A etapa não foi alterada%')->exists(),
                "$stage: a recusa fica no histórico do processo"
            );
        }
    }

    // -- G5: lembrete manual de documentos --------------------------------

    public function test_the_manual_docs_reminder_goes_to_a_live_process_but_not_a_closed_one(): void
    {
        $live = $this->process('Documentos requisitados');
        $this->actingAs($this->gc)->post("/processos/{$live->id}/docs/lembrete")->assertSessionHasNoErrors();
        $this->assertGreaterThan(0, $this->mailCount(), 'âncora: o lembrete sai num processo vivo');

        foreach (self::CLOSED as $stage) {
            $this->flushMail();
            $p = $this->process($stage);
            $this->actingAs($this->gc)->post("/processos/{$p->id}/docs/lembrete")->assertSessionHasErrors('docs_reminder');
            $this->assertSame(0, $this->mailCount(), $stage);
        }
    }

    private function transport()
    {
        return app('mail.manager')->mailer()->getSymfonyTransport();
    }

    private function flushMail(): void
    {
        $this->transport()->flush();
    }

    private function mailCount(): int
    {
        return count($this->transport()->messages());
    }
}
