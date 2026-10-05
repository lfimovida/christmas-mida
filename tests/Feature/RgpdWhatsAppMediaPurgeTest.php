<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\WhatsAppMessage;
use App\Services\RgpdConsentWithdrawalService;
use App\Services\WhatsAppMediaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesWhatsAppMediaProcesses;
use Tests\TestCase;

/**
 * A retirada do consentimento apaga os ficheiros da conversa WhatsApp
 * (LF-100371): as fotografias, PDFs e mensagens de voz do cliente, o que a
 * gestora lhe enviou, a cópia guardada como documento do processo — e as
 * colunas que os identificam ou os voltariam a ir buscar à Meta. O processo
 * vizinho, com o seu próprio ficheiro, fica intacto.
 */
class RgpdWhatsAppMediaPurgeTest extends TestCase
{
    use RefreshDatabase;
    use MakesWhatsAppMediaProcesses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWhatsAppMedia();

        foreach ([['funding-rgpd-rejected', 'Recusado RGPD']] as [$slug, $name]) {
            if (! ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill(['slug' => $slug, 'name' => $name, 'business_sector_id' => 2])->save();
            }
        }
    }

    private function consentFor(Proposal $proposal): ProposalRgpdConsent
    {
        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id'  => $proposal->id,
            'client_name'  => 'Joana Martins',
            'client_email' => 'joana@teste.pt',
            'client_nif'   => '245678913',
            'token'        => bin2hex(random_bytes(16)),
            'sent_at'      => now()->subDay(),
            'signed_at'    => now()->subHours(2),
        ])->save();

        return $consent->fresh();
    }

    public function test_withdrawal_deletes_the_conversation_files_and_leaves_the_neighbour_untouched(): void
    {
        [$proposal, $holder, $cm] = $this->makeWaProcess();
        [$neighbour, $neighbourHolder] = $this->makeWaProcess(null, '913000000', 'Nova Aquisição', '9002');

        // O que o cliente mandou, e a cópia guardada nos documentos do processo.
        $photo = $this->storedMedia($proposal, $holder, self::JPEG_BYTES, 'image/jpeg', 'image');
        $pdf = $this->storedMedia($proposal, $holder, self::PDF_BYTES, 'application/pdf', 'document', 'IRS Joana Martins.pdf');
        $slot = FundingRequiredDocument::forType('Nova Aquisição')->where('title', 'Recibos de vencimento')->firstOrFail();
        $this->actingAs($cm)->withHeaders(['Accept' => 'application/json'])
            ->post(route('process.whatsapp.media.save-document', ['proposalId' => $proposal->id, 'messageId' => $pdf->id]), [
                'funding_required_document_id' => $slot->id, 'holder_id' => $holder->id,
            ])->assertOk();
        $savedDoc = Document::where('proposal_id', $proposal->id)->firstOrFail();

        // Um ficheiro que uma descarga escreveu sem chegar a gravar a linha.
        Storage::disk('private')->put('whatsapp/' . $proposal->id . '/orfao.jpg', self::JPEG_BYTES);

        // O vizinho: mesmo tipo de ficheiro, outro processo.
        $theirs = $this->storedMedia($neighbour, $neighbourHolder, self::PDF_BYTES, 'application/pdf', 'document', 'IRS vizinho.pdf');

        // Âncora: antes da retirada, tudo está no disco.
        foreach ([$photo->media_path, $pdf->media_path, $savedDoc->path, $theirs->media_path] as $path) {
            $this->assertTrue(Storage::disk('private')->exists($path), $path);
        }

        $result = RgpdConsentWithdrawalService::withdraw($this->consentFor($proposal), '245678913', Request::create('/', 'POST'));
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);

        // Os ficheiros do processo saíram do disco — a pasta inteira.
        $this->assertSame([], Storage::disk('private')->allFiles('whatsapp/' . $proposal->id));
        $this->assertFalse(Storage::disk('private')->exists($savedDoc->path), 'a cópia nos documentos do processo sai com purgeDocuments');

        // As linhas ficam como registo, sem o que identifica o ficheiro.
        foreach ([$photo->fresh(), $pdf->fresh()] as $row) {
            $this->assertSame(WhatsAppMediaService::STATUS_PURGED, $row->media_status);
            $this->assertNull($row->media_path);
            $this->assertNull($row->media_original_name);
            $this->assertNull($row->media_sha256);
            $this->assertNull($row->media_id, 'com o id e o token, a Meta devolvia o ficheiro');
            $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $row->phone);
            // O facto fica: que tipo de ficheiro, quando.
            $this->assertNotNull($row->media_type);
            $this->assertNotNull($row->created_at);
        }
        $this->assertNotNull($savedDoc->fresh()->purged_at);
        $this->assertNull($savedDoc->fresh()->path);

        // O vizinho não foi tocado.
        $this->assertSame(self::PDF_BYTES, Storage::disk('private')->get($theirs->media_path));
        $fresh = $theirs->fresh();
        $this->assertSame(WhatsAppMediaService::STATUS_STORED, $fresh->media_status);
        $this->assertSame('IRS vizinho.pdf', $fresh->media_original_name);
        $this->assertSame('+351912345678', $fresh->phone);
        $this->assertNotNull($fresh->media_id);
    }

    public function test_after_withdrawal_the_file_route_has_nothing_to_serve(): void
    {
        [$proposal, $holder, $cm] = $this->makeWaProcess();
        $photo = $this->storedMedia($proposal, $holder, self::JPEG_BYTES, 'image/jpeg', 'image');
        $url = route('process.whatsapp.media', ['proposalId' => $proposal->id, 'messageId' => $photo->id]);
        $this->actingAs($cm)->get($url)->assertOk();

        RgpdConsentWithdrawalService::withdraw($this->consentFor($proposal), '245678913', Request::create('/', 'POST'));

        $this->actingAs($cm)->get($url)->assertNotFound();
    }
}
