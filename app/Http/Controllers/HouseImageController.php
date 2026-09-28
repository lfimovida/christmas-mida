<?php

namespace App\Http\Controllers;

use App\Models\House;
use App\Models\HouseImage;
use App\Models\RealEstateProcess;
use Illuminate\Support\Facades\Auth;

/**
 * Serve uma fotografia de imóvel — LF-1421.
 *
 * As fotografias deixaram o disco público (ver HouseImage). Passam por aqui, e
 * a autorização é **a regra de negócio da LF-100243**, não uma flag nova:
 *
 *   uma fotografia é pública exactamente enquanto o imóvel estiver anunciado.
 *
 * Quem decide isso é `House::isPubliclyAdvertised()` — a MESMA função que
 * decide se o imóvel aparece em /imobiliario. Uma função só: o site e as
 * fotografias não podem discordar.
 *
 * Fora disso, a fotografia é privada: só a vê quem gere imóveis ou quem tem
 * acesso ao processo daquele imóvel. E a recusa é **404**, não 403 — um 403
 * confirmaria a existência da fotografia a quem está a adivinhar ids.
 */
class HouseImageController extends Controller
{
    /**
     * Papéis que gerem o parque de imóveis todo (HousingManagementAccess menos
     * o RealEstateAgent, que nessa área só trata dos imóveis dele — aqui chega
     * pelo `agent_id` ou pelo processo, como qualquer consultor).
     */
    private const HOUSING_ROLES = [
        'RealEstateManager', 'CEO', 'SuperAdmin',
        'AdministrativeCoordinator', 'MarketingDirector', 'OperationsDirector',
    ];

    public function show($id)
    {
        $image = HouseImage::with('house')->find($id);

        if (! $image || ! $image->house) {
            abort(404);
        }

        if (! $this->mayView($image->house)) {
            abort(404);
        }

        $path = $image->absolutePath();

        if (! $path) {
            abort(404, 'Fotografia não encontrada.');
        }

        $response = response()->file($path, [
            'Content-Type' => $this->mimeFor($path),
            // Nunca deixar o browser adivinhar o tipo: as fotografias entram
            // por upload e um ficheiro mal tipado servido na nossa origem é a
            // LF-1422 outra vez.
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
        ]);

        // Um imóvel pode sair do site a qualquer momento (vendido, reservado,
        // cancelado). Uma cache PARTILHADA manteria a fotografia a servir
        // depois disso a quem já não tem direito a vê-la, que é precisamente o
        // que esta fatia fecha — por isso a cache é só do browser de quem a
        // pediu, e curta.
        //
        // Posto DEPOIS e com `replace`: passar 'Cache-Control' no array de
        // cabeçalhos do `response()->file()` deixa o Symfony recalcular o valor
        // e o que saía era `public, max-age=300`. Medido com curl, não assumido.
        $response->headers->set('Cache-Control', 'private, max-age=300', true);

        return $response;
    }

    /**
     * Anunciado → toda a gente. Não anunciado → só quem gere imóveis ou tem o
     * processo.
     */
    private function mayView(House $house): bool
    {
        if ($house->isPubliclyAdvertised()) {
            return true;
        }

        $user = Auth::user();

        if (! $user) {
            return false;
        }

        if ($user->hasAnyRole(self::HOUSING_ROLES)) {
            return true;
        }

        // O agente a quem o imóvel está atribuído na Gestão de Imóveis.
        if ((int) $house->agent_id === (int) $user->id) {
            return true;
        }

        return RealEstateProcess::query()
            ->visibleTo($user)
            ->where('house_id', $house->id)
            ->exists();
    }

    /** Tipo por extensão — o ficheiro foi validado por `mimes` ao entrar. */
    private function mimeFor(string $path): string
    {
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            default => 'image/jpeg',
        };
    }
}
