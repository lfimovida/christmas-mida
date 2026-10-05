<?php

namespace Tests\Feature;

use App\Models\GeneralSetting;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppUnmatchedMessage;
use App\Services\WhatsAppMediaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesWhatsAppMediaProcesses;
use Tests\TestCase;

/**
 * Ficheiros que o cliente manda por WhatsApp (LF-100371): o webhook grava a
 * mensagem, a descarga corre depois da resposta à Meta, com repetições
 * guardadas na linha, e o que não é um PDF/imagem/áudio/vídeo legítimo dentro
 * dos limites da Meta é recusado.
 */
class WhatsAppMediaInboundTest extends TestCase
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

    public function test_an_image_from_a_titular_is_downloaded_to_the_private_disk_and_replaces_the_placeholder(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $this->metaHas('1000000001', self::JPEG_BYTES, 'image/jpeg');

        $this->deliverWa($this->mediaMessage('wamid.IMG1', '351912345678', 'image', '1000000001', 'image/jpeg', null, 'O meu recibo de agosto'));

        $row = $this->inbound();
        $this->assertSame(WhatsAppMediaService::STATUS_STORED, $row->media_status);
        $this->assertSame($proposal->id, $row->proposal_id);
        $this->assertSame($holder->id, $row->account_holder_id);
        $this->assertStringStartsWith('whatsapp/' . $proposal->id . '/', $row->media_path);
        $this->assertStringEndsWith('.jpg', $row->media_path);
        $this->assertSame(self::JPEG_BYTES, Storage::disk('private')->get($row->media_path));
        $this->assertSame('image/jpeg', $row->media_mime);
        $this->assertSame(strlen(self::JPEG_BYTES), (int) $row->media_size);
        $this->assertSame(hash('sha256', self::JPEG_BYTES), $row->media_sha256);
        // O marcador sai; fica o que o cliente escreveu com a fotografia.
        $this->assertSame('O meu recibo de agosto', $row->body);
        $this->assertSame(1, (int) $row->media_attempts);

        // O token vai para a Meta — nos dois pedidos, e só para a Meta.
        Http::assertSent(fn ($r) => str_contains($r->url(), 'graph.facebook.com/v21.0/1000000001')
            && $r->hasHeader('Authorization', 'Bearer token-de-teste'));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'lookaside.fbsbx.com')
            && $r->hasHeader('Authorization', 'Bearer token-de-teste'));
    }

    public function test_nothing_is_downloaded_while_the_whatsapp_switch_is_off(): void
    {
        [$proposal] = $this->makeWaProcess();
        $this->metaHas('1000000002', self::JPEG_BYTES, 'image/jpeg');
        GeneralSetting::updateOrCreate(['key' => 'whatsapp_enabled'], ['value' => 'false', 'type' => 'boolean']);

        $this->deliverWa($this->mediaMessage('wamid.IMG2', '351912345678', 'image', '1000000002', 'image/jpeg'));

        $row = $this->inbound();
        $this->assertSame($proposal->id, $row->proposal_id);
        $this->assertStringContainsString('enviou uma imagem', $row->body);
        $this->assertStringContainsString('ainda não é guardado', $row->body);
        $this->assertNull($row->media_status);
        Http::assertNothingSent();
    }

    public function test_media_from_an_unknown_number_is_held_and_never_downloaded(): void
    {
        $this->makeWaProcess();
        $this->metaHas('1000000003', self::PDF_BYTES, 'application/pdf');

        $this->deliverWa($this->mediaMessage('wamid.DOC3', '351919999999', 'document', '1000000003', 'application/pdf', 'cc.pdf'));

        $this->assertSame(0, WhatsAppMessage::count());
        $this->assertSame('unsupported_type', WhatsAppUnmatchedMessage::firstOrFail()->reason);
        Http::assertNothingSent();
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_a_voice_note_is_stored_as_audio(): void
    {
        $this->makeWaProcess();
        $this->metaHas('1000000004', self::OGG_BYTES, 'audio/ogg; codecs=opus');

        $message = $this->mediaMessage('wamid.VOZ', '351912345678', 'audio', '1000000004', 'audio/ogg; codecs=opus');
        $message['audio']['voice'] = true;
        $this->deliverWa($message);

        $row = $this->inbound();
        $this->assertSame(WhatsAppMediaService::STATUS_STORED, $row->media_status);
        $this->assertSame('audio', $row->media_type);
        $this->assertSame('audio/ogg', $row->media_mime);
        $this->assertStringEndsWith('.ogg', $row->media_path);
    }

    public function test_a_temporary_failure_is_retried_by_the_scheduled_command(): void
    {
        $this->makeWaProcess();
        $this->metaHas('1000000005', self::PDF_BYTES, 'application/pdf');
        $calls = 0;
        $this->metaMedia['1000000005']['bytes'] = function () use (&$calls) {
            return ++$calls === 1 ? 503 : self::PDF_BYTES;
        };

        $this->deliverWa($this->mediaMessage('wamid.DOC5', '351912345678', 'document', '1000000005', 'application/pdf', 'Recibo.pdf'));

        $row = $this->inbound();
        $this->assertSame(WhatsAppMediaService::STATUS_PENDING, $row->media_status);
        $this->assertSame(1, (int) $row->media_attempts);
        $this->assertSame('http_503', $row->media_error);
        $this->assertTrue($row->media_next_attempt_at->isFuture());
        $this->assertStringContainsString('A guardar o ficheiro', $row->body);

        // Antes da hora marcada, o comando não lhe toca.
        $this->artisan('whatsapp:retry-media')->assertSuccessful();
        $this->assertSame(1, (int) $row->fresh()->media_attempts);

        $this->travel(2)->minutes();
        $this->artisan('whatsapp:retry-media')->assertSuccessful();

        $row->refresh();
        $this->assertSame(WhatsAppMediaService::STATUS_STORED, $row->media_status);
        $this->assertSame(2, (int) $row->media_attempts);
        $this->assertSame('Recibo.pdf', $row->media_original_name);
        $this->assertNull($row->body, 'sem legenda, o marcador «a guardar» não fica a mentir');
    }

    public function test_a_download_that_keeps_failing_ends_with_the_placeholder_after_the_last_attempt(): void
    {
        $this->makeWaProcess();
        $this->metaHas('1000000006', self::JPEG_BYTES, 'image/jpeg');
        $this->metaMedia['1000000006']['bytes'] = 500;

        $this->deliverWa($this->mediaMessage('wamid.IMG6', '351912345678', 'image', '1000000006', 'image/jpeg', null, 'frente do CC'));

        for ($i = 0; $i < WhatsAppMediaService::MAX_ATTEMPTS + 2; $i++) {
            $this->travel(3)->hours();
            $this->artisan('whatsapp:retry-media')->assertSuccessful();
        }

        $row = $this->inbound();
        $this->assertSame(WhatsAppMediaService::STATUS_FAILED, $row->media_status);
        $this->assertSame(WhatsAppMediaService::MAX_ATTEMPTS, (int) $row->media_attempts);
        $this->assertStringContainsString('O ficheiro não foi guardado na plataforma', $row->body);
        $this->assertStringContainsString('pede-lhe o envio pela página de documentos', $row->body);
        $this->assertStringContainsString('frente do CC', $row->body, 'a legenda do cliente não se perde');
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_a_permanent_meta_error_is_not_retried(): void
    {
        $this->makeWaProcess();
        // Id que a Meta já não conhece (expirado): GET /{id} → 404.

        $this->deliverWa($this->mediaMessage('wamid.IMG7', '351912345678', 'image', '1000000007', 'image/jpeg'));

        $row = $this->inbound();
        $this->assertSame(WhatsAppMediaService::STATUS_FAILED, $row->media_status);
        $this->assertSame('http_404', $row->media_error);
        $this->assertSame(1, (int) $row->media_attempts);
    }

    public function test_an_executable_sent_as_a_pdf_is_refused_and_not_stored(): void
    {
        $this->makeWaProcess();
        $exe = "MZ\x90\x00\x03\x00\x00\x00This program cannot be run in DOS mode.";
        $this->metaHas('1000000008', $exe, 'application/pdf');

        $this->deliverWa($this->mediaMessage('wamid.EXE', '351912345678', 'document', '1000000008', 'application/pdf', 'Recibo.pdf'));

        $row = $this->inbound();
        $this->assertSame(WhatsAppMediaService::STATUS_REFUSED, $row->media_status);
        $this->assertSame('executable', $row->media_error);
        $this->assertNull($row->media_path);
        $this->assertStringContainsString('foi recusado', $row->body);
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_png_bytes_announced_as_jpeg_are_refused(): void
    {
        $this->makeWaProcess();
        $this->metaHas('1000000009', self::PNG_BYTES, 'image/jpeg');

        $this->deliverWa($this->mediaMessage('wamid.PNG', '351912345678', 'image', '1000000009', 'image/jpeg'));

        $this->assertSame('content_mismatch', $this->inbound()->media_error);
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_a_document_whose_extension_is_not_its_type_is_refused_before_download(): void
    {
        $this->makeWaProcess();
        $this->metaHas('1000000010', self::PDF_BYTES, 'application/pdf');

        $this->deliverWa($this->mediaMessage('wamid.EXT', '351912345678', 'document', '1000000010', 'application/pdf', 'fatura.pdf.exe'));

        $row = $this->inbound();
        $this->assertSame(WhatsAppMediaService::STATUS_REFUSED, $row->media_status);
        $this->assertSame('extension_mismatch', $row->media_error);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'lookaside.fbsbx.com'));
    }

    public function test_a_type_meta_does_not_list_is_refused(): void
    {
        $this->makeWaProcess();
        $this->metaHas('1000000011', "PK\x03\x04apk", 'application/vnd.android.package-archive');

        $this->deliverWa($this->mediaMessage('wamid.APK', '351912345678', 'document', '1000000011', 'application/vnd.android.package-archive', 'app.apk'));

        $this->assertSame('type_not_allowed', $this->inbound()->media_error);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'lookaside.fbsbx.com'));
    }

    public function test_an_image_over_the_meta_limit_is_refused_both_declared_and_streamed(): void
    {
        [$proposal] = $this->makeWaProcess();

        // Declarado acima do limite: nem se descarrega.
        $this->metaHas('1000000012', self::JPEG_BYTES, 'image/jpeg', ['file_size' => 5 * 1024 * 1024 + 1]);
        $this->deliverWa($this->mediaMessage('wamid.BIG1', '351912345678', 'image', '1000000012', 'image/jpeg'));
        $this->assertSame('too_large', WhatsAppMessage::where('wa_message_id', 'wamid.BIG1')->value('media_error'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'mid=1000000012'));

        // Declarado pequeno, mas os bytes passam do limite: parado a meio.
        $big = self::JPEG_BYTES . str_repeat('A', 5 * 1024 * 1024);
        $this->metaHas('1000000013', $big, 'image/jpeg', ['file_size' => 1000, 'sha256' => '']);
        $this->deliverWa($this->mediaMessage('wamid.BIG2', '351912345678', 'image', '1000000013', 'image/jpeg'));
        $this->assertSame('too_large', WhatsAppMessage::where('wa_message_id', 'wamid.BIG2')->value('media_error'));

        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_an_office_document_with_macros_is_refused(): void
    {
        $this->makeWaProcess();
        $docm = "PK\x03\x04\x14\x00\x00\x00word/document.xml...PK\x01\x02word/vbaProject.bin";
        $this->metaHas('1000000014', $docm, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');

        $this->deliverWa($this->mediaMessage('wamid.MAC', '351912345678', 'document', '1000000014',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'contrato.docx'));

        $this->assertSame('macro', $this->inbound()->media_error);
    }

    public function test_the_token_is_never_sent_to_a_host_that_is_not_meta(): void
    {
        $this->makeWaProcess();
        $this->metaHas('1000000015', self::JPEG_BYTES, 'image/jpeg', [
            'url' => 'https://evil.example/steal?mid=1000000015',
        ]);

        $this->deliverWa($this->mediaMessage('wamid.EVIL', '351912345678', 'image', '1000000015', 'image/jpeg'));

        $this->assertSame('bad_media_url', $this->inbound()->media_error);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'graph.facebook.com/v21.0/1000000015'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'evil.example'));
    }

    public function test_a_media_id_that_is_not_a_meta_id_never_reaches_the_graph_api(): void
    {
        $this->makeWaProcess();

        $this->deliverWa($this->mediaMessage('wamid.TRAV', '351912345678', 'image', '../me?fields=id', 'image/jpeg'));

        $row = $this->inbound();
        $this->assertNull($row->media_status);
        $this->assertStringContainsString('enviou uma imagem', $row->body);
        Http::assertNothingSent();
    }

    public function test_a_corrupted_download_is_retried_not_stored(): void
    {
        $this->makeWaProcess();
        $this->metaHas('1000000016', self::JPEG_BYTES, 'image/jpeg', ['sha256' => str_repeat('a', 64)]);

        $this->deliverWa($this->mediaMessage('wamid.SHA', '351912345678', 'image', '1000000016', 'image/jpeg'));

        $row = $this->inbound();
        $this->assertSame(WhatsAppMediaService::STATUS_PENDING, $row->media_status);
        $this->assertSame('sha256_mismatch', $row->media_error);
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_a_row_is_downloaded_once_even_if_two_attempts_race(): void
    {
        $this->makeWaProcess();
        $this->metaHas('1000000017', self::JPEG_BYTES, 'image/jpeg');
        $this->deliverWa($this->mediaMessage('wamid.RACE', '351912345678', 'image', '1000000017', 'image/jpeg'));
        $row = $this->inbound();
        $this->assertSame(WhatsAppMediaService::STATUS_STORED, $row->media_status);

        // O cron chega depois com a mesma linha: não descarrega outra vez.
        WhatsAppMediaService::attempt($row->id);
        $this->artisan('whatsapp:retry-media')->assertSuccessful();

        $this->assertCount(1, Storage::disk('private')->allFiles());
        Http::assertSentCount(2); // GET /{id} + a descarga, uma vez cada
    }

    public function test_nothing_is_fetched_for_a_process_whose_consent_was_withdrawn(): void
    {
        [$proposal] = $this->makeWaProcess();
        $this->metaHas('1000000018', self::JPEG_BYTES, 'image/jpeg');
        // A mensagem chega; a descarga é pedida depois da resposta. Aqui a
        // retirada acontece entre as duas coisas.
        \Illuminate\Support\Facades\Bus::fake();
        $this->deliverWa($this->mediaMessage('wamid.RGPD', '351912345678', 'image', '1000000018', 'image/jpeg'));
        $proposal->forceFill(['stage' => 'Recusado RGPD'])->save();

        WhatsAppMediaService::attempt($this->inbound()->id);

        $row = $this->inbound();
        $this->assertSame(WhatsAppMediaService::STATUS_PURGED, $row->media_status);
        $this->assertNull($row->media_id);
        $this->assertSame([], Storage::disk('private')->allFiles());
        Http::assertNothingSent();
    }
}
