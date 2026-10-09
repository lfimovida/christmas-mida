<?php

namespace App\Services\MidaMeet;

use App\Models\MidaMeeting;
use GuzzleHttp\Psr7\StreamWrapper;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * LF-100512 — os ficheiros de uma reunião no disco da plataforma
 * (`storage/app/mida-meetings/{uuid}/`): a cópia vinda do worker e o expurgo.
 *
 * O disco `local` não atira num delete falhado (throw=false): cada delete é
 * verificado, e um ficheiro que não saiu mantém o caminho na linha para o
 * expurgo do dia seguinte voltar a tentar.
 */
class MeetingArtifacts
{
    public const DISK = 'local';

    public function __construct(private WorkerClient $worker)
    {
    }

    /** Depois do fim, quanto tempo um 404 do worker ainda pode ser «ainda não está pronto». */
    public const ARTIFACT_GRACE_HOURS = 24;

    /**
     * Copia do worker a gravação e a transcrição que ainda faltam. Idempotente:
     * o que já está no disco não volta a ser pedido. A ata vem pelo callback
     * `minutes` (a entrega do worker repete até chegar), não daqui.
     *
     * Devolve true quando a plataforma já tem tudo o que vai ter: a ata, e cada
     * ficheiro copiado ou (passadas ARTIFACT_GRACE_HOURS do fim) inexistente no
     * worker. Só então se pode mandar o worker apagar os dele (release()).
     */
    public function copyFromWorker(MidaMeeting $meeting): bool
    {
        // A ata DESTA sessão chegou (numa reabertura a anterior foi arquivada e
        // minutes_received_at limpo: sem isto o worker era apagado antes da
        // ata da nova sessão).
        $complete = $meeting->minutes_received_at !== null;
        $graceOver = $meeting->ended_at !== null
            && $meeting->ended_at->lt(now()->subHours(self::ARTIFACT_GRACE_HOURS));

        foreach (['recording' => 'recording_path', 'transcript' => 'transcript_path'] as $kind => $column) {
            if ($meeting->{$column} && Storage::disk(self::DISK)->exists($meeting->{$column})) {
                continue;
            }

            $response = $this->worker->artifact($meeting, $kind);
            if ($response === null) {
                // 404: ainda não existe — ou nunca existirá (sem gravação).
                $complete = $complete && $graceOver;
                continue;
            }

            $path = $meeting->storageDir() . '/' . $kind . $this->extension($kind, (string) $response->header('Content-Type'));
            $stream = StreamWrapper::getResource($response->toPsrResponse()->getBody());
            $ok = Storage::disk(self::DISK)->writeStream($path, $stream);
            if (is_resource($stream)) {
                fclose($stream);
            }

            if (! $ok) {
                Log::warning("Reunião da Mida {$meeting->uuid}: não foi possível gravar {$kind} no disco; o worker fica com o ficheiro.");
                $complete = false;
                continue;
            }

            $meeting->forceFill([$column => $path])->save();
        }

        return $complete;
    }

    /** Apaga um ficheiro; true quando já não está lá. */
    public function deleteFile(?string $path): bool
    {
        if (! $path) {
            return true;
        }

        $disk = Storage::disk(self::DISK);
        if (! $disk->exists($path)) {
            return true;
        }

        if (! $disk->delete($path)) {
            Log::warning("Reunião da Mida: o ficheiro {$path} não saiu do disco; fica para o próximo expurgo.");

            return false;
        }

        return true;
    }

    private function extension(string $kind, string $contentType): string
    {
        if ($kind === 'recording') {
            return str_contains($contentType, 'webm') ? '.webm' : '.mp4';
        }

        return str_contains($contentType, 'json') ? '.json' : '.txt';
    }
}
