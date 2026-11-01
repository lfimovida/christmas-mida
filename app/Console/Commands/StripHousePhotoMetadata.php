<?php

namespace App\Console\Commands;

use App\Models\HouseImage;
use App\Support\ImageMetadataStripper;
use Illuminate\Console\Command;

/**
 * Tira o EXIF (GPS) das fotografias de imóveis já guardadas. As novas já
 * entram limpas (HouseImage::storeFor); este comando trata das que vieram
 * antes. Idempotente: correr duas vezes não muda nada.
 */
class StripHousePhotoMetadata extends Command
{
    protected $signature = 'house-images:strip-metadata {--dry-run : só conta, não reescreve}';

    protected $description = 'Tira os metadados (EXIF/GPS) das fotografias de imóveis já guardadas';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $found = 0;
        $stripped = 0;
        $missing = 0;

        HouseImage::query()->whereNotNull('stored_path')->orderBy('id')->chunkById(200, function ($images) use ($dryRun, &$found, &$stripped, &$missing) {
            foreach ($images as $image) {
                $path = $image->absolutePath();
                if (! $path) {
                    $missing++;
                    continue;
                }
                $found++;
                if (! $dryRun && ImageMetadataStripper::strip($path)) {
                    $stripped++;
                }
            }
        });

        $this->info($dryRun
            ? "Fotografias encontradas: {$found} (sem ficheiro: {$missing}). Nada reescrito (--dry-run)."
            : "Fotografias reescritas sem metadados: {$stripped} de {$found} (sem ficheiro: {$missing}).");

        return self::SUCCESS;
    }
}
