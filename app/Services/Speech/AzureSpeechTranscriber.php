<?php

namespace App\Services\Speech;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * LF-1465 — Azure Speech-to-Text, pt-PT, com a MESMA chave e região da voz da
 * Mida (services.mida.speech.key / .region; o recurso lf-mida-speech).
 *
 * Dois caminhos, escolhidos pelo ficheiro:
 *  - REST de áudio curto (`{região}.stt.speech.microsoft.com`): só WAV ou
 *    Ogg/Opus e no máximo 60 s de áudio. É o caso normal: uma nota de voz do
 *    WhatsApp é Ogg/Opus e dura segundos.
 *  - Transcrição rápida (`{região}.api.cognitive.microsoft.com`, 2024-11-15):
 *    sem o limite dos 60 s (até 2 h / 300 MB) e com mais formatos (MP3, AAC,
 *    AMR…). Serve tudo o que o REST curto não aceita.
 * A duração sai do próprio Ogg (granule position da última página); sem ela
 * num Ogg, vai-se pela transcrição rápida, que nunca trunca.
 *
 * Nunca regista o texto nem a chave.
 */
class AzureSpeechTranscriber implements SpeechTranscriber
{
    public function configured(): bool
    {
        return (string) config('services.mida.speech.key') !== '';
    }

    public function transcribe(string $path, string $mime): TranscriptionResult
    {
        $key = (string) config('services.mida.speech.key');
        $region = (string) config('services.mida.speech.region');
        if ($key === '' || $region === '' || ! preg_match('/^[a-z0-9-]{2,40}$/i', $region)) {
            throw new SpeechTranscriptionException('not_configured');
        }

        $audio = @file_get_contents($path);
        if ($audio === false || $audio === '') {
            throw new SpeechTranscriptionException('bad_audio');
        }

        $isOgg = str_starts_with($audio, 'OggS');
        $seconds = $isOgg ? self::oggSeconds($path) : null;
        $restMax = (int) config('services.mida.speech.stt.rest_max_seconds', 60);
        $useRest = $isOgg && $seconds !== null && $seconds <= $restMax;

        $started = microtime(true);
        try {
            $response = $useRest
                ? $this->rest($key, $region, $audio)
                : $this->fast($key, $region, $audio, $mime);
        } catch (ConnectionException $e) {
            $elapsed = (int) round((microtime(true) - $started) * 1000);
            $timedOut = str_contains(strtolower($e->getMessage()), 'timed out') || str_contains($e->getMessage(), 'cURL error 28');
            throw new SpeechTranscriptionException($timedOut ? 'timeout' : 'unavailable', null, $elapsed);
        }
        $elapsed = (int) round((microtime(true) - $started) * 1000);

        if (! $response->successful()) {
            throw new SpeechTranscriptionException(self::reasonForStatus($response->status()), $response->status(), $elapsed);
        }

        $text = $useRest
            ? self::restText($response, $elapsed)
            : trim((string) data_get($response->json(), 'combinedPhrases.0.text', ''));
        if ($text === '') {
            throw new SpeechTranscriptionException($useRest ? 'no_speech' : 'empty', $response->status(), $elapsed);
        }

        return new TranscriptionResult(
            $text,
            $useRest ? 'rest' : 'fast',
            $response->status(),
            strlen($audio),
            $seconds,
            $elapsed,
        );
    }

    private function client(string $key): PendingRequest
    {
        return Http::withHeaders(['Ocp-Apim-Subscription-Key' => $key, 'Accept' => 'application/json'])
            ->timeout(max(5, (int) config('services.mida.speech.stt.timeout', 60)));
    }

    private function rest(string $key, string $region, string $audio): Response
    {
        $url = "https://{$region}.stt.speech.microsoft.com/speech/recognition/conversation/cognitiveservices/v1"
            . '?' . http_build_query(['language' => config('services.mida.speech.stt.locale', 'pt-PT'), 'format' => 'simple']);

        return $this->client($key)->withBody($audio, 'audio/ogg; codecs=opus')->post($url);
    }

    private function fast(string $key, string $region, string $audio, string $mime): Response
    {
        $url = "https://{$region}.api.cognitive.microsoft.com/speechtotext/transcriptions:transcribe?api-version=2024-11-15";
        $ext = match (strtolower(trim(explode(';', $mime)[0]))) {
            'audio/mpeg' => 'mp3',
            'audio/mp4' => 'm4a',
            'audio/aac' => 'aac',
            'audio/amr' => 'amr',
            default => 'ogg',
        };

        return $this->client($key)
            ->attach('audio', $audio, "nota.{$ext}")
            ->post($url, ['definition' => json_encode(['locales' => [config('services.mida.speech.stt.locale', 'pt-PT')]])]);
    }

    /** O REST curto responde 200 mesmo quando não percebeu nada: o estado vem no corpo. */
    private static function restText(Response $response, int $elapsed): string
    {
        $status = (string) data_get($response->json(), 'RecognitionStatus', '');
        if ($status === 'Success') {
            return trim((string) data_get($response->json(), 'DisplayText', ''));
        }
        if (in_array($status, ['NoMatch', 'InitialSilenceTimeout', 'BabbleTimeout'], true)) {
            throw new SpeechTranscriptionException('no_speech', $response->status(), $elapsed);
        }

        throw new SpeechTranscriptionException('unavailable', $response->status(), $elapsed);
    }

    private static function reasonForStatus(int $status): string
    {
        return match (true) {
            $status === 401 || $status === 403 => 'unauthorized',
            $status === 429 => 'rate_limited',
            $status === 408 => 'timeout',
            in_array($status, [400, 413, 415, 422], true) => 'bad_audio',
            default => 'unavailable',
        };
    }

    /**
     * Duração de um Ogg/Opus, em segundos: a granule position da ÚLTIMA página
     * (amostras a 48 kHz, sempre, em Opus). null se não der para ler.
     */
    public static function oggSeconds(string $path): ?float
    {
        $size = @filesize($path);
        $h = @fopen($path, 'rb');
        if ($size === false || $h === false) {
            return null;
        }
        try {
            $tail = min($size, 65307); // uma página Ogg tem no máximo 65307 bytes
            fseek($h, $size - $tail);
            $data = (string) fread($h, $tail);
        } finally {
            fclose($h);
        }

        $pos = strrpos($data, 'OggS');
        if ($pos === false || strlen($data) < $pos + 14) {
            return null;
        }
        $granule = unpack('P', substr($data, $pos + 6, 8))[1] ?? -1;
        if (! is_int($granule) || $granule <= 0) {
            return null;
        }

        return round($granule / 48000, 2);
    }
}
