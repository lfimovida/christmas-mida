<?php

namespace App\Console\Commands;

use App\Models\HouseImage;
use App\Support\ImageMetadataStripper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Tira o EXIF (GPS) das fotografias de imóveis já guardadas. As novas já
 * entram limpas (HouseImage::storeFor); este comando trata das que vieram
 * antes. Idempotente: uma fotografia já sem metadados não é reescrita (fica
 * byte a byte igual), por isso correr outra vez não reencoda nem perde
 * qualidade.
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

        // Linhas sem stored_path (só o image_path herdado): não há ficheiro
        // nosso a limpar aqui; fica uma linha no log por cada uma.
        HouseImage::query()->whereNull('stored_path')->orderBy('id')->select(['id', 'house_id'])
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    Log::info('house-images:strip-metadata: fotografia sem stored_path, ignorada.', ['house_image_id' => $row->id, 'house_id' => $row->house_id]);
                }
            });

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
            : "Fotografias sem metadados (limpas agora ou já limpas): {$stripped} de {$found} (sem ficheiro: {$missing}).");

        return self::SUCCESS;
    }
}
