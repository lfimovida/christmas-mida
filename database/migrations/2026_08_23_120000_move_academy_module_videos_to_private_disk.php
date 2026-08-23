<?php

use App\Models\AcademyModuleVideo;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * LF-100090 — Segurança: os vídeos dos módulos da Academia estavam no disco
 * `public` e eram alcançáveis por adivinhação em /storage/academy/module-videos/…,
 * contornando a proteção por autenticação/papel da rota de streaming.
 *
 * A partir daqui os vídeos são escritos no disco `private` (ver
 * AcademyModulesController::createVideo) e servidos apenas pela rota autenticada
 * `academy.modules.videos.stream` com suporte a Range requests. O caminho
 * relativo guardado em `academy_module_videos.path` é o MESMO nos dois discos, por
 * isso não é preciso repontar linhas — basta mover cada ficheiro de `public`
 * para `private`.
 *
 * Idempotente: um vídeo já em `private` (ou ausente de `public`) é ignorado, por
 * isso re-correr esta migração é seguro. Usa streams para não carregar ficheiros
 * grandes inteiros em memória.
 */
return new class extends Migration
{
    public function up(): void
    {
        $public = Storage::disk('public');
        $private = Storage::disk('private');

        AcademyModuleVideo::query()
            ->whereNotNull('path')
            ->orderBy('id')
            ->chunkById(100, function ($videos) use ($public, $private) {
                foreach ($videos as $video) {
                    $path = $video->path;

                    // Já migrado (ou nunca esteve em public): nada a fazer.
                    if ($private->exists($path)) {
                        if ($public->exists($path)) {
                            // Cópia órfã deixada no disco público — remover.
                            $public->delete($path);
                        }
                        continue;
                    }

                    if (!$public->exists($path)) {
                        Log::warning('LF-100090: vídeo de módulo sem ficheiro em nenhum disco', [
                            'video_id' => $video->id,
                            'path' => $path,
                        ]);
                        continue;
                    }

                    $stream = $public->readStream($path);
                    if ($stream === false || $stream === null) {
                        Log::warning('LF-100090: falha a ler vídeo de módulo do disco público', [
                            'video_id' => $video->id,
                            'path' => $path,
                        ]);
                        continue;
                    }

                    $private->writeStream($path, $stream);
                    if (is_resource($stream)) {
                        fclose($stream);
                    }

                    // Só remove o original depois de confirmar que a cópia privada existe.
                    if ($private->exists($path)) {
                        $public->delete($path);
                    }
                }
            });
    }

    public function down(): void
    {
        // Reversão: devolve os ficheiros ao disco público (mesmo caminho).
        $public = Storage::disk('public');
        $private = Storage::disk('private');

        AcademyModuleVideo::query()
            ->whereNotNull('path')
            ->orderBy('id')
            ->chunkById(100, function ($videos) use ($public, $private) {
                foreach ($videos as $video) {
                    $path = $video->path;

                    if ($public->exists($path)) {
                        if ($private->exists($path)) {
                            $private->delete($path);
                        }
                        continue;
                    }

                    if (!$private->exists($path)) {
                        continue;
                    }

                    $stream = $private->readStream($path);
                    if ($stream === false || $stream === null) {
                        continue;
                    }

                    $public->writeStream($path, $stream);
                    if (is_resource($stream)) {
                        fclose($stream);
                    }

                    if ($public->exists($path)) {
                        $private->delete($path);
                    }
                }
            });
    }
};
