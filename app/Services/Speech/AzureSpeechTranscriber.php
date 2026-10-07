<?php

namespace App\Services\Speech;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * LF-1465 — Azure Speech-to-Text, pt-PT, com a MESMA chave e região da voz da
 * Mida (services.mida.speech.key / .region; o recurso lf-mida-speech).
 *
 * Toda a nota vai para a transcrição rápida (`{região}.api.cognitive.microsoft.com`,
 * 2024-11-15): transcreve o áudio inteiro, com pausas, em Ogg/Opus a qualquer
 * taxa (o WhatsApp do iOS grava a 48 kHz) e sem o limite dos 60 s. O REST de
 * áudio curto NÃO serve: reconhece uma só frase (pára no primeiro silêncio ou
 * aos ~15 s) e devolveria «Success» com metade da nota.
 *
 * A duração do Ogg só serve ao registo de custo: se não der para a ler, segue-se
 * sem ela.
 *
 * Nunca regista o texto nem a chave.
 */
class AzureSpeechTranscriber implements SpeechTranscriber
{
    public function configured(): bool
    {
        return (string) config('services.mida.speech.key') !== '';
    }

    public function transcribe(#[SensitiveParameter] string $path, #[SensitiveParameter] string $mime, #[SensitiveParameter] ?string $expectedSha256 = null): TranscriptionResult
    {
        $key = (string) config('services.mida.speech.key');
        $region = (string) config('services.mida.speech.region');
        if ($key === '' || $region === '' || ! preg_match('/^[a-z0-9-]{2,40}$/i', $region)) {
            throw new SpeechTranscriptionException('not_configured');
        }

        $audio = @file_get_contents($path);
        if ($audio === false || $audio === '' || ($expectedSha256 !== null && ! hash_equals($expectedSha256, hash('sha256', $audio)))) {
            throw new SpeechTranscriptionException('bad_audio');
        }

        $seconds = str_starts_with($audio, 'OggS') ? self::oggSeconds($path) : null;

        $started = microtime(true);
        try {
            $response = $this->fast($key, $region, $audio, $mime);
        } catch (ConnectionException $e) {
            $elapsed = (int) round((microtime(true) - $started) * 1000);
            $timedOut = str_contains(strtolower($e->getMessage()), 'timed out') || str_contains($e->getMessage(), 'cURL error 28');
            throw new SpeechTranscriptionException($timedOut ? 'timeout' : 'unavailable', null, $elapsed);
        } catch (\Throwable) {
            throw new SpeechTranscriptionException('unavailable', null, (int) round((microtime(true) - $started) * 1000));
        }
        $elapsed = (int) round((microtime(true) - $started) * 1000);

        if (! $response->successful()) {
            throw new SpeechTranscriptionException(self::reasonForStatus($response->status()), $response->status(), $elapsed);
        }

        // Preserve [] versus {}: an empty object is malformed, not no speech.
        $payload = json_decode($response->body());
        $phrases = is_object($payload) ? ($payload->combinedPhrases ?? null) : null;
        // The fast endpoint returns one merged phrase for the requested audio.
        // Reject malformed/partial responses instead of turning them into a
        // durable "no speech" result.
        if ($response->status() !== 200 || ! is_array($phrases) || ! array_is_list($phrases)
            || count($phrases) > 1 || (count($phrases) === 1
                && (! is_object($phrases[0]) || ! is_string($phrases[0]->text ?? null)))) {
            throw new SpeechTranscriptionException('invalid_response', $response->status(), $elapsed);
        }

        $text = trim($phrases[0]->text ?? '');
        if ($text === '') {
            throw new SpeechTranscriptionException('no_speech', $response->status(), $elapsed);
        }

        return new TranscriptionResult($text, 'fast', $response->status(), strlen($audio), $seconds, $elapsed);
    }

    private function client(#[SensitiveParameter] string $key): PendingRequest
    {
        return Http::withHeaders(['Ocp-Apim-Subscription-Key' => $key, 'Accept' => 'application/json'])
            ->timeout(max(5, (int) config('services.mida.speech.stt.timeout', 60)));
    }

    private function fast(
        #[SensitiveParameter] string $key,
        #[SensitiveParameter] string $region,
        #[SensitiveParameter] string $audio,
        #[SensitiveParameter] string $mime,
    ): Response {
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
     * Duração de um Ogg/Opus, em segundos, só para o registo de custo: a granule
     * position da última página (amostras a 48 kHz, sempre, em Opus). Procura a
     * última «OggS» com cabeçalho válido (versão 0) e tolera qualquer falha: null.
     */
    public static function oggSeconds(#[SensitiveParameter] string $path): ?float
    {
        try {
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

            $end = strlen($data);
            while (($pos = strrpos(substr($data, 0, $end), 'OggS')) !== false) {
                // Cabeçalho de página: versão 0 e granule position legível.
                if (strlen($data) >= $pos + 14 && $data[$pos + 4] === "\x00") {
                    $granule = unpack('P', substr($data, $pos + 6, 8))[1] ?? -1;
                    if (is_int($granule) && $granule > 0) {
                        return round($granule / 48000, 2);
                    }
                }
                $end = $pos;
            }
        } catch (\Throwable) {
            // só custo: nunca falha a transcrição por isto
        }

        return null;
    }
}
