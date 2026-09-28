<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\GeneralSetting;
use App\Models\WhatsAppMessage;
use App\Services\SecondHolderService;
use App\Services\WhatsAppMediaService;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesWhatsAppMediaProcesses;
use Tests\TestCase;

/**
 * As correções da revisão dupla do LF-100371. Cada teste fica vermelho com a
 * sua correção desfeita.
 */
class WhatsAppMediaReviewFixesTest extends TestCase
{
    use RefreshDatabase;
    use MakesWhatsAppMediaProcesses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWhatsAppMedia();
    }

    private function inbound(): WhatsAppMessage
    {
        return WhatsAppMessage::where('direction', 'inbound')->firstOrFail();
    }

    // ---------------------------------------------------------------
    // Remover um titular acrescentado leva os ficheiros DELE, não os do outro
    // ---------------------------------------------------------------

    public function test_removing_an_added_titular_deletes_his_files_and_keeps_the_other_titulars(): void
    {
        [$proposal, $first, $cm] = $this->makeWaProcess();
        $added = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $first->funding_proposal_id, 'name' => 'Rui Martins',
            'email' => 'rui@teste.pt', 'phone_number' => '913000000', 'nif' => '123456789',
            'first_holder' => false, 'added_at' => now()->subDay(), 'added_by_user_id' => $cm->id,
        ]);
        $added->save();

        $his = $this->storedMedia($proposal, $added, self::JPEG_BYTES, 'image/jpeg', 'image', 'CC Rui.jpg');
        $hers = $this->storedMedia($proposal, $first, self::PDF_BYTES, 'application/pdf', 'document', 'IRS Joana.pdf');
        $url = fn ($m) => route('process.whatsapp.media', ['proposalId' => $proposal->id, 'messageId' => $m->id]);
        $this->actingAs($cm)->get($url($his))->assertOk();

        SecondHolderService::remove($proposal->fresh(), $added->fresh(), $cm);

        $this->assertFalse(Storage::disk('private')->exists($his->media_path));
        $row = $his->fresh();
        $this->assertSame(WhatsAppMediaService::STATUS_PURGED, $row->media_status);
        $this->assertNull($row->media_path);
        $this->assertNull($row->media_original_name);
        $this->assertNull($row->media_id);
        $this->assertNull($row->media_sha256);
        $this->actingAs($cm)->get($url($his))->assertNotFound();

        // A 1.ª titular fica com o seu ficheiro.
        $this->assertSame(self::PDF_BYTES, Storage::disk('private')->get($hers->media_path));
        $this->assertSame('IRS Joana.pdf', $hers->fresh()->media_original_name);
        $this->actingAs($cm)->get($url($hers))->assertOk();
    }

    public function test_deleting_the_process_deletes_its_conversation_files(): void
    {
        [$proposal, $holder, $cm] = $this->makeWaProcess();
        [$other, $otherHolder] = $this->makeWaProcess(null, '913000000', 'Nova Aquisição', '9002');
        $mine = $this->storedMedia($proposal, $holder, self::JPEG_BYTES, 'image/jpeg');
        $theirs = $this->storedMedia($other, $otherHolder, self::JPEG_BYTES, 'image/jpeg');

        $this->actingAs($cm)->withHeaders(['Accept' => 'application/json'])
            ->delete(route('process.delete', $proposal->id))->assertOk();

        $this->assertSame([], Storage::disk('private')->allFiles('whatsapp/' . $proposal->id));
        $this->assertTrue(Storage::disk('private')->exists($theirs->media_path), 'o processo vizinho fica');
        $this->assertSame(0, WhatsAppMessage::whereKey($mine->id)->count());
    }

    // ---------------------------------------------------------------
    // Descarga: casos que ficavam errados
    // ---------------------------------------------------------------

    public function test_a_document_named_without_an_extension_is_stored_by_its_type_and_signature(): void
    {
        $this->makeWaProcess();
        $this->metaHas('2000000001', self::PDF_BYTES, 'application/pdf');

        $this->deliverWa($this->mediaMessage('wamid.NOEXT', '351912345678', 'document', '2000000001', 'application/pdf', 'Documento digitalizado'));

        $row = $this->inbound();
        $this->assertSame(WhatsAppMediaService::STATUS_STORED, $row->media_status);
        $this->assertStringEndsWith('.pdf', $row->media_path);
        // E sem extensão continua a valer a assinatura: um executável não passa.
        $this->metaHas('2000000002', "MZ\x90\x00programa", 'application/pdf');
        $this->deliverWa($this->mediaMessage('wamid.NOEXT2', '351912345678', 'document', '2000000002', 'application/pdf', 'Documento'));
        $this->assertSame('executable', WhatsAppMessage::where('wa_message_id', 'wamid.NOEXT2')->value('media_error'));
    }

    public function test_an_expired_token_is_retried_not_given_up(): void
    {
        $this->makeWaProcess();
        $this->metaMedia['2000000003'] = ['info' => 401, 'bytes' => 404];

        $this->deliverWa($this->mediaMessage('wamid.401', '351912345678', 'image', '2000000003', 'image/jpeg'));

        $row = $this->inbound();
        $this->assertSame(WhatsAppMediaService::STATUS_PENDING, $row->media_status);
        $this->assertSame('http_401', $row->media_error);

        // O token foi corrigido: a tentativa seguinte guarda o ficheiro.
        $this->metaHas('2000000003', self::JPEG_BYTES, 'image/jpeg');
        $this->travel(2)->minutes();
        $this->artisan('whatsapp:retry-media')->assertSuccessful();
        $this->assertSame(WhatsAppMediaService::STATUS_STORED, $row->fresh()->media_status);
    }

    public function test_the_token_never_travels_over_plain_http(): void
    {
        $this->makeWaProcess();
        $this->metaHas('2000000004', self::JPEG_BYTES, 'image/jpeg', [
            'url' => 'http://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=2000000004',
        ]);

        $this->deliverWa($this->mediaMessage('wamid.HTTP', '351912345678', 'image', '2000000004', 'image/jpeg'));

        $this->assertSame('bad_media_url', $this->inbound()->media_error);
        Http::assertNotSent(fn ($r) => str_starts_with($r->url(), 'http://'));
    }

    public function test_without_credentials_the_message_keeps_the_placeholder_instead_of_waiting_forever(): void
    {
        $this->makeWaProcess();
        $this->metaHas('2000000005', self::JPEG_BYTES, 'image/jpeg');
        config(['services.whatsapp.token' => '']);

        $this->deliverWa($this->mediaMessage('wamid.NOCRED', '351912345678', 'image', '2000000005', 'image/jpeg'));

        $row = $this->inbound();
        $this->assertNull($row->media_status);
        $this->assertStringContainsString('ainda não é guardado', $row->body);
        Http::assertNothingSent();
    }

    public function test_a_text_file_carrying_markup_or_a_script_is_refused(): void
    {
        $this->makeWaProcess();
        $this->metaHas('2000000006', "Olá\n<script>alert(1)</script>", 'text/plain');
        $this->metaHas('2000000007', "Notas do cliente: rendimento 1 850 €\n", 'text/plain');

        $this->deliverWa($this->mediaMessage('wamid.TXT1', '351912345678', 'document', '2000000006', 'text/plain', 'notas.txt'));
        $this->deliverWa($this->mediaMessage('wamid.TXT2', '351912345678', 'document', '2000000007', 'text/plain', 'notas2.txt'));

        $this->assertSame('executable', WhatsAppMessage::where('wa_message_id', 'wamid.TXT1')->value('media_error'));
        $this->assertSame(WhatsAppMediaService::STATUS_STORED, WhatsAppMessage::where('wa_message_id', 'wamid.TXT2')->value('media_status'));
    }

    public function test_a_row_stuck_after_its_last_attempt_is_closed_and_does_not_block_the_queue(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        // Um processo morreu a meio da 5.ª tentativa: pending, 5 tentativas, reserva expirada.
        $stuck = WhatsAppMessage::create([
            'direction' => 'inbound', 'wa_message_id' => 'wamid.STUCK', 'phone' => '+351912345678',
            'body' => WhatsAppMediaService::pendingNotice('image'), 'status' => 'received',
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
            'media_type' => 'image', 'media_id' => '2000000008', 'media_status' => 'pending',
            'media_attempts' => WhatsAppMediaService::MAX_ATTEMPTS, 'media_next_attempt_at' => now()->subMinute(),
        ]);
        $this->assertFalse(WhatsAppMediaService::dueForRetry()->contains($stuck->id));

        $this->artisan('whatsapp:retry-media')->assertSuccessful();

        $row = $stuck->fresh();
        $this->assertSame(WhatsAppMediaService::STATUS_FAILED, $row->media_status);
        $this->assertSame('lease_expired', $row->media_error);
        $this->assertStringContainsString('O ficheiro não foi guardado na plataforma', $row->body);
    }

    public function test_with_the_switch_off_the_retry_command_leaves_pending_rows_alone(): void
    {
        $this->makeWaProcess();
        $this->metaHas('2000000009', self::JPEG_BYTES, 'image/jpeg');
        $this->metaMedia['2000000009']['bytes'] = 503;
        $this->deliverWa($this->mediaMessage('wamid.OFF', '351912345678', 'image', '2000000009', 'image/jpeg'));
        $this->assertSame(1, (int) $this->inbound()->media_attempts);

        GeneralSetting::updateOrCreate(['key' => 'whatsapp_enabled'], ['value' => 'false', 'type' => 'boolean']);
        $this->travel(3)->hours();
        $this->artisan('whatsapp:retry-media')->assertSuccessful();

        $this->assertSame(1, (int) $this->inbound()->media_attempts);
        $this->assertSame(WhatsAppMediaService::STATUS_PENDING, $this->inbound()->media_status);
    }

    public function test_the_webhook_answer_is_closed_so_meta_does_not_wait_for_the_download(): void
    {
        $this->makeWaProcess();
        $this->metaHas('2000000010', self::JPEG_BYTES, 'image/jpeg');

        $response = $this->deliverWa($this->mediaMessage('wamid.CLOSE', '351912345678', 'image', '2000000010', 'image/jpeg'));

        $response->assertJson(['received' => true]);
        $this->assertSame('close', $response->headers->get('Connection'));
        $this->assertSame((string) strlen($response->getContent()), $response->headers->get('Content-Length'));
    }

    // ---------------------------------------------------------------
    // Guardar como documento / anexar: as metades que não tinham teste
    // ---------------------------------------------------------------

    public function test_seeing_the_documents_is_not_enough_to_save_one_uploading_is_required_too(): void
    {
        $admin = $this->makeWaUser('AdministrativeCoordinator', ['is_interno' => true]);
        [$proposal, $holder] = $this->makeWaProcess($admin);
        $m = $this->storedMedia($proposal, $holder, self::PDF_BYTES, 'application/pdf', 'document');
        $slot = FundingRequiredDocument::forType('Nova Aquisição')->where('title', 'Recibos de vencimento')->firstOrFail();
        $url = route('process.whatsapp.media', ['proposalId' => $proposal->id, 'messageId' => $m->id]);

        // Âncora: vê os documentos do processo, e por isso abre o ficheiro.
        $this->actingAs($admin)->get($url)->assertOk();
        $log = $this->actingAs($admin)->get(route('process.detail', $proposal->id))
            ->viewData('page')['props']['proposal']['whatsappLogs'][0];
        $this->assertFalse($log['media']['hidden']);
        $this->assertFalse($log['media']['can_save']);

        $this->actingAs($admin)->withHeaders(['Accept' => 'application/json'])
            ->post(route('process.whatsapp.media.save-document', ['proposalId' => $proposal->id, 'messageId' => $m->id]), [
                'funding_required_document_id' => $slot->id, 'holder_id' => $holder->id,
            ])->assertForbidden();
        $this->assertSame(0, Document::count());
    }

    public function test_only_what_the_client_sent_and_within_16_mb_can_become_a_process_document(): void
    {
        $cm = $this->makeWaUser('CreditManager');
        [$proposal, $holder] = $this->makeWaProcess($cm);
        $slot = FundingRequiredDocument::forType('Nova Aquisição')->where('title', 'Recibos de vencimento')->firstOrFail();
        $save = fn ($m) => $this->actingAs($cm)->withHeaders(['Accept' => 'application/json'])
            ->post(route('process.whatsapp.media.save-document', ['proposalId' => $proposal->id, 'messageId' => $m->id]), [
                'funding_required_document_id' => $slot->id, 'holder_id' => $holder->id,
            ]);

        $sent = $this->storedMedia($proposal, $holder, self::PDF_BYTES, 'application/pdf', 'document');
        $sent->forceFill(['direction' => 'outbound'])->save();
        $save($sent)->assertNotFound();

        $big = $this->storedMedia($proposal, $holder, self::PDF_BYTES, 'application/pdf', 'document');
        $big->forceFill(['media_size' => WhatsAppMediaService::DOCUMENT_MAX_BYTES + 1])->save();
        $save($big)->assertStatus(422);
        $logs = collect($this->actingAs($cm)->get(route('process.detail', $proposal->id))
            ->viewData('page')['props']['proposal']['whatsappLogs']);
        $this->assertFalse($logs->firstWhere('id', $big->id)['media']['can_save']);

        $this->assertSame(0, Document::count());

        // Âncora: um PDF do cliente dentro do limite passa.
        $ok = $this->storedMedia($proposal, $holder, self::PDF_BYTES, 'application/pdf', 'document');
        $save($ok)->assertOk();
        $this->assertSame(1, Document::count());
    }

    public function test_the_attach_option_is_offered_only_to_who_may_send_files(): void
    {
        $consultant = $this->makeWaUser('Consultant');
        [$proposal] = $this->makeWaProcess($consultant);
        $meta = fn ($u) => $this->actingAs($u)->get(route('process.detail', $proposal->id))
            ->viewData('page')['props']['proposal']['whatsappMeta'];

        $this->assertTrue($meta($this->makeWaUser('CreditManager'))['can_attach']);
        $this->assertFalse($meta($consultant)['can_attach']);
    }

    public function test_a_file_is_not_sent_once_the_consent_was_withdrawn(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $proposal->forceFill(['stage' => 'Recusado RGPD'])->save();

        $sent = WhatsAppService::sendMedia(true, '912345678',
            UploadedFile::fake()->createWithContent('simulacao.pdf', self::PDF_BYTES), 'application/pdf', $proposal, $holder->id);

        $this->assertNull($sent);
        $this->assertSame(0, WhatsAppMessage::count());
        $this->assertSame([], Storage::disk('private')->allFiles());
        Http::assertNothingSent();

        // Âncora: o mesmo envio num processo vivo sai.
        [$live, $liveHolder] = $this->makeWaProcess(null, '913000000', 'Nova Aquisição', '9002');
        $ok = WhatsAppService::sendMedia(true, '913000000',
            UploadedFile::fake()->createWithContent('simulacao.pdf', self::PDF_BYTES), 'application/pdf', $live, $liveHolder->id);
        $this->assertSame('sent', $ok->status);
    }
}
