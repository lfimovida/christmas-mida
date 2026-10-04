<?php

namespace Tests\Feature;

use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\WhatsAppMessage;
use App\Services\RgpdConsentWithdrawalService;
use App\Services\Speech\AzureSpeechTranscriber;
use App\Services\Speech\SpeechTranscriber;
use App\Services\Speech\SpeechTranscriptionException;
use App\Services\WhatsAppTranscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesWhatsAppMediaProcesses;
use Tests\Support\FakeSpeechTranscriber;
use Tests\TestCase;

/**
 * LF-1465 — «Transcrever» numa nota de voz da conversa WhatsApp: a pedido, uma
 * vez por mensagem, atrás da regra dos ficheiros do processo, com falha
 * explicada e sem texto no registo. Nenhum teste fala com o Azure: o serviço é
 * trocado por um falso, e o adaptador do Azure é provado com Http::fake.
 */
class WhatsAppTranscriptionTest extends TestCase
{
    use RefreshDatabase;
    use MakesWhatsAppMediaProcesses;

    private FakeSpeechTranscriber $speech;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWhatsAppMedia();
        $this->speech = new FakeSpeechTranscriber();
        $this->app->instance(SpeechTranscriber::class, $this->speech);
        Cache::flush();
    }

    private function voice($proposal, $holder, string $direction = 'inbound'): WhatsAppMessage
    {
        $m = $this->storedMedia($proposal, $holder, self::OGG_BYTES, 'audio/ogg', 'audio');
        if ($direction !== 'inbound') {
            $m->update(['direction' => $direction, 'status' => 'delivered']);
        }

        return $m->fresh();
    }

    private function url($proposal, WhatsAppMessage $m): string
    {
        return route('process.whatsapp.transcribe', ['proposalId' => $proposal->id, 'messageId' => $m->id]);
    }

    private function click($user, $proposal, WhatsAppMessage $m)
    {
        return $this->actingAs($user)->postJson($this->url($proposal, $m));
    }

    // ------------------------------------------------------------------
    // A pedido
    // ------------------------------------------------------------------

    public function test_an_inbound_voice_note_is_not_transcribed_on_arrival(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $this->metaHas('1000000004', self::OGG_BYTES, 'audio/ogg; codecs=opus');
        $message = $this->mediaMessage('wamid.VOZ1465', '351912345678', 'audio', '1000000004', 'audio/ogg; codecs=opus');
        $message['audio']['voice'] = true;
        $this->deliverWa($message);

        $row = WhatsAppMessage::where('wa_message_id', 'wamid.VOZ1465')->firstOrFail();
        // Âncora: a nota chegou e ficou guardada...
        $this->assertSame('stored', $row->media_status);
        $this->assertSame('audio', $row->media_type);
        // ...e o Azure não foi chamado, nem há texto (gate «a pedido»).
        $this->assertSame(0, $this->speech->calls, 'a chegada de uma nota de voz não pode transcrever');
        $this->assertNull($row->transcription);
        $this->assertNull($row->transcribed_at);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'speech.microsoft.com') || str_contains($request->url(), 'cognitive.microsoft.com'));
    }

    public function test_the_conversation_offers_the_button_but_calls_nothing(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $m = $this->voice($proposal, $holder);

        $log = $this->actingAs($this->makeWaUser('CreditManager'))
            ->get(route('process.detail', $proposal->id))->assertOk()
            ->viewData('page')['props']['proposal']['whatsappLogs'][0];

        $this->assertSame($this->url($proposal, $m), $log['media']['transcribe_url']);
        $this->assertNull($log['media']['transcription']);
        $this->assertSame(0, $this->speech->calls, 'abrir a conversa não transcreve');
    }

    public function test_no_button_without_the_speech_service_configured(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $this->voice($proposal, $holder);
        $this->speech->isConfigured = false;

        $log = $this->actingAs($this->makeWaUser('CreditManager'))
            ->get(route('process.detail', $proposal->id))->viewData('page')['props']['proposal']['whatsappLogs'][0];

        $this->assertNull($log['media']['transcribe_url']);
    }

    // ------------------------------------------------------------------
    // Uma vez por mensagem
    // ------------------------------------------------------------------

    public function test_the_click_transcribes_stores_and_returns_the_text(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $m = $this->voice($proposal, $holder);

        $this->click($this->makeWaUser('CreditManager'), $proposal, $m)
            ->assertOk()
            ->assertJson(['transcription' => $this->speech->text, 'cached' => false]);

        $this->assertSame(1, $this->speech->calls);
        $row = $m->fresh();
        $this->assertSame($this->speech->text, $row->transcription);
        $this->assertNotNull($row->transcribed_at);
        // O ficheiro enviado ao serviço é o guardado no disco privado.
        $this->assertStringEndsWith($m->media_path, $this->speech->paths[0]);
    }

    public function test_the_second_click_returns_the_stored_text_without_calling_the_service(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $m = $this->voice($proposal, $holder);
        $cm = $this->makeWaUser('CreditManager');

        $this->click($cm, $proposal, $m)->assertOk();
        $this->speech->text = 'OUTRO TEXTO QUE NÃO PODE SAIR';
        $second = $this->click($cm, $proposal, $m)->assertOk();

        $second->assertJson(['transcription' => 'Bom dia, segue o recibo de vencimento em anexo.', 'cached' => true]);
        $this->assertSame(1, $this->speech->calls, 'o 2.º clique não volta a pagar ao Azure');
    }

    public function test_an_outbound_voice_note_can_be_transcribed_too(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $m = $this->voice($proposal, $holder, 'outbound');

        $this->click($this->makeWaUser('CreditManager'), $proposal, $m)->assertOk();
        $this->assertSame(1, $this->speech->calls);
        $this->assertNotNull($m->fresh()->transcription);
    }

    public function test_the_detail_page_returns_the_stored_text_and_no_button_afterwards(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $m = $this->voice($proposal, $holder);
        $cm = $this->makeWaUser('CreditManager');
        $this->click($cm, $proposal, $m)->assertOk();

        $media = $this->actingAs($cm)->get(route('process.detail', $proposal->id))
            ->viewData('page')['props']['proposal']['whatsappLogs'][0]['media'];

        $this->assertSame($this->speech->text, $media['transcription']);
        $this->assertNull($media['transcribe_url']);
    }

    // ------------------------------------------------------------------
    // Concorrência
    // ------------------------------------------------------------------

    public function test_a_second_click_while_the_first_is_running_does_not_call_the_service_again(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $m = $this->voice($proposal, $holder);
        $cm = $this->makeWaUser('CreditManager');

        // A meio da chamada do 1.º clique chega o 2.º.
        $inner = null;
        $this->speech->during = function () use ($cm, $proposal, $m, &$inner) {
            $inner = $this->click($cm, $proposal, $m);
        };

        $this->click($cm, $proposal, $m)->assertOk();

        $inner->assertStatus(409);
        $this->assertStringContainsString('já está a ser transcrita', $inner->json('message'));
        $this->assertSame(1, $this->speech->calls, 'a reserva Cache::add impede a chamada dupla');
        // A reserva solta-se no fim: não fica a mensagem presa.
        $this->assertTrue(Cache::add(WhatsAppTranscriptionService::LOCK_PREFIX . $m->id, 1, 5));
    }

    // ------------------------------------------------------------------
    // Falha do serviço
    // ------------------------------------------------------------------

    public function test_a_provider_failure_is_a_clear_message_not_a_500_and_stores_nothing(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $m = $this->voice($proposal, $holder);
        $cm = $this->makeWaUser('CreditManager');
        $this->speech->failure = new SpeechTranscriptionException('unavailable', 503, 1200);

        $r = $this->click($cm, $proposal, $m);

        $r->assertStatus(503);
        $this->assertStringContainsString('não está disponível', $r->json('message'));
        $this->assertNull($m->fresh()->transcription);

        // E volta a poder tentar: a falha não prende a mensagem.
        $this->speech->failure = null;
        $this->click($cm, $proposal, $m)->assertOk();
        $this->assertSame(2, $this->speech->calls);
    }

    public function test_audio_without_speech_is_a_422_with_its_own_sentence(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $m = $this->voice($proposal, $holder);
        $this->speech->failure = new SpeechTranscriptionException('no_speech', 200, 90);

        $r = $this->click($this->makeWaUser('CreditManager'), $proposal, $m);

        $r->assertStatus(422);
        $this->assertStringContainsString('perceber fala', $r->json('message'));
    }

    public function test_a_voice_note_whose_file_is_gone_does_not_call_the_service(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $m = $this->voice($proposal, $holder);
        Storage::disk('private')->delete($m->media_path);

        $this->click($this->makeWaUser('CreditManager'), $proposal, $m)->assertStatus(404);
        $this->assertSame(0, $this->speech->calls);
    }

    public function test_only_stored_voice_notes_can_be_transcribed(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $cm = $this->makeWaUser('CreditManager');
        $image = $this->storedMedia($proposal, $holder, self::JPEG_BYTES, 'image/jpeg', 'image');
        $pending = $this->voice($proposal, $holder);
        $pending->update(['media_status' => 'pending']);

        $this->click($cm, $proposal, $image)->assertStatus(422);
        $this->click($cm, $proposal, $pending)->assertStatus(422);
        $this->assertSame(0, $this->speech->calls);
    }

    public function test_it_logs_cost_and_time_but_never_the_text(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $m = $this->voice($proposal, $holder);
        $logged = [];
        Log::shouldReceive('info')->andReturnUsing(function ($msg, $ctx = []) use (&$logged) {
            $logged[] = [$msg, $ctx];
        });
        Log::shouldReceive('warning')->andReturnNull();
        Log::shouldReceive('debug')->andReturnNull();

        $this->click($this->makeWaUser('CreditManager'), $proposal, $m)->assertOk();

        $entry = collect($logged)->first(fn ($e) => str_contains($e[0], 'transcrição'));
        $this->assertNotNull($entry, 'a transcrição regista custo e tempo');
        foreach (['audio_seconds', 'bytes', 'elapsed_ms', 'http_status', 'endpoint'] as $key) {
            $this->assertArrayHasKey($key, $entry[1]);
        }
        $this->assertSame(200, $entry[1]['http_status']);
        $this->assertStringNotContainsString('recibo de vencimento', json_encode($logged), 'o texto nunca vai para o registo');
    }

    // ------------------------------------------------------------------
    // Quem pode
    // ------------------------------------------------------------------

    public function test_the_consultant_without_access_to_the_files_gets_403_and_no_service_call(): void
    {
        $consultant = $this->makeWaUser('Consultant');
        [$proposal, $holder] = $this->makeWaProcess($consultant);
        $m = $this->voice($proposal, $holder);

        $this->click($consultant, $proposal, $m)->assertForbidden();
        $this->assertSame(0, $this->speech->calls);
        $this->assertNull($m->fresh()->transcription);

        // Nem o botão nem o texto vão na página dele.
        $media = $this->actingAs($consultant)->get(route('process.detail', $proposal->id))
            ->viewData('page')['props']['proposal']['whatsappLogs'][0]['media'];
        $this->assertSame(['kind' => 'audio', 'status' => 'stored', 'hidden' => true], $media);
    }

    public function test_a_stored_transcription_is_not_shown_to_the_consultant(): void
    {
        $consultant = $this->makeWaUser('Consultant');
        [$proposal, $holder] = $this->makeWaProcess($consultant);
        $m = $this->voice($proposal, $holder);
        $m->update(['transcription' => 'texto do cliente', 'transcribed_at' => now()]);

        $page = $this->actingAs($consultant)->get(route('process.detail', $proposal->id));
        $this->assertStringNotContainsString('texto do cliente', json_encode($page->viewData('page')['props']));
        $this->click($consultant, $proposal, $m)->assertForbidden();
    }

    public function test_a_message_of_another_process_is_a_404_and_a_guest_is_refused(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        [$other, $otherHolder] = $this->makeWaProcess(null, '913000000', 'Nova Aquisição', '9002');
        $theirs = $this->voice($other, $otherHolder);
        $cm = $this->makeWaUser('CreditManager');

        $this->click($cm, $proposal, $theirs)->assertNotFound();
        $this->assertSame(0, $this->speech->calls);

        auth()->logout();
        $this->postJson($this->url($proposal, $theirs))->assertUnauthorized();
    }

    // ------------------------------------------------------------------
    // RGPD
    // ------------------------------------------------------------------

    public function test_the_rgpd_withdrawal_clears_the_transcription(): void
    {
        $this->seedRejectedStatus();
        [$proposal, $holder, $cm] = $this->makeWaProcess();
        [$neighbour, $neighbourHolder] = $this->makeWaProcess(null, '913000000', 'Nova Aquisição', '9002');
        $mine = $this->voice($proposal, $holder);
        $theirs = $this->voice($neighbour, $neighbourHolder);
        $this->click($cm, $proposal, $mine)->assertOk();
        $this->click($cm, $neighbour, $theirs)->assertOk();
        // Âncora: antes da retirada há texto nos dois.
        $this->assertNotNull($mine->fresh()->transcription);

        $result = RgpdConsentWithdrawalService::withdraw($this->consentFor($proposal), '245678913', Request::create('/', 'POST'));
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);

        $row = $mine->fresh();
        $this->assertNull($row->transcription);
        $this->assertNull($row->transcribed_at);
        // O processo vizinho fica como estava.
        $this->assertSame($this->speech->text, $theirs->fresh()->transcription);
    }

    public function test_a_withdrawn_process_cannot_be_transcribed(): void
    {
        $this->seedRejectedStatus();
        [$proposal, $holder, $cm] = $this->makeWaProcess();
        $m = $this->voice($proposal, $holder);
        $proposal->forceFill(['stage' => 'Recusado RGPD'])->save();

        $this->click($cm, $proposal, $m)->assertStatus(409);
        $this->assertSame(0, $this->speech->calls);
    }

    public function test_a_withdrawal_that_lands_while_azure_answers_stores_nothing(): void
    {
        [$proposal, $holder, $cm] = $this->makeWaProcess();
        $m = $this->voice($proposal, $holder);
        $this->speech->during = fn () => Proposal::whereKey($proposal->id)->update(['stage' => 'Recusado RGPD']);

        $this->click($cm, $proposal, $m)->assertStatus(409);

        $this->assertNull($m->fresh()->transcription);
    }

    private function seedRejectedStatus(): void
    {
        if (! ProposalStatus::where('slug', 'funding-rgpd-rejected')->exists()) {
            (new ProposalStatus())->forceFill(['slug' => 'funding-rgpd-rejected', 'name' => 'Recusado RGPD', 'business_sector_id' => 2])->save();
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

    // ------------------------------------------------------------------
    // O adaptador do Azure (Http::fake)
    // ------------------------------------------------------------------

    private function oggOf(float $seconds): string
    {
        // Uma página Ogg mínima: «OggS», versão, tipo, granule position (48 kHz).
        return 'OggS' . "\x00\x04" . pack('P', (int) round($seconds * 48000)) . str_repeat("\x00", 24);
    }

    private function azure(string $bytes, array $fake): array
    {
        config(['services.mida.speech.key' => 'chave-de-teste', 'services.mida.speech.region' => 'swedencentral']);
        $file = tempnam(sys_get_temp_dir(), 'stt');
        file_put_contents($file, $bytes);
        $sent = [];
        // A Meta falsa do setUp apanharia primeiro: Http novo, só com o Azure.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function ($request) use ($fake, &$sent) {
            $sent[] = $request;
            foreach ($fake as $needle => $response) {
                if (str_contains($request->url(), $needle)) {
                    return $response;
                }
            }

            return Http::response('não falsificado', 599);
        });

        try {
            $result = (new AzureSpeechTranscriber())->transcribe($file, 'audio/ogg');
        } catch (SpeechTranscriptionException $e) {
            $result = $e;
        } finally {
            @unlink($file);
        }

        return [$result, $sent];
    }

    public function test_azure_short_note_uses_the_rest_endpoint_in_pt_pt_with_the_mida_key(): void
    {
        [$result, $sent] = $this->azure($this->oggOf(8.5), [
            'stt.speech.microsoft.com' => Http::response(['RecognitionStatus' => 'Success', 'DisplayText' => 'Olá, bom dia.'], 200),
        ]);

        $this->assertSame('Olá, bom dia.', $result->text);
        $this->assertSame('rest', $result->endpoint);
        $this->assertEquals(8.5, $result->audioSeconds);
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('swedencentral.stt.speech.microsoft.com', $sent[0]->url());
        $this->assertStringContainsString('language=pt-PT', $sent[0]->url());
        $this->assertSame(['chave-de-teste'], $sent[0]->header('Ocp-Apim-Subscription-Key'));
    }

    public function test_azure_note_over_the_rest_limit_goes_to_fast_transcription(): void
    {
        [$exact] = $this->azure($this->oggOf(60), ['stt.speech.microsoft.com' => Http::response(['RecognitionStatus' => 'Success', 'DisplayText' => 'no limite'], 200)]);
        $this->assertSame('rest', $exact->endpoint, '60 s ainda cabe no REST curto');

        [$long, $sent] = $this->azure($this->oggOf(61), [
            'api.cognitive.microsoft.com' => Http::response(['combinedPhrases' => [['text' => 'uma nota longa']]], 200),
        ]);

        $this->assertSame('uma nota longa', $long->text);
        $this->assertSame('fast', $long->endpoint);
        $this->assertStringContainsString('transcriptions:transcribe?api-version=2024-11-15', $sent[0]->url());
        $this->assertStringContainsString('pt-PT', $sent[0]->body());
    }

    public function test_azure_http_failures_become_pt_pt_reasons(): void
    {
        $expect = [401 => 'unauthorized', 429 => 'rate_limited', 400 => 'bad_audio', 500 => 'unavailable'];
        foreach ($expect as $status => $reason) {
            [$e] = $this->azure($this->oggOf(5), ['stt.speech.microsoft.com' => Http::response('x', $status)]);
            $this->assertInstanceOf(SpeechTranscriptionException::class, $e, (string) $status);
            $this->assertSame($reason, $e->reason, (string) $status);
            $this->assertSame($status, $e->httpStatus);
        }
    }

    public function test_azure_no_match_is_no_speech_and_a_missing_key_is_not_configured(): void
    {
        [$e] = $this->azure($this->oggOf(5), ['stt.speech.microsoft.com' => Http::response(['RecognitionStatus' => 'NoMatch'], 200)]);
        $this->assertSame('no_speech', $e->reason);

        config(['services.mida.speech.key' => null]);
        $this->assertFalse((new AzureSpeechTranscriber())->configured());
        $this->expectException(SpeechTranscriptionException::class);
        (new AzureSpeechTranscriber())->transcribe(__FILE__, 'audio/ogg');
    }
}
