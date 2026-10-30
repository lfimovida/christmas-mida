<?php

namespace App\Services;

use App\Models\HouseImage;
use App\Models\HouseVirtualTour;
use App\Models\HouseVirtualTourScene;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Imagens das visitas virtuais (LF-1554): validar o panorama, gerar os
 * tamanhos do visualizador e a capa.
 *
 * Tudo é re-codificado pelo GD antes de ser guardado. Duas razões: o
 * visualizador precisa de um tamanho que o telemóvel aguente (uma textura
 * WebGL de 4096 px é o mínimo garantido; 72 MP de uma Insta360 X5 não cabem),
 * e a re-codificação larga o EXIF — uma fotografia 360° tirada com o
 * telemóvel traz a localização GPS da casa, e esta imagem é pública.
 */
class HouseVirtualTourImages
{
    /** Uma divisão: JPG até 40MB. */
    public const SCENE_MAX_KB = 40960;

    /** A capa: o mesmo que as fotografias do anúncio. */
    public const COVER_MAX_KB = 16384;

    public const MIN_WIDTH = 1024;

    /** 12 000 px de largura = 72 MP em 2:1, a maior câmara 360° de consumo. */
    public const MAX_WIDTH = 12000;

    /** Tolerância do rácio: 2:1 com 1% de folga (as câmaras arredondam). */
    public const RATIO_TOLERANCE = 0.02;

    public const VIEWER_WIDTH = 4096;

    public const THUMB_WIDTH = 640;

    public const COVER_WIDTH = 1600;

    /**
     * A frase do erro, ou null quando a imagem é um panorama equirretangular
     * que o visualizador consegue mostrar.
     */
    public function panoramaProblem(UploadedFile $file): ?string
    {
        $info = @getimagesize($file->getRealPath());

        if (! $info || ($info[2] ?? null) !== IMAGETYPE_JPEG) {
            return 'A imagem 360° tem de ser um ficheiro JPG.';
        }

        [$width, $height] = $info;

        if ($height <= 0 || abs($width / $height - 2) > self::RATIO_TOLERANCE) {
            return "A imagem tem {$width}×{$height} px: uma imagem 360° equirretangular tem o dobro da largura em relação à altura (rácio 2:1).";
        }

        if ($width < self::MIN_WIDTH) {
            return 'A imagem 360° tem de ter pelo menos ' . self::MIN_WIDTH . ' px de largura.';
        }

        if ($width > self::MAX_WIDTH) {
            return 'A imagem 360° não pode ter mais de ' . self::MAX_WIDTH . ' px de largura.';
        }

        return null;
    }

    /** Guarda uma divisão já validada por panoramaProblem(). */
    public function storeScene(HouseVirtualTour $tour, UploadedFile $file, string $name, int $order): HouseVirtualTourScene
    {
        [$width, $height] = getimagesize($file->getRealPath());

        $this->ensureMemoryFor($width, $height);

        $source = @imagecreatefromjpeg($file->getRealPath());

        if (! $source) {
            throw new \RuntimeException('Não foi possível ler a imagem 360°.');
        }

        $dir = $this->dirFor($tour);
        $base = Str::random(24);
        $written = [];

        try {
            $viewer = $this->writeResized($source, $width, $height, min($width, self::VIEWER_WIDTH), "{$dir}/{$base}-viewer.jpg", 85);
            $written[] = $viewer;
            $thumb = $this->writeResized($source, $width, $height, self::THUMB_WIDTH, "{$dir}/{$base}-thumb.jpg", 78);
            $written[] = $thumb;
        } catch (\Throwable $e) {
            foreach ($written as $path) {
                HouseVirtualTour::deleteFile(HouseImage::DISK, $path);
            }
            throw $e;
        } finally {
            imagedestroy($source);
        }

        return HouseVirtualTourScene::create([
            'house_virtual_tour_id' => $tour->id,
            'name' => $name,
            'viewer_path' => $viewer,
            'thumb_path' => $thumb,
            'disk' => HouseImage::DISK,
            'width' => $width,
            'height' => $height,
            'order' => $order,
        ]);
    }

    /** Re-codifica a capa (JPG/PNG/WEBP) para JPG e devolve o caminho. */
    public function storeCover(HouseVirtualTour $tour, UploadedFile $file): string
    {
        $info = @getimagesize($file->getRealPath());

        if (! $info) {
            throw new \RuntimeException('Não foi possível ler a imagem de capa.');
        }

        [$width, $height, $type] = $info;
        $this->ensureMemoryFor($width, $height);

        $source = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($file->getRealPath()),
            IMAGETYPE_PNG => @imagecreatefrompng($file->getRealPath()),
            IMAGETYPE_WEBP => @imagecreatefromwebp($file->getRealPath()),
            default => false,
        };

        if (! $source) {
            throw new \RuntimeException('Não foi possível ler a imagem de capa.');
        }

        try {
            return $this->writeResized($source, $width, $height, min($width, self::COVER_WIDTH), $this->dirFor($tour) . '/' . Str::random(24) . '-cover.jpg', 82);
        } finally {
            imagedestroy($source);
        }
    }

    private function dirFor(HouseVirtualTour $tour): string
    {
        return 'houses/' . $tour->house_id . '/visitas/' . $tour->id;
    }

    /** @param \GdImage $source */
    private function writeResized($source, int $width, int $height, int $targetWidth, string $path, int $quality): string
    {
        $targetHeight = max(1, (int) round($height * $targetWidth / $width));
        $target = imagecreatetruecolor($targetWidth, $targetHeight);

        // Fundo branco para PNG/WEBP com transparência (o JPG não a tem).
        imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
        imageinterlace($target, true);

        ob_start();
        $ok = imagejpeg($target, null, $quality);
        $bytes = ob_get_clean();
        imagedestroy($target);

        if (! $ok || $bytes === false || $bytes === '') {
            throw new \RuntimeException('Não foi possível gerar a imagem da visita.');
        }

        $disk = Storage::disk(HouseImage::DISK);

        if (! $disk->put($path, $bytes)) {
            throw new \RuntimeException('Não foi possível guardar a imagem da visita.');
        }

        @chmod($disk->path($path), 0600);

        return $path;
    }

    /**
     * O GD descomprime a imagem inteira: 12 000×6 000 são ~290MB só para a
     * origem, e o `memory_limit` do contentor é 512M. Sobe o limite deste
     * pedido o que for preciso (até 1,5G) em vez de morrer a meio com um 500.
     */
    private function ensureMemoryFor(int $width, int $height): void
    {
        $needed = (int) ($width * $height * 5.2) + self::VIEWER_WIDTH * (self::VIEWER_WIDTH / 2) * 5 + 64 * 1024 * 1024;
        $limit = $this->bytes((string) ini_get('memory_limit'));

        if ($limit < 0) {
            return;
        }

        $wanted = memory_get_usage(true) + $needed;

        if ($wanted > $limit) {
            @ini_set('memory_limit', (string) min($wanted, 1536 * 1024 * 1024));
        }
    }

    private function bytes(string $value): int
    {
        $value = trim($value);

        if ($value === '' || $value === '-1') {
            return -1;
        }

        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
