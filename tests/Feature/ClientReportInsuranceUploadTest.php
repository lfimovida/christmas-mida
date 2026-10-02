<?php

namespace Tests\Feature;

use App\Mail\ClientReportMail;
use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Models\ProposalClientReport;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1146 — a Gestora de Crédito carrega a simulação de seguro REAL (PDF
 * emitido pela Real Vida) para seguir no relatório ao cliente em vez da que
 * geramos a partir do mapa (LF-1099).
 *
 * O que estes testes prendem:
 *  - com upload, o email leva o ficheiro carregado e NÃO o gerado;
 *  - sem upload, tudo fica exatamente como estava (o gerado segue);
 *  - remover o upload devolve o comportamento anterior;
 *  - o ficheiro fica no disco PRIVADO e só sai por rota autenticada;
 *  - só PDF, com limite de tamanho, e só quem já pode enviar o relatório;
 *  - o histórico de emails regista QUAL das duas seguiu.
 */
class ClientReportInsuranceUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        Storage::fake('private');
        Mail::fake();
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function makeProposal(User $gc): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'credit_manager_id'  => $gc->id,
            'stage'              => 'Documentos Aprovados',
            // Fixture anterior ao fluxo de consentimento (o RGPD tem o seu teste).
            'rgpd_consent_flow_exempt' => true,
            'priority'           => 'media',
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'requested_capital' => 150000,
            'financing_type'    => 'Nova Aquisição',
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Paula Silva',
            'email'               => 'paula@teste.pt',
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();

        // O cenário enviado tem de ser publicável (guarda do saveClientReport).
        FundingSimulationMap::create([
            'proposal_id'    => $proposal->id,
            'scenario_index' => 0,
            'scenario_name'  => 'Cenário 1',
            'bank_name'      => 'CGD',
            'prestacao'      => '750,00€',
            'duracao'        => '30',
            'seguro_vida'    => '40,00€',
            'multirriscos'   => '20,00€',
        ]);

        return $proposal;
    }

    private function upload(User $user, Proposal $proposal, ?UploadedFile $file = null)
    {
        return $this->actingAs($user)->post(
            route('process.client-report.insurance.upload', $proposal->id),
            ['file' => $file ?: UploadedFile::fake()->create('Simulacao Real Vida.pdf', 30, 'application/pdf')]
        );
    }

    private function send(User $user, Proposal $proposal, array $extra = [])
    {
        return $this->actingAs($user)->post(
            route('process.client-report.save', $proposal->id),
            $extra + ['body' => 'Segue o relatório do processo.', 'action' => 'send']
        );
    }

    private function generatedInsurancePdf(): UploadedFile
    {
        // O que o frontend gera hoje a partir do mapa (LF-1099).
        return UploadedFile::fake()->create('PaulaSilva_SeguroVida_TaxaMista_100000.pdf', 20, 'application/pdf');
    }

    private function attachmentNames(ClientReportMail $mail): array
    {
        return array_map(fn ($a) => $a['name'] ?? '', $mail->attachmentFiles);
    }

    private function lastReportLogContext(Proposal $proposal): array
    {
        $row = DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)
            ->where('email_type_key', 'client_report_sent')
            ->orderByDesc('id')
            ->first();

        return $row ? (array) json_decode($row->context ?? '{}', true) : [];
    }

    // ---- o upload substitui o gerado ------------------------------------

    public function test_an_uploaded_simulation_replaces_the_generated_one(): void
    {
        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeProposal($gc);

        $this->upload($gc, $proposal)->assertStatus(302)->assertSessionHasNoErrors();

        // O frontend deixa de gerar o PDF quando há upload, mas o servidor não
        // pode depender disso: mesmo com o gerado POSTado, é o carregado que vai.
        $this->send($gc, $proposal, [
            'map_pdf'       => UploadedFile::fake()->create('mapa_simulacoes.pdf', 20, 'application/pdf'),
            'insurance_pdf' => $this->generatedInsurancePdf(),
        ])->assertStatus(302)->assertSessionHasNoErrors();

        Mail::assertSent(ClientReportMail::class, function (ClientReportMail $mail) {
            $names = $this->attachmentNames($mail);

            return $mail->withInsurancePdf === true
                && in_array('Simulacao_Real_Vida.pdf', $names, true)
                && ! in_array('PaulaSilva_SeguroVida_TaxaMista_100000.pdf', $names, true);
        });

        $context = $this->lastReportLogContext($proposal);
        $this->assertSame('uploaded', $context['insurance_attachment'] ?? null);
        $this->assertSame('Simulacao_Real_Vida.pdf', $context['insurance_attachment_name'] ?? null);
    }

    public function test_without_an_upload_the_generated_simulation_still_goes(): void
    {
        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeProposal($gc);

        $this->send($gc, $proposal, [
            'map_pdf'       => UploadedFile::fake()->create('mapa_simulacoes.pdf', 20, 'application/pdf'),
            'insurance_pdf' => $this->generatedInsurancePdf(),
        ])->assertStatus(302)->assertSessionHasNoErrors();

        Mail::assertSent(ClientReportMail::class, function (ClientReportMail $mail) {
            $names = $this->attachmentNames($mail);

            return $mail->withInsurancePdf === true
                && in_array('PaulaSilva_SeguroVida_TaxaMista_100000.pdf', $names, true);
        });

        $context = $this->lastReportLogContext($proposal);
        $this->assertSame('generated', $context['insurance_attachment'] ?? null);
    }

    public function test_removing_the_upload_restores_the_generated_simulation(): void
    {
        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeProposal($gc);

        $this->upload($gc, $proposal)->assertStatus(302);
        $stored = ProposalClientReport::where('proposal_id', $proposal->id)->first()->insurance_pdf_path;
        Storage::disk('private')->assertExists($stored);

        $this->actingAs($gc)
            ->delete(route('process.client-report.insurance.delete', $proposal->id))
            ->assertStatus(302)->assertSessionHasNoErrors();

        Storage::disk('private')->assertMissing($stored);
        $this->assertNull(ProposalClientReport::where('proposal_id', $proposal->id)->first()->insurance_pdf_path);

        $this->send($gc, $proposal, ['insurance_pdf' => $this->generatedInsurancePdf()])
            ->assertStatus(302)->assertSessionHasNoErrors();

        Mail::assertSent(ClientReportMail::class, function (ClientReportMail $mail) {
            return in_array('PaulaSilva_SeguroVida_TaxaMista_100000.pdf', $this->attachmentNames($mail), true);
        });
    }

    public function test_a_second_upload_replaces_the_first_file_on_disk(): void
    {
        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeProposal($gc);

        $this->upload($gc, $proposal)->assertStatus(302);
        $first = ProposalClientReport::where('proposal_id', $proposal->id)->first()->insurance_pdf_path;

        $this->upload($gc, $proposal, UploadedFile::fake()->create('Simulacao v2.pdf', 30, 'application/pdf'))
            ->assertStatus(302)->assertSessionHasNoErrors();

        $report = ProposalClientReport::where('proposal_id', $proposal->id)->first();
        $this->assertNotSame($first, $report->insurance_pdf_path);
        $this->assertSame('Simulacao v2.pdf', $report->insurance_pdf_name);
        Storage::disk('private')->assertMissing($first);
        Storage::disk('private')->assertExists($report->insurance_pdf_path);
    }

    // ---- disco privado, leitura autenticada ------------------------------

    public function test_the_file_lands_on_the_private_disk_and_is_streamed_by_an_authenticated_route(): void
    {
        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeProposal($gc);

        $this->upload($gc, $proposal)->assertStatus(302);

        $path = ProposalClientReport::where('proposal_id', $proposal->id)->first()->insurance_pdf_path;
        $this->assertStringStartsWith('client-report-insurance/' . $proposal->id . '/', $path);
        Storage::disk('private')->assertExists($path);
        // Nunca no disco público — não pode existir um /storage/… para isto.
        Storage::disk('public')->assertMissing($path);

        $this->actingAs($gc)
            ->get(route('process.client-report.insurance.view', $proposal->id))
            ->assertStatus(200)
            ->assertHeader('Content-Type', 'application/pdf');

        // Sem sessão, nem os metadados: a rota vive atrás do middleware de auth
        // e um visitante é mandado para o login, nunca para o PDF.
        $this->app['auth']->guard()->logout();
        $this->app['auth']->forgetGuards();
        $this->get(route('process.client-report.insurance.view', $proposal->id))
            ->assertRedirect(route('login'));
    }

    // ---- validação -------------------------------------------------------

    public function test_a_non_pdf_upload_is_rejected(): void
    {
        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeProposal($gc);

        $this->upload($gc, $proposal, UploadedFile::fake()->create('nao-e-pdf.exe', 20, 'application/octet-stream'))
            ->assertSessionHasErrors('file');

        $this->assertNull(ProposalClientReport::where('proposal_id', $proposal->id)->first()?->insurance_pdf_path);
    }

    public function test_a_pdf_extension_over_a_non_pdf_body_is_rejected(): void
    {
        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeProposal($gc);

        // Extensão .pdf, conteúdo que não é PDF: é a regra `mimetypes` (lida do
        // conteúdo) que tem de a apanhar.
        $this->upload($gc, $proposal, UploadedFile::fake()->create('disfarçado.pdf', 20, 'application/x-msdownload'))
            ->assertSessionHasErrors('file');

        $this->assertNull(ProposalClientReport::where('proposal_id', $proposal->id)->first()?->insurance_pdf_path);
    }

    public function test_an_oversized_upload_is_rejected(): void
    {
        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeProposal($gc);

        // 20481 KB — um KB acima do teto de 20MB.
        $this->upload($gc, $proposal, UploadedFile::fake()->create('enorme.pdf', 20481, 'application/pdf'))
            ->assertSessionHasErrors('file');

        $this->assertNull(ProposalClientReport::where('proposal_id', $proposal->id)->first()?->insurance_pdf_path);
    }

    // ---- papéis e âmbito -------------------------------------------------

    public function test_a_consultant_cannot_upload_view_or_delete(): void
    {
        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeProposal($gc);
        $this->upload($gc, $proposal)->assertStatus(302);

        $consultant = $this->makeUser('Consultant');

        $this->upload($consultant, $proposal)->assertStatus(403);
        $this->actingAs($consultant)
            ->get(route('process.client-report.insurance.view', $proposal->id))
            ->assertStatus(403);
        $this->actingAs($consultant)
            ->delete(route('process.client-report.insurance.delete', $proposal->id))
            ->assertStatus(403);

        // O ficheiro do processo continua lá.
        Storage::disk('private')->assertExists(
            ProposalClientReport::where('proposal_id', $proposal->id)->first()->insurance_pdf_path
        );
    }

    public function test_a_gc_from_another_team_cannot_touch_this_process(): void
    {
        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeProposal($gc);
        $this->upload($gc, $proposal)->assertStatus(302);

        $otherGc = $this->makeUser('CreditTeamManager');

        $this->upload($otherGc, $proposal)->assertStatus(403);
        $this->actingAs($otherGc)
            ->get(route('process.client-report.insurance.view', $proposal->id))
            ->assertStatus(403);
        $this->actingAs($otherGc)
            ->delete(route('process.client-report.insurance.delete', $proposal->id))
            ->assertStatus(403);
    }

    // ---- o que a página do processo mostra -------------------------------

    public function test_the_process_page_carries_the_uploaded_file_metadata_and_no_public_url(): void
    {
        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeProposal($gc);

        $this->actingAs($gc)->get(route('process.detail', $proposal->id))
            ->assertStatus(200)
            ->assertInertia(fn ($page) => $page->where('clientReport.insurance_pdf', null));

        $this->upload($gc, $proposal)->assertStatus(302);

        $this->actingAs($gc)->get(route('process.detail', $proposal->id))
            ->assertStatus(200)
            ->assertInertia(fn ($page) => $page
                ->where('clientReport.insurance_pdf.name', 'Simulacao Real Vida.pdf')
                // Só metadados: o caminho no disco nunca sai para o browser.
                ->missing('clientReport.insurance_pdf.path')
                ->etc());
    }

    public function test_the_ceo_can_upload_on_any_process(): void
    {
        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeProposal($gc);

        $this->upload($this->makeUser('CEO'), $proposal)
            ->assertStatus(302)->assertSessionHasNoErrors();

        $this->assertNotNull(ProposalClientReport::where('proposal_id', $proposal->id)->first()->insurance_pdf_path);
    }
}
