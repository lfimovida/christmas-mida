<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Tira os metadados (EXIF com GPS, XMP, IPTC, comentários) de uma fotografia,
 * no próprio ficheiro, sem mudar o formato.
 *
 * As fotografias dos imóveis são servidas a qualquer visitante do site
 * (HouseImageController). Uma fotografia tirada com o telemóvel traz no EXIF a
 * posição GPS ao metro: é a morada, que o site deixou de mostrar.
 *
 * Antes de tirar o EXIF aplica-se a orientação que ele dava (senão uma foto
 * tirada ao alto aparecia deitada) e guarda-se o perfil de cor ICC, que não é
 * dado pessoal e sem ele as cores mudam.
 */
final class ImageMetadataStripper
{
    private const FORMATS = ['JPEG', 'JPG', 'PNG', 'WEBP'];

    /**
     * True quando o ficheiro fica sem metadados: reescrito agora, ou já
     * estava limpo (e então não se toca, nem um byte). False quando não se
     * conseguiu ler, escrever ou o formato não é suportado.
     */
    public static function strip(string $path): bool
    {
        if (! extension_loaded('imagick') || ! is_file($path)) {
            return false;
        }

        try {
            $image = new \Imagick($path);
        } catch (\ImagickException $e) {
            Log::warning('ImageMetadataStripper: não foi possível ler a imagem.', ['path' => basename($path)]);

            return false;
        }

        try {
            $format = strtoupper((string) $image->getImageFormat());
            if (! in_array($format, self::FORMATS, true) || $image->getNumberImages() !== 1) {
                return false;
            }

            // Já limpa: não se reescreve. Cada reencode de um JPEG ou de um
            // WEBP com perdas perde qualidade, por isso o backfill só é
            // idempotente se um ficheiro sem metadados ficar byte a byte igual.
            if (! self::hasMetadata($image)) {
                return true;
            }

            // A qualidade do original (sem isto o Imagick usaria a sua).
            $quality = (int) $image->getImageCompressionQuality();

            self::applyOrientation($image);

            $profiles = $image->getImageProfiles('icc', true);
            $image->stripImage();
            if (isset($profiles['icc'])) {
                $image->profileImage('icc', $profiles['icc']);
            }
            if ($quality > 0) {
                $image->setImageCompressionQuality($quality);
            }

            $bytes = $image->getImageBlob();
        } catch (\ImagickException $e) {
            Log::warning('ImageMetadataStripper: não foi possível limpar a imagem.', ['path' => basename($path)]);

            return false;
        } finally {
            $image->clear();
        }

        if ($bytes === '') {
            return false;
        }

        // Escrever para um ficheiro ao lado e trocar: um erro a meio nunca
        // deixa a fotografia cortada.
        $tmp = $path . '.strip';
        if (@file_put_contents($tmp, $bytes) === false) {
            return false;
        }
        // O ficheiro novo nasce do utilizador que corre isto (root num
        // `docker exec`): repõe-se o dono, o grupo e as permissões do original,
        // senão o Apache (www-data) deixa de conseguir ler a fotografia.
        $mode = @fileperms($path);
        $owner = @fileowner($path);
        $group = @filegroup($path);
        if (! @rename($tmp, $path)) {
            @unlink($tmp);

            return false;
        }
        if ($mode !== false) {
            @chmod($path, $mode & 0777);
        }
        if ($owner !== false && $owner !== @fileowner($path)) {
            @chown($path, $owner);
        }
        if ($group !== false && $group !== @filegroup($path)) {
            @chgrp($path, $group);
        }

        return true;
    }

    /**
     * Há alguma coisa a tirar? Perfis EXIF/XMP/IPTC/8BIM (o ICC fica), um
     * comentário, ou uma orientação EXIF por aplicar.
     */
    private static function hasMetadata(\Imagick $image): bool
    {
        foreach (array_keys($image->getImageProfiles('*', false)) as $name) {
            if (strtolower((string) $name) !== 'icc') {
                return true;
            }
        }
        if ($image->getImageProperties('comment', false) !== []) {
            return true;
        }
        $orientation = $image->getImageOrientation();

        return $orientation !== \Imagick::ORIENTATION_UNDEFINED && $orientation !== \Imagick::ORIENTATION_TOPLEFT;
    }

    private static function applyOrientation(\Imagick $image): void
    {
        switch ($image->getImageOrientation()) {
            case \Imagick::ORIENTATION_TOPRIGHT:
                $image->flopImage();
                break;
            case \Imagick::ORIENTATION_BOTTOMRIGHT:
                $image->rotateImage('#000', 180);
                break;
            case \Imagick::ORIENTATION_BOTTOMLEFT:
                $image->flipImage();
                break;
            case \Imagick::ORIENTATION_LEFTTOP:
                $image->transposeImage();
                break;
            case \Imagick::ORIENTATION_RIGHTTOP:
                $image->rotateImage('#000', 90);
                break;
            case \Imagick::ORIENTATION_RIGHTBOTTOM:
                $image->transverseImage();
                break;
            case \Imagick::ORIENTATION_LEFTBOTTOM:
                $image->rotateImage('#000', -90);
                break;
            default:
                return;
        }
        $image->setImageOrientation(\Imagick::ORIENTATION_TOPLEFT);
    }
}
