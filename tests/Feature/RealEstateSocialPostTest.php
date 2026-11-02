<?php

namespace Tests\Feature;

use App\Models\HouseImage;
use App\Models\RealEstateFlyer;
use App\Models\RealEstateProcess;
use App\Models\RealEstateSocialPost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * Publicações para redes sociais — LF-100460 (parte 1).
 *
 * O módulo Imobiliário só fazia flyers. Uma publicação nasce preenchida a
 * partir do imóvel (imagem no tamanho da rede + legenda), com o consultor a
 * editar por cima; segue as regras dos flyers (permissão do marketing, porta
 * do RGPD/contrato, fotografia deste imóvel, comparação com os dados).
 */
class RealEstateSocialPostTest extends TestCase
{
    use RefreshDatabase, MakesRealEstateProcesses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Storage::fake('private');
    }

    private function openProcess(): RealEstateProcess
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant);
        $this->signRgpd($process);
        $this->registerContract($process);

        return $process->fresh();
    }

    private function createPost(RealEstateProcess $process, string $format = 'square'): RealEstateSocialPost
    {
        $this->actingAs($process->assignee)
            ->post(route('real-estate.process.store-social-post', ['id' => $process->id]), ['format' => $format])
            ->assertSessionHasNoErrors();

        return $process->socialPosts()->latest('id')->firstOrFail();
    }

    private function payload(RealEstateProcess $process): array
    {
        return $this->actingAs($process->assignee)
            ->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props'];
    }

    public function test_a_new_post_is_born_filled_from_the_property_image_text_and_caption(): void
    {
        $process = $this->openProcess();
        $process->forceFill(['marketing_listing_text' => 'Moradia com vista sobre o vale.'])->save();
        $photo = HouseImage::storeFor($process->house, UploadedFile::fake()->image('a.jpg'), 0);

        $post = $this->createPost($process->fresh(), 'portrait');

        $this->assertSame('portrait', $post->format);
        $this->assertSame($photo->id, $post->hero_house_image_id);
        $this->assertSame('Vende-se', $post->fields['kicker']);
        $this->assertSame('240.000 €', $post->fields['price_label']);
        $this->assertStringContainsString('Vila Real', $post->fields['location_label']);
        // A legenda: o texto do anúncio, o preço, a localização, o contacto e hashtags dos dados.
        $this->assertStringContainsString('Moradia com vista sobre o vale.', $post->caption);
        $this->assertStringContainsString('Preço: 240.000 €', $post->caption);
        $this->assertStringContainsString('Vila Real', $post->caption);
        $this->assertStringContainsString('Contacte ' . $process->assignee->name, $post->caption);
        $this->assertStringContainsString('#VilaReal', $post->caption);
        $this->assertStringContainsString('#venda', $post->caption);
        // A mesma fotografia dos dados que os flyers usam.
        $this->assertSame(RealEstateFlyer::snapshotOf($process->house), $post->source_snapshot);
    }

    public function test_the_prefill_never_carries_the_street_or_the_door_number(): void
    {
        // No processo, houses.location é a «Morada» (rua e porta). A publicação
        // é pública: leva só a localidade e o distrito.
        $process = $this->openProcess();
        $process->house->update(['location' => 'Rua das Flores 12, 3.º Esq.', 'city' => 'Vila Real', 'district' => 'Vila Real']);

        $post = $this->createPost($process->fresh());

        $this->assertSame('Vila Real', $post->fields['location_label']);
        foreach (array_merge(array_values($post->fields), [$post->caption]) as $text) {
            $this->assertStringNotContainsString('Rua das Flores', (string) $text);
            $this->assertStringNotContainsString('12', (string) $text);
        }
        $this->assertStringContainsString('Vila Real', $post->caption);
    }

    public function test_a_rent_post_says_arrenda_se_and_a_property_without_price_never_says_zero(): void
    {
        $process = $this->openProcess();
        $process->house->update(['listing_type' => 'rent', 'price' => 0]);

        $post = $this->createPost($process->fresh());

        $this->assertSame('Arrenda-se', $post->fields['kicker']);
        $this->assertSame('Sob consulta', $post->fields['price_label']);
        $this->assertStringNotContainsString('0 €', $post->caption);
        $this->assertStringContainsString('#arrendamento', $post->caption);
    }

    public function test_four_formats_with_the_networks_sizes_and_no_other(): void
    {
        $process = $this->openProcess();

        $this->assertSame(['square' => [1080, 1080], 'portrait' => [1080, 1350], 'story' => [1080, 1920], 'landscape' => [1200, 630]], RealEstateSocialPost::FORMATS);
        $this->actingAs($process->assignee)
            ->post(route('real-estate.process.store-social-post', ['id' => $process->id]), ['format' => 'tiktok'])
            ->assertSessionHasErrors('format');

        $this->createPost($process, 'story');
        $post = $this->payload($process)['process']['social_posts'][0];
        $this->assertSame(1080, $post['width']);
        $this->assertSame(1920, $post['height']);
        $this->assertSame('Story / Reels 9:16', $post['format_label']);
    }

    public function test_the_consultant_edits_image_text_caption_and_format(): void
    {
        $process = $this->openProcess();
        $post = $this->createPost($process);
        $second = HouseImage::storeFor($process->house, UploadedFile::fake()->image('b.jpg'), 1);

        $this->actingAs($process->assignee)
            ->patch(route('real-estate.process.update-social-post', ['id' => $process->id, 'postId' => $post->id]), [
                'format' => 'landscape',
                'hero_house_image_id' => $second->id,
                'kicker' => 'Novidade',
                'headline' => 'T3 com jardim',
                'price_label' => '239.000 €',
                'location_label' => 'Vila Real',
                'cta' => 'Ligue já',
                'caption' => 'Legenda nova 🏡 #casa',
            ])
            ->assertSessionHasNoErrors();

        $post->refresh();
        $this->assertSame('landscape', $post->format);
        $this->assertSame($second->id, $post->hero_house_image_id);
        $this->assertSame('T3 com jardim', $post->fields['headline']);
        $this->assertSame('Legenda nova 🏡 #casa', $post->caption);
        $this->assertSame($process->assignee->id, $post->updated_by);
    }

    public function test_limits_a_foreign_photo_and_a_caption_longer_than_instagram_takes_are_refused(): void
    {
        $process = $this->openProcess();
        $post = $this->createPost($process);
        $alien = HouseImage::storeFor($this->makeHouse(), UploadedFile::fake()->image('x.jpg'), 0);
        $url = route('real-estate.process.update-social-post', ['id' => $process->id, 'postId' => $post->id]);

        $this->actingAs($process->assignee)->patch($url, ['format' => 'square', 'hero_house_image_id' => $alien->id])
            ->assertSessionHasErrors('hero_house_image_id');
        $this->actingAs($process->assignee)->patch($url, ['format' => 'square', 'caption' => str_repeat('a', RealEstateSocialPost::CAPTION_MAX + 1)])
            ->assertSessionHasErrors('caption');
        $this->actingAs($process->assignee)->patch($url, ['format' => 'square', 'headline' => str_repeat('a', RealEstateSocialPost::FIELD_MAX['headline'] + 1)])
            ->assertSessionHasErrors('headline');
        // Exatamente no limite passa (carateres, não bytes).
        $this->actingAs($process->assignee)->patch($url, ['format' => 'square', 'caption' => str_repeat('é', RealEstateSocialPost::CAPTION_MAX)])
            ->assertSessionHasNoErrors();
    }

    public function test_a_long_listing_text_never_makes_the_new_caption_too_long(): void
    {
        $process = $this->openProcess();
        $process->forceFill(['marketing_listing_text' => str_repeat('Texto longo do anúncio. ', 300)])->save();

        $post = $this->createPost($process->fresh());

        $this->assertLessThanOrEqual(RealEstateSocialPost::CAPTION_MAX, mb_strlen($post->caption));
        $this->assertStringContainsString('Contacte ', $post->caption, 'o contacto não é cortado pelo texto');
    }

    public function test_a_price_change_shows_up_and_saving_resets_the_comparison(): void
    {
        $process = $this->openProcess();
        $post = $this->createPost($process);
        $this->assertSame([], $this->payload($process)['process']['social_posts'][0]['changes']);

        $process->house->update(['price' => 219000]);
        $changes = $this->payload($process)['process']['social_posts'][0]['changes'];
        $this->assertSame(['Preço'], array_column($changes, 'label'));
        $this->assertSame('240.000 €', $changes[0]['before']);
        $this->assertSame('219.000 €', $changes[0]['after']);

        $this->actingAs($process->assignee)
            ->patch(route('real-estate.process.update-social-post', ['id' => $process->id, 'postId' => $post->id]), ['format' => 'square'] + $post->fields)
            ->assertSessionHasNoErrors();
        $this->assertSame([], $this->payload($process)['process']['social_posts'][0]['changes']);
    }

    public function test_deleting_the_photo_keeps_the_post_and_the_screen_says_what_it_knows(): void
    {
        $process = $this->openProcess();
        $photo = HouseImage::storeFor($process->house, UploadedFile::fake()->image('a.jpg'), 0);
        $post = $this->createPost($process);

        $photo->deleteWithFile();

        $payload = $this->payload($process)['process']['social_posts'][0];
        $this->assertDatabaseHas('real_estate_social_posts', ['id' => $post->id]);
        $this->assertNull($payload['hero_src']);
        $this->assertNull($payload['hero_house_image_id']);
        $this->assertSame('no_photos', $payload['hero_status']);
    }

    public function test_closed_while_the_gate_is_closed_and_without_a_property(): void
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant);

        $this->actingAs($consultant)
            ->post(route('real-estate.process.store-social-post', ['id' => $process->id]), ['format' => 'square'])
            ->assertSessionHasErrors('marketing');
        $this->assertSame(0, RealEstateSocialPost::count());
        $this->assertStringStartsWith('As publicações deste imóvel só abrem', (string) $this->actingAs($consultant)
            ->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props']['process']['social_posts_locked_reason']);
    }

    public function test_a_stranger_cannot_touch_the_posts_and_a_post_of_another_process_is_not_reachable(): void
    {
        $process = $this->openProcess();
        $post = $this->createPost($process);
        $other = $this->openProcess();
        $stranger = $this->userWithRole('Consultant');

        $this->actingAs($stranger)
            ->delete(route('real-estate.process.delete-social-post', ['id' => $process->id, 'postId' => $post->id]))
            ->assertNotFound();
        $this->actingAs($stranger)
            ->patch(route('real-estate.process.update-social-post', ['id' => $process->id, 'postId' => $post->id]), ['format' => 'square', 'caption' => 'x'])
            ->assertNotFound();
        // O consultor do OUTRO processo, pelo processo dele, não alcança esta publicação.
        $this->actingAs($other->assignee)
            ->delete(route('real-estate.process.delete-social-post', ['id' => $other->id, 'postId' => $post->id]))
            ->assertNotFound();
        $this->actingAs($other->assignee)
            ->patch(route('real-estate.process.update-social-post', ['id' => $other->id, 'postId' => $post->id]), ['format' => 'story', 'caption' => 'sequestrada'])
            ->assertNotFound();
        $post->refresh();
        $this->assertSame('square', $post->format);
        $this->assertNotSame('sequestrada', $post->caption);
        $this->assertSame($process->assignee->id, $post->created_by);
        $this->assertNull($post->updated_by);
        $this->assertDatabaseHas('real_estate_social_posts', ['id' => $post->id, 'caption' => $post->caption]);

        $this->actingAs($process->assignee)
            ->delete(route('real-estate.process.delete-social-post', ['id' => $process->id, 'postId' => $post->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame(0, RealEstateSocialPost::count());
    }
}
