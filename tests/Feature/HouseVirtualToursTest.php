<?php

namespace Tests\Feature;

use App\Models\HouseImage;
use App\Models\HouseVirtualTour;
use App\Models\HouseVirtualTourScene;
use App\Models\RealEstateProcess;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * Visitas virtuais 360° de um imóvel — LF-1554.
 *
 * CRUD, ordem, publicada/oculta, a página pública só com as publicadas, a
 * lista de domínios dos links externos, o rácio 2:1, as permissões (as das
 * fotografias do anúncio) e a flag.
 */
class HouseVirtualToursTest extends TestCase
{
    use RefreshDatabase;
    use MakesRealEstateProcesses;

    private User $consultant;

    private RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Storage::fake(HouseImage::DISK);
        config(['features.virtual_tours' => true]);

        $this->consultant = $this->userWithRole('Consultant');
        $this->process = $this->makeProcess($this->consultant, ['stage' => 'Marketing do Imóvel']);
        $this->signRgpd($this->process);
        $this->registerContract($this->process);
    }

    private function panorama(string $name = 'sala.jpg', int $width = 1024, int $height = 512): UploadedFile
    {
        return UploadedFile::fake()->image($name, $width, $height);
    }

    private function createTour(array $data = [], ?RealEstateProcess $process = null): HouseVirtualTour
    {
        $process ??= $this->process;

        $this->actingAs($this->consultant)->post(
            route('real-estate.process.store-virtual-tour', ['id' => $process->id]),
            $data + ['name' => 'Rés-do-chão', 'type' => 'panorama']
        )->assertSessionHasNoErrors();

        return HouseVirtualTour::where('house_id', $process->house_id)->latest('id')->firstOrFail();
    }

    private function uploadScenes(HouseVirtualTour $tour, array $files, array $names = [], ?RealEstateProcess $process = null)
    {
        return $this->actingAs($this->consultant)->post(
            route('real-estate.process.upload-virtual-tour-scenes', ['id' => ($process ?? $this->process)->id, 'tourId' => $tour->id]),
            ['panoramas' => $files, 'names' => $names]
        );
    }

    private function publish(HouseVirtualTour $tour, bool $published = true, ?RealEstateProcess $process = null)
    {
        return $this->actingAs($this->consultant)->patch(
            route('real-estate.process.publish-virtual-tour', ['id' => ($process ?? $this->process)->id, 'tourId' => $tour->id]),
            ['is_published' => $published]
        );
    }

    // ------------------------------------------------------------- CRUD

    public function test_a_panorama_tour_is_created_hidden_and_gets_rooms_with_derived_sizes(): void
    {
        $tour = $this->createTour();

        $this->assertSame('panorama', $tour->type);
        $this->assertFalse($tour->is_published);

        $this->uploadScenes($tour, [$this->panorama('sala.jpg', 4400, 2200), $this->panorama('cozinha.jpg')], ['Sala', ''])
            ->assertSessionHasNoErrors();

        $scenes = $tour->scenes()->get();
        $this->assertSame(['Sala', 'Divisão 2'], $scenes->pluck('name')->all());

        $disk = Storage::disk(HouseImage::DISK);
        foreach ($scenes as $scene) {
            $this->assertTrue($disk->exists($scene->viewer_path));
            $this->assertTrue($disk->exists($scene->thumb_path));
        }

        // O visualizador nunca passa dos 4096 px; a miniatura tem 640.
        [$vw, $vh] = getimagesizefromstring($disk->get($scenes[0]->viewer_path));
        $this->assertSame([4096, 2048], [$vw, $vh]);
        [$tw, $th] = getimagesizefromstring($disk->get($scenes[0]->thumb_path));
        $this->assertSame([640, 320], [$tw, $th]);
        // Uma imagem já pequena não é ampliada.
        [$small] = getimagesizefromstring($disk->get($scenes[1]->viewer_path));
        $this->assertSame(1024, $small);
    }

    public function test_tour_and_room_can_be_renamed_and_removed_with_their_files(): void
    {
        $tour = $this->createTour();
        $this->uploadScenes($tour, [$this->panorama(), $this->panorama('quarto.jpg')])->assertSessionHasNoErrors();
        [$first, $second] = $tour->scenes()->get()->all();

        $this->actingAs($this->consultant)->post(
            route('real-estate.process.update-virtual-tour', ['id' => $this->process->id, 'tourId' => $tour->id]),
            ['name' => 'Piso 1']
        )->assertSessionHasNoErrors();
        $this->assertSame('Piso 1', $tour->fresh()->name);

        $this->actingAs($this->consultant)->patch(
            route('real-estate.process.rename-virtual-tour-scene', ['id' => $this->process->id, 'tourId' => $tour->id, 'sceneId' => $first->id]),
            ['name' => 'Suite']
        )->assertSessionHasNoErrors();
        $this->assertSame('Suite', $first->fresh()->name);

        $disk = Storage::disk(HouseImage::DISK);

        $this->actingAs($this->consultant)->delete(
            route('real-estate.process.delete-virtual-tour-scene', ['id' => $this->process->id, 'tourId' => $tour->id, 'sceneId' => $first->id])
        )->assertSessionHasNoErrors();
        $this->assertNull($first->fresh());
        $this->assertFalse($disk->exists($first->viewer_path));
        $this->assertFalse($disk->exists($first->thumb_path));

        $this->actingAs($this->consultant)->delete(
            route('real-estate.process.delete-virtual-tour', ['id' => $this->process->id, 'tourId' => $tour->id])
        )->assertSessionHasNoErrors();
        $this->assertNull($tour->fresh());
        $this->assertSame(0, HouseVirtualTourScene::count());
        $this->assertFalse($disk->exists($second->viewer_path));
    }

    public function test_a_failed_disk_delete_is_reported_and_the_tour_still_goes(): void
    {
        $tour = $this->createTour();
        $this->uploadScenes($tour, [$this->panorama()])->assertSessionHasNoErrors();

        // Um disco que diz «apaguei» sem apagar — o `delete()` devolve false
        // em vez de levantar excepção, e isso não pode passar em silêncio.
        $fake = Storage::disk(HouseImage::DISK);
        $stubborn = \Mockery::mock($fake)->makePartial();
        $stubborn->shouldReceive('delete')->andReturn(false);
        Storage::set(HouseImage::DISK, $stubborn);

        $this->actingAs($this->consultant)->delete(
            route('real-estate.process.delete-virtual-tour', ['id' => $this->process->id, 'tourId' => $tour->id])
        )->assertSessionHas('warning');

        $this->assertNull($tour->fresh());
    }

    public function test_the_cover_image_is_stored_and_can_be_removed(): void
    {
        $tour = $this->createTour(['cover' => UploadedFile::fake()->image('capa.png', 800, 600)]);
        $this->assertNotNull($tour->cover_path);
        $this->assertTrue(Storage::disk(HouseImage::DISK)->exists($tour->cover_path));

        $this->actingAs($this->consultant)->post(
            route('real-estate.process.update-virtual-tour', ['id' => $this->process->id, 'tourId' => $tour->id]),
            ['name' => $tour->name, 'remove_cover' => true]
        )->assertSessionHasNoErrors();

        $this->assertNull($tour->fresh()->cover_path);
        $this->assertFalse(Storage::disk(HouseImage::DISK)->exists($tour->cover_path));
    }

    // ------------------------------------------------------------ ordem

    public function test_tours_follow_the_dragged_order(): void
    {
        $a = $this->createTour(['name' => 'A']);
        $b = $this->createTour(['name' => 'B']);
        $c = $this->createTour(['name' => 'C']);

        $this->assertSame(['A', 'B', 'C'], $this->process->house->virtualTours()->pluck('name')->all());

        $this->actingAs($this->consultant)->patch(
            route('real-estate.process.reorder-virtual-tours', ['id' => $this->process->id]),
            ['ids' => [$c->id, $a->id, $b->id]]
        )->assertSessionHasNoErrors();

        $this->assertSame(['C', 'A', 'B'], $this->process->house->virtualTours()->pluck('name')->all());
    }

    public function test_an_order_with_a_foreign_or_missing_id_is_refused(): void
    {
        $a = $this->createTour(['name' => 'A']);
        $b = $this->createTour(['name' => 'B']);

        $other = $this->makeProcess($this->consultant, ['stage' => 'Marketing do Imóvel']);
        $alien = HouseVirtualTour::create(['house_id' => $other->house_id, 'name' => 'X', 'type' => 'panorama', 'order' => 0]);

        $route = route('real-estate.process.reorder-virtual-tours', ['id' => $this->process->id]);

        $this->actingAs($this->consultant)->patch($route, ['ids' => [$b->id, $alien->id]])->assertSessionHasErrors('ids');
        $this->actingAs($this->consultant)->patch($route, ['ids' => [$b->id]])->assertSessionHasErrors('ids');

        $this->assertSame(['A', 'B'], $this->process->house->virtualTours()->pluck('name')->all());
        $this->assertSame(0, $alien->fresh()->order);
    }

    public function test_rooms_follow_their_own_order(): void
    {
        $tour = $this->createTour();
        $this->uploadScenes($tour, [$this->panorama(), $this->panorama(), $this->panorama()], ['Sala', 'Cozinha', 'Quarto'])
            ->assertSessionHasNoErrors();
        $ids = $tour->scenes()->pluck('id', 'name');

        $this->actingAs($this->consultant)->patch(
            route('real-estate.process.reorder-virtual-tour-scenes', ['id' => $this->process->id, 'tourId' => $tour->id]),
            ['ids' => [$ids['Quarto'], $ids['Sala'], $ids['Cozinha']]]
        )->assertSessionHasNoErrors();

        $this->assertSame(['Quarto', 'Sala', 'Cozinha'], $tour->scenes()->pluck('name')->all());
    }

    // ------------------------------------------------ publicada / oculta

    public function test_a_panorama_without_rooms_cannot_be_published(): void
    {
        $tour = $this->createTour();

        $this->publish($tour)->assertSessionHasErrors('is_published');
        $this->assertFalse($tour->fresh()->is_published);

        $this->uploadScenes($tour, [$this->panorama()])->assertSessionHasNoErrors();
        $this->publish($tour)->assertSessionHasNoErrors();
        $this->assertTrue($tour->fresh()->is_published);
    }

    public function test_hiding_is_never_blocked_by_the_marketing_gate_but_publishing_is(): void
    {
        $locked = $this->makeProcess($this->consultant);
        $tour = HouseVirtualTour::create(['house_id' => $locked->house_id, 'name' => 'Link', 'type' => 'external', 'external_url' => 'https://kuula.co/share/abc', 'is_published' => true, 'order' => 0]);

        $this->publish($tour, false, $locked)->assertSessionHasNoErrors();
        $this->assertFalse($tour->fresh()->is_published);

        $this->publish($tour, true, $locked)->assertSessionHasErrors('marketing');
        $this->assertFalse($tour->fresh()->is_published);

        // E criar também fica fechado.
        $this->actingAs($this->consultant)->post(
            route('real-estate.process.store-virtual-tour', ['id' => $locked->id]),
            ['name' => 'Nova', 'type' => 'panorama']
        )->assertSessionHasErrors('marketing');
    }

    // ------------------------------------------------- página pública

    public function test_the_public_page_shows_only_published_tours_in_order(): void
    {
        $process = $this->makeAdvertisedProcess($this->consultant);

        $hidden = $this->createTour(['name' => 'Oculta'], $process);
        $this->uploadScenes($hidden, [$this->panorama()], [], $process)->assertSessionHasNoErrors();

        $second = $this->createTour(['name' => 'Exterior (Kuula)', 'type' => 'external', 'external_url' => 'https://kuula.co/share/collection/7Xyz'], $process);
        $first = $this->createTour(['name' => 'Interior'], $process);
        $this->uploadScenes($first, [$this->panorama(), $this->panorama()], ['Sala', 'Cozinha'], $process)->assertSessionHasNoErrors();
        $empty = $this->createTour(['name' => 'Sem imagens'], $process);
        $empty->update(['is_published' => true]); // à força: o ecrã recusa-o

        $this->publish($second, true, $process)->assertSessionHasNoErrors();
        $this->publish($first, true, $process)->assertSessionHasNoErrors();

        $this->actingAs($this->consultant)->patch(
            route('real-estate.process.reorder-virtual-tours', ['id' => $process->id]),
            ['ids' => [$first->id, $hidden->id, $empty->id, $second->id]]
        )->assertSessionHasNoErrors();

        auth()->logout();

        $this->get(route('property-details', ['id' => $process->house_id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('property.virtual_tours', 2)
                ->where('property.virtual_tours.0.name', 'Interior')
                ->where('property.virtual_tours.0.type', 'panorama')
                ->where('property.virtual_tours.0.scenes.0.name', 'Sala')
                ->where('property.virtual_tours.0.scenes.1.name', 'Cozinha')
                ->where('property.virtual_tours.1.name', 'Exterior (Kuula)')
                ->where('property.virtual_tours.1.external_url', 'https://kuula.co/share/collection/7Xyz'));
    }

    public function test_the_public_media_route_serves_only_published_tours_of_an_advertised_house(): void
    {
        $process = $this->makeAdvertisedProcess($this->consultant);
        $tour = $this->createTour([], $process);
        $this->uploadScenes($tour, [$this->panorama()], [], $process)->assertSessionHasNoErrors();
        $scene = $tour->scenes()->first();

        auth()->logout();
        $this->get($scene->url('viewer'))->assertNotFound();

        // Quem trabalha o imóvel vê a oculta, para a rever antes de publicar.
        $this->actingAs($this->consultant)->get($scene->url('viewer'))->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        $this->publish($tour, true, $process)->assertSessionHasNoErrors();
        auth()->logout();
        $this->get($scene->url('viewer'))->assertOk();
        $this->get($scene->url('thumb'))->assertOk();

        // O imóvel sai do site: a visita sai com ele.
        $process->forceFill(['stage' => 'Vendido'])->save();
        $this->get($scene->url('viewer'))->assertNotFound();
    }

    // -------------------------------------------- links externos

    public function test_external_links_are_limited_to_the_allowlisted_hosts(): void
    {
        foreach ([
            'https://kuula.co/share/collection/7Xyz',
            'https://my.matterport.com/show/?m=abc123',
            'https://app.cloudpano.com/tours/abc',
        ] as $url) {
            $this->assertTrue(HouseVirtualTour::isAllowedExternalUrl($url), $url);
        }

        foreach ([
            'http://kuula.co/share/abc',             // sem https
            'https://exemplo.com/kuula.co',
            'https://kuula.co.exemplo.com/share',    // subdomínio de outro
            'https://kuula.co@exemplo.com/share',    // userinfo
            'https://evilkuula.co/share',
            'javascript:alert(1)//kuula.co',
            'https://kuula.co:8443/share',
            // Revisão do PR #791: o parse_url lê estes hosts como «….kuula.co»
            // e o browser como «evil.com».
            'https://evil.com\\.kuula.co/x',
            'https://evil.com;.kuula.co/x',
            'https://evil.com%2f.kuula.co/x',
            'https://evil.com%2F.kuula.co/x',
            "https://evil.com\t.kuula.co/x",
            "https://kuula.co/share\nx",
            'https://kuula.co/share x',
            'https://evil.com..kuula.co/x',
        ] as $url) {
            $this->assertFalse(HouseVirtualTour::isAllowedExternalUrl($url), $url);
        }

        // O que se guarda é o URL reconstruído das partes.
        $this->assertSame('https://kuula.co/share/x?a=1#b', HouseVirtualTour::normaliseExternalUrl('HTTPS://Kuula.CO/share/x?a=1#b'));
        $this->assertSame('https://kuula.co/', HouseVirtualTour::normaliseExternalUrl('https://kuula.co'));

        $this->actingAs($this->consultant)->post(
            route('real-estate.process.store-virtual-tour', ['id' => $this->process->id]),
            ['name' => 'Fora', 'type' => 'external', 'external_url' => 'https://exemplo.com/tour']
        )->assertSessionHasErrors('external_url');

        $this->assertSame(0, HouseVirtualTour::count());

        $tour = $this->createTour(['name' => 'Matterport', 'type' => 'external', 'external_url' => 'https://my.matterport.com/show/?m=abc123']);

        $this->actingAs($this->consultant)->post(
            route('real-estate.process.update-virtual-tour', ['id' => $this->process->id, 'tourId' => $tour->id]),
            ['name' => 'Matterport', 'external_url' => 'https://exemplo.com/']
        )->assertSessionHasErrors('external_url');

        $this->assertSame('https://my.matterport.com/show/?m=abc123', $tour->fresh()->external_url);
    }

    public function test_a_stored_link_whose_host_is_no_longer_allowed_never_reaches_the_public_page(): void
    {
        $process = $this->makeAdvertisedProcess($this->consultant);
        HouseVirtualTour::create(['house_id' => $process->house_id, 'name' => 'Antiga', 'type' => 'external', 'external_url' => 'https://exemplo.com/tour', 'is_published' => true, 'order' => 0]);

        $this->get(route('property-details', ['id' => $process->house_id]))
            ->assertInertia(fn ($page) => $page->has('property.virtual_tours', 0));
    }

    public function test_the_3d_type_is_reserved_and_refused(): void
    {
        $this->actingAs($this->consultant)->post(
            route('real-estate.process.store-virtual-tour', ['id' => $this->process->id]),
            ['name' => '3D', 'type' => 'model_3d']
        )->assertSessionHasErrors('type');

        $this->assertSame(0, HouseVirtualTour::count());
    }

    // ------------------------------------------------------- rácio

    public function test_only_2_to_1_jpg_panoramas_are_accepted(): void
    {
        $tour = $this->createTour();

        $this->uploadScenes($tour, [$this->panorama('quadrada.jpg', 1024, 1024)])->assertSessionHasErrors('panoramas.0');
        $this->uploadScenes($tour, [$this->panorama('pequena.jpg', 800, 400)])->assertSessionHasErrors('panoramas.0');
        $this->uploadScenes($tour, [UploadedFile::fake()->image('sala.png', 1024, 512)])->assertSessionHasErrors('panoramas.0');

        // Um lote com uma imagem errada não fica meio carregado.
        $this->uploadScenes($tour, [$this->panorama('boa.jpg'), $this->panorama('má.jpg', 1600, 900)])->assertSessionHasErrors('panoramas.1');
        $this->assertSame(0, $tour->scenes()->count());
        $this->assertSame([], Storage::disk(HouseImage::DISK)->allFiles());

        // 2:1 com o arredondamento das câmaras passa.
        $this->uploadScenes($tour, [$this->panorama('boa.jpg', 2000, 1001)])->assertSessionHasNoErrors();
        $this->assertSame(1, $tour->scenes()->count());
    }

    // ------------------------------------------------- permissões

    public function test_a_role_without_rights_on_the_house_photos_is_refused(): void
    {
        $tour = $this->createTour();

        $create = route('real-estate.process.store-virtual-tour', ['id' => $this->process->id]);
        $delete = route('real-estate.process.delete-virtual-tour', ['id' => $this->process->id, 'tourId' => $tour->id]);

        // A Direção vê o processo mas não mexe — como nas fotografias.
        $director = $this->userWithRole('OperationsDirector');
        $this->actingAs($director)->post($create, ['name' => 'X', 'type' => 'panorama'])->assertForbidden();
        $this->actingAs($director)->delete($delete)->assertForbidden();
        $this->actingAs($director)->post(route('real-estate.process.upload-house-images', ['id' => $this->process->id]), ['images' => [UploadedFile::fake()->image('a.jpg')]])->assertForbidden();

        // Um consultor de fora nem vê o processo.
        $stranger = $this->userWithRole('Consultant');
        $this->actingAs($stranger)->post($create, ['name' => 'X', 'type' => 'panorama'])->assertNotFound();
        $this->actingAs($stranger)->delete($delete)->assertNotFound();

        $this->assertSame(1, HouseVirtualTour::count());
    }

    public function test_a_tour_of_another_house_cannot_be_touched_through_this_process(): void
    {
        $other = $this->makeProcess($this->consultant, ['stage' => 'Marketing do Imóvel']);
        $alien = HouseVirtualTour::create(['house_id' => $other->house_id, 'name' => 'Alheia', 'type' => 'panorama', 'order' => 0]);

        $this->actingAs($this->consultant)->delete(
            route('real-estate.process.delete-virtual-tour', ['id' => $this->process->id, 'tourId' => $alien->id])
        )->assertNotFound();

        $this->assertNotNull($alien->fresh());
    }

    // ------------------------------------------------------- flag

    public function test_with_the_flag_off_the_feature_is_absent(): void
    {
        $process = $this->makeAdvertisedProcess($this->consultant);
        $tour = $this->createTour([], $process);
        $this->uploadScenes($tour, [$this->panorama()], [], $process)->assertSessionHasNoErrors();
        $this->publish($tour, true, $process)->assertSessionHasNoErrors();
        $scene = $tour->scenes()->first();

        config(['features.virtual_tours' => false]);

        $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->assertInertia(fn ($page) => $page->where('process.marketing.virtual_tours', null));

        $this->actingAs($this->consultant)->post(
            route('real-estate.process.store-virtual-tour', ['id' => $process->id]),
            ['name' => 'X', 'type' => 'panorama']
        )->assertNotFound();

        auth()->logout();
        $this->get(route('property-details', ['id' => $process->house_id]))
            ->assertInertia(fn ($page) => $page->has('property.virtual_tours', 0));
        $this->get($scene->url('viewer'))->assertNotFound();
    }

    public function test_userinfo_is_refused_by_its_own_check(): void
    {
        // O host é mesmo kuula.co: só a verificação do userinfo o recusa.
        $this->assertSame('kuula.co', parse_url('https://user@kuula.co/share', PHP_URL_HOST));
        $this->assertFalse(HouseVirtualTour::isAllowedExternalUrl('https://user@kuula.co/share'));
        $this->assertFalse(HouseVirtualTour::isAllowedExternalUrl('https://user:pw@kuula.co/share'));
        // E a forma do achado da revisão, cujo host já é outro.
        $this->assertFalse(HouseVirtualTour::isAllowedExternalUrl('https://kuula.co@evil.com/share'));
    }

    // -------------------------------------- descompressão limitada (MED-1)

    /** Um PNG válido no cabeçalho, com dimensões enormes e quase sem bytes. */
    private function hugePng(int $width, int $height): UploadedFile
    {
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $bytes = "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
            . $chunk('IDAT', gzcompress(str_repeat("\0", 1024)))
            . $chunk('IEND', '');

        return UploadedFile::fake()->createWithContent('capa.png', $bytes);
    }

    public function test_a_cover_with_huge_dimensions_is_refused_before_decoding(): void
    {
        $limit = ini_get('memory_limit');

        // Espião: conta as vezes que se chega a descomprimir uma capa. «Antes
        // de descomprimir» quer dizer zero, não «falhou ao descomprimir».
        $spy = new class extends \App\Services\HouseVirtualTourImages {
            public int $decodes = 0;

            public function storeCover(HouseVirtualTour $tour, UploadedFile $file): string
            {
                $this->decodes++;

                return parent::storeCover($tour, $file);
            }
        };
        $this->app->instance(\App\Services\HouseVirtualTourImages::class, $spy);

        $this->actingAs($this->consultant)->post(
            route('real-estate.process.store-virtual-tour', ['id' => $this->process->id]),
            ['name' => 'Capa enorme', 'type' => 'panorama', 'cover' => $this->hugePng(20000, 20000)]
        )->assertSessionHasErrors(['cover' => 'A capa tem 20000×20000 px: o máximo são 40 megapíxeis.']);
        $this->assertSame(0, $spy->decodes);

        $this->assertSame(0, HouseVirtualTour::count());
        $this->assertSame([], Storage::disk(HouseImage::DISK)->allFiles());
        $this->assertSame($limit, ini_get('memory_limit'));

        // E também a substituir a capa de uma visita que já existe.
        $tour = $this->createTour();
        $this->actingAs($this->consultant)->post(
            route('real-estate.process.update-virtual-tour', ['id' => $this->process->id, 'tourId' => $tour->id]),
            ['name' => $tour->name, 'cover' => $this->hugePng(9000, 9000)]
        )->assertSessionHasErrors(['cover' => 'A capa tem 9000×9000 px: o máximo são 40 megapíxeis.']);
        $this->assertNull($tour->fresh()->cover_path);
        $this->assertSame(0, $spy->decodes);
    }

    public function test_storing_a_panorama_never_raises_the_php_memory_limit(): void
    {
        $tour = $this->createTour();
        $original = ini_get('memory_limit');
        // Um limite apertado mas real: o GD da primeira versão subia-o (pedia
        // ~120MB para esta imagem); o Imagick não usa a memória do PHP.
        $tight = (string) (memory_get_usage(true) + 96 * 1024 * 1024);
        ini_set('memory_limit', $tight);

        try {
            $this->uploadScenes($tour, [$this->panorama('sala.jpg', 2048, 1024)])->assertSessionHasNoErrors();
            $this->assertSame($tight, ini_get('memory_limit'));
        } finally {
            ini_set('memory_limit', $original);
        }

        $this->assertSame(1, $tour->scenes()->count());
    }

    public function test_exif_and_comments_are_stripped_from_the_stored_images(): void
    {
        $file = $this->panorama();
        $jpeg = file_get_contents($file->getRealPath());
        $tiff = "II*\0" . pack('V', 8) . pack('v', 0) . pack('V', 0);
        $app1 = "Exif\0\0" . $tiff . 'LF1554-GPS-MARK';
        $com = 'LF1554-SECRET-COMMENT';
        $tagged = "\xFF\xD8"
            . "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1
            . "\xFF\xFE" . pack('n', strlen($com) + 2) . $com
            . substr($jpeg, 2);

        $this->uploadScenes($this->createTour(), [UploadedFile::fake()->createWithContent('sala.jpg', $tagged)])->assertSessionHasNoErrors();

        $scene = HouseVirtualTourScene::sole();
        foreach ([$scene->viewer_path, $scene->thumb_path] as $path) {
            $bytes = Storage::disk(HouseImage::DISK)->get($path);
            $this->assertStringNotContainsString('Exif', $bytes);
            $this->assertStringNotContainsString('LF1554-GPS-MARK', $bytes);
            $this->assertStringNotContainsString('LF1554-SECRET', $bytes);
        }
    }

    public function test_a_corrupt_body_rolls_back_the_whole_batch_with_a_422(): void
    {
        // Cabeçalho e SOF de um JPG 2:1 verdadeiro (passa o getimagesize),
        // seguidos de lixo: só se descobre ao descomprimir.
        $base = $this->panorama('base.jpg');
        $jpeg = file_get_contents($base->getRealPath());
        $sof = strpos($jpeg, "\xFF\xC0");
        $this->assertNotFalse($sof);
        $length = unpack('n', substr($jpeg, $sof + 2, 2))[1];
        $broken = substr($jpeg, 0, $sof + 2 + $length) . str_repeat("\xA5\x5A", 4096);
        $this->assertSame([1024, 512], array_slice(getimagesizefromstring($broken), 0, 2));

        $tour = $this->createTour();
        $this->uploadScenes($tour, [$this->panorama('boa.jpg'), UploadedFile::fake()->createWithContent('partida.jpg', $broken)])
            ->assertSessionHasErrors('panoramas.1');

        $this->assertSame(0, $tour->scenes()->count());
        $this->assertSame([], Storage::disk(HouseImage::DISK)->allFiles());
    }

    // ------------------------------------- quem vê uma visita oculta

    public function test_a_hidden_tour_image_is_shown_to_housing_roles_and_the_house_agent_only(): void
    {
        $tour = $this->createTour();
        $this->uploadScenes($tour, [$this->panorama()])->assertSessionHasNoErrors();
        $url = $tour->scenes()->first()->url('thumb');

        $this->assertFalse($this->process->house->fresh()->isPubliclyAdvertised());

        // HouseMediaAccess::HOUSING_ROLES — sem processo nenhum dele.
        $this->actingAs($this->userWithRole('MarketingDirector'))->get($url)->assertOk();

        // O agente da casa na Gestão de Imóveis (agent_id), também sem processo.
        $agent = $this->userWithRole('RealEstateAgent');
        $this->process->house->update(['agent_id' => $agent->id]);
        $this->actingAs($agent)->get($url)->assertOk();

        // Um outro agente e um consultor com sessão, mas de fora: 404.
        $this->actingAs($this->userWithRole('RealEstateAgent'))->get($url)->assertNotFound();
        $this->actingAs($this->userWithRole('Consultant'))->get($url)->assertNotFound();
    }

    // ----------------------------------------------- seeder do DEV

    public function test_the_demo_seeder_builds_an_advertised_house_with_published_tours_and_is_idempotent(): void
    {
        $sample = $this->panorama();
        $jpeg = file_get_contents($sample->getRealPath());
        \Illuminate\Support\Facades\Http::fake(['dl.polyhaven.org/*' => fn () => \Illuminate\Support\Facades\Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg'])]);

        $this->seed(\Database\Seeders\VirtualToursDemoSeeder::class);
        $this->seed(\Database\Seeders\VirtualToursDemoSeeder::class);

        $house = \App\Models\House::where('title', \Database\Seeders\VirtualToursDemoSeeder::TITLE)->sole();
        $this->assertTrue($house->isPubliclyAdvertised());
        $this->assertSame(['Interior', 'Entrada e pátio'], $house->virtualTours()->pluck('name')->all());
        $this->assertSame(5, HouseVirtualTourScene::count());
        // Os ficheiros da primeira corrida foram apagados com as visitas antigas.
        $this->assertCount(10, Storage::disk(HouseImage::DISK)->allFiles());

        \Illuminate\Support\Facades\Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://dl.polyhaven.org/file/ph-assets/HDRIs/extra/Tonemapped%20JPG/lebombo.jpg'));

        $this->get(route('property-details', ['id' => $house->id]))
            ->assertInertia(fn ($page) => $page
                ->has('property.virtual_tours', 2)
                ->has('property.virtual_tours.0.scenes', 3));
    }

    public function test_the_demo_seeder_refuses_production(): void
    {
        $this->app['env'] = 'production';

        try {
            // Directo, sem `db:seed` (que em produção pede confirmação).
            app(\Database\Seeders\VirtualToursDemoSeeder::class)->run(app(\App\Services\HouseVirtualTourImages::class));
            $this->fail('O seeder correu em produção.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('recusado', $e->getMessage());
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame(0, HouseVirtualTour::count());
    }

    public function test_the_marketing_card_lists_the_tours_with_hidden_ones(): void
    {
        $tour = $this->createTour(['name' => 'Piso 0']);

        $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn ($page) => $page
                ->has('process.marketing.virtual_tours', 1)
                ->where('process.marketing.virtual_tours.0.id', $tour->id)
                ->where('process.marketing.virtual_tours.0.is_published', false)
                ->where('process.marketing.virtual_tours.0.has_content', false));
    }
}
