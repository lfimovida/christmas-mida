<?php

namespace Tests\Feature;

use App\Mail\ClientReportMail;
use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1099 — o PDF da simulação do Seguro de Vida no relatório ao cliente.
 *
 * O envio (saveClientReport) já anexava mapa + FINEs; passa a aceitar um
 * `insurance_pdf` gerado no browser (mesmo pipeline @react-pdf do mapa) e:
 *  - anexa-o com o nome vindo do frontend, SANEADO (é um nome de ficheiro
 *    fornecido pelo browser);
 *  - só menciona "a simulação do Seguro de Vida" na caixa "Em anexo" do email
 *    quando o anexo segue mesmo (withInsurancePdf) — nunca promete um anexo
 *    que não existe;
 *  - sem insurance_pdf tudo fica exatamente como estava.
 */
class ClientReportInsurancePdfTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        Mail::fake();
    }

    private function makeGc(): User
    {
        $user = User::factory()->create();
        $user->assignRole('CreditTeamManager');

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
            // Fixture anterior ao fluxo de consentimento: o que se testa aqui não é o RGPD
            // (esse portão tem o seu teste: OutgoingSendGuardsTest).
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

        // O cenário enviado tem de ter valores (guarda do saveClientReport).
        FundingSimulationMap::create([
            'proposal_id'    => $proposal->id,
            'scenario_index' => 0,
            'scenario_name'  => 'Cenário 1',
            'bank_name'      => 'CGD',
            'prestacao'      => '750,00€',
            'duracao'        => '30',
            // Coluna comparável: sem as três parcelas do total mensal o portão
            // de envio recusa o cenário (H1).
            'seguro_vida'    => '40,00€',
            'multirriscos'   => '20,00€',
        ]);

        return $proposal;
    }

    private function send(User $gc, Proposal $proposal, array $extra = [])
    {
        return $this->actingAs($gc)->post(
            route('process.client-report.save', $proposal->id),
            $extra + ['body' => 'Segue o relatório do processo.', 'action' => 'send']
        );
    }

    public function test_the_insurance_pdf_is_attached_and_announced_when_sent(): void
    {
        $gc = $this->makeGc();
        $proposal = $this->makeProposal($gc);

        $this->send($gc, $proposal, [
            'map_pdf'       => UploadedFile::fake()->create('mapa_simulacoes.pdf', 20, 'application/pdf'),
            // O nome vem do frontend no padrão dos anexos manuais das GCs
            // ("…_TxMista3Anos_100000.pdf"); o acento tem de ser saneado.
            'insurance_pdf' => UploadedFile::fake()->create('PaulaBiléuSilva_SeguroVida_TaxaMista_100000.pdf', 20, 'application/pdf'),
        ])->assertStatus(302)->assertSessionHasNoErrors();

        Mail::assertSent(ClientReportMail::class, function (ClientReportMail $mail) {
            $names = array_map(fn ($a) => $a['name'] ?? '', $mail->attachmentFiles);

            return $mail->withInsurancePdf === true
                && in_array('Mapa de Simulacoes.pdf', $names, true)
                && in_array('PaulaBileuSilva_SeguroVida_TaxaMista_100000.pdf', $names, true);
        });
    }

    public function test_without_the_insurance_pdf_nothing_changes(): void
    {
        $gc = $this->makeGc();
        $proposal = $this->makeProposal($gc);

        $this->send($gc, $proposal, [
            'map_pdf' => UploadedFile::fake()->create('mapa_simulacoes.pdf', 20, 'application/pdf'),
        ])->assertStatus(302)->assertSessionHasNoErrors();

        Mail::assertSent(ClientReportMail::class, function (ClientReportMail $mail) {
            $names = array_map(fn ($a) => $a['name'] ?? '', $mail->attachmentFiles);

            return $mail->withInsurancePdf === false
                && in_array('Mapa de Simulacoes.pdf', $names, true)
                && count($names) === 1; // sem FINEs neste processo, só o mapa
        });
    }

    /** LF-100380 (validation 29/09, finding 4): two offers of one bank never reach the client as two identical file names. */
    public function test_two_offers_of_one_bank_are_attached_under_their_own_names(): void
    {
        \Illuminate\Support\Facades\Storage::fake('private');
        $gc = $this->makeGc();
        $proposal = $this->makeProposal($gc);
        foreach ([null, 'CGD – Aquisição + obras'] as $i => $label) {
            $path = "fines/{$proposal->id}/fine-{$i}.pdf";
            \Illuminate\Support\Facades\Storage::disk('private')->put($path, '%PDF-1.4');
            \App\Models\BankFine::create(['proposal_id' => $proposal->id, 'bank_name' => 'CGD', 'scenario_type' => 'mista', 'offer_label' => $label, 'path' => $path, 'original_name' => 'FINE.pdf', 'size' => 8]);
        }

        $this->send($gc, $proposal)->assertStatus(302)->assertSessionHasNoErrors();

        Mail::assertSent(ClientReportMail::class, function (ClientReportMail $mail) {
            $names = array_map(fn ($a) => $a['name'] ?? '', $mail->attachmentFiles);

            return in_array('FINE.pdf', $names, true)
                && in_array('FINE - CGD - Aquisicao + obras.pdf', $names, true);
        });
    }

    public function test_a_hostile_filename_falls_back_to_a_safe_name(): void
    {
        $gc = $this->makeGc();
        $proposal = $this->makeProposal($gc);

        $this->send($gc, $proposal, [
            'insurance_pdf' => UploadedFile::fake()->create('___.pdf', 20, 'application/pdf'),
        ])->assertStatus(302)->assertSessionHasNoErrors();

        Mail::assertSent(ClientReportMail::class, function (ClientReportMail $mail) {
            $names = array_map(fn ($a) => $a['name'] ?? '', $mail->attachmentFiles);

            return $mail->withInsurancePdf === true
                && in_array('Simulacao Seguro de Vida.pdf', $names, true);
        });
    }

    public function test_the_email_body_mentions_the_insurance_attachment_only_when_present(): void
    {
        // O render é feito diretamente no Mailable — é o mesmo template que o
        // envio usa, sem depender do transporte.
        $with = new ClientReportMail(
            bodyText: 'Corpo.',
            processNumber: 'LFS.08.001',
            clientName: 'Paula Silva',
            withInsurancePdf: true,
        );
        $without = new ClientReportMail(
            bodyText: 'Corpo.',
            processNumber: 'LFS.08.001',
            clientName: 'Paula Silva',
            withInsurancePdf: false,
        );

        $this->assertStringContainsString('a simulação do Seguro de Vida', $with->render());
        $this->assertStringNotContainsString('a simulação do Seguro de Vida', $without->render());
    }

    public function test_a_non_pdf_insurance_file_is_rejected(): void
    {
        $gc = $this->makeGc();
        $proposal = $this->makeProposal($gc);

        $this->send($gc, $proposal, [
            'insurance_pdf' => UploadedFile::fake()->create('nao-e-pdf.exe', 20, 'application/octet-stream'),
        ])->assertSessionHasErrors('insurance_pdf');

        Mail::assertNothingSent();
    }
}
