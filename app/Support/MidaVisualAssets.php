<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class MidaVisualAssets
{
    /** Validade do veredicto do hash; a chave já muda com qualquer alteração ao ficheiro. */
    public const VERIFICATION_CACHE_DAYS = 7;

    /** Quantos ficheiros foram hasheados neste processo (observável pelos testes). */
    public static int $hashedFiles = 0;

    public const SCENE_DEFAULTS = [
        'camera_distance' => 3.9,
        'camera_x' => 0,
        'camera_target_y' => 0.86,
        'light_intensity' => 1,
        'model_scale' => 1,
        'avatar_x' => 0,
        'avatar_y' => 0,
        'avatar_z' => 0,
        'avatar_rotation_y' => 0,
        'environment_x' => 0,
        'environment_y' => 0,
        'environment_z' => 0,
        'environment_rotation_y' => 0,
        'environment_scale' => 1,
    ];

    public static function activeRelease(): ?object
    {
        return DB::table('mida_visual_active as active')
            ->join('mida_visual_releases as releases', 'releases.id', '=', 'active.release_id')
            ->where('active.id', 1)
            ->select('releases.*')
            ->first();
    }

    public static function asset(object $release, string $slot): array
    {
        return json_decode($release->{$slot}, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * A release built from ONE combined GLB (the whole character): both slots
     * point at the same file, flagged `combined`. The viewer then frames the
     * head for the bust and plays the body clips in both views.
     */
    public static function combined(object $release): bool
    {
        $bust = self::asset($release, 'bust');
        $full = self::asset($release, 'full');

        return ! empty($bust['combined']) && ! empty($full['combined'])
            && ($bust['hash'] ?? null) === ($full['hash'] ?? false)
            && ($bust['path'] ?? null) === ($full['path'] ?? false);
    }

    /**
     * What the release's model lacks for the full Mida (MidaGlb::validate's
     * warnings, saved on each asset at upload): one list for a combined
     * model, prefixed by slot for a two-file release. Releases made before
     * 02/11 carry none (they passed the strict contract).
     *
     * @return list<string>
     */
    public static function warnings(object $release): array
    {
        if (self::combined($release)) {
            return array_values(self::asset($release, 'bust')['warnings'] ?? []);
        }
        $warnings = [];
        foreach (['bust' => 'Busto', 'full' => 'Corpo inteiro'] as $slot => $label) {
            foreach (self::asset($release, $slot)['warnings'] ?? [] as $warning) {
                $warnings[] = "{$label}: {$warning}";
            }
        }

        return $warnings;
    }

    public static function environment(object $release): ?array
    {
        return $release->environment ? json_decode($release->environment, true, flags: JSON_THROW_ON_ERROR) : null;
    }

    public static function sceneConfig(object $release): array
    {
        return $release->scene_config
            ? array_merge(self::SCENE_DEFAULTS, json_decode($release->scene_config, true, flags: JSON_THROW_ON_ERROR))
            : self::SCENE_DEFAULTS;
    }

    public static function filesPresent(object $release, bool $forceVerification = true): bool
    {
        return self::filesProblem($release, $forceVerification) === null;
    }

    /**
     * LF-1887: null when bust and full are both usable; otherwise which slot
     * failed and why (see assetProblem), so the error log says what to fix.
     *
     * @return array{slot: string, reason: string, path: ?string, owner: ?int, perms: ?string}|null
     */
    public static function filesProblem(object $release, bool $forceVerification = true): ?array
    {
        $checked = [];
        foreach (['bust', 'full'] as $slot) {
            $asset = self::asset($release, $slot);
            // A combined release has the same file in both slots: hash it once.
            $key = ($asset['path'] ?? '').'|'.($asset['hash'] ?? '');
            if (isset($checked[$key])) {
                continue;
            }
            $reason = self::assetProblem($asset, $forceVerification);
            if ($reason !== null) {
                return ['slot' => $slot, 'reason' => $reason] + self::fileDiagnostics($asset);
            }
            $checked[$key] = true;
        }

        return null;
    }

    public static function assetPresent(array $asset, bool $forceVerification = true): bool
    {
        return self::assetProblem($asset, $forceVerification) === null;
    }

    /**
     * null when the file is on the private disk and matches its hash; otherwise
     * the reason: `no_path_or_hash`, `not_found`, `stat_failed`, `unreadable`
     * (hash_file failed, e.g. a root-owned 0600 file), `hash_mismatch`, or
     * `hash_mismatch_cached` (an earlier request hashed this exact file).
     */
    public static function assetProblem(array $asset, bool $forceVerification = true): ?string
    {
        if (empty($asset['path']) || empty($asset['hash'])) {
            return 'no_path_or_hash';
        }
        if (! Storage::disk('private')->exists($asset['path'])) {
            return 'not_found';
        }
        $path = Storage::disk('private')->path($asset['path']);
        clearstatcache(true, $path);
        $stat = @stat($path);
        if ($stat === false) {
            return 'stat_failed';
        }
        $fingerprint = array_intersect_key($stat, array_flip(['size', 'mtime', 'ctime', 'ino']));
        ksort($fingerprint);
        // O veredicto fica em cache ENTRE pedidos, ligado ao ficheiro tal como
        // está no disco (tamanho, mtime, ctime, inode): uma escrita muda o ctime
        // (ao segundo), mesmo que alguém reponha o mtime. Sem isto cada página de quem
        // tem o avatar fazia SHA-256 a até 128 MB (bust + full + ambiente).
        // Carregar, ativar e o bootstrap pedem $forceVerification e hasheiam sempre.
        $key = 'mida.visual.verified.'.hash('sha256', $path.'|'.$asset['hash'].'|'.implode('|', $fingerprint));
        if (! $forceVerification) {
            $cached = Cache::get($key);
            if (is_bool($cached)) {
                return $cached ? null : 'hash_mismatch_cached';
            }
        }
        self::$hashedFiles++;
        $actual = @hash_file('sha256', $path);
        // Um erro de leitura (hash_file false) não fica guardado: o próximo pedido tenta outra vez.
        if ($actual === false) {
            return 'unreadable';
        }
        $valid = hash_equals($asset['hash'], $actual);
        Cache::put($key, $valid, now()->addDays(self::VERIFICATION_CACHE_DAYS));

        return $valid ? null : 'hash_mismatch';
    }

    /**
     * Who owns the file and with which mode, as the PHP process sees it: an
     * `unreadable` file is almost always a root-owned 0600 left by a command
     * run as root inside the container.
     *
     * @return array{path: ?string, owner: ?int, perms: ?string}
     */
    private static function fileDiagnostics(array $asset): array
    {
        $diagnostics = ['path' => $asset['path'] ?? null, 'owner' => null, 'perms' => null];
        if (! empty($asset['path'])) {
            $absolute = Storage::disk('private')->path($asset['path']);
            $owner = @fileowner($absolute);
            $perms = @fileperms($absolute);
            $diagnostics['owner'] = $owner === false ? null : $owner;
            $diagnostics['perms'] = $perms === false ? null : substr(sprintf('%o', $perms), -4);
        }

        return $diagnostics;
    }

    public static function urls(object $release, bool $preview = false): array
    {
        $urls = [];
        foreach (['bust', 'full'] as $slot) {
            $asset = self::asset($release, $slot);
            $urls[$slot] = route($preview ? 'admin.mida-assets.file' : 'mida.visual-assets.file', [
                'release' => $release->id,
                'slot' => $slot,
                'hash' => $asset['hash'],
            ], false);
        }

        // Two URLs even for one combined file: the bust and the full body can be
        // on screen together (the preview), and a three.js scene loaded once
        // cannot sit in two canvases.
        $urls['combined'] = self::combined($release);

        $environment = self::environment($release);
        $urls['environment'] = null;
        if ($environment) {
            $environmentProblem = self::assetProblem($environment, false);
            if ($environmentProblem === null) {
                $urls['environment'] = route($preview ? 'admin.mida-assets.environment' : 'mida.visual-assets.environment', [
                    'release' => $release->id,
                    'hash' => $environment['hash'],
                ], false);
            } else {
                Log::warning('MIDA visual release environment is unavailable', ['release_id' => $release->id, 'reason' => $environmentProblem] + self::fileDiagnostics($environment));
            }
        }
        $urls['scene'] = self::sceneConfig($release);

        return $urls;
    }

    public static function activeUrls(): ?array
    {
        if (! config('services.mida.visual_assets_enabled')) {
            return null;
        }

        try {
            $release = self::activeRelease();
            if ($release === null) {
                return null;
            }
            $problem = self::filesProblem($release, false);
            if ($problem !== null) {
                Log::error('MIDA visual active release has missing files', ['release_id' => $release->id] + $problem);

                return null;
            }

            return self::urls($release);
        } catch (\Throwable $e) {
            Log::error('MIDA visual active release could not be resolved', ['exception' => $e]);

            return null;
        }
    }
}
