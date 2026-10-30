<?php

namespace App\Services\MarketingStudio;

/**
 * LF-1558 — o acabamento de cada imagem do Estúdio: o recorte para a proporção
 * do formato e a marca «Gerado por IA» DENTRO do ficheiro.
 *
 * O modelo só desenha 1024x1024, 1024x1536 e 1536x1024. Uma story (9:16) e um
 * flyer A4 (1:1,414) saem de um 1024x1536 cortado ao centro, para o ficheiro
 * descarregado já ter a proporção certa.
 *
 * A marca vai em blocos tEXt do PNG (Description, Comment, Software, Source):
 * qualquer leitor de metadados a mostra, e o nome do ficheiro diz o mesmo.
 */
final class StudioPng
{
    public const AI_MARK = 'Gerado por IA';

    public static function finish(string $bytes, float $ratio, string $model): string
    {
        $bytes = self::crop($bytes, $ratio);

        return self::withText($bytes, [
            'Description' => self::AI_MARK.' - Estudio de Marketing L&F',
            'Comment' => self::AI_MARK,
            'Software' => 'L&F Estudio de Marketing',
            'Source' => $model !== '' ? $model : 'IA',
        ]);
    }

    /** Corte ao centro para a proporção largura/altura pedida; sem GD fica como veio. */
    public static function crop(string $bytes, float $ratio): string
    {
        if (! function_exists('imagecreatefromstring')) {
            return $bytes;
        }

        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return $bytes;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $targetWidth = $width;
        $targetHeight = $height;

        if (abs($width / $height - $ratio) > 0.01) {
            if ($width / $height > $ratio) {
                $targetWidth = (int) round($height * $ratio);
            } else {
                $targetHeight = (int) round($width / $ratio);
            }
        }

        if ($targetWidth !== $width || $targetHeight !== $height) {
            $cropped = imagecrop($image, [
                'x' => intdiv($width - $targetWidth, 2),
                'y' => intdiv($height - $targetHeight, 2),
                'width' => $targetWidth,
                'height' => $targetHeight,
            ]);
            if ($cropped !== false) {
                imagedestroy($image);
                $image = $cropped;
            }
        }

        imagesavealpha($image, true);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        imagedestroy($image);

        return $png !== '' ? $png : $bytes;
    }

    /**
     * Acrescenta blocos tEXt logo a seguir ao IHDR. Um ficheiro que não seja PNG
     * fica como está (o nome do ficheiro continua a levar a marca).
     *
     * @param  array<string, string>  $texts  palavra-chave => texto (Latin-1)
     */
    public static function withText(string $bytes, array $texts): string
    {
        if (! str_starts_with($bytes, "\x89PNG\r\n\x1a\n") || substr($bytes, 12, 4) !== 'IHDR') {
            return $bytes;
        }

        $ihdrEnd = 8 + 4 + 4 + unpack('N', substr($bytes, 8, 4))[1] + 4;
        $chunks = '';
        foreach ($texts as $keyword => $text) {
            $data = $keyword."\0".$text;
            $chunks .= pack('N', strlen($data)).'tEXt'.$data.pack('N', crc32('tEXt'.$data));
        }

        return substr($bytes, 0, $ihdrEnd).$chunks.substr($bytes, $ihdrEnd);
    }

    /**
     * Os blocos tEXt de um PNG (para os testes e para quem queira confirmar).
     *
     * @return array<string, string>
     */
    public static function readText(string $bytes): array
    {
        $texts = [];
        $offset = 8;
        while ($offset + 8 <= strlen($bytes)) {
            $length = unpack('N', substr($bytes, $offset, 4))[1];
            $type = substr($bytes, $offset + 4, 4);
            if ($type === 'tEXt') {
                [$keyword, $text] = array_pad(explode("\0", substr($bytes, $offset + 8, $length), 2), 2, '');
                $texts[$keyword] = $text;
            }
            if ($type === 'IEND') {
                break;
            }
            $offset += 12 + $length;
        }

        return $texts;
    }
}
