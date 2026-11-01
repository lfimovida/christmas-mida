<?php

namespace Tests\Feature;

use App\Models\HouseImage;
use App\Models\RealEstateFlyer;
use App\Models\RealEstateOfferLink;
use App\Models\RealEstateProcess;
use App\Models\RealEstateSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * Morada só por dentro: o site público, a página da proposta do comprador e o
 * flyer impresso mostram a localidade, nunca a rua.
 *
 * `houses.location` é a «Morada» do processo imobiliário (Create.jsx,
 * Detail.jsx): rua e número de porta do proprietário. O site mostrava-a como
 * localização, o mapa punha um ponto nas coordenadas exatas e o flyer nascia
 * com ela.
 *
 * Cada negativa anda com o seu controlo positivo: a localidade continua a
 * sair, para que um payload vazio não passe por «sem morada».
 */
class PublicAddressTownOnlyTest extends TestCase
{
    use RefreshDatabase, MakesRealEstateProcesses;

    private const STREET = 'Rua das Flores 12';

    private RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Storage::fake('private');
        Storage::fake('public');

        $this->process = $this->makeAdvertisedProcess($this->userWithRole('RealEstateAgent'));
        $this->process->house->update(['latitude' => 41.2987654, 'longitude' => -7.7512345]);
    }

    private function assertTownOnly(mixed $payload, string $where): void
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString(self::STREET, $encoded, "$where leva a rua");
        $this->assertStringContainsString('Vila Real', $encoded, "$where perdeu a localidade");
    }

    public function test_the_public_listing_shows_the_town_not_the_street(): void
    {
        $houses = $this->get('/imobiliario')->assertOk()->viewData('page')['props']['houses'];
        $house = collect($houses)->firstWhere('id', $this->process->house->id);

        $this->assertNotNull($house, 'o imóvel anunciado está na lista');
        $this->assertTownOnly($house, 'a lista');
        $this->assertStringStartsWith('Vila Real', $house['location']);
    }

    public function test_the_public_detail_has_no_street_and_no_exact_coordinates(): void
    {
        $props = $this->get('/imobiliario/'.$this->process->house->id)->assertOk()->viewData('page')['props'];

        $this->assertTownOnly($props['property'], 'o detalhe');
        $this->assertArrayNotHasKey('coordinates', $props['property']);
        $encoded = json_encode($props['property']);
        $this->assertStringNotContainsString('41.2987654', $encoded);
        $this->assertStringNotContainsString('-7.7512345', $encoded);

        $json = $this->getJson('/imobiliario/'.$this->process->house->id)->assertOk()->json('property');
        $this->assertTownOnly($json, 'o detalhe em JSON');
        $this->assertArrayNotHasKey('coordinates', $json);
    }

    public function test_search_and_favourites_have_no_street(): void
    {
        // getSettings() procura o id 1 (o `id` não é fillable, por isso numa base
        // de testes o firstOrCreate pode gravar outro id): grava-se o 1 à mão.
        RealEstateSetting::query()->delete();
        RealEstateSetting::forceCreate(['id' => 1, 'is_simplified_mode' => false, 'hero_text' => 'Teste']);

        $search = $this->getJson('/imobiliario/search?city=Vila')->assertOk()->json();
        $this->assertTownOnly($search, 'a pesquisa');

        $favourites = $this->getJson('/favoritos?ids='.$this->process->house->id)->assertOk()->json('houses');
        $this->assertCount(1, $favourites);
        $this->assertTownOnly($favourites, 'os favoritos');
    }

    public function test_the_buyer_offer_page_shows_the_town_not_the_street(): void
    {
        $link = RealEstateOfferLink::create([
            'real_estate_process_id' => $this->process->id,
            'created_by' => $this->process->assignee->id,
        ]);

        $property = $this->get(route('public.real-estate-offer.show', ['token' => $link->token]))
            ->assertOk()->viewData('page')['props']['property'];

        $this->assertTownOnly($property, 'a página da proposta');
        $this->assertSame('Vila Real', $property['city']);
        $this->assertArrayNotHasKey('label', $property);
    }

    public function test_a_new_flyer_is_born_with_the_town_not_the_street(): void
    {
        $fields = RealEstateFlyer::defaultFields($this->process, $this->process->house);

        $this->assertStringNotContainsString(self::STREET, $fields['location_label']);
        $this->assertStringStartsWith('Vila Real', $fields['location_label']);
    }

    /** O consultor continua a ver a morada completa: só o que sai para fora muda. */
    public function test_the_process_still_keeps_the_full_address(): void
    {
        $this->assertStringContainsString(self::STREET, (string) $this->process->house->fresh()->location);
    }

    // ------------------------------------------------ revisão do #843

    /** A «Freguesia / Zona» é texto livre (bairro, urbanização): não sai. */
    public function test_the_parish_or_zone_free_text_does_not_reach_the_public_site(): void
    {
        $this->process->house->update(['district' => 'Urbanização Quinta Secreta']);

        $props = $this->get('/imobiliario/'.$this->process->house->id)->assertOk()->viewData('page')['props'];
        $encoded = json_encode([$props['property']['location'], RealEstateFlyer::defaultFields($this->process->fresh(), $this->process->house->fresh())['location_label']], JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('Quinta Secreta', $encoded);
        $this->assertSame('Vila Real', $props['property']['location']);
    }

    /** O processo grava «Código-postal: NNNN-NNN»; o site mostra só os 4 primeiros. */
    public function test_the_public_detail_shows_only_the_first_four_digits_of_the_postal_code(): void
    {
        $this->process->house->update(['location_description' => 'Código-postal: 5000-123']);

        $property = $this->get('/imobiliario/'.$this->process->house->id)->assertOk()->viewData('page')['props']['property'];

        $this->assertStringNotContainsString('5000-123', json_encode($property));
        $this->assertSame('Código-postal: 5000', $property['location_description']);
        $this->assertSame('Código-postal: 5000-123', $this->process->house->fresh()->location_description, 'o processo guarda o CP7');
    }

    /** Uma JPEG com a secção EXIF de GPS que um telemóvel escreve. */
    private function jpegWithGps(): string
    {
        $img = imagecreatetruecolor(40, 30);
        imagefill($img, 0, 0, imagecolorallocate($img, 200, 120, 40));
        ob_start();
        imagejpeg($img);
        $jpeg = ob_get_clean();

        // TIFF little-endian: IFD0 com o apontador GPSInfo; IFD GPS com a versão e «N».
        $tiff = "II\x2A\x00".pack('V', 8)
            .pack('v', 1).pack('vvV', 0x8825, 4, 1).pack('V', 26).pack('V', 0)
            .pack('v', 2)
            .pack('vvV', 0x0000, 1, 4)."\x02\x02\x00\x00"
            .pack('vvV', 0x0001, 2, 2)."N\x00\x00\x00"
            .pack('V', 0);
        $app1 = "Exif\x00\x00".$tiff;
        $segment = "\xFF\xE1".pack('n', strlen($app1) + 2).$app1;

        $path = sys_get_temp_dir().'/lf-gps-'.uniqid().'.jpg';
        file_put_contents($path, substr($jpeg, 0, 2).$segment.substr($jpeg, 2));

        return $path;
    }

    private function hasGps(string $path): bool
    {
        $exif = @exif_read_data($path, 'GPS', true);

        return is_array($exif) && ! empty($exif['GPS']);
    }

    public function test_an_uploaded_photo_loses_its_gps_before_anyone_can_download_it(): void
    {
        if (! extension_loaded('imagick')) {
            $this->markTestSkipped('Imagick não está instalado.');
        }
        $source = $this->jpegWithGps();
        $this->assertTrue($this->hasGps($source), 'controlo: o ficheiro de teste traz GPS');

        $image = HouseImage::storeFor($this->process->house, new UploadedFile($source, 'casa.jpg', 'image/jpeg', null, true), 0);

        $this->assertFalse($this->hasGps($image->absolutePath()), 'a fotografia guardada ainda traz GPS');
        $this->assertNotFalse(@getimagesize($image->absolutePath()), 'a fotografia continua a ser uma imagem');
        @unlink($source);
    }

    public function test_the_backfill_strips_photos_stored_before_the_fix(): void
    {
        if (! extension_loaded('imagick')) {
            $this->markTestSkipped('Imagick não está instalado.');
        }
        $source = $this->jpegWithGps();
        $path = 'houses/'.$this->process->house->id.'/antiga.jpg';
        Storage::disk(HouseImage::DISK)->put($path, file_get_contents($source));
        $old = HouseImage::create(['house_id' => $this->process->house->id, 'stored_path' => $path, 'disk' => HouseImage::DISK, 'order' => 5]);
        $this->assertTrue($this->hasGps($old->absolutePath()), 'controlo: a fotografia antiga traz GPS');

        Artisan::call('house-images:strip-metadata', ['--dry-run' => true]);
        $this->assertTrue($this->hasGps($old->absolutePath()), '--dry-run não reescreve');

        Artisan::call('house-images:strip-metadata');
        $this->assertFalse($this->hasGps($old->absolutePath()));
        @unlink($source);
    }

    public function test_saved_flyers_with_the_street_are_rewritten_to_the_town(): void
    {
        $withStreet = RealEstateFlyer::create([
            'real_estate_process_id' => $this->process->id,
            'template' => 'classico',
            'source_snapshot' => [],
            'fields' => ['location_label' => 'Rua das Flores 12, Parada de Cunhos, Vila Real', 'headline' => 'Moradia'],
        ]);
        $handWritten = RealEstateFlyer::create([
            'real_estate_process_id' => $this->process->id,
            'template' => 'classico',
            'source_snapshot' => [],
            'fields' => ['location_label' => 'Centro de Vila Real', 'headline' => 'Moradia'],
        ]);

        (require base_path('database/migrations/2026_11_01_200000_flyers_location_label_town_only.php'))->up();

        $this->assertSame('Vila Real', $withStreet->fresh()->fields['location_label']);
        $this->assertSame('Moradia', $withStreet->fresh()->fields['headline'], 'os outros campos ficam');
        $this->assertSame('Centro de Vila Real', $handWritten->fresh()->fields['location_label'], 'sem a rua, fica como o consultor escreveu');
    }

    /** O código postal escrito à mão, de qualquer maneira, também fica nos 4 algarismos. */
    public function test_a_postal_code_typed_any_way_is_cut_to_four_digits(): void
    {
        foreach (['5000123', '5000 123', "5000\u{2013}123", '5000 - 123'] as $typed) {
            $this->process->house->update(['location_description' => 'Código-postal: '.$typed]);
            $this->assertSame('Código-postal: 5000', $this->process->house->fresh()->publicLocationDescription(), $typed);
        }
        // Um telemóvel (9 algarismos) não é um código postal.
        $this->process->house->update(['location_description' => 'Ligue 912345678']);
        $this->assertSame('Ligue 912345678', $this->process->house->fresh()->publicLocationDescription());
    }

    /** Correr o comando como root não pode deixar a fotografia ilegível para o Apache. */
    public function test_stripping_keeps_the_file_owner_group_and_mode(): void
    {
        if (! extension_loaded('imagick') || ! function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            $this->markTestSkipped('Só como root com Imagick se prova que o dono é reposto.');
        }
        $path = $this->jpegWithGps();
        chown($path, 65534);
        chgrp($path, 65534);
        chmod($path, 0640);

        $this->assertTrue(\App\Support\ImageMetadataStripper::strip($path));

        clearstatcache();
        $this->assertSame(65534, fileowner($path));
        $this->assertSame(65534, filegroup($path));
        $this->assertSame(0640, fileperms($path) & 0777);
        $this->assertFalse($this->hasGps($path));
        @unlink($path);
    }

    /** Correr o backfill outra vez não reencoda: um WEBP com perdas ou um JPEG perderia qualidade a cada volta. */
    public function test_stripping_twice_leaves_the_bytes_identical(): void
    {
        if (! extension_loaded('imagick') || ! function_exists('imagewebp')) {
            $this->markTestSkipped('Imagick e GD com WEBP são precisos.');
        }

        $img = imagecreatetruecolor(64, 48);
        for ($x = 0; $x < 64; $x++) {
            imageline($img, $x, 0, $x, 47, imagecolorallocate($img, ($x * 4) % 256, 90, 255 - ($x * 4) % 256));
        }
        $webp = sys_get_temp_dir().'/lf-strip-'.uniqid().'.webp';
        imagewebp($img, $webp, 60);

        $jpeg = $this->jpegWithGps();

        foreach (['webp' => $webp, 'jpeg' => $jpeg] as $kind => $path) {
            $this->assertTrue(\App\Support\ImageMetadataStripper::strip($path), "$kind: 1.ª volta");
            clearstatcache();
            $first = sha1_file($path);
            $this->assertTrue(\App\Support\ImageMetadataStripper::strip($path), "$kind: 2.ª volta");
            clearstatcache();
            $this->assertSame($first, sha1_file($path), "$kind: a 2.ª volta reescreveu o ficheiro");
            @unlink($path);
        }
    }
}
