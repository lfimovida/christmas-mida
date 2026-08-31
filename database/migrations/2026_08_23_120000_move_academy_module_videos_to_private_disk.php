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
        $hadFailure = false;

        AcademyModuleVideo::query()
            ->whereNotNull('path')
            ->orderBy('id')
            ->chunkById(100, function ($videos) use ($public, $private, &$hadFailure) {
                foreach ($videos as $video) {
                    $path = $video->path;

                    // Já migrado (ou nunca esteve em public): nada a fazer.
                    // Só se pode confiar na cópia privada quando o original
                    // público já não existe, ou quando os tamanhos batem — uma
                    // cópia truncada de uma execução falhada também "exists",
                    // e tratá-la como migrada apagaria aqui o único original
                    // bom. Nesse caso remove-se a cópia incompleta e repete-se
                    // a cópia mais abaixo.
                    if ($private->exists($path)) {
                        if (!$public->exists($path)) {
                            continue;
                        }
                        if ($private->size($path) === $public->size($path)) {
                            // Cópia órfã deixada no disco público — remover.
                            $public->delete($path);
                            continue;
                        }
                        $private->delete($path);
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
                        $hadFailure = true;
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

                    // Endurece o ficheiro e os diretórios recém-criados: o deploy
                    // corre o migrate como ROOT (docker/entrypoint.sh) mas o apache
                    // serve como www-data, e o disco privado é visibility=private —
                    // um ficheiro/dir root:root 0700 deixaria o vídeo migrado a dar
                    // 404 (a app não o lê) e novos uploads a dar 500 (dir root). Sem
                    // isto, a migração "com sucesso" partia tudo. (Ver #191.)
                    $this->harden($private, $path);
                    $this->harden($private, 'academy/module-videos');
                    $this->harden($private, 'academy');

                    // Só remove o original depois de confirmar que a cópia privada
                    // está lá E completa (um writeStream truncado ainda "exists").
                    if ($private->exists($path) && $private->size($path) === $public->size($path)) {
                        $public->delete($path);
                    } else {
                        $hadFailure = true;
                        // A cópia truncada não pode ficar para trás: uma
                        // re-execução leria "private exists" como "já migrado"
                        // e apagaria o original público — o único bom.
                        if ($private->exists($path)) {
                            $private->delete($path);
                        }
                        Log::warning('LF-100090: cópia privada do vídeo incompleta — original público mantido', [
                            'video_id' => $video->id,
                            'path' => $path,
                        ]);
                    }
                }
            });

        // Limpa o diretório público inteiro no fim: além dos ficheiros com linha
        // (já movidos acima), apaga quaisquer órfãos históricos sem linha que
        // continuariam guessáveis em /storage/academy/module-videos/…. Os novos
        // uploads já vão todos para o disco privado. SÓ se tudo migrou — se algum
        // original foi retido (leitura/cópia falhada), não apagamos o diretório
        // para não perder a única cópia boa; uma re-execução limpa depois.
        if (!$hadFailure && $public->exists('academy/module-videos')) {
            $public->deleteDirectory('academy/module-videos');
        }
    }

    /**
     * Tranca um ficheiro/diretório privado recém-escrito e entrega-o ao
     * utilizador com que o servidor web corre (www-data). O dono é copiado da
     * raiz do disco (não hardcoded), por isso vale onde quer que corra; em dev
     * (não-root) só ajusta as permissões. Ficheiros 0600, diretórios 0700.
     */
    private function harden(\Illuminate\Contracts\Filesystem\Filesystem $disk, string $relativePath): void
    {
        $full = $disk->path($relativePath);
        if (!file_exists($full)) {
            return;
        }

        @chmod($full, is_dir($full) ? 0700 : 0600);

        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }

        $root = $disk->path('');
        $owner = @fileowner($root);
        $group = @filegroup($root);

        if ($owner !== false && $owner !== 0) {
            @chown($full, $owner);
        }
        if ($group !== false && $group !== 0) {
            @chgrp($full, $group);
        }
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

                    // Mesmo guard do up(), em espelho: um writeStream truncado
                    // ainda "exists", e apagar a origem com base nisso deixaria
                    // o ficheiro truncado como única cópia.
                    if ($public->exists($path)) {
                        if (!$private->exists($path)) {
                            continue;
                        }
                        if ($public->size($path) === $private->size($path)) {
                            $private->delete($path);
                            continue;
                        }
                        $public->delete($path);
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

                    if ($public->exists($path) && $public->size($path) === $private->size($path)) {
                        $private->delete($path);
                    } else {
                        if ($public->exists($path)) {
                            $public->delete($path);
                        }
                        Log::warning('LF-100090: reversão — cópia pública incompleta, original privado mantido', [
                            'video_id' => $video->id,
                            'path' => $path,
                        ]);
                    }
                }
            });
    }
};
