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
 * Tudo é re-codificado antes de ser guardado. Duas razões: o visualizador
 * precisa de um tamanho que o telemóvel aguente (uma textura WebGL de 4096 px
 * é o mínimo garantido; 72 MP de uma Insta360 X5 não cabem), e a
 * re-codificação larga o EXIF (`stripImage`) — uma fotografia 360° tirada com
 * o telemóvel traz a localização GPS da casa, e esta imagem é pública.
 *
 * **Imagick, não GD (revisão do PR #791).** O GD descomprime a imagem inteira
 * para a memória do PHP: um PNG de 48 KB com 20 000×20 000 px pedia 1,5G e
 * rebentava o pedido com um 500. Aqui:
 *  - as dimensões lêem-se do cabeçalho (`getimagesize`, sem descomprimir) e o
 *    que passa dos limites é recusado ANTES de descomprimir;
 *  - um JPG é descomprimido já reduzido pelo libjpeg (`jpeg:size`): um
 *    panorama de 12 000 px entra a 6 000 px, nunca a 72 MP;
 *  - o ImageMagick tem limites próprios de memória (MEMORY), de memória
 *    mapeada (MAP) e de área (AREA): sem o MAP, uma capa de 40 MP RGBA chegava
 *    aos ~570 MB de RSS (a cache de píxeis passava para mmap); com ele, ~335 MB.
 *    O que passar dos três falha a leitura (422), não cresce sem tecto;
 *  - o `memory_limit` do PHP não é tocado.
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

    /** A capa é uma fotografia: até ~40 MP (uma 8K tem 33 MP). */
    public const COVER_MAX_PIXELS = 40_000_000;

    /** Tolerância do rácio: 2:1 com 1% de folga (as câmaras arredondam). */
    public const RATIO_TOLERANCE = 0.02;

    public const VIEWER_WIDTH = 4096;

    public const THUMB_WIDTH = 640;

    public const COVER_WIDTH = 1600;

    /** Limites do ImageMagick por processo. */
    public const IMAGICK_MEMORY_BYTES = 256 * 1024 * 1024;

    public const IMAGICK_MAP_BYTES = 256 * 1024 * 1024;

    public const IMAGICK_AREA_PIXELS = 80_000_000;

    /**
     * A frase do erro, ou null quando a imagem é um panorama equirretangular
     * que o visualizador consegue mostrar. Só lê o cabeçalho.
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

    /** A frase do erro da capa, ou null. Só lê o cabeçalho. */
    public function coverProblem(UploadedFile $file): ?string
    {
        $info = @getimagesize($file->getRealPath());

        if (! $info || ! in_array($info[2] ?? null, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return 'A capa tem de ser uma imagem (JPG, PNG ou WEBP).';
        }

        if ($info[0] <= 0 || $info[1] <= 0 || $info[0] * $info[1] > self::COVER_MAX_PIXELS) {
            return "A capa tem {$info[0]}×{$info[1]} px: o máximo são 40 megapíxeis.";
        }

        return null;
    }

    /**
     * Guarda uma divisão já validada por panoramaProblem().
     *
     * @throws \RuntimeException quando a imagem não se deixa descomprimir
     */
    public function storeScene(HouseVirtualTour $tour, UploadedFile $file, string $name, int $order): HouseVirtualTourScene
    {
        [$width, $height] = getimagesize($file->getRealPath());

        $targetWidth = min($width, self::VIEWER_WIDTH);
        $image = $this->read($file->getRealPath(), $targetWidth, (int) round($targetWidth / 2));

        $dir = $this->dirFor($tour);
        $base = Str::random(24);
        $written = [];

        try {
            $viewer = $this->write($image, $targetWidth, "{$dir}/{$base}-viewer.jpg", 85);
            $written[] = $viewer;
            $thumb = $this->write($image, self::THUMB_WIDTH, "{$dir}/{$base}-thumb.jpg", 78);
            $written[] = $thumb;
        } catch (\Throwable $e) {
            foreach ($written as $path) {
                HouseVirtualTour::deleteFile(HouseImage::DISK, $path);
            }
            throw $e;
        } finally {
            $image->clear();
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

    /** Re-codifica a capa (JPG/PNG/WEBP, validada por coverProblem) para JPG. */
    public function storeCover(HouseVirtualTour $tour, UploadedFile $file): string
    {
        [$width] = getimagesize($file->getRealPath());
        $targetWidth = min($width, self::COVER_WIDTH);

        $image = $this->read($file->getRealPath(), $targetWidth, $targetWidth);

        try {
            return $this->write($image, $targetWidth, $this->dirFor($tour) . '/' . Str::random(24) . '-cover.jpg', 82);
        } finally {
            $image->clear();
        }
    }

    private function dirFor(HouseVirtualTour $tour): string
    {
        return 'houses/' . $tour->house_id . '/visitas/' . $tour->id;
    }

    /**
     * Descomprime com os limites postos. `jpeg:size` é só uma sugestão ao
     * libjpeg (reduz por 1/2, 1/4 ou 1/8 ao descomprimir, nunca abaixo do
     * pedido); nos outros formatos é ignorada, e aí valem os limites de
     * dimensão já verificados no cabeçalho.
     */
    private function read(string $path, int $hintWidth, int $hintHeight): \Imagick
    {
        if (! extension_loaded('imagick')) {
            throw new \RuntimeException('Falta a extensão Imagick para tratar as imagens das visitas virtuais.');
        }

        \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_MEMORY, self::IMAGICK_MEMORY_BYTES);
        \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_MAP, self::IMAGICK_MAP_BYTES);
        \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_AREA, self::IMAGICK_AREA_PIXELS);

        try {
            $image = new \Imagick();
            $image->setOption('jpeg:size', max(1, $hintWidth) . 'x' . max(1, $hintHeight));
            $image->readImage($path);
            $image->setIteratorIndex(0);
        } catch (\ImagickException $e) {
            throw new \RuntimeException('Não foi possível ler a imagem.', 0, $e);
        }

        // Transparência (PNG/WEBP) sobre branco: o JPG não a tem.
        if ($image->getImageAlphaChannel()) {
            $image->setImageBackgroundColor('white');
            $image->setImageAlphaChannel(\Imagick::ALPHACHANNEL_REMOVE);
        }

        $image->transformImageColorspace(\Imagick::COLORSPACE_SRGB);

        return $image;
    }

    private function write(\Imagick $source, int $targetWidth, string $path, int $quality): string
    {
        $image = clone $source;

        try {
            if ($image->getImageWidth() !== $targetWidth) {
                $image->resizeImage($targetWidth, 0, \Imagick::FILTER_LANCZOS, 1);
            }

            // EXIF (GPS), XMP, ICC e comentários fora.
            $image->stripImage();
            $image->setImageFormat('jpeg');
            $image->setImageCompression(\Imagick::COMPRESSION_JPEG);
            $image->setImageCompressionQuality($quality);
            $image->setInterlaceScheme(\Imagick::INTERLACE_JPEG);
            $bytes = $image->getImagesBlob();
        } catch (\ImagickException $e) {
            throw new \RuntimeException('Não foi possível gerar a imagem da visita.', 0, $e);
        } finally {
            $image->clear();
        }

        if ($bytes === '') {
            throw new \RuntimeException('Não foi possível gerar a imagem da visita.');
        }

        $disk = Storage::disk(HouseImage::DISK);

        if (! $disk->put($path, $bytes)) {
            throw new \RuntimeException('Não foi possível guardar a imagem da visita.');
        }

        @chmod($disk->path($path), 0600);

        return $path;
    }
}
