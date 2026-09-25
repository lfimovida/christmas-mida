<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class MidaVisualAssets
{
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

    public static function filesPresent(object $release): bool
    {
        foreach (['bust', 'full'] as $slot) {
            if (! self::assetPresent(self::asset($release, $slot))) {
                return false;
            }
        }

        return true;
    }

    public static function assetPresent(array $asset): bool
    {
        if (empty($asset['path']) || empty($asset['hash']) || ! Storage::disk('private')->exists($asset['path'])) {
            return false;
        }
        $actual = hash_file('sha256', Storage::disk('private')->path($asset['path']));

        return $actual !== false && hash_equals($asset['hash'], $actual);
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
            if (! self::filesPresent($release)) {
                Log::error('MIDA visual active release has missing files', ['release_id' => $release->id]);

                return null;
            }

            return self::urls($release);
        } catch (\Throwable $e) {
            Log::error('MIDA visual active release could not be resolved', ['exception' => $e]);

            return null;
        }
    }
}
