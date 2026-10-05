<?php

namespace Tests\Feature;

use App\Models\ProcessNote;
use App\Models\WhatsAppMessage;
use App\Services\WhatsAppMediaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesWhatsAppMediaProcesses;
use Tests\TestCase;

/**
 * A gestora anexa um PDF ou uma imagem à resposta por WhatsApp (LF-100371):
 * dentro da janela de 24 h, pela nota ao Cliente com a via WhatsApp — upload
 * para /media da Meta e uma mensagem document/image, registada na conversa como
 * as respostas de texto.
 */
class WhatsAppMediaSendTest extends TestCase
{
    use RefreshDatabase;
    use MakesWhatsAppMediaProcesses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWhatsAppMedia();
    }

    /** Processo com a janela de 24 h aberta (o cliente escreveu há uma hora). */
    private function openWindow($creator = null): array
    {
        [$proposal, $holder, $creator] = $this->makeWaProcess($creator);
        WhatsAppMessage::create([
            'direction' => 'inbound', 'wa_message_id' => 'wamid.IN-' . uniqid(),
            'phone' => '+351912345678', 'body' => 'Podem mandar-me a simulação?', 'status' => 'received',
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
            'created_at' => now()->subHour(), 'updated_at' => now()->subHour(),
        ]);

        return [$proposal, $holder, $creator];
    }

    private function note($user, $proposal, ?UploadedFile $file, array $channels = ['whatsapp'], string $to = 'cliente')
    {
        $data = ['note' => 'Segue a simulação em anexo.', 'assigned_to' => $to, 'delivery_channels' => $channels];
        if ($file) {
            $data['whatsapp_attachment'] = $file;
        }

        return $this->actingAs($user)
            ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => \Inertia\Inertia::getVersion()])
            ->post(route('process.add-note', ['id' => $proposal->id]), $data);
    }

    private function pdf(string $name = 'Simulação.pdf', ?string $bytes = null): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $bytes ?? self::PDF_BYTES);
    }

    public function test_the_credit_team_sends_a_pdf_after_the_text_and_it_is_logged_in_the_conversation(): void
    {
        [$proposal, $holder, $cm] = $this->openWindow();

        $this->note($cm, $proposal, $this->pdf())->assertRedirect()->assertSessionMissing('warning');

        $out = WhatsAppMessage::where('direction', 'outbound')->orderBy('id')->get();
        $this->assertCount(2, $out, 'o texto e o ficheiro');
        $this->assertSame('Segue a simulação em anexo.', $out[0]->body);
        $file = $out[1];
        $this->assertSame('document', $file->media_type);
        $this->assertSame('sent', $file->status);
        $this->assertSame(\App\Services\WhatsAppService::MANUAL_REPLY_TYPE, $file->type_key);
        $this->assertSame('990000000001', $file->media_id);
        $this->assertSame('Simulação.pdf', $file->media_original_name);
        $this->assertSame($holder->id, $file->account_holder_id);
        $this->assertSame($cm->id, $file->user_id);
        $this->assertSame(self::PDF_BYTES, Storage::disk('private')->get($file->media_path));
        $this->assertStringStartsWith('whatsapp/' . $proposal->id . '/', $file->media_path);

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/111222333/media')
            && $r->isMultipart()
            && collect($r->data())->contains(fn ($part) => ($part['name'] ?? null) === 'type' && ($part['contents'] ?? null) === 'application/pdf'));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/111222333/messages')
            && ($r['type'] ?? null) === 'document'
            && ($r['document']['id'] ?? null) === '990000000001'
            && ($r['document']['filename'] ?? null) === 'Simulação.pdf'
            && ($r['to'] ?? null) === '+351912345678');
    }

    public function test_an_image_goes_as_an_image_message(): void
    {
        [$proposal, , $cm] = $this->openWindow();

        $this->note($cm, $proposal, UploadedFile::fake()->createWithContent('mapa.png', self::PNG_BYTES))
            ->assertSessionMissing('warning');

        $file = WhatsAppMessage::whereNotNull('media_type')->firstOrFail();
        $this->assertSame('image', $file->media_type);
        $this->assertSame('image/png', $file->media_mime);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/messages') && ($r['type'] ?? null) === 'image'
            && ($r['image']['id'] ?? null) === '990000000001' && ! isset($r['image']['filename']));
    }

    public function test_a_consultant_cannot_attach_a_file_and_no_note_is_left_behind(): void
    {
        $consultant = $this->makeWaUser('Consultant');
        [$proposal, , $cm] = $this->openWindow($consultant);

        // Âncora: sem anexo, o mesmo Consultor escreve a nota.
        $this->note($consultant, $proposal, null, [])->assertRedirect();
        $this->assertSame(1, ProcessNote::where('proposal_id', $proposal->id)->count());

        $this->note($consultant, $proposal, $this->pdf())->assertForbidden();
        $this->assertSame(1, ProcessNote::where('proposal_id', $proposal->id)->count());
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/media'));
    }

    public function test_an_attachment_without_the_whatsapp_channel_to_the_client_is_refused_before_saving(): void
    {
        [$proposal, , $cm] = $this->openWindow();

        $this->note($cm, $proposal, $this->pdf(), ['email'])->assertSessionHasErrors('whatsapp_attachment');
        $this->note($cm, $proposal, $this->pdf(), ['whatsapp'], 'consultor')->assertSessionHasErrors('whatsapp_attachment');

        $this->assertSame(0, ProcessNote::count());
        Http::assertNothingSent();
    }

    public function test_the_attachment_is_checked_by_its_bytes_not_its_name(): void
    {
        [$proposal, , $cm] = $this->openWindow();

        $cases = [
            'um executável com nome de PDF' => UploadedFile::fake()->createWithContent('simulacao.pdf', "MZ\x90\x00programa"),
            'um PNG com nome de JPG'        => UploadedFile::fake()->createWithContent('mapa.jpg', self::PNG_BYTES),
            'um HTML com nome de PDF'       => UploadedFile::fake()->createWithContent('simulacao.pdf', '<html><script>alert(1)</script></html>'),
            'uma imagem acima de 5 MB'      => UploadedFile::fake()->createWithContent('mapa.jpg', self::JPEG_BYTES . str_repeat('A', 5 * 1024 * 1024)),
        ];

        foreach ($cases as $what => $file) {
            $this->note($cm, $proposal, $file)->assertSessionHasErrors('whatsapp_attachment', null, 'default');
            $this->assertSame(0, ProcessNote::count(), "{$what}: a nota não pode ficar gravada");
        }
        Http::assertNothingSent();

        // Âncora: um PDF verdadeiro passa.
        $this->note($cm, $proposal, $this->pdf())->assertSessionHasNoErrors();
        $this->assertSame(1, ProcessNote::count());
    }

    public function test_a_meta_refusal_of_the_upload_is_shown_and_logged(): void
    {
        [$proposal, , $cm] = $this->openWindow();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            'graph.facebook.com/v21.0/111222333/media' => Http::response(['error' => ['code' => 131053, 'message' => 'Media upload error']], 400),
            'graph.facebook.com/v21.0/111222333/messages' => Http::response(['messages' => [['id' => 'wamid.TXT']]], 200),
        ]);

        // The text went and only the file did not: the warning says exactly
        // that, and never «não seguiu por WhatsApp» (validação do #434).
        $this->note($cm, $proposal, $this->pdf())
            ->assertSessionHas('warning', fn ($w) => str_contains($w, 'o texto seguiu por WhatsApp, mas o anexo não: a Meta recusou o ficheiro')
                && ! str_contains($w, 'não seguiu por WhatsApp'));

        $file = WhatsAppMessage::whereNotNull('media_type')->firstOrFail();
        $this->assertSame('failed', $file->status);
        $this->assertStringContainsString('131053', $file->error);
    }

    public function test_the_attachment_needs_the_24h_window_like_the_text(): void
    {
        [$proposal, , $cm] = $this->makeWaProcess(); // o cliente nunca escreveu

        $this->note($cm, $proposal, $this->pdf())
            ->assertSessionHas('warning', fn ($w) => str_contains($w, 'não seguiu por WhatsApp'));

        $this->assertSame(0, WhatsAppMessage::whereNotNull('media_type')->count());
        Http::assertNothingSent();
    }
}
