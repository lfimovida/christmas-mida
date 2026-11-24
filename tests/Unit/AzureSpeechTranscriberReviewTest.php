<?php

namespace Tests\Unit;

use App\Services\Speech\AzureSpeechTranscriber;
use App\Services\Speech\SpeechTranscriptionException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AzureSpeechTranscriberReviewTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.mida.speech.key' => 'synthetic-key', 'services.mida.speech.region' => 'swedencentral']);
        Http::preventStrayRequests();
        $this->file = tempnam(sys_get_temp_dir(), 'stt-review');
        file_put_contents($this->file, 'OggS'.str_repeat("\0", 40));
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    public function test_valid_response_uses_azure_fast_shape(): void
    {
        Http::fake(['*' => Http::response(['combinedPhrases' => [['text' => 'Synthetic speech']]], 200)]);

        $result = (new AzureSpeechTranscriber)->transcribe($this->file, 'audio/ogg; codecs=opus');

        $this->assertSame('Synthetic speech', $result->text);
        Http::assertSent(fn ($request) => str_contains($request->body(), 'filename="nota.ogg"')
            && ! str_contains($request->body(), basename($this->file)));
    }

    public function test_empty_speech_is_distinct_from_malformed_response(): void
    {
        foreach ([['combinedPhrases' => []], ['combinedPhrases' => [['text' => '   ']]]] as $payload) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::preventStrayRequests();
            Http::fake(['*' => Http::response($payload, 200)]);

            try {
                (new AzureSpeechTranscriber)->transcribe($this->file, 'audio/ogg');
                $this->fail('Expected no speech.');
            } catch (SpeechTranscriptionException $e) {
                $this->assertSame('no_speech', $e->reason);
            }
        }
    }

    public function test_malformed_json_and_shapes_are_generic_invalid_response(): void
    {
        foreach (['PRIVATE-provider-body', '', '{}', '{"combinedPhrases":[{}]}', '{"combinedPhrases":[{"text":"first"},{"text":"second"}]}', '{"combinedPhrases":{}}', '{"combinedPhrases":null}', '{"combinedPhrases":[{"text":["PRIVATE"]}]}'] as $body) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::preventStrayRequests();
            Http::fake(['*' => Http::response($body, 200)]);

            try {
                (new AzureSpeechTranscriber)->transcribe($this->file, 'audio/ogg');
                $this->fail('Expected invalid response.');
            } catch (SpeechTranscriptionException $e) {
                $this->assertSame('invalid_response', $e->reason);
                $this->assertNull($e->getPrevious());
                $this->assertStringNotContainsString('PRIVATE', $e->getMessage());
            }
        }
    }

    public function test_status_failures_and_connection_errors_never_expose_provider_details(): void
    {
        foreach ([400 => 'bad_audio', 401 => 'unauthorized', 403 => 'unauthorized', 408 => 'timeout', 429 => 'rate_limited', 500 => 'unavailable'] as $status => $reason) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::preventStrayRequests();
            Http::fake(['*' => Http::response('PRIVATE-REMOTE-BODY', $status)]);

            try {
                (new AzureSpeechTranscriber)->transcribe($this->file, 'audio/ogg');
                $this->fail('Expected provider failure.');
            } catch (SpeechTranscriptionException $e) {
                $this->assertSame($reason, $e->reason);
                $this->assertSame($status, $e->httpStatus);
                $this->assertNull($e->getPrevious());
                $this->assertStringNotContainsString('PRIVATE', $e->getMessage());
            }
        }

        foreach (['cURL error 28: timed out PRIVATE-key-and-body' => 'timeout', 'connection failed PRIVATE-key-and-body' => 'unavailable'] as $message => $reason) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::preventStrayRequests();
            Http::fake(fn () => throw new ConnectionException($message));

            try {
                (new AzureSpeechTranscriber)->transcribe($this->file, 'audio/ogg');
                $this->fail('Expected connection failure.');
            } catch (SpeechTranscriptionException $e) {
                $this->assertSame($reason, $e->reason);
                $this->assertNull($e->getPrevious());
                $this->assertStringNotContainsString('PRIVATE', $e->getMessage());
            }
        }
    }

    public function test_changed_audio_bytes_are_refused_before_http(): void
    {
        Http::fake();
        try {
            (new AzureSpeechTranscriber)->transcribe($this->file, 'audio/ogg', str_repeat('0', 64));
            $this->fail('Expected mismatched audio refusal.');
        } catch (SpeechTranscriptionException $e) {
            $this->assertSame('bad_audio', $e->reason);
        }
        Http::assertNothingSent();
    }

    public function test_exception_trace_redacts_arguments_and_unknown_http_failures(): void
    {
        $old = ini_set('zend.exception_ignore_args', '0');
        Http::fake(fn () => throw new \RuntimeException('PRIVATE-token-audio-payload'));
        try {
            (new AzureSpeechTranscriber)->transcribe($this->file, 'audio/ogg');
            $this->fail('Expected sanitized failure.');
        } catch (SpeechTranscriptionException $e) {
            $serialized = (string) $e;
            $this->assertSame('unavailable', $e->reason);
            $this->assertNull($e->getPrevious());
            foreach (['PRIVATE', 'synthetic-key', $this->file, 'OggS'] as $private) {
                $this->assertStringNotContainsString($private, $serialized);
            }
            $frame = array_values(array_filter($e->getTrace(), fn ($f) => ($f['function'] ?? '') === 'transcribe'))[0];
            $this->assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][0]);
        } finally {
            ini_set('zend.exception_ignore_args', $old);
        }
    }

    public function test_sensitive_provider_arguments_are_marked(): void
    {
        $method = new \ReflectionMethod(AzureSpeechTranscriber::class, 'transcribe');
        foreach ($method->getParameters() as $parameter) {
            $this->assertNotEmpty($parameter->getAttributes(\SensitiveParameter::class));
        }
    }
}
