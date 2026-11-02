<?php

namespace App\Http\Controllers;

use App\Models\HouseVirtualTour;
use App\Models\HouseVirtualTourScene;
use App\Support\Features;
use App\Support\HouseMediaAccess;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

/**
 * Serve as imagens das visitas virtuais — LF-1554.
 *
 * A mesma regra das fotografias (HouseImageController, LF-1421), com uma
 * condição a mais: ao público só sai uma visita PUBLICADA de um imóvel
 * anunciado. Uma visita oculta só a vê quem trabalha o imóvel por dentro
 * (HouseMediaAccess::isStaffViewer), para a poder rever antes de a publicar.
 * A recusa é 404, como nas fotografias.
 */
class HouseVirtualTourMediaController extends Controller
{
    public function scene($id, string $variant)
    {
        abort_unless(Features::virtualTours(), 404);
        abort_unless(in_array($variant, HouseVirtualTourScene::VARIANTS, true), 404);

        $scene = HouseVirtualTourScene::with('tour.house')->find($id);
        $tour = $scene?->tour;

        abort_unless($tour && $tour->house && $this->mayView($tour), 404);

        return $this->serve($scene->disk, $scene->pathFor($variant));
    }

    public function cover($id)
    {
        abort_unless(Features::virtualTours(), 404);

        $tour = HouseVirtualTour::with('house')->find($id);

        abort_unless($tour && $tour->house && $tour->cover_path && $this->mayView($tour), 404);

        return $this->serve($tour->disk, $tour->cover_path);
    }

    private function mayView(HouseVirtualTour $tour): bool
    {
        if ($tour->is_published && $tour->house->isPubliclyAdvertised()) {
            return true;
        }

        return HouseMediaAccess::isStaffViewer($tour->house, Auth::user());
    }

    private function serve(?string $disk, ?string $path)
    {
        $storage = Storage::disk($disk ?: 'private');

        abort_unless($path && $storage->exists($path), 404);

        // Tudo o que aqui está foi re-codificado para JPG pelo GD.
        $response = response()->file($storage->path($path), [
            'Content-Type' => 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
        ]);

        // Como nas fotografias: uma visita sai do ar quando o imóvel sai ou
        // quando é ocultada; uma cache partilhada continuaria a servi-la.
        $response->headers->set('Cache-Control', 'private, max-age=300', true);

        return $response;
    }
}
