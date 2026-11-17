<?php

namespace Database\Seeders;

use App\Models\House;
use App\Models\HouseImage;
use App\Models\HouseVirtualTour;
use App\Services\HouseVirtualTourImages;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Casa de exemplo com visitas virtuais 360° para mostrar ao cliente no DEV —
 * LF-1554. Seeder MANUAL: não está no DatabaseSeeder e corre-se à mão:
 *
 *   php artisan db:seed --class="Database\Seeders\VirtualToursDemoSeeder"
 *
 * (com REAL_ESTATE_VIRTUAL_TOURS_ENABLED=true, senão a casa aparece sem
 * visitas.)
 *
 * ## As imagens
 *
 * Panoramas equirretangulares da **Poly Haven**, licença **CC0** (domínio
 * público, sem atribuição obrigatória: https://polyhaven.com/license). A versão
 * «Tonemapped JPG» de cada HDRI, 8192×4096, descarregada QUANDO O SEEDER CORRE
 * (nada de binários no repositório) e passada pelo mesmo
 * HouseVirtualTourImages que os uploads do ecrã usam — por isso valida o rácio
 * e gera os mesmos tamanhos derivados.
 *
 * ## Regras
 *
 * - Recusa correr em produção: o mesmo triplo teste do QaAccountsSeeder
 *   (`environment('production')`, allowlist de APP_ENV, host do APP_URL).
 * - Idempotente: a casa é encontrada pelo título; correr outra vez apaga as
 *   visitas dela (com os ficheiros) e cria-as de novo. Nenhuma outra linha é
 *   tocada.
 * - A casa não tem processo de imobiliário: está anunciada pelo `is_active`
 *   (a regra das casas da Gestão de Imóveis), sem inventar proprietário, RGPD
 *   nem contrato numa base que é um dump de produção.
 */
class VirtualToursDemoSeeder extends Seeder
{
    public const TITLE = 'Casa de exemplo — visitas virtuais 360° (LF-1554)';

    private const ALLOWED_ENVIRONMENTS = ['local', 'dev', 'development', 'testing', 'staging'];

    private const PRODUCTION_HOSTS = ['lfimovida.pt', 'www.lfimovida.pt'];

    private const SOURCE = 'https://dl.polyhaven.org/file/ph-assets/HDRIs/extra/Tonemapped%20JPG/';

    /**
     * Visitas => divisões. `slug` é o da Poly Haven; a página de cada uma é
     * https://polyhaven.com/a/{slug} (autor e licença CC0 lá indicados).
     */
    private const TOURS = [
        [
            'name' => 'Interior',
            'scenes' => [
                ['slug' => 'lebombo', 'name' => 'Sala de estar'],        // Greg Zaal, CC0
                ['slug' => 'hotel_room', 'name' => 'Quarto'],            // Greg Zaal, CC0
                ['slug' => 'fireplace', 'name' => 'Sala da lareira'],    // Greg Zaal, CC0
            ],
        ],
        [
            'name' => 'Entrada e pátio',
            'scenes' => [
                ['slug' => 'entrance_hall', 'name' => 'Hall de entrada'], // Sergej Majboroda, CC0
                ['slug' => 'courtyard', 'name' => 'Pátio'],               // Greg Zaal, CC0
            ],
        ],
    ];

    public function run(HouseVirtualTourImages $images): void
    {
        $this->assertSafeEnvironment();

        $house = House::firstOrNew(['title' => self::TITLE]);
        $house->fill([
            'listing_type' => 'buy',
            'location' => 'Vila Real (exemplo)',
            'city' => 'Vila Real',
            'district' => 'Vila Real',
            'property_type' => 'Moradia T3',
            'price' => 0,
            'bedrooms' => 3,
            'bathrooms' => 2,
            'area' => 0,
            'description' => "Casa de exemplo para demonstrar as visitas virtuais 360°.\n\nAs imagens são panoramas de domínio público (Poly Haven, CC0) e não correspondem a nenhum imóvel real.",
            'is_active' => true,
            'status' => 'approved',
        ]);
        $house->save();

        foreach ($house->virtualTours()->get() as $old) {
            $left = $old->deleteWithFiles();
            if ($left) {
                $this->command?->warn('Ficheiros que ficaram por apagar: ' . implode(', ', $left));
            }
        }

        $tmp = storage_path('app/tmp-virtual-tours-demo');
        if (! is_dir($tmp) && ! mkdir($tmp, 0700, true) && ! is_dir($tmp)) {
            throw new RuntimeException("Não foi possível criar {$tmp}.");
        }

        try {
            foreach (self::TOURS as $position => $spec) {
                $tour = HouseVirtualTour::create([
                    'house_id' => $house->id,
                    'name' => $spec['name'],
                    'type' => HouseVirtualTour::TYPE_PANORAMA,
                    'disk' => HouseImage::DISK,
                    'is_published' => true,
                    'order' => $position,
                ]);

                foreach ($spec['scenes'] as $order => $scene) {
                    $file = $this->download($scene['slug'], $tmp);

                    if ($problem = $images->panoramaProblem($file)) {
                        throw new RuntimeException("{$scene['slug']}: {$problem}");
                    }

                    $images->storeScene($tour, $file, $scene['name'], $order);
                    @unlink($file->getRealPath());
                    $this->command?->info("  {$spec['name']} / {$scene['name']} ({$scene['slug']})");
                }
            }
        } finally {
            foreach (glob($tmp . '/*') ?: [] as $leftover) {
                @unlink($leftover);
            }
            @rmdir($tmp);
        }

        $this->command?->info('Casa de exemplo #' . $house->id . ': ' . route('property-details', ['id' => $house->id]));
    }

    private function download(string $slug, string $dir): UploadedFile
    {
        $path = $dir . '/' . $slug . '.jpg';
        // Cada panorama tem 2–7MB: cabe em memória, e assim não há ficheiro
        // meio escrito se a ligação cair a meio.
        $response = Http::timeout(180)->retry(2, 2000, throw: false)->get(self::SOURCE . $slug . '.jpg');
        $body = $response->successful() ? $response->body() : '';

        if ($body === '' || file_put_contents($path, $body) !== strlen($body)) {
            throw new RuntimeException("Não foi possível descarregar o panorama {$slug} (HTTP {$response->status()}).");
        }

        return new UploadedFile($path, $slug . '.jpg', 'image/jpeg', null, true);
    }

    private function assertSafeEnvironment(): void
    {
        $env = app()->environment();

        if (app()->environment('production')) {
            throw new RuntimeException('VirtualToursDemoSeeder: recusado — APP_ENV=production.');
        }

        if (! in_array($env, self::ALLOWED_ENVIRONMENTS, true)) {
            throw new RuntimeException("VirtualToursDemoSeeder: recusado — APP_ENV='{$env}'.");
        }

        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        if ($host !== null && in_array(strtolower($host), self::PRODUCTION_HOSTS, true)) {
            throw new RuntimeException("VirtualToursDemoSeeder: recusado — APP_URL aponta para produção ({$host}).");
        }
    }
}
