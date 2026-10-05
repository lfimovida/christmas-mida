<?php

namespace App\Console\Commands;

use App\Support\MidaGlb;
use App\Support\MidaVisualAssets;
use Illuminate\Console\Command;
use Illuminate\Http\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class BootstrapMidaVisualRelease extends Command
{
    protected $signature = 'mida:bootstrap-visual-release';

    protected $description = 'Importa os GLB atuais da MIDA como primeira release visual ativa, se ainda não houver releases.';

    public function handle(): int
    {
        if (! config('services.mida.visual_assets_enabled')) {
            $this->error('Ative MIDA_VISUAL_ASSETS_ENABLED antes de criar a release inicial.');

            return self::FAILURE;
        }

        $stored = [];
        try {
            $releaseId = DB::transaction(function () use (&$stored): ?int {
                // The singleton row serializes concurrent runs of this command.
                $active = DB::table('mida_visual_active')->where('id', 1)->lockForUpdate()->first();
                if (! $active) {
                    throw new RuntimeException('Estado das releases visuais indisponível. Execute as migrations primeiro.');
                }

                $releases = DB::table('mida_visual_releases')->get();
                if ($releases->isNotEmpty()) {
                    foreach ($releases as $release) {
                        if (! $release->deleted_at) {
                            try {
                                if (MidaVisualAssets::filesPresent($release)) {
                                    return null;
                                }
                            } catch (Throwable) {
                                // A malformed release does not hide another valid one.
                            }
                        }
                    }

                    throw new RuntimeException('Já existem releases, mas nenhuma tem os GLB disponíveis. Corrija esse estado antes do bootstrap.');
                }
                if ($active->release_id !== null || (int) $active->revision !== 0) {
                    throw new RuntimeException('O estado de ativação não está vazio. O bootstrap não alterou dados.');
                }

                $sources = [
                    'bust' => public_path('mida/avatar/mida.glb'),
                    'full' => public_path('mida/avatar/mida-full.glb'),
                ];
                foreach ($sources as $slot => $source) {
                    if (! is_file($source) || ! is_readable($source)) {
                        throw new RuntimeException("O GLB atual da MIDA está em falta ou não é legível: {$source}");
                    }
                    MidaGlb::validate($source, $slot);
                }

                $assets = [];
                foreach ($sources as $slot => $source) {
                    $file = new File($source);
                    $name = Str::uuid().'.glb';
                    $target = 'mida-visual/'.$name;
                    if (Storage::disk('private')->exists($target)) {
                        throw new RuntimeException('O path gerado para o GLB já existe.');
                    }
                    $stored[] = $target;
                    $path = Storage::disk('private')->putFileAs('mida-visual', $file, $name);
                    if ($path !== $target) {
                        throw new RuntimeException("Não foi possível importar {$source} para o storage privado.");
                    }
                    $asset = [
                        'path' => $path,
                        'original_name' => basename($source),
                        'mime' => $file->getMimeType(),
                        'size' => filesize($source),
                        'hash' => hash_file('sha256', $source),
                    ];
                    if (! MidaVisualAssets::assetPresent($asset)) {
                        throw new RuntimeException("A cópia privada de {$source} não corresponde ao GLB original.");
                    }
                    $assets[$slot] = $asset;
                }

                $releaseId = DB::table('mida_visual_releases')->insertGetId([
                    'note' => 'Assets visuais atuais da MIDA',
                    'bust' => json_encode($assets['bust'], JSON_THROW_ON_ERROR),
                    'full' => json_encode($assets['full'], JSON_THROW_ON_ERROR),
                    'environment' => null,
                    'scene_config' => json_encode(MidaVisualAssets::SCENE_DEFAULTS, JSON_THROW_ON_ERROR),
                    'created_by' => null,
                    'created_at' => now(),
                ]);
                DB::table('mida_visual_active')->where('id', 1)->update([
                    'release_id' => $releaseId,
                    'revision' => 1,
                    'updated_at' => now(),
                ]);
                DB::table('mida_visual_activation_events')->insert([
                    'from_release_id' => null,
                    'to_release_id' => $releaseId,
                    'actor_id' => null,
                    'reason' => 'Bootstrap inicial dos assets visuais atuais da MIDA',
                    'created_at' => now(),
                ]);

                return $releaseId;
            });
        } catch (Throwable $e) {
            Storage::disk('private')->delete($stored);
            $this->error('Bootstrap da release visual falhou: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info($releaseId === null
            ? 'Já existe uma release visual válida. Nenhuma alteração efetuada.'
            : "Release visual inicial #{$releaseId} criada e ativada.");

        return self::SUCCESS;
    }
}
