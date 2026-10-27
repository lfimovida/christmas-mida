<?php

namespace App\Services\Academy\VideoGeneration;

use App\Models\AcademyModule;
use App\Models\AcademyModuleVideo;
use App\Models\AcademyVideoGeneration;
use App\Models\User;
use App\Services\EmailNotificationService;
use App\Support\VideoDuration;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * LF-100445 — o ciclo de vida de um vídeo de formação gerado pela Mida.
 *
 *  request()   o staff cola o guião: nasce uma versão `queued` e tenta-se já
 *              entregá-la ao worker (dispatch()).
 *  dispatch()  entrega ao worker com um token novo (só o sha256 fica). Falha
 *              repetível (rede, 429, 5xx, worker por configurar) → fica
 *              `queued` e o academy:video-generations-sync volta a tentar; um
 *              4xx é definitivo → `failed`. O worker é idempotente no uuid e,
 *              num pedido repetido, fica com o token MAIS RECENTE — por isso
 *              trocar o token a cada tentativa nunca deixa o callback órfão.
 *  ready()     o worker devolve o MP4: entra no módulo como um vídeo normal
 *              (disco privado, duração lida do ficheiro). Uma versão nova de
 *              um título que já tinha vídeo gerado SUBSTITUI esse vídeo no
 *              mesmo lugar (mesma linha, secção e ordem): o módulo mostra
 *              sempre a última versão; os guiões antigos ficam no histórico.
 *  failed()    o worker desistiu (ou o sync deu o pedido por perdido).
 */
class VideoGenerationService
{
    public function __construct(private VideoWorkerClient $worker) {}

    public function request(AcademyModule $module, string $titulo, string $script, ?int $sectionId, ?User $user): AcademyVideoGeneration
    {
        $titulo = trim($titulo);

        $generation = DB::transaction(function () use ($module, $titulo, $script, $sectionId, $user) {
            // lockForUpdate no módulo: dois cliques seguidos não dão a mesma versão.
            AcademyModule::whereKey($module->id)->lockForUpdate()->first();
            $version = (int) AcademyVideoGeneration::where('module_id', $module->id)
                ->where('titulo', $titulo)
                ->max('version') + 1;

            return AcademyVideoGeneration::create([
                'uuid' => (string) Str::uuid(),
                'module_id' => $module->id,
                'section_id' => $sectionId,
                'version' => $version,
                'titulo' => $titulo,
                'script' => $script,
                'status' => AcademyVideoGeneration::QUEUED,
                'requested_by' => $user?->id,
            ]);
        });

        $this->dispatch($generation);

        return $generation->refresh();
    }

    /** Uma tentativa de entregar o pedido ao worker. Devolve true se ficou aceite. */
    public function dispatch(AcademyVideoGeneration $generation): bool
    {
        if ($generation->status !== AcademyVideoGeneration::QUEUED) {
            return false;
        }

        $token = Str::random(64);
        $generation->forceFill([
            'callback_token_hash' => hash('sha256', $token),
            'attempts' => $generation->attempts + 1,
        ])->save();

        try {
            $this->worker->create($generation, $token);
        } catch (VideoWorkerUnavailable $e) {
            $definitive = $this->worker->configured() && ! $e->retryable();
            $generation->forceFill([
                'status' => $definitive ? AcademyVideoGeneration::FAILED : AcademyVideoGeneration::QUEUED,
                'error' => mb_substr($e->getMessage(), 0, 500),
                'finished_at' => $definitive ? now() : null,
            ])->save();
            Log::warning('Academy video generation not dispatched', [
                'generation' => $generation->uuid,
                'http_status' => $e->httpStatus,
                'definitive' => $definitive,
            ]);
            if ($definitive) {
                $this->notify($generation);
            }

            return false;
        }

        $generation->forceFill([
            'status' => AcademyVideoGeneration::GENERATING,
            'error' => null,
            'dispatched_at' => now(),
        ])->save();

        return true;
    }

    /**
     * O worker entregou o vídeo. Idempotente: uma segunda entrega do mesmo
     * pedido (o worker repete até 2xx) devolve o vídeo que já entrou.
     */
    public function ready(AcademyVideoGeneration $generation, UploadedFile $file, ?float $reportedDuration): AcademyModuleVideo
    {
        // Grava o ficheiro FORA da transação (pode ser grande); se outro pedido
        // ganhar a corrida, este ficheiro é apagado no fim.
        $path = $file->store('academy/module-videos', 'private');
        $duration = VideoDuration::fromFile(Storage::disk('private')->path($path)) ?? $reportedDuration;

        $replacedPath = null;
        $result = DB::transaction(function () use ($generation, $file, $path, $duration, &$replacedPath) {
            $locked = AcademyVideoGeneration::whereKey($generation->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === AcademyVideoGeneration::READY && $locked->video) {
                return [$locked->video, false];
            }

            $module = AcademyModule::findOrFail($locked->module_id);
            $attributes = [
                'titulo' => $locked->titulo,
                'path' => $path,
                'original_name' => Str::slug($locked->titulo).'-v'.$locked->version.'.mp4',
                'mime_type' => 'video/mp4',
                'size' => $file->getSize(),
                'duration' => $duration,
            ];

            // A versão anterior deste título, se ainda estiver no módulo.
            $previous = AcademyVideoGeneration::where('module_id', $locked->module_id)
                ->where('titulo', $locked->titulo)
                ->where('id', '!=', $locked->id)
                ->where('status', AcademyVideoGeneration::READY)
                ->whereNotNull('video_id')
                ->orderByDesc('version')
                ->first();
            $video = $previous ? AcademyModuleVideo::where('module_id', $module->id)->find($previous->video_id) : null;

            if ($video) {
                $replacedPath = $video->path;
                $video->update($attributes);
            } else {
                $video = $module->videos()->create($attributes + [
                    'ordem' => (int) $module->videos()->max('ordem') + 1,
                    'section_id' => $locked->section_id && $module->sections()->whereKey($locked->section_id)->exists()
                        ? $locked->section_id
                        : null,
                ]);
            }

            $locked->forceFill([
                'status' => AcademyVideoGeneration::READY,
                'video_id' => $video->id,
                'duration' => $duration,
                'error' => null,
                'finished_at' => now(),
            ])->save();

            return [$video, true];
        });

        [$video, $fresh] = $result;
        if (! $fresh) {
            $this->deletePath($path);

            return $video;
        }
        if ($replacedPath && $replacedPath !== $path) {
            $this->deletePath($replacedPath);
        }

        $this->notify($generation->refresh());

        return $video;
    }

    public function failed(AcademyVideoGeneration $generation, string $reason): void
    {
        $changed = DB::transaction(function () use ($generation, $reason) {
            $locked = AcademyVideoGeneration::whereKey($generation->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isPending()) {
                return false;
            }
            $locked->forceFill([
                'status' => AcademyVideoGeneration::FAILED,
                'error' => mb_substr($reason !== '' ? $reason : 'O gerador não disse porquê.', 0, 500),
                'finished_at' => now(),
            ])->save();

            return true;
        });

        if ($changed) {
            $this->notify($generation->refresh());
        }
    }

    /** O worker começou (ou recomeçou) este pedido. */
    public function generating(AcademyVideoGeneration $generation): void
    {
        AcademyVideoGeneration::whereKey($generation->id)
            ->where('status', AcademyVideoGeneration::QUEUED)
            ->update(['status' => AcademyVideoGeneration::GENERATING, 'dispatched_at' => now(), 'updated_at' => now()]);
    }

    private function notify(AcademyVideoGeneration $generation): void
    {
        $generation->loadMissing('module');
        try {
            EmailNotificationService::send('academy_video_ready', [
                'status' => $generation->status,
                'titulo' => $generation->titulo,
                'version' => $generation->version,
                'module_id' => $generation->module_id,
                'module_name' => $generation->module?->nome ?? 'Módulo',
                'error' => $generation->status === AcademyVideoGeneration::FAILED ? $generation->error : null,
                'duration' => $generation->duration,
                'url' => route('academy.modules.edit', $generation->module_id),
            ], $generation);
        } catch (\Throwable $e) {
            // O vídeo já está no módulo: um aviso que não sai não pode desfazer isso.
            Log::warning('Academy video ready notification failed', ['generation' => $generation->uuid, 'error' => $e->getMessage()]);
        }
    }

    private function deletePath(string $path): void
    {
        // As Storage não atiram num delete falhado: lê-se o retorno.
        if (Storage::disk('private')->exists($path) && ! Storage::disk('private')->delete($path)) {
            Log::warning('Academy generated video file not deleted', ['path' => $path]);
        }
    }
}
