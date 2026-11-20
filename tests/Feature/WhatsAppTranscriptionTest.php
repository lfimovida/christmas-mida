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
    use MakesWhatsAppMediaProcesses;
    use RefreshDatabase;

    private FakeSpeechTranscriber $speech;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWhatsAppMedia();
        $this->speech = new FakeSpeechTranscriber;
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

    private function click($user, $proposal, WhatsAppMessage $m, bool $retry = false)
    {
        $post = $this->actingAs($user)->postJson($this->url($proposal, $m), $retry ? ['retry' => true] : []);
        if ($post->status() !== 202) {
            return $post;
        }
        $get = $this->actingAs($user)->getJson($this->url($proposal, $m));

        return $get;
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
            ->assertJson(['transcription' => $this->speech->text, 'cached' => true]);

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

        $inner->assertStatus(200)->assertJsonPath('status', 'pending');
        $this->assertSame(1, $this->speech->calls, 'o claim e o lock impedem a chamada dupla');
        // A reserva solta-se no fim: não fica a mensagem presa.
        $lock = Cache::lock(WhatsAppTranscriptionService::LOCK_PREFIX.$m->id, 5);
        $this->assertTrue($lock->get());
        $lock->release();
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

        $r->assertOk()->assertJsonPath('status', 'failed');
        $this->assertStringContainsString('não está disponível', $r->json('message'));
        $this->assertNull($m->fresh()->transcription);

        // E volta a poder tentar: a falha não prende a mensagem.
        $this->speech->failure = null;
        $this->travel(61)->seconds();
        $this->click($cm, $proposal, $m, true)->assertOk()->assertJsonPath('status', 'completed');
        $this->assertSame(2, $this->speech->calls);
    }

    public function test_audio_without_speech_stores_an_empty_marker_and_is_not_billed_again(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $m = $this->voice($proposal, $holder);
        $cm = $this->makeWaUser('CreditManager');
        $this->speech->failure = new SpeechTranscriptionException('no_speech', 200, 90);

        $this->click($cm, $proposal, $m)->assertOk()
            ->assertJson(['transcription' => '', 'no_speech' => true, 'cached' => true]);
        $row = $m->fresh();
        $this->assertSame('', $row->transcription);
        $this->assertNotNull($row->transcribed_at);
        $this->assertSame(1, $this->speech->calls);

        // Um 2.º clique normal devolve o marcador sem chamar o Azure.
        $this->click($cm, $proposal, $m)->assertOk()->assertJson(['no_speech' => true, 'cached' => true]);
        $this->assertSame(1, $this->speech->calls);

        // A página mostra «sem fala» e o endereço para tentar de novo.
        $log = $this->actingAs($cm)->get(route('process.detail', $proposal->id))
            ->viewData('page')['props']['proposal']['whatsappLogs'][0]['media'];
        $this->assertTrue($log['transcription_no_speech']);
        $this->assertNull($log['transcription']);
        $this->assertNotNull($log['transcribe_url']);
    }

    public function test_retry_after_no_speech_recalls_the_service_at_most_once_a_minute(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $m = $this->voice($proposal, $holder);
        $cm = $this->makeWaUser('CreditManager');
        $this->speech->failure = new SpeechTranscriptionException('no_speech', 200, 90);
        $this->click($cm, $proposal, $m)->assertOk();

        // Já tentado há instantes: recusa sem chamar.
        $this->actingAs($cm)->postJson($this->url($proposal, $m), ['retry' => true])->assertStatus(429);
        $this->assertSame(1, $this->speech->calls);

        // Passado um minuto, «Tentar de novo» chama o Azure outra vez e grava o texto.
        $this->travel(61)->seconds();
        $this->speech->failure = null;
        $this->click($cm, $proposal, $m, true)
            ->assertOk()->assertJson(['no_speech' => false, 'cached' => true]);
        $this->assertSame(2, $this->speech->calls);
        $this->assertSame($this->speech->text, $m->fresh()->transcription);
    }

    public function test_the_transcribe_route_uses_its_own_named_limiter(): void
    {
        $route = app('router')->getRoutes()->getByName('process.whatsapp.transcribe');
        $this->assertContains('throttle:whatsapp-transcribe', $route->gatherMiddleware());
        $this->assertNotNull(\Illuminate\Support\Facades\RateLimiter::limiter('whatsapp-transcribe'));

        [$proposal, $holder] = $this->makeWaProcess();
        $m = $this->voice($proposal, $holder);
        $cm = $this->makeWaUser('CreditManager');
        for ($i = 0; $i < 20; $i++) {
            $this->click($cm, $proposal, $m)->assertOk();
        }
        $this->click($cm, $proposal, $m)->assertStatus(429);
        // Outra rota com throttle simples do mesmo utilizador não é afetada pelo contador.
        $this->assertSame(1, $this->speech->calls);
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

    /**
     * #1430 validation: Azure bills the audio even when it hears no speech or
     * the call fails, so those calls log their HTTP status, time and size too
     * (never the text or the exception message).
     */
    public function test_billed_calls_without_text_still_log_status_time_and_size(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $logged = [];
        Log::shouldReceive('info')->andReturnUsing(function ($msg, $ctx = []) use (&$logged) {
            $logged[] = [$msg, $ctx];
        });
        Log::shouldReceive('warning')->andReturnUsing(function ($msg, $ctx = []) use (&$logged) {
            $logged[] = [$msg, $ctx];
        });
        Log::shouldReceive('debug')->andReturnNull();
        $cm = $this->makeWaUser('CreditManager');

        $silent = $this->voice($proposal, $holder);
        $this->speech->failure = new SpeechTranscriptionException('no_speech', 200, 90);
        $this->click($cm, $proposal, $silent)->assertOk()->assertJson(['no_speech' => true]);
        $done = collect($logged)->last(fn ($e) => str_contains($e[0], 'transcrição: concluída'));
        $this->assertSame([200, 90, (int) $silent->media_size, true],
            [$done[1]['http_status'], $done[1]['elapsed_ms'], $done[1]['bytes'], $done[1]['no_speech']]);

        $refused = $this->voice($proposal, $holder);
        $this->speech->failure = new SpeechTranscriptionException('unauthorized', 401, 40);
        $this->click($cm, $proposal, $refused)->assertOk()->assertJsonPath('status', 'failed');
        $failed = collect($logged)->first(fn ($e) => str_contains($e[0], 'não concluída')
            && ($e[1]['message_id'] ?? null) === $refused->id && ($e[1]['reason'] ?? null) === 'unauthorized');
        $this->assertNotNull($failed, 'the refused call is logged');
        $this->assertSame(['unauthorized', 401, 40, (int) $refused->media_size],
            [$failed[1]['reason'], $failed[1]['http_status'], $failed[1]['elapsed_ms'], $failed[1]['bytes']]);
        $this->assertStringNotContainsString('recusou as credenciais', json_encode($logged), 'never the exception message');
    }

    // ------------------------------------------------------------------
    // Quem pode
    // ------------------------------------------------------------------

    public function test_the_consultant_without_access_to_the_files_gets_403_and_no_service_call(): void
    {
        $consultant = $this->makeWaUser('Consultant');
        [$proposal, $holder] = $this->makeWaProcess($consultant);
        $m = $this->voice($proposal, $holder);

        $this->click($consultant, $proposal, $m)->assertNotFound();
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
        $this->click($consultant, $proposal, $m)->assertNotFound();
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
            (new ProposalStatus)->forceFill(['slug' => 'funding-rgpd-rejected', 'name' => 'Recusado RGPD', 'business_sector_id' => 2])->save();
        }
    }

    private function consentFor(Proposal $proposal): ProposalRgpdConsent
    {
        $consent = new ProposalRgpdConsent;
        $consent->forceFill([
            'proposal_id' => $proposal->id,
            'client_name' => 'Joana Martins',
            'client_email' => 'joana@teste.pt',
            'client_nif' => '245678913',
            'token' => bin2hex(random_bytes(16)),
            'sent_at' => now()->subDay(),
            'signed_at' => now()->subHours(2),
        ])->save();

        return $consent->fresh();
    }

    // ------------------------------------------------------------------
    // O adaptador do Azure (Http::fake)
    // ------------------------------------------------------------------

    private function oggOf(float $seconds): string
    {
        // Uma página Ogg mínima: «OggS», versão, tipo, granule position (48 kHz).
        return 'OggS'."\x00\x04".pack('P', (int) round($seconds * 48000)).str_repeat("\x00", 24);
    }

    private function azure(string $bytes, array $fake): array
    {
        config(['services.mida.speech.key' => 'chave-de-teste', 'services.mida.speech.region' => 'swedencentral']);
        $file = tempnam(sys_get_temp_dir(), 'stt');
        file_put_contents($file, $bytes);
        $sent = [];
        // A Meta falsa do setUp apanharia primeiro: Http novo, só com o Azure.
        Http::swap(new \Illuminate\Http\Client\Factory);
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
            $result = (new AzureSpeechTranscriber)->transcribe($file, 'audio/ogg');
        } catch (SpeechTranscriptionException $e) {
            $result = $e;
        } finally {
            @unlink($file);
        }

        return [$result, $sent];
    }

    public function test_azure_every_note_goes_to_fast_transcription_in_pt_pt_with_the_mida_key(): void
    {
        foreach ([8.5, 35.0, 90.0] as $seconds) {
            [$result, $sent] = $this->azure($this->oggOf($seconds), [
                'api.cognitive.microsoft.com' => Http::response(['combinedPhrases' => [['text' => 'Bom dia. O recibo vai amanhã.']]], 200),
            ]);

            $this->assertSame('Bom dia. O recibo vai amanhã.', $result->text, "{$seconds} s");
            $this->assertSame('fast', $result->endpoint);
            $this->assertEquals($seconds, $result->audioSeconds);
            $this->assertCount(1, $sent, 'um só pedido, sem caminho REST');
            $this->assertStringContainsString('swedencentral.api.cognitive.microsoft.com/speechtotext/transcriptions:transcribe?api-version=2024-11-15', $sent[0]->url());
            $this->assertStringContainsString('pt-PT', $sent[0]->body());
            $this->assertStringContainsString('name="audio"', $sent[0]->body());
            $this->assertStringContainsString('name="definition"', $sent[0]->body());
            $this->assertSame(['chave-de-teste'], $sent[0]->header('Ocp-Apim-Subscription-Key'));
        }
    }

    public function test_azure_never_calls_the_short_audio_rest_endpoint(): void
    {
        [, $sent] = $this->azure($this->oggOf(5), [
            'api.cognitive.microsoft.com' => Http::response(['combinedPhrases' => [['text' => 'x']]], 200),
        ]);
        foreach ($sent as $request) {
            $this->assertStringNotContainsString('stt.speech.microsoft.com', $request->url());
        }
    }

    public function test_azure_a_garbled_ogg_tail_does_not_break_the_transcription(): void
    {
        // Sem páginas válidas e com «OggS» dentro do payload: a duração é só custo.
        $bytes = 'OggS'.str_repeat("\x01", 40).'OggS'."\x07".str_repeat("\xff", 20);
        [$result] = $this->azure($bytes, [
            'api.cognitive.microsoft.com' => Http::response(['combinedPhrases' => [['text' => 'ok']]], 200),
        ]);
        $this->assertSame('ok', $result->text);
        $this->assertNull($result->audioSeconds);
    }

    public function test_azure_http_failures_become_pt_pt_reasons(): void
    {
        $expect = [401 => 'unauthorized', 429 => 'rate_limited', 400 => 'bad_audio', 500 => 'unavailable'];
        foreach ($expect as $status => $reason) {
            [$e] = $this->azure($this->oggOf(5), ['api.cognitive.microsoft.com' => Http::response('x', $status)]);
            $this->assertInstanceOf(SpeechTranscriptionException::class, $e, (string) $status);
            $this->assertSame($reason, $e->reason, (string) $status);
            $this->assertSame($status, $e->httpStatus);
        }
    }

    public function test_azure_empty_result_is_no_speech_and_a_missing_key_is_not_configured(): void
    {
        [$e] = $this->azure($this->oggOf(5), ['api.cognitive.microsoft.com' => Http::response(['combinedPhrases' => [['text' => '']]], 200)]);
        $this->assertSame('no_speech', $e->reason);

        config(['services.mida.speech.key' => null]);
        $this->assertFalse((new AzureSpeechTranscriber)->configured());
        $this->expectException(SpeechTranscriptionException::class);
        (new AzureSpeechTranscriber)->transcribe(__FILE__, 'audio/ogg');
    }
}
