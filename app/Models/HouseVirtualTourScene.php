<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uma divisão de uma visita 360° (LF-1554): uma imagem equirretangular.
 *
 * Guardam-se só os tamanhos derivados, re-codificados pelo GD
 * (HouseVirtualTourImages): `viewer` (até 4096×2048, o que qualquer telemóvel
 * consegue pôr numa textura WebGL) e `thumb` (640×320). O original não fica:
 * pode ter 40MB, e traz o EXIF da câmara (incluindo a localização GPS), que a
 * re-codificação deixa para trás.
 */
class HouseVirtualTourScene extends Model
{
    public const VARIANTS = ['viewer', 'thumb'];

    protected $fillable = [
        'house_virtual_tour_id', 'name', 'viewer_path', 'thumb_path', 'disk',
        'width', 'height', 'order',
    ];

    protected $casts = [
        'width' => 'integer',
        'height' => 'integer',
        'order' => 'integer',
    ];

    public function tour(): BelongsTo
    {
        return $this->belongsTo(HouseVirtualTour::class, 'house_virtual_tour_id');
    }

    public function pathFor(string $variant): ?string
    {
        return match ($variant) {
            'viewer' => $this->viewer_path,
            'thumb' => $this->thumb_path,
            default => null,
        };
    }

    public function url(string $variant = 'viewer'): string
    {
        return route('house-virtual-tours.scene', ['id' => $this->id, 'variant' => $variant]);
    }

    /** @return array<int, string> caminhos que não foi possível apagar */
    public function deleteWithFiles(): array
    {
        $left = [];

        foreach ([$this->viewer_path, $this->thumb_path] as $path) {
            if ($path && ! HouseVirtualTour::deleteFile($this->disk, $path)) {
                $left[] = $path;
            }
        }

        $this->delete();

        return $left;
    }
}
