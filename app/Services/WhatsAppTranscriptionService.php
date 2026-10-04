<?php

namespace App\Services;

use App\Models\Proposal;
use App\Models\WhatsAppMessage;
use App\Services\Speech\SpeechTranscriber;
use App\Services\Speech\SpeechTranscriptionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * LF-1465 — transcrição, a pedido, de uma nota de voz da conversa WhatsApp.
 *
 * Só corre quando alguém clica em «Transcrever»: nada na chegada de uma
 * mensagem (webhook, descarga) chama isto — é o gate «a pedido», que um teste
 * prova. Cada chamada ao Azure custa dinheiro, e a conversa pode ter dezenas de
 * notas que ninguém vai ouvir.
 *
 * Usa o áudio JÁ GUARDADO no disco privado (WhatsAppMediaService). Não há
 * re-descarga pela Meta: uma nota `pending`, `failed`, `refused` ou `purged` não
 * tem ficheiro, e a descarga tem o seu próprio ciclo de tentativas
 * (whatsapp:retry-media) — duplicá-lo aqui abria um segundo caminho com o
 * token da Meta, sem ganho (a Meta só guarda o ficheiro 30 dias).
 *
 * Uma só vez por mensagem: o texto fica na linha (transcription +
 * transcribed_at) e o segundo clique devolve-o sem chamar o Azure. Um áudio sem
 * fala também fica registado (transcription = '' e transcribed_at): não se paga
 * outra vez a cada clique; só «Tentar de novo» (retry), no máximo uma vez por
 * minuto por mensagem, volta a chamar o Azure. Dois cliques
 * ao mesmo tempo: um `Cache::add` reserva a mensagem, o segundo recebe «já está
 * a ser transcrito».
 */
class WhatsAppTranscriptionService
{
    public const LOCK_PREFIX = 'whatsapp.transcribe.';
    public const RETRY_SECONDS = 60;

    public function __construct(private readonly SpeechTranscriber $speech)
    {
    }

    /** A nota pode ser transcrita (ou já foi)? Decide se o botão se desenha. */
    public static function isVoiceNote(WhatsAppMessage $m): bool
    {
        return $m->media_type === 'audio'
            && $m->media_status === WhatsAppMediaService::STATUS_STORED;
    }

    /**
     * `text` vazio com `no_speech` = o Azure não percebeu fala (marcador guardado).
     *
     * @return array{text: string, transcribed_at: \Illuminate\Support\Carbon|null, cached: bool, no_speech: bool}
     *
     * @throws TranscriptionRefused
     */
    public function transcribe(WhatsAppMessage $message, bool $retry = false): array
    {
        if ($message->transcription !== null && $message->transcription !== '') {
            return self::stored($message);
        }
        if (self::isEmptyMarker($message)) {
            if (! $retry) {
                return self::stored($message);
            }
            if ($message->transcribed_at->gt(now()->subSeconds(self::RETRY_SECONDS))) {
                throw new TranscriptionRefused('Já tentaste há instantes. Aguarda um minuto antes de tentar de novo.', 429);
            }
        }

        if (! self::isVoiceNote($message)) {
            throw new TranscriptionRefused('Só se transcrevem mensagens de voz guardadas.', 422);
        }

        $stage = Proposal::whereKey($message->proposal_id)->value('stage');
        if ($stage === null || $stage === 'Recusado RGPD') {
            throw new TranscriptionRefused('Este processo já não permite ver a conversa (RGPD).', 409);
        }

        if (! $this->speech->configured()) {
            throw new TranscriptionRefused(SpeechTranscriptionException::MESSAGES['not_configured'], 503);
        }

        $path = WhatsAppMediaService::safePathFor($message);
        $disk = Storage::disk(DocumentStorageService::DISK);
        if ($path === null || ! $disk->exists($path)) {
            throw new TranscriptionRefused('O ficheiro de áudio já não está guardado.', 404);
        }

        $lockKey = self::LOCK_PREFIX . $message->id;
        $ttl = max(60, (int) config('services.mida.speech.stt.timeout', 60) + 30);
        if (! Cache::add($lockKey, 1, $ttl)) {
            throw new TranscriptionRefused('Esta mensagem já está a ser transcrita. Aguarda um momento.', 409);
        }

        try {
            // Outro pedido pode ter acabado entre a leitura e a reserva.
            $fresh = WhatsAppMessage::find($message->id);
            if ($fresh && (($fresh->transcription !== null && $fresh->transcription !== '')
                || (self::isEmptyMarker($fresh) && $fresh->transcribed_at->gt(now()->subSeconds(self::RETRY_SECONDS))))) {
                return self::stored($fresh);
            }

            try {
                $result = $this->speech->transcribe($disk->path($path), (string) $message->media_mime);
            } catch (SpeechTranscriptionException $e) {
                if (in_array($e->reason, ['no_speech', 'empty'], true)) {
                    return $this->storeNoSpeech($message, $e);
                }
                // Custo e tempo, nunca o texto.
                Log::warning('WhatsApp transcrição: o serviço falhou', [
                    'message_id'  => $message->id,
                    'proposal_id' => $message->proposal_id,
                    'reason'      => $e->reason,
                    'http_status' => $e->httpStatus,
                    'elapsed_ms'  => $e->elapsedMs,
                    'bytes'       => (int) $message->media_size,
                ]);
                $status = $e->reason === 'bad_audio' ? 422 : 503;

                throw new TranscriptionRefused($e->getMessage(), $status);
            }

            $stored = $this->store($message->id, (int) $message->proposal_id, $result->text);

            Log::info('WhatsApp transcrição: concluída', [
                'message_id'    => $message->id,
                'proposal_id'   => $message->proposal_id,
                'endpoint'      => $result->endpoint,
                'audio_seconds' => $result->audioSeconds,
                'bytes'         => $result->bytes,
                'elapsed_ms'    => $result->elapsedMs,
                'http_status'   => $result->httpStatus,
                'stored'        => $stored !== null,
            ]);

            if ($stored === null) {
                throw new TranscriptionRefused('O processo foi apagado ou o consentimento retirado entretanto.', 409);
            }

            return ['text' => $result->text, 'transcribed_at' => $stored, 'cached' => false, 'no_speech' => false];
        } finally {
            Cache::forget($lockKey);
        }
    }

    private static function isEmptyMarker(WhatsAppMessage $m): bool
    {
        return $m->transcription === '' && $m->transcribed_at !== null;
    }

    /** @return array{text: string, transcribed_at: \Illuminate\Support\Carbon|null, cached: bool, no_speech: bool} */
    private static function stored(WhatsAppMessage $m): array
    {
        return [
            'text'           => (string) $m->transcription,
            'transcribed_at' => $m->transcribed_at,
            'cached'         => true,
            'no_speech'      => (string) $m->transcription === '',
        ];
    }

    /** Sem fala: grava o marcador vazio (para não voltar a pagar a cada clique). */
    private function storeNoSpeech(WhatsAppMessage $message, SpeechTranscriptionException $e): array
    {
        Log::info('WhatsApp transcrição: sem fala', [
            'message_id'  => $message->id,
            'proposal_id' => $message->proposal_id,
            'http_status' => $e->httpStatus,
            'elapsed_ms'  => $e->elapsedMs,
            'bytes'       => (int) $message->media_size,
        ]);
        $at = $this->store($message->id, (int) $message->proposal_id, '');
        if ($at === null) {
            throw new TranscriptionRefused('O processo foi apagado ou o consentimento retirado entretanto.', 409);
        }

        return ['text' => '', 'transcribed_at' => $at, 'cached' => false, 'no_speech' => true];
    }

    /**
     * Grava o texto — ou nada, se o titular retirou o consentimento enquanto o
     * Azure respondia. Mesmo bloqueio da descarga (storeDownloaded): a etapa do
     * processo relida com a linha bloqueada, para o texto não nascer depois de a
     * retirada ter limpado a conversa.
     */
    private function store(int $messageId, int $proposalId, string $text): ?\Illuminate\Support\Carbon
    {
        return DB::transaction(function () use ($messageId, $proposalId, $text) {
            $stage = Proposal::whereKey($proposalId)->lockForUpdate()->value('stage');
            $row = WhatsAppMessage::whereKey($messageId)->lockForUpdate()->first();

            if ($stage === null || $stage === 'Recusado RGPD' || ! $row || $row->media_status !== WhatsAppMediaService::STATUS_STORED) {
                return null;
            }

            $now = now();
            $row->forceFill(['transcription' => $text, 'transcribed_at' => $now])->save();

            return $now;
        });
    }
}
