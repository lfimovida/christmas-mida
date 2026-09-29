<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\WhatsAppMessage;
use App\Services\WhatsAppMediaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesWhatsAppMediaProcesses;
use Tests\TestCase;

/**
 * Quem vê e quem guarda os ficheiros da conversa WhatsApp (LF-100371): a regra
 * dos documentos do processo (canViewProposalDocuments), no ecrã E na rota, e
 * «Guardar como documento» a pôr o ficheiro nos documentos por validar.
 */
class WhatsAppMediaAccessTest extends TestCase
{
    use RefreshDatabase;
    use MakesWhatsAppMediaProcesses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWhatsAppMedia();
    }

    private function mediaUrl($proposal, WhatsAppMessage $m, array $query = []): string
    {
        return route('process.whatsapp.media', ['proposalId' => $proposal->id, 'messageId' => $m->id] + $query);
    }

    private function logFor($user, $proposal): array
    {
        return $this->actingAs($user)
            ->get(route('process.detail', $proposal->id))
            ->assertOk()
            ->viewData('page')['props']['proposal']['whatsappLogs'][0];
    }

    public function test_the_conversation_shows_the_file_to_the_credit_team_and_hides_it_from_the_consultant(): void
    {
        $consultant = $this->makeWaUser('Consultant');
        [$proposal, $holder] = $this->makeWaProcess($consultant);
        $m = $this->storedMedia($proposal, $holder, self::PDF_BYTES, 'application/pdf', 'document', 'IRS 2025.pdf');

        // Âncora: a Gestora de Crédito (CreditManager) vê nome, tamanho e link.
        $log = $this->logFor($this->makeWaUser('CreditManager'), $proposal);
        $this->assertFalse($log['media']['hidden']);
        $this->assertSame('IRS 2025.pdf', $log['media']['name']);
        $this->assertSame($this->mediaUrl($proposal, $m), $log['media']['url']);
        $this->assertTrue($log['media']['can_save']);

        // O Consultor, criador do processo, sabe que houve um documento — mas
        // nem o nome, nem o link.
        $log = $this->logFor($consultant, $proposal);
        $this->assertSame(['kind' => 'document', 'status' => 'stored', 'hidden' => true], $log['media']);
        $this->assertStringNotContainsString('IRS 2025', json_encode($log));
    }

    public function test_the_file_route_serves_the_credit_team_and_refuses_the_consultant(): void
    {
        $consultant = $this->makeWaUser('Consultant');
        [$proposal, $holder] = $this->makeWaProcess($consultant);
        $m = $this->storedMedia($proposal, $holder, self::JPEG_BYTES, 'image/jpeg', 'image');

        $response = $this->actingAs($this->makeWaUser('CreditManager'))->get($this->mediaUrl($proposal, $m));
        $response->assertOk();
        $this->assertSame(self::JPEG_BYTES, file_get_contents($response->baseResponse->getFile()->getPathname()));
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('sandbox', $response->headers->get('Content-Security-Policy'));
        $this->assertStringStartsWith('inline', $response->headers->get('Content-Disposition'));

        $download = $this->actingAs($this->makeWaUser('CreditManager'))
            ->get($this->mediaUrl($proposal, $m, ['download' => 1]));
        $download->assertOk();
        $this->assertStringStartsWith('attachment', $download->headers->get('Content-Disposition'));

        $this->actingAs($consultant)->get($this->mediaUrl($proposal, $m))->assertForbidden();
    }

    public function test_a_voice_note_or_a_video_opened_in_a_tab_can_play_while_documents_stay_sandboxed(): void
    {
        // `sandbox` left the browser's media document with a disabled player
        // at «0:00» (validação do #434): audio and video get a policy that lets
        // only the media load; PDFs and images keep the sandbox.
        $cm = $this->makeWaUser('CreditManager');
        [$proposal, $holder] = $this->makeWaProcess($cm);
        $cases = [
            ['audio/ogg', 'audio', self::OGG_BYTES, "default-src 'none'; media-src 'self'"],
            ['video/mp4', 'video', "\x00\x00\x00\x20ftypisom-video-do-cliente", "default-src 'none'; media-src 'self'"],
            ['application/pdf', 'document', self::PDF_BYTES, 'sandbox'],
            ['image/jpeg', 'image', self::JPEG_BYTES, 'sandbox'],
        ];

        foreach ($cases as [$mime, $type, $bytes, $policy]) {
            $m = $this->storedMedia($proposal, $holder, $bytes, $mime, $type);
            $response = $this->actingAs($cm)->get($this->mediaUrl($proposal, $m));
            $response->assertOk();
            $this->assertSame($mime, $response->headers->get('Content-Type'), $mime);
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'), $mime);
            $this->assertSame($policy, $response->headers->get('Content-Security-Policy'), $mime);
        }
    }

    public function test_a_gestora_de_credito_only_opens_files_of_her_own_processes(): void
    {
        $gc = $this->makeWaUser('CreditTeamManager');
        [$mine, $holder] = $this->makeWaProcess($gc);
        [$other, $otherHolder] = $this->makeWaProcess(null, '913000000', 'Nova Aquisição', '9002');
        $own = $this->storedMedia($mine, $holder, self::JPEG_BYTES, 'image/jpeg');
        $foreign = $this->storedMedia($other, $otherHolder, self::JPEG_BYTES, 'image/jpeg');

        $this->actingAs($gc)->get($this->mediaUrl($mine, $own))->assertOk();
        $this->actingAs($gc)->get($this->mediaUrl($other, $foreign))->assertForbidden();
    }

    public function test_a_message_of_another_process_is_not_found_through_this_one(): void
    {
        $cm = $this->makeWaUser('CreditManager');
        [$proposal, $holder] = $this->makeWaProcess($cm);
        [$other, $otherHolder] = $this->makeWaProcess(null, '913000000', 'Nova Aquisição', '9002');
        $own = $this->storedMedia($proposal, $holder, self::JPEG_BYTES, 'image/jpeg');
        $foreign = $this->storedMedia($other, $otherHolder, self::PDF_BYTES, 'application/pdf', 'document');

        $this->actingAs($cm)->get($this->mediaUrl($proposal, $own))->assertOk();
        $this->actingAs($cm)
            ->get(route('process.whatsapp.media', ['proposalId' => $proposal->id, 'messageId' => $foreign->id]))
            ->assertNotFound();
    }

    public function test_a_path_outside_the_process_folder_is_never_served(): void
    {
        $cm = $this->makeWaUser('CreditManager');
        [$proposal, $holder] = $this->makeWaProcess($cm);
        [$other, $otherHolder] = $this->makeWaProcess(null, '913000000', 'Nova Aquisição', '9002');
        $foreign = $this->storedMedia($other, $otherHolder, self::PDF_BYTES, 'application/pdf', 'document');
        $m = $this->storedMedia($proposal, $holder, self::JPEG_BYTES, 'image/jpeg');
        $this->actingAs($cm)->get($this->mediaUrl($proposal, $m))->assertOk();

        foreach ([
            $foreign->media_path,                                                    // pasta de outro processo
            'whatsapp/' . $proposal->id . '/../' . $other->id . '/' . basename($foreign->media_path),
            'documents/qualquer.pdf',
            'whatsapp/' . $proposal->id . '/sub/../../' . $other->id . '/x.pdf',
        ] as $path) {
            $m->forceFill(['media_path' => $path])->save();
            $this->actingAs($cm)->get($this->mediaUrl($proposal, $m))->assertNotFound();
        }
    }

    public function test_a_type_that_does_not_render_in_the_browser_is_always_a_download(): void
    {
        $cm = $this->makeWaUser('CreditManager');
        [$proposal, $holder] = $this->makeWaProcess($cm);
        $m = $this->storedMedia($proposal, $holder, "just text\n", 'text/plain', 'document', 'nota.txt');

        $response = $this->actingAs($cm)->get($this->mediaUrl($proposal, $m));
        $response->assertOk();
        $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment', $response->headers->get('Content-Disposition'));
    }

    private function reciboSlot(): FundingRequiredDocument
    {
        return FundingRequiredDocument::forType('Nova Aquisição')->where('title', 'Recibos de vencimento')->firstOrFail();
    }

    private function save($user, $proposal, WhatsAppMessage $m, array $data)
    {
        return $this->actingAs($user)
            ->withHeaders(['Accept' => 'application/json'])
            ->post(route('process.whatsapp.media.save-document', ['proposalId' => $proposal->id, 'messageId' => $m->id]), $data);
    }

    public function test_save_as_document_files_it_under_the_category_as_a_team_upload_marked_as_whatsapp(): void
    {
        $cm = $this->makeWaUser('CreditManager');
        [$proposal, $holder] = $this->makeWaProcess($cm);
        $m = $this->storedMedia($proposal, $holder, self::PDF_BYTES, 'application/pdf', 'document', 'recibo agosto.pdf');
        $slot = $this->reciboSlot();

        $this->save($cm, $proposal, $m, ['funding_required_document_id' => $slot->id, 'holder_id' => $holder->id])
            ->assertOk();

        $doc = Document::where('proposal_id', $proposal->id)->firstOrFail();
        $this->assertSame($slot->id, (int) $doc->funding_required_document_id);
        $this->assertSame($holder->id, (int) $doc->account_holder_id);
        $this->assertSame($cm->id, (int) $doc->created_by);
        $this->assertNotNull($doc->submitted_at, 'publicado no painel dos documentos');
        $this->assertTrue((bool) $doc->encrypted);
        $this->assertStringEndsWith('.pdf', $doc->path);
        $this->assertSame(self::PDF_BYTES, Crypt::decrypt(Storage::disk('private')->get($doc->path)));
        $this->assertSame($doc->id, (int) $m->fresh()->media_document_id);

        // What the documents panel shows (validação do #434): a team upload —
        // outside the validation cycle, the category counted as approved, like
        // a document the client e-mailed to the credit manager (decisão de
        // 19/08) — and marked as received through WhatsApp.
        $props = $this->actingAs($cm)
            ->get(route('process.detail', $proposal->id))
            ->assertOk()
            ->viewData('page')['props'];
        $row = collect(\Illuminate\Support\Arr::dot($props))
            ->filter(fn ($v, $k) => str_ends_with($k, '.id') && $v === $doc->id && str_contains($k, '.files.'))
            ->keys()
            ->map(fn ($k) => \Illuminate\Support\Str::beforeLast($k, '.files.'))
            ->first();
        $this->assertNotNull($row, 'o documento aparece numa linha da checklist do painel');
        $category = \Illuminate\Support\Arr::get($props, $row);
        $file = collect($category['files'])->firstWhere('id', $doc->id);
        $this->assertTrue($file['outside_cycle'], 'upload da equipa: fora do ciclo de validação');
        $this->assertTrue($file['via_whatsapp'], 'o painel diz que veio pela conversa WhatsApp');
        $this->assertSame($cm->name, $file['uploaded_by']);
        $this->assertSame('approved', $category['category_status'], 'implicitamente validado, como o upload por email');
        $this->assertSame(0, $proposal->fresh()->fundingValidationSummary()['total'], 'não entra na contagem «por validar»');

        // O mesmo ficheiro não entra duas vezes.
        $this->save($cm, $proposal, $m, ['funding_required_document_id' => $slot->id, 'holder_id' => $holder->id])
            ->assertStatus(422);
        $this->assertSame(1, Document::where('proposal_id', $proposal->id)->count());
    }

    public function test_save_as_document_refuses_whoever_cannot_see_the_documents(): void
    {
        $consultant = $this->makeWaUser('Consultant');
        [$proposal, $holder] = $this->makeWaProcess($consultant);
        $m = $this->storedMedia($proposal, $holder, self::PDF_BYTES, 'application/pdf', 'document');

        $this->save($this->makeWaUser('CreditManager'), $proposal, $m, ['funding_required_document_id' => $this->reciboSlot()->id, 'holder_id' => $holder->id])
            ->assertOk();
        $m->forceFill(['media_document_id' => null])->save();
        Document::query()->delete();

        $this->save($consultant, $proposal, $m, ['funding_required_document_id' => $this->reciboSlot()->id, 'holder_id' => $holder->id])
            ->assertForbidden();
        $this->assertSame(0, Document::count());
    }

    public function test_save_as_document_refuses_the_cc_a_foreign_category_a_foreign_holder_and_a_non_document_type(): void
    {
        $cm = $this->makeWaUser('CreditManager');
        [$proposal, $holder] = $this->makeWaProcess($cm);
        [, $otherHolder] = $this->makeWaProcess(null, '913000000', 'Nova Aquisição', '9002');
        $m = $this->storedMedia($proposal, $holder, self::JPEG_BYTES, 'image/jpeg');
        $cc = FundingRequiredDocument::forType('Nova Aquisição')->where('title', 'Cartão de Cidadão')->firstOrFail();
        $foreignSlot = FundingRequiredDocument::where('financing_type', 'Financiamento a 100%')
            ->where('title', 'Certidão Predial Negativa – AT')->firstOrFail();

        $this->save($cm, $proposal, $m, ['funding_required_document_id' => $cc->id, 'holder_id' => $holder->id])
            ->assertStatus(422)->assertJsonValidationErrors('funding_required_document_id');
        $this->save($cm, $proposal, $m, ['funding_required_document_id' => $foreignSlot->id, 'holder_id' => $holder->id])
            ->assertStatus(422)->assertJsonValidationErrors('funding_required_document_id');
        $this->save($cm, $proposal, $m, ['funding_required_document_id' => $this->reciboSlot()->id, 'holder_id' => $otherHolder->id])
            ->assertStatus(422)->assertJsonValidationErrors('holder_id');

        $voice = $this->storedMedia($proposal, $holder, self::OGG_BYTES, 'audio/ogg', 'audio');
        $this->save($cm, $proposal, $voice, ['funding_required_document_id' => $this->reciboSlot()->id, 'holder_id' => $holder->id])
            ->assertStatus(422);

        $this->assertSame(0, Document::count());

        // Âncora: o mesmo pedido, válido, passa.
        $this->save($cm, $proposal, $m, ['funding_required_document_id' => $this->reciboSlot()->id, 'holder_id' => $holder->id])
            ->assertOk();
        $this->assertSame(1, Document::count());
    }

    public function test_save_as_document_is_refused_once_consent_was_withdrawn(): void
    {
        $cm = $this->makeWaUser('CreditManager');
        [$proposal, $holder] = $this->makeWaProcess($cm);
        $m = $this->storedMedia($proposal, $holder, self::PDF_BYTES, 'application/pdf', 'document');
        $proposal->forceFill(['stage' => 'Recusado RGPD'])->save();

        $this->save($cm, $proposal, $m, ['funding_required_document_id' => $this->reciboSlot()->id, 'holder_id' => $holder->id])
            ->assertForbidden();
        $this->assertSame(0, Document::count());
    }
}
