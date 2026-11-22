<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\MidaGlb;
use App\Support\MidaVisualAssets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * 02/11 — the 3D artist now delivers ONE GLB with the whole character. A
 * release may use it for both views (`model_glb`): stored once, both slots
 * point at it, flagged `combined`; the viewer frames the head for the bust
 * and plays the body clips (stand/talk) in both. Two-file releases keep
 * working. The GLBs here are tiny synthetic ones built in the test, never
 * the artist's files.
 */
class MidaVisualCombinedModelTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $temp = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config()->set('services.mida.visual_assets_enabled', true);
        Storage::fake('private');
    }

    protected function tearDown(): void
    {
        foreach ($this->temp as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    private function manager(): User
    {
        $user = User::factory()->create();
        Permission::findOrCreate('manage mida visual assets', 'web');
        $user->givePermissionTo('manage mida visual assets');

        return $user;
    }

    /**
     * A minimal valid GLB: one triangle with a mouth morph target and the
     * given clips (each animates the morph weight). $padBytes grows the BIN
     * chunk (the buffer itself stays small), to test the size limit.
     *
     * @param  list<string>  $clips
     */
    public static function syntheticGlb(array $clips = ['stand', 'talk'], string $morph = 'jawOpen', int $padBytes = 0): string
    {
        $bin = pack('g9', 0, 0, 0, 1, 0, 0, 0, 1, 0)     // POSITION
            .pack('g9', 0, 0, 0, 0, -0.1, 0, 0, 0, 0)   // morph target delta
            .pack('g2', 0, 1)                           // keyframe times
            .pack('g2', 0, 1);                          // morph weights
        $used = strlen($bin); // 88
        $bin .= str_repeat("\0", $padBytes - $padBytes % 4);
        $json = [
            'asset' => ['version' => '2.0', 'generator' => 'lf-seguros test'],
            'scene' => 0,
            'scenes' => [['nodes' => [0]]],
            'nodes' => [['name' => 'Mida', 'mesh' => 0]],
            'meshes' => [[
                'primitives' => [['attributes' => ['POSITION' => 0], 'targets' => [['POSITION' => 1]]]],
                'extras' => ['targetNames' => [$morph]],
            ]],
            'buffers' => [['byteLength' => $used]],
            'bufferViews' => [
                ['buffer' => 0, 'byteOffset' => 0, 'byteLength' => 36],
                ['buffer' => 0, 'byteOffset' => 36, 'byteLength' => 36],
                ['buffer' => 0, 'byteOffset' => 72, 'byteLength' => 8],
                ['buffer' => 0, 'byteOffset' => 80, 'byteLength' => 8],
            ],
            'accessors' => [
                ['bufferView' => 0, 'componentType' => 5126, 'count' => 3, 'type' => 'VEC3', 'min' => [0, 0, 0], 'max' => [1, 1, 0]],
                ['bufferView' => 1, 'componentType' => 5126, 'count' => 3, 'type' => 'VEC3', 'min' => [0, -0.1, 0], 'max' => [0, 0, 0]],
                ['bufferView' => 2, 'componentType' => 5126, 'count' => 2, 'type' => 'SCALAR', 'min' => [0], 'max' => [1]],
                ['bufferView' => 3, 'componentType' => 5126, 'count' => 2, 'type' => 'SCALAR'],
            ],
            'animations' => array_map(fn (string $name) => [
                'name' => $name,
                'samplers' => [['input' => 2, 'output' => 3]],
                'channels' => [['sampler' => 0, 'target' => ['node' => 0, 'path' => 'weights']]],
            ], $clips),
        ];
        $text = json_encode($json, JSON_THROW_ON_ERROR);
        $text .= str_repeat(' ', (4 - strlen($text) % 4) % 4);

        return 'glTF'.pack('V2', 2, 28 + strlen($text) + strlen($bin))
            .pack('V', strlen($text)).'JSON'.$text
            .pack('V', strlen($bin))."BIN\0".$bin;
    }

    /** The same GLB with its meshes (and the node's reference to one) removed. */
    private static function withoutMeshes(string $glb): string
    {
        $jsonLength = unpack('V', substr($glb, 12, 4))[1];
        $json = json_decode(substr($glb, 20, $jsonLength), true);
        $bin = substr($glb, 20 + $jsonLength);
        $json['meshes'] = [];
        unset($json['nodes'][0]['mesh'], $json['animations']);
        $text = json_encode($json, JSON_THROW_ON_ERROR);
        $text .= str_repeat(' ', (4 - strlen($text) % 4) % 4);

        return 'glTF'.pack('V2', 2, 20 + strlen($text) + strlen($bin)).pack('V', strlen($text)).'JSON'.$text.$bin;
    }

    /** A static model (no clips, no skin, no mouth morph), like the artist's first deliveries: accepted with warnings. */
    public function test_a_static_combined_model_is_accepted_with_its_warnings_shown(): void
    {
        $manager = $this->manager();
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Estático', 'model_glb' => $this->upload(self::syntheticGlb([], 'smile')),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $release = DB::table('mida_visual_releases')->sole();
        $expected = [MidaGlb::WARNING_NO_ANIMATIONS, MidaGlb::WARNING_NO_SKIN, MidaGlb::WARNING_NO_MOUTH, MidaGlb::WARNING_NO_BLINK];
        $this->assertSame($expected, json_decode($release->bust, true)['warnings']);
        $this->assertSame($expected, MidaVisualAssets::warnings($release));

        $this->actingAs($manager)->get(route('admin.mida-assets.index'))->assertInertia(fn (Assert $page) => $page
            ->where('releases.0.warnings', $expected));
        $this->actingAs($manager)->get(route('admin.mida-assets.preview', $release->id))->assertInertia(fn (Assert $page) => $page
            ->where('warnings', $expected));
        $this->actingAs($manager)->post(route('admin.mida-assets.activate', $release->id), ['expected_revision' => 0])->assertSessionHasNoErrors();
        $this->assertSame($release->id, (int) DB::table('mida_visual_active')->where('id', 1)->value('release_id'));
    }

    private function upload(string $bytes, string $name = 'mida-completa.glb'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'mida-glb-');
        file_put_contents($path, $bytes);
        $this->temp[] = $path;

        return new UploadedFile($path, $name, 'model/gltf-binary', null, true);
    }

    private function twoFileRelease(User $manager): int
    {
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Dois ficheiros',
            'bust_glb' => new UploadedFile(public_path('mida/avatar/mida.glb'), 'mida.glb', 'model/gltf-binary', null, true),
            'full_glb' => new UploadedFile(public_path('mida/avatar/mida-full.glb'), 'mida-full.glb', 'model/gltf-binary', null, true),
        ])->assertSessionHasNoErrors()->assertRedirect();

        return (int) DB::table('mida_visual_releases')->max('id');
    }

    public function test_the_synthetic_fixture_is_a_valid_combined_model_and_the_contract_holds(): void
    {
        $path = $this->upload(self::syntheticGlb())->getRealPath();
        // The synthetic model animates a morph (jawOpen), not a skeleton: no skin, and since LF-101082
        // the face contract too: no visemes (only the mouth-open fallback), no blink, and clips that
        // animate the mouth morph (they fight the lip-sync).
        $face = [
            MidaGlb::WARNING_NO_SKIN,
            'Sem os 22 visemas da Azure (sufixos _00 a _21): o lip-sync só abre a boca (jawOpen).',
            MidaGlb::WARNING_NO_BLINK,
        ];
        $mouthClip = fn (string $clip) => "A animação «{$clip}» mexe na boca (morphs): durante a fala luta com o lip-sync.";
        $this->assertSame([...$face, $mouthClip('stand'), $mouthClip('talk')], MidaGlb::validate($path, 'model'));
        $this->assertSame([...$face, $mouthClip('stand'), $mouthClip('talk')], MidaGlb::validate($path, 'full'));
        $this->assertSame(
            ['Faltam as animações stand, talk: nesses estados a Mida usa outra animação.', ...$face, $mouthClip('idle'), $mouthClip('speaking')],
            MidaGlb::validate($this->upload(self::syntheticGlb(['idle', 'speaking']))->getRealPath(), 'model'),
        );
        $this->assertSame(
            [MidaGlb::WARNING_NO_ANIMATIONS, MidaGlb::WARNING_NO_SKIN, MidaGlb::WARNING_NO_MOUTH, MidaGlb::WARNING_NO_BLINK],
            MidaGlb::validate($this->upload(self::syntheticGlb([], 'smile'))->getRealPath(), 'model'),
            'a static mesh like the artist\'s first deliveries',
        );
    }

    public function test_a_release_with_one_combined_glb_serves_bust_and_full_from_one_stored_file(): void
    {
        $manager = $this->manager();
        $bytes = self::syntheticGlb();
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Modelo único', 'model_glb' => $this->upload($bytes),
        ])->assertSessionHasNoErrors()->assertRedirect();

        $release = DB::table('mida_visual_releases')->sole();
        $bust = json_decode($release->bust, true);
        $full = json_decode($release->full, true);
        $this->assertTrue(MidaVisualAssets::combined($release));
        $this->assertSame($bust['path'], $full['path'], 'stored once');
        $this->assertSame(hash('sha256', $bytes), $bust['hash']);
        $this->assertSame('mida-completa.glb', $bust['original_name']);
        $this->assertCount(1, Storage::disk('private')->files('mida-visual'));
        $this->assertTrue(MidaVisualAssets::filesPresent($release));

        $urls = MidaVisualAssets::urls($release, true);
        $this->assertTrue($urls['combined']);
        $this->assertNotSame($urls['bust'], $urls['full'], 'two URLs: the preview shows both views at once');
        foreach (['bust', 'full'] as $slot) {
            $response = $this->actingAs($manager)->get($urls[$slot])->assertOk();
            $this->assertSame($bytes, $response->streamedContent(), "the {$slot} view gets the combined file");
        }

        $this->actingAs($manager)->get(route('admin.mida-assets.preview', $release->id))->assertInertia(fn (Assert $page) => $page
            ->component('Admin/MidaVisualAssetPreview')->where('assetUrls.combined', true));
        $this->actingAs($manager)->get(route('admin.mida-assets.index'))->assertInertia(fn (Assert $page) => $page
            ->where('releases.0.combined', true)->missing('releases.0.bust.path'));

        $this->actingAs($manager)->post(route('admin.mida-assets.activate', $release->id), ['expected_revision' => 0])->assertSessionHasNoErrors();
        $this->assertTrue(MidaVisualAssets::activeUrls()['combined']);
    }

    public function test_two_file_releases_keep_working_and_are_not_combined(): void
    {
        $manager = $this->manager();
        $id = $this->twoFileRelease($manager);
        $release = DB::table('mida_visual_releases')->find($id);
        $this->assertFalse(MidaVisualAssets::combined($release));
        $this->assertFalse(MidaVisualAssets::urls($release)['combined']);
        $this->assertNotSame(json_decode($release->bust, true)['hash'], json_decode($release->full, true)['hash']);
        $this->assertCount(2, Storage::disk('private')->files('mida-visual'));
    }

    public function test_a_combined_model_cannot_be_mixed_with_the_two_slots(): void
    {
        $manager = $this->manager();
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Misturado', 'model_glb' => $this->upload(self::syntheticGlb()),
            'full_glb' => new UploadedFile(public_path('mida/avatar/mida-full.glb'), 'mida-full.glb', 'model/gltf-binary', null, true),
        ])->assertSessionHasErrors('model_glb');
        // Truly broken files are still refused.
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Não é GLB', 'model_glb' => $this->upload('not a GLB at all, just text'),
        ])->assertSessionHasErrors('model_glb');
        $truncated = substr(self::syntheticGlb(), 0, -8);
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Cortado', 'model_glb' => $this->upload($truncated),
        ])->assertSessionHasErrors('model_glb');
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Sem mesh', 'model_glb' => $this->upload(self::withoutMeshes(self::syntheticGlb())),
        ])->assertSessionHasErrors('model_glb');
        $this->assertSame(0, DB::table('mida_visual_releases')->count());
        $this->assertSame([], Storage::disk('private')->files('mida-visual'));
    }

    /**
     * 16/11, release #4: a texture with no image. LF-101082: the viewer now drops it before loading
     * (the material keeps its colour), so the upload is accepted and SAYS so, naming material + texture.
     */
    public function test_a_model_whose_material_uses_a_texture_without_image_is_accepted_with_a_warning_naming_it(): void
    {
        $glb = self::syntheticGlb();
        $jsonLength = unpack('V', substr($glb, 12, 4))[1];
        $json = json_decode(substr($glb, 20, $jsonLength), true);
        // What the artist's WebP export left behind: a material whose texture has no image.
        $json['materials'] = [['name' => 'MidaCollar', 'pbrMetallicRoughness' => ['baseColorTexture' => ['index' => 0]]]];
        $json['textures'] = [['name' => 'sem imagem']];
        $json['meshes'][0]['primitives'][0]['material'] = 0;
        $text = json_encode($json, JSON_THROW_ON_ERROR);
        $text .= str_repeat(' ', (4 - strlen($text) % 4) % 4);
        $bin = substr($glb, 20 + $jsonLength);
        $broken = 'glTF'.pack('V2', 2, 20 + strlen($text) + strlen($bin)).pack('V', strlen($text)).'JSON'.$text.$bin;

        $this->actingAs($this->manager())->post(route('admin.mida-assets.store'), [
            'note' => 'Texturas WebP partidas', 'model_glb' => $this->upload($broken),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $release = DB::table('mida_visual_releases')->sole();
        $this->assertContains(
            'O material «MidaCollar» não tem a imagem da textura «sem imagem» (cor base): a Mida carrega com a cor do material. Volte a exportar o GLB com as imagens incluídas.',
            MidaVisualAssets::warnings($release),
        );
    }

    public function test_reuse_a_combined_model_and_reuse_one_slot_of_it_as_a_plain_file(): void
    {
        $manager = $this->manager();
        $split = $this->twoFileRelease($manager);
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Modelo único', 'model_glb' => $this->upload(self::syntheticGlb()),
        ])->assertSessionHasNoErrors();
        $combined = (int) DB::table('mida_visual_releases')->max('id');

        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Reutiliza o modelo', 'model_source_release_id' => $combined,
        ])->assertSessionHasNoErrors();
        $reuse = DB::table('mida_visual_releases')->find((int) DB::table('mida_visual_releases')->max('id'));
        $this->assertTrue(MidaVisualAssets::combined($reuse));
        $this->assertSame($combined, json_decode($reuse->bust, true)['source_release_id']);

        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Não tem modelo único', 'model_source_release_id' => $split,
        ])->assertSessionHasErrors('model_source_release_id');

        // One slot of the combined release, the other a new body file: a plain two-file release.
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Mistura de releases', 'bust_source_release_id' => $split,
            'full_source_release_id' => $combined,
        ])->assertSessionHasNoErrors();
        $mixed = DB::table('mida_visual_releases')->find((int) DB::table('mida_visual_releases')->max('id'));
        $this->assertFalse(MidaVisualAssets::combined($mixed));
        $this->assertArrayNotHasKey('combined', json_decode($mixed->full, true));

        $options = $this->actingAs($manager)->getJson(route('admin.mida-assets.release-options'))->json('options');
        $this->assertSame([$combined, $reuse->id], collect($options)->where('combined', true)->pluck('id')->sort()->values()->all());
    }

    /**
     * Review of #852: a single-model file is the whole body with its origin at her
     * feet. As a plain bust it would lose the head offset and frame her legs, so the
     * server refuses it and nothing is stored.
     */
    public function test_a_combined_release_is_refused_as_the_bust_of_a_two_file_release(): void
    {
        $manager = $this->manager();
        $split = $this->twoFileRelease($manager);
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Modelo único', 'model_glb' => $this->upload(self::syntheticGlb()),
        ])->assertSessionHasNoErrors();
        $combined = (int) DB::table('mida_visual_releases')->max('id');
        $before = DB::table('mida_visual_releases')->count();

        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Corpo inteiro como busto', 'bust_source_release_id' => $combined,
            'full_source_release_id' => $split,
        ])->assertSessionHasErrors(['bust_source_release_id' => 'Essa release tem um modelo único: use-a como modelo único, não como busto.']);
        $this->assertSame($before, DB::table('mida_visual_releases')->count());

        // A new bust file next to the combined release's body is still fine.
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Busto novo', 'bust_glb' => new UploadedFile(public_path('mida/avatar/mida.glb'), 'mida.glb', 'model/gltf-binary', null, true),
            'full_source_release_id' => $combined,
        ])->assertSessionHasNoErrors();
        $this->assertSame($before + 1, DB::table('mida_visual_releases')->count());
    }

    public function test_the_size_limit_is_32_mb_and_a_6_mb_model_goes_through(): void
    {
        $manager = $this->manager();
        $bytes = self::syntheticGlb(padBytes: 6 * 1024 * 1024);
        $this->assertGreaterThan(5 * 1024 * 1024, strlen($bytes));
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Acima de 5 MB', 'model_glb' => $this->upload($bytes),
        ])->assertSessionHasNoErrors();
        $this->assertSame(strlen($bytes), json_decode(DB::table('mida_visual_releases')->sole()->bust, true)['size']);

        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Acima de 32 MB', 'model_glb' => UploadedFile::fake()->create('huge.glb', 32769),
        ])->assertSessionHasErrors(['model_glb' => 'O GLB pode ter até 32 MB.']);
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Busto acima de 32 MB', 'bust_glb' => UploadedFile::fake()->create('huge.glb', 32769),
            'full_glb' => new UploadedFile(public_path('mida/avatar/mida-full.glb'), 'mida-full.glb', 'model/gltf-binary', null, true),
        ])->assertSessionHasErrors(['bust_glb' => 'O GLB pode ter até 32 MB.']);
        $this->assertSame(1, DB::table('mida_visual_releases')->count());
    }

    /** The image's PHP lets a 32 MB GLB through (the Dockerfile ini, not the CLI's). */
    public function test_the_image_php_ini_allows_32_mb_uploads(): void
    {
        $dockerfile = file_get_contents(base_path('Dockerfile'));
        $this->assertMatchesRegularExpression('/upload_max_filesize=(\d+)M/', $dockerfile);
        preg_match('/upload_max_filesize=(\d+)M/', $dockerfile, $upload);
        preg_match('/post_max_size=(\d+)M/', $dockerfile, $post);
        $this->assertGreaterThanOrEqual(32, (int) $upload[1]);
        $this->assertGreaterThan(32 * 2 + 64, (int) $post[1], 'bust + full + office in one POST');
    }
}
