<?php

namespace Tests\Feature;

use App\Models\GeneralSetting;
use App\Models\House;
use App\Models\HouseImage;
use App\Models\MarketingStudioGeneration;
use App\Models\User;
use App\Services\MarketingStudio\AzureOpenAIImageGenerator;
use App\Services\MarketingStudio\Contracts\ImageGenerator;
use App\Services\MarketingStudio\FallbackImageGenerator;
use App\Services\MarketingStudio\MarketingStudioService;
use App\Services\MarketingStudio\StudioPng;
use App\Support\MarketingStudioAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1558 — Marketing → Estúdio (imagens, histórico, quotas).
 *
 * O modelo de imagens é sempre um falso ligado ao contrato ImageGenerator;
 * o AzureOpenAIImageGenerator só é exercitado contra Http::fake. Nenhum teste
 * chama uma API real.
 */
class MarketingStudioTest extends TestCase
{
    use RefreshDatabase;

    private object $fake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('private');

        foreach (['CEO', 'SuperAdmin', 'MarketingDirector', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        config(['services.marketing_studio.enabled' => true]);

        $this->fake = new class implements ImageGenerator
        {
            public bool $available = true;

            public ?string $fail = null;

            /** @var array<int, string>|null  o que devolver em vez de PNG pretos */
            public ?array $output = null;

            /** @var (\Closure(): void)|null  corre depois de desenhar (corridas) */
            public ?\Closure $after = null;

            /** @var array<int, array{prompt: string, count: int, size: string, references: array}> */
            public array $calls = [];

            public function available(): bool
            {
                return $this->available;
            }

            public function model(): string
            {
                return 'fake-image';
            }

            public function generate(string $prompt, int $count, string $size, array $references = []): array
            {
                $this->calls[] = compact('prompt', 'count', 'size', 'references');
                if ($this->fail !== null) {
                    throw new RuntimeException($this->fail);
                }
                if ($this->after) {
                    ($this->after)();
                }
                if ($this->output !== null) {
                    return $this->output;
                }

                return array_fill(0, $count, MarketingStudioTest::png($size));
            }
        };
        $this->app->instance(ImageGenerator::class, $this->fake);
    }

    public static function png(string $size = '1024x1024'): string
    {
        [$w, $h] = array_map('intval', explode('x', $size));
        $image = imagecreatetruecolor($w, $h);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function person(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function house(array $overrides = []): House
    {
        return House::create(array_merge([
            'title' => 'Moradia T3 em Tavira',
            'listing_type' => 'buy',
            'location' => 'Rua Secreta 12, Tavira',
            'city' => 'Tavira',
            'district' => 'Faro',
            'property_type' => 'Moradia',
            'price' => 345000,
            'bedrooms' => 3,
            'bathrooms' => 2,
            'area' => 180,
            'is_active' => true,
            'description' => 'Proprietário: Sr. Joaquim, telemóvel 912345678',
        ], $overrides));
    }

    private function setting(string $key, mixed $value, string $type = 'json'): void
    {
        GeneralSetting::updateOrCreate(['key' => $key], ['value' => is_array($value) ? json_encode($value) : (string) $value, 'type' => $type]);
    }

    private function ask(User $user, array $data = [])
    {
        return $this->actingAs($user)->postJson(route('marketing-studio.store'), $data + [
            'format' => 'post',
            'prompt' => 'Post de boas-vindas ao outono',
            'variations' => 1,
        ]);
    }

    // ------------------------------------------------------------ acesso

    public function test_the_flag_off_hides_the_studio_from_everyone(): void
    {
        config(['services.marketing_studio.enabled' => false]);
        $ceo = $this->person('CEO');

        $this->actingAs($ceo)->get(route('marketing-studio.index'))->assertNotFound();
        $this->ask($ceo)->assertNotFound();
        $this->assertFalse(MarketingStudioAccess::allows($ceo));
        $this->assertSame(0, MarketingStudioGeneration::count());
        $this->assertSame([], $this->fake->calls);
    }

    public function test_who_sees_the_studio_is_the_general_settings_role_list(): void
    {
        $ceo = $this->person('CEO');
        $director = $this->person('MarketingDirector');
        $consultant = $this->person('Consultant');

        // Por omissão: CEO, SuperAdmin, Diretor(a) de Marketing.
        $this->actingAs($ceo)->get(route('marketing-studio.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Marketing/Estudio')->where('routeAccess.marketingStudio', true));
        $this->actingAs($director)->get(route('marketing-studio.index'))->assertOk();
        $this->actingAs($consultant)->get(route('marketing-studio.index'))->assertNotFound();

        $this->setting(MarketingStudioAccess::ROLES_KEY, ['Consultant']);
        $this->actingAs($consultant)->get(route('marketing-studio.index'))->assertOk();
        $this->actingAs($ceo)->get(route('marketing-studio.index'))->assertNotFound();

        // Lista vazia = ninguém.
        $this->setting(MarketingStudioAccess::ROLES_KEY, []);
        $this->actingAs($consultant)->get(route('marketing-studio.index'))->assertNotFound();
        $this->ask($consultant)->assertNotFound();
    }

    public function test_the_general_settings_page_saves_the_studio_settings(): void
    {
        $ceo = $this->person('CEO');
        foreach (['cc_upload_mandatory', 'cc_upload_mandatory_funding', 'life_quote_itp60', 'life_quote_doencas_graves', 'life_quote_update_capital'] as $key) {
            $this->setting($key, 'true', 'boolean');
        }
        $this->setting('mida_visible_roles', ['CEO']);

        $this->actingAs($ceo)->putJson(route('admin.general-settings.update'), [
            'cc_upload_mandatory' => true, 'cc_upload_mandatory_funding' => false,
            'life_quote_itp60' => true, 'life_quote_doencas_graves' => true, 'life_quote_update_capital' => true,
            'mida_visible_roles' => ['CEO'],
            'marketing_studio_roles' => ['Consultant', 'CargoInventado'],
            'marketing_studio_monthly_quota' => 12,
            'marketing_studio_role_quotas' => ['Consultant' => 5, 'CargoInventado' => 99, 'CEO' => null],
            'marketing_studio_monthly_budget_eur' => 7.5,
        ])->assertSessionHasNoErrors();

        $this->assertSame(['Consultant'], MarketingStudioAccess::roles());
        $this->assertSame(12, MarketingStudioAccess::baseQuota());
        $this->assertSame(['Consultant' => 5], MarketingStudioAccess::roleQuotas());
        $this->assertSame(7.5, MarketingStudioAccess::monthlyBudgetEur());
    }

    public function test_without_an_image_deployment_the_studio_says_unavailable(): void
    {
        $this->fake->available = false;
        $ceo = $this->person('CEO');

        $this->actingAs($ceo)->get(route('marketing-studio.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('available', false)
                ->where('unavailableMessage', MarketingStudioService::UNAVAILABLE_MESSAGE));
        $this->ask($ceo)->assertStatus(422)->assertJsonPath('errors.studio.0', MarketingStudioService::UNAVAILABLE_MESSAGE);
        $this->assertSame(0, MarketingStudioGeneration::count());
    }

    public function test_the_real_generator_is_unavailable_until_a_deployment_is_configured(): void
    {
        config(['services.marketing_studio.image' => ['endpoint' => 'https://x.openai.azure.com', 'api_key' => 'k', 'deployment' => '', 'api_version' => 'v', 'quality' => 'medium', 'timeout' => 60]]);
        $this->assertFalse((new AzureOpenAIImageGenerator)->available());

        config(['services.marketing_studio.image.deployment' => 'gpt-image-1']);
        $this->assertTrue((new AzureOpenAIImageGenerator)->available());
    }

    // ------------------------------------------------------------ gerar

    public function test_a_request_generates_after_the_response_and_marks_every_file_as_ai(): void
    {
        $ceo = $this->person('CEO');

        $response = $this->ask($ceo, ['format' => 'story', 'variations' => 2, 'include_mida' => true])->assertStatus(202);
        $id = $response->json('id');

        // O falso correu depois da resposta (terminate) com o tamanho do modelo.
        $this->assertCount(1, $this->fake->calls);
        $this->assertSame('1024x1536', $this->fake->calls[0]['size']);
        $this->assertSame(2, $this->fake->calls[0]['count']);
        $this->assertStringContainsString('Brand style', $this->fake->calls[0]['prompt']);
        $this->assertStringContainsString('Include Mida', $this->fake->calls[0]['prompt']);
        $this->assertStringContainsString('Post de boas-vindas ao outono', $this->fake->calls[0]['prompt']);
        $this->assertSame([public_path(MarketingStudioService::MIDA_REFERENCE)], $this->fake->calls[0]['references']);

        $row = MarketingStudioGeneration::findOrFail($id);
        $this->assertSame('completed', $row->status);
        $this->assertCount(2, $row->files);

        foreach ($row->files as $path) {
            $this->assertStringContainsString('gerado-por-ia', $path);
            $bytes = Storage::disk('private')->get($path);
            $this->assertSame(StudioPng::AI_MARK, StudioPng::readText($bytes)['Comment'] ?? null);
            // Story 9:16, cortada ao centro de um 1024x1536.
            [$w, $h] = getimagesizefromstring($bytes);
            $this->assertSame([864, 1536], [$w, $h]);
        }

        $this->actingAs($ceo)->getJson(route('marketing-studio.show', $id))->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('ai_mark', 'Gerado por IA')
            ->assertJsonCount(2, 'images');

        $this->actingAs($ceo)->get(route('marketing-studio.file', ['generation' => $id, 'index' => 1, 'download' => 1]))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Content-Disposition', 'attachment; filename="lf-estudio-'.$id.'-2-gerado-por-ia.png"');
    }

    public function test_a_provider_failure_leaves_the_request_failed_and_does_not_use_the_quota(): void
    {
        $this->setting(MarketingStudioAccess::QUOTA_KEY, 1, 'integer');
        $this->fake->fail = AzureOpenAIImageGenerator::REFUSED_MESSAGE;
        $ceo = $this->person('CEO');

        $id = $this->ask($ceo)->assertStatus(202)->json('id');

        $row = MarketingStudioGeneration::findOrFail($id);
        $this->assertSame('failed', $row->status);
        $this->assertSame(AzureOpenAIImageGenerator::REFUSED_MESSAGE, $row->error_message);
        $this->assertNull($row->files);
        $this->assertSame([], Storage::disk('private')->allFiles());
        $this->actingAs($ceo)->getJson(route('marketing-studio.show', $id))
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('error', AzureOpenAIImageGenerator::REFUSED_MESSAGE)
            ->assertJsonCount(0, 'images');

        // O falhado não gastou a única imagem do mês.
        $this->fake->fail = null;
        $this->ask($ceo)->assertStatus(202);
    }

    public function test_a_stale_pending_request_reads_as_failed(): void
    {
        $ceo = $this->person('CEO');
        $row = MarketingStudioGeneration::create([
            'user_id' => $ceo->id, 'format' => 'post', 'prompt' => 'x', 'variations' => 1,
            'status' => 'pending', 'generation' => (string) \Illuminate\Support\Str::uuid(),
        ]);
        MarketingStudioGeneration::whereKey($row->id)->update(['created_at' => now()->subMinutes(MarketingStudioService::STALE_MINUTES + 1)]);

        $this->actingAs($ceo)->getJson(route('marketing-studio.show', $row->id))->assertJsonPath('status', 'failed');
    }

    // ------------------------------------------------------------ casas

    public function test_a_house_the_user_cannot_see_is_refused_and_not_offered(): void
    {
        $this->setting(MarketingStudioAccess::ROLES_KEY, ['Consultant']);
        $consultant = $this->person('Consultant');
        $hidden = $this->house(['is_active' => false, 'title' => 'Casa escondida']);
        $public = $this->house(['title' => 'Casa anunciada']);

        $this->actingAs($consultant)->get(route('marketing-studio.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('houses', 1)->where('houses.0.id', $public->id));

        $this->ask($consultant, ['house_id' => $hidden->id])->assertStatus(422)
            ->assertJsonPath('errors.house_id.0', MarketingStudioService::HOUSE_REFUSED_MESSAGE);
        $this->ask($consultant, ['house_id' => 999999])->assertStatus(422)
            ->assertJsonPath('errors.house_id.0', MarketingStudioService::HOUSE_REFUSED_MESSAGE);
        $this->assertSame(0, MarketingStudioGeneration::count());

        // A casa atribuída a este agente/consultor é dele: passa.
        $hidden->update(['agent_id' => $consultant->id]);
        $this->ask($consultant, ['house_id' => $hidden->id])->assertStatus(202);
    }

    public function test_the_house_data_and_cover_photo_feed_the_request_without_address_price_or_owner(): void
    {
        $ceo = $this->person('CEO');
        $house = $this->house();
        Storage::disk('private')->put('houses/'.$house->id.'/capa.jpg', 'jpeg-bytes');
        HouseImage::create(['house_id' => $house->id, 'stored_path' => 'houses/'.$house->id.'/capa.jpg', 'disk' => 'private', 'order' => 0]);

        $this->ask($ceo, ['house_id' => $house->id])->assertStatus(202);

        $call = $this->fake->calls[0];
        $this->assertStringContainsString('Moradia T3 em Tavira', $call['prompt']);
        $this->assertStringContainsString('Bedrooms: 3', $call['prompt']);
        $this->assertStringContainsString('Tavira, Faro', $call['prompt']);
        foreach (['Rua Secreta', '345', 'Joaquim', '912345678'] as $secret) {
            $this->assertStringNotContainsString($secret, $call['prompt']);
        }
        $this->assertSame([Storage::disk('private')->path('houses/'.$house->id.'/capa.jpg')], $call['references']);
    }

    // ------------------------------------------------------------ quotas

    public function test_the_monthly_quota_per_user_and_per_role_is_enforced(): void
    {
        $this->setting(MarketingStudioAccess::QUOTA_KEY, 3, 'integer');
        $ceo = $this->person('CEO');
        $other = $this->person('CEO');

        $this->ask($ceo, ['variations' => 2])->assertStatus(202);
        $this->ask($ceo, ['variations' => 2])->assertStatus(422)
            ->assertJsonPath('errors.variations.0', 'Restam-lhe 1 imagens este mês: escolha no máximo 1 variações.');
        $this->ask($ceo, ['variations' => 1])->assertStatus(202);
        $this->ask($ceo)->assertStatus(422)
            ->assertJsonPath('errors.studio.0', 'Atingiu a sua quota mensal do Estúdio (3 imagens). A quota renova-se no dia 1 do próximo mês.');

        // A quota é por pessoa: outro CEO começa do zero.
        $this->ask($other, ['variations' => 3])->assertStatus(202);

        // Uma quota própria do cargo sobrepõe-se à base.
        $this->setting(MarketingStudioAccess::ROLE_QUOTAS_KEY, ['CEO' => 5]);
        $this->ask($ceo, ['variations' => 2])->assertStatus(202);

        // O mês passado não conta.
        MarketingStudioGeneration::query()->update(['created_at' => now()->subMonthNoOverflow()->startOfMonth()]);
        $this->ask($ceo, ['variations' => 4])->assertStatus(202);
    }

    public function test_the_global_monthly_cost_ceiling_is_enforced(): void
    {
        config(['services.marketing_studio.image.quality' => 'medium']);
        $this->setting(MarketingStudioAccess::BUDGET_KEY, '0.10', 'string');
        $ceo = $this->person('CEO');
        $director = $this->person('MarketingDirector');

        // 2 × 0,042 = 0,084 ≤ 0,10.
        $this->ask($ceo, ['variations' => 2])->assertStatus(202);
        // Mais 0,042 passava o teto — para toda a empresa, não só para quem pediu.
        $this->ask($director)->assertStatus(422)->assertJsonPath('errors.studio.0', MarketingStudioService::BUDGET_MESSAGE);
        $this->ask($ceo)->assertStatus(422)->assertJsonPath('errors.studio.0', MarketingStudioService::BUDGET_MESSAGE);
        $this->assertSame(1, MarketingStudioGeneration::count());
    }

    // ------------------------------------------------------------ histórico

    public function test_each_person_sees_and_touches_only_their_own_history(): void
    {
        $ceo = $this->person('CEO');
        $director = $this->person('MarketingDirector');
        $mine = $this->ask($ceo)->json('id');
        $theirs = $this->ask($director)->json('id');

        $this->actingAs($ceo)->get(route('marketing-studio.index'))
            ->assertInertia(fn (Assert $page) => $page->has('history', 1)->where('history.0.id', $mine));

        $this->actingAs($ceo)->getJson(route('marketing-studio.show', $theirs))->assertNotFound();
        $this->actingAs($ceo)->get(route('marketing-studio.file', ['generation' => $theirs, 'index' => 0]))->assertNotFound();
        $this->actingAs($ceo)->postJson(route('marketing-studio.regenerate', $theirs))->assertNotFound();
        $this->actingAs($ceo)->deleteJson(route('marketing-studio.destroy', $theirs))->assertNotFound();
        $this->assertNotNull(MarketingStudioGeneration::find($theirs));
    }

    public function test_regenerate_repeats_the_same_parameters_as_a_new_request(): void
    {
        $ceo = $this->person('CEO');
        $id = $this->ask($ceo, ['format' => 'flyer', 'variations' => 3])->json('id');

        $new = $this->actingAs($ceo)->postJson(route('marketing-studio.regenerate', $id))->assertStatus(202)->json('id');

        $this->assertNotSame($id, $new);
        $row = MarketingStudioGeneration::findOrFail($new);
        $this->assertSame(['flyer', 3, 'Post de boas-vindas ao outono', 'completed'], [$row->format, $row->variations, $row->prompt, $row->status]);
        // Flyer A4 vertical (210:297) cortado de um 1024x1536: 1024 x 1448.
        [$w, $h] = getimagesizefromstring(Storage::disk('private')->get($row->files[0]));
        $this->assertSame([1024, 1448], [$w, $h]);
    }

    public function test_delete_removes_the_files_and_the_text_but_keeps_only_the_counts(): void
    {
        $ceo = $this->person('CEO');
        $id = $this->ask($ceo, ['variations' => 2])->json('id');
        $files = MarketingStudioGeneration::findOrFail($id)->files;
        $this->assertCount(2, Storage::disk('private')->allFiles());

        $this->actingAs($ceo)->deleteJson(route('marketing-studio.destroy', $id))->assertOk();

        $this->assertNull(MarketingStudioGeneration::find($id));
        foreach ($files as $path) {
            Storage::disk('private')->assertMissing($path);
        }
        $this->assertSame([], Storage::disk('private')->allFiles());

        // A linha fica, apagada e só com o que a quota conta.
        $kept = MarketingStudioGeneration::withTrashed()->findOrFail($id);
        $this->assertTrue($kept->trashed());
        $this->assertSame(['', null, null, 2], [$kept->prompt, $kept->files, $kept->house_id, $kept->variations]);
        $this->actingAs($ceo)->get(route('marketing-studio.index'))
            ->assertInertia(fn (Assert $page) => $page->has('history', 0));
        $this->actingAs($ceo)->getJson(route('marketing-studio.show', $id))->assertNotFound();
    }

    public function test_deleting_history_does_not_refund_the_quota(): void
    {
        $this->setting(MarketingStudioAccess::QUOTA_KEY, 2, 'integer');
        $ceo = $this->person('CEO');

        $id = $this->ask($ceo, ['variations' => 2])->assertStatus(202)->json('id');
        $this->actingAs($ceo)->deleteJson(route('marketing-studio.destroy', $id))->assertOk();

        $this->ask($ceo)->assertStatus(422)
            ->assertJsonPath('errors.studio.0', 'Atingiu a sua quota mensal do Estúdio (2 imagens). A quota renova-se no dia 1 do próximo mês.');
        $this->assertSame(1, MarketingStudioGeneration::withTrashed()->count());
    }

    public function test_deleting_history_does_not_refund_the_global_cost_ceiling(): void
    {
        config(['services.marketing_studio.image.quality' => 'medium']);
        $this->setting(MarketingStudioAccess::BUDGET_KEY, '0.05', 'string');
        $ceo = $this->person('CEO');
        $director = $this->person('MarketingDirector');

        $id = $this->ask($ceo)->assertStatus(202)->json('id');
        $this->actingAs($ceo)->deleteJson(route('marketing-studio.destroy', $id))->assertOk();

        $this->ask($ceo)->assertStatus(422)->assertJsonPath('errors.studio.0', MarketingStudioService::BUDGET_MESSAGE);
        $this->ask($director)->assertStatus(422)->assertJsonPath('errors.studio.0', MarketingStudioService::BUDGET_MESSAGE);
    }

    public function test_a_busy_quota_lock_answers_429_in_portuguese(): void
    {
        MarketingStudioService::$lockWaitSeconds = 0;
        $ceo = $this->person('CEO');
        $lock = \Illuminate\Support\Facades\Cache::lock('marketing-studio:quota', 15);
        $this->assertTrue($lock->get());

        try {
            $this->ask($ceo)->assertStatus(429)->assertJsonPath('errors.studio.0', MarketingStudioService::BUSY_MESSAGE);
            $this->assertSame(0, MarketingStudioGeneration::withTrashed()->count());
        } finally {
            $lock->release();
            MarketingStudioService::$lockWaitSeconds = 10;
        }
    }

    public function test_the_purge_sweeps_the_files_of_a_deleted_person(): void
    {
        $ceo = $this->person('CEO');
        $this->ask($ceo, ['variations' => 2])->assertStatus(202);
        $this->assertCount(2, Storage::disk('private')->allFiles());

        // A pessoa sai (FK em cascata leva as linhas); os PNG ficavam órfãos.
        \Illuminate\Support\Facades\DB::table('users')->where('id', $ceo->id)->delete();
        $this->assertSame(0, MarketingStudioGeneration::withTrashed()->count());

        $this->artisan('marketing-studio:purge')->assertSuccessful();

        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_the_purge_command_removes_requests_past_the_retention(): void
    {
        config(['services.marketing_studio.retention_days' => 30]);
        $ceo = $this->person('CEO');
        $old = $this->ask($ceo)->json('id');
        $recent = $this->ask($ceo)->json('id');
        $oldFiles = MarketingStudioGeneration::findOrFail($old)->files;
        MarketingStudioGeneration::whereKey($old)->update(['created_at' => now()->subDays(31)]);

        // Também um pedido apagado no histórico (só contagens) sai de vez.
        $this->actingAs($ceo)->deleteJson(route('marketing-studio.destroy', $recent))->assertOk();
        MarketingStudioGeneration::withTrashed()->whereKey($recent)->update(['created_at' => now()->subDays(31)]);
        $kept = $this->ask($ceo)->json('id');

        $this->artisan('marketing-studio:purge')->assertSuccessful();

        $this->assertNull(MarketingStudioGeneration::withTrashed()->find($old));
        $this->assertNull(MarketingStudioGeneration::withTrashed()->find($recent));
        Storage::disk('private')->assertMissing($oldFiles[0]);
        $this->assertNotNull(MarketingStudioGeneration::find($kept));
    }

    // ------------------------------------------------------------ revisão #795 (F2-F5)

    /** Um cabeçalho PNG válido que declara $w x $h (sem píxeis por trás). */
    private static function pngHeader(int $w, int $h): string
    {
        $ihdr = pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0);

        return "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.$ihdr.pack('N', crc32('IHDR'.$ihdr));
    }

    private function usedBy(User $user): int
    {
        return app(MarketingStudioService::class)->imagesUsedThisMonth($user);
    }

    public function test_f2_content_that_is_not_an_image_fails_and_does_not_use_the_quota(): void
    {
        $this->setting(MarketingStudioAccess::QUOTA_KEY, 1, 'integer');
        $ceo = $this->person('CEO');
        $this->fake->output = ['not an image'];

        $id = $this->ask($ceo)->assertStatus(202)->json('id');

        $row = MarketingStudioGeneration::findOrFail($id);
        $this->assertSame('failed', $row->status);
        $this->assertSame(AzureOpenAIImageGenerator::FAILED_MESSAGE, $row->error_message);
        $this->assertSame([], Storage::disk('private')->allFiles());
        $this->assertSame(0, $this->usedBy($ceo));
    }

    public function test_f2_only_the_valid_images_are_kept_and_counted(): void
    {
        $ceo = $this->person('CEO');
        // Um PNG a sério, lixo, um PNG truncado e um cabeçalho de 20000x20000:
        // só o primeiro fica.
        $this->fake->output = [self::png(), 'garbage', substr(self::png(), 0, 40), self::pngHeader(20000, 20000)];

        $id = $this->ask($ceo, ['variations' => 4])->assertStatus(202)->json('id');

        $row = MarketingStudioGeneration::findOrFail($id);
        $this->assertSame('completed', $row->status);
        $this->assertCount(1, $row->files);
        $this->assertCount(1, Storage::disk('private')->allFiles());
        $this->assertSame(1, $this->usedBy($ceo));
        $this->actingAs($ceo)->getJson(route('marketing-studio.show', $id))->assertJsonCount(1, 'images');
    }

    public function test_f2_the_png_check_refuses_garbage_huge_and_oversized_bytes(): void
    {
        $this->assertTrue(StudioPng::isImage(self::png()));
        $this->assertFalse(StudioPng::isImage('not an image'));
        $this->assertFalse(StudioPng::isImage(''));
        $this->assertFalse(StudioPng::isImage(substr(self::png(), 0, 40)));
        $this->assertFalse(StudioPng::isImage(self::pngHeader(20000, 20000)));
        $this->assertFalse(StudioPng::isImage(self::png().str_repeat("\0", StudioPng::MAX_BYTES)));
        $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        $this->assertFalse(StudioPng::isImage($gif), 'só PNG, JPEG e WebP');
    }

    public function test_f3_fewer_images_than_asked_count_only_what_was_saved(): void
    {
        $ceo = $this->person('CEO');
        $this->fake->output = [self::png()];

        $id = $this->ask($ceo, ['variations' => 4])->assertStatus(202)->json('id');

        $row = MarketingStudioGeneration::findOrFail($id);
        $this->assertSame('completed', $row->status);
        $this->assertCount(1, $row->files);
        $this->assertSame(1, $this->usedBy($ceo));
        // O pedido continua a dizer o que se pediu (o «Voltar a gerar» repete-o).
        $this->assertSame(4, $row->variations);
    }

    public function test_f3_more_images_than_asked_save_only_the_number_asked(): void
    {
        $ceo = $this->person('CEO');
        $this->fake->output = array_fill(0, 5, self::png());

        $id = $this->ask($ceo)->assertStatus(202)->json('id');

        $row = MarketingStudioGeneration::findOrFail($id);
        $this->assertCount(1, $row->files);
        $this->assertCount(1, Storage::disk('private')->allFiles());
        $this->assertSame(1, $this->usedBy($ceo));
    }

    public function test_f4_a_delete_loaded_while_pending_still_removes_the_files_written_meanwhile(): void
    {
        $ceo = $this->person('CEO');
        $studio = app(MarketingStudioService::class);
        $row = $studio->request($ceo, ['format' => 'post', 'prompt' => 'Corrida', 'variations' => 2]);

        // O DELETE carregou a linha pendente; a geração acaba antes de ele apagar.
        $stale = MarketingStudioGeneration::findOrFail($row->id);
        $studio->generate($row->id, $row->generation);
        $this->assertCount(2, Storage::disk('private')->allFiles());

        $this->assertTrue($stale->deleteWithFiles());

        $this->assertSame([], Storage::disk('private')->allFiles());
        $kept = MarketingStudioGeneration::withTrashed()->findOrFail($row->id);
        $this->assertTrue($kept->trashed());
        $this->assertSame(['', null], [$kept->prompt, $kept->files]);
    }

    public function test_f4_a_delete_while_the_model_draws_leaves_no_file_or_folder_behind(): void
    {
        $ceo = $this->person('CEO');
        $studio = app(MarketingStudioService::class);
        $row = $studio->request($ceo, ['format' => 'post', 'prompt' => 'Corrida', 'variations' => 2]);
        $this->fake->after = fn () => $this->assertTrue(MarketingStudioGeneration::findOrFail($row->id)->deleteWithFiles());

        $studio->generate($row->id, $row->generation);

        $this->assertSame([], Storage::disk('private')->allFiles());
        $this->assertSame([], Storage::disk('private')->allDirectories('marketing-studio/'.$ceo->id));
        $this->assertTrue(MarketingStudioGeneration::withTrashed()->findOrFail($row->id)->trashed());
    }

    public function test_f5_a_late_poll_for_a_deleted_request_is_404(): void
    {
        $ceo = $this->person('CEO');
        $row = app(MarketingStudioService::class)->request($ceo, ['format' => 'post', 'prompt' => 'Tarde', 'variations' => 1]);
        $this->actingAs($ceo)->deleteJson(route('marketing-studio.destroy', $row->id))->assertOk();

        app(MarketingStudioService::class)->generate($row->id, $row->generation);

        $this->actingAs($ceo)->getJson(route('marketing-studio.show', $row->id))->assertNotFound();
        $this->actingAs($ceo)->get(route('marketing-studio.file', ['generation' => $row->id, 'index' => 0]))->assertNotFound();
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_generating_never_imposes_a_time_limit_on_a_process_that_has_none(): void
    {
        // Sem limite (CLI/testes): um set_time_limit(300) aqui matava a suite inteira 300 s depois.
        $ceo = $this->person('CEO');
        set_time_limit(0);
        $row = app(MarketingStudioService::class)->request($ceo, ['format' => 'post', 'prompt' => 'Sem limite', 'variations' => 1]);
        app(MarketingStudioService::class)->generate($row->id, $row->generation);
        $this->assertSame('0', ini_get('max_execution_time'));

        // Com limite (pedido web): alarga-o para caber a chamada ao modelo.
        try {
            set_time_limit(30);
            $row = app(MarketingStudioService::class)->request($ceo, ['format' => 'post', 'prompt' => 'Com limite', 'variations' => 1]);
            app(MarketingStudioService::class)->generate($row->id, $row->generation);
            $this->assertGreaterThanOrEqual(300, (int) ini_get('max_execution_time'));
        } finally {
            set_time_limit(0);
        }
    }

    // ------------------------------------------------------------ 2.ª revisão do #795 (MED-1 a MED-3)

    /**
     * O disco falso do teste com falhas a pedido: `failDelete` faz o delete e o
     * deleteDirectory devolverem false (como um disco local com throw=false);
     * `failPut` escreve meio ficheiro e devolve false; `beforePut` corre uma
     * vez antes da primeira escrita (para pôr uma corrida a meio).
     */
    private function flakyDisk(): \Illuminate\Filesystem\FilesystemAdapter
    {
        $fake = Storage::disk('private');
        $disk = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends \Illuminate\Filesystem\FilesystemAdapter
        {
            public bool $failDelete = false;

            public bool $failPut = false;

            public ?\Closure $beforePut = null;

            public ?\Closure $beforeDelete = null;

            public function put($path, $contents, $options = [])
            {
                if ($hook = $this->beforePut) {
                    $this->beforePut = null;
                    $hook();
                }
                if ($this->failPut) {
                    parent::put($path, 'meio ficheiro');

                    return false;
                }

                return parent::put($path, $contents, $options);
            }

            public function delete($paths)
            {
                if ($hook = $this->beforeDelete) {
                    $this->beforeDelete = null;

                    return $hook($paths);
                }

                return $this->failDelete ? false : parent::delete($paths);
            }

            public function deleteDirectory($directory)
            {
                return $this->failDelete ? false : parent::deleteDirectory($directory);
            }
        };
        Storage::set('private', $disk);

        return $disk;
    }

    public function test_r2_med1_a_failed_storage_delete_never_brings_back_a_row_another_delete_finished(): void
    {
        $ceo = $this->person('CEO');
        $id = $this->ask($ceo, ['variations' => 2])->json('id');
        $disk = $this->flakyDisk();
        $d1 = MarketingStudioGeneration::findOrFail($id);

        // D1 já marcou a linha; antes de o seu delete no disco responder, D2
        // corre inteiro e apaga tudo; depois o disco recusa o delete de D1.
        $disk->beforeDelete = function () use ($id) {
            $this->assertTrue(MarketingStudioGeneration::withTrashed()->findOrFail($id)->deleteWithFiles());

            return false;
        };
        $d1->deleteWithFiles();

        $this->assertNull(MarketingStudioGeneration::find($id), 'o apagado voltou ao histórico');
        $this->assertTrue(MarketingStudioGeneration::withTrashed()->findOrFail($id)->trashed());
        $this->assertSame([], Storage::disk('private')->allFiles());
        $this->actingAs($ceo)->get(route('marketing-studio.index'))
            ->assertInertia(fn (Assert $page) => $page->has('history', 0));
    }

    public function test_r2_med1_a_storage_failure_keeps_the_row_deleted_and_the_purge_takes_the_files(): void
    {
        $ceo = $this->person('CEO');
        $id = $this->ask($ceo, ['variations' => 2])->json('id');
        $disk = $this->flakyDisk();
        $disk->failDelete = true;

        $this->actingAs($ceo)->deleteJson(route('marketing-studio.destroy', $id));

        // Fica apagada e sem o texto; os ficheiros ficam nomeados para o purge.
        $this->assertNull(MarketingStudioGeneration::find($id));
        $kept = MarketingStudioGeneration::withTrashed()->findOrFail($id);
        $this->assertSame('', $kept->prompt);
        $this->assertCount(2, $kept->files);

        $disk->failDelete = false;
        $this->artisan('marketing-studio:purge')->assertSuccessful();
        $this->assertSame([], Storage::disk('private')->allFiles());
        $this->assertNull(MarketingStudioGeneration::withTrashed()->findOrFail($id)->files);
    }

    public function test_r2_med2_a_late_generation_whose_cleanup_fails_leaves_nothing_after_the_purge(): void
    {
        $ceo = $this->person('CEO');
        $studio = app(MarketingStudioService::class);
        $row = $studio->request($ceo, ['format' => 'post', 'prompt' => 'Corrida', 'variations' => 2]);
        $disk = $this->flakyDisk();
        // Apagado entre o modelo responder e a primeira escrita; depois o disco
        // deixa de apagar: a limpeza da geração falha.
        $disk->beforePut = function () use ($row, $disk) {
            $this->assertTrue(MarketingStudioGeneration::findOrFail($row->id)->deleteWithFiles());
            $disk->failDelete = true;
        };

        $studio->generate($row->id, $row->generation);

        $disk->failDelete = false;
        $this->artisan('marketing-studio:purge')->assertSuccessful();
        $this->assertSame([], Storage::disk('private')->allFiles());
        $this->assertTrue(MarketingStudioGeneration::withTrashed()->findOrFail($row->id)->trashed());
    }

    public function test_r2_med2_a_partial_write_that_returns_false_is_cleaned_up(): void
    {
        $ceo = $this->person('CEO');
        $studio = app(MarketingStudioService::class);
        $row = $studio->request($ceo, ['format' => 'post', 'prompt' => 'Disco cheio', 'variations' => 1]);
        $disk = $this->flakyDisk();
        $disk->failPut = true;

        $studio->generate($row->id, $row->generation);

        $this->assertSame('failed', MarketingStudioGeneration::findOrFail($row->id)->status);
        $this->assertSame([], Storage::disk('private')->allFiles(), 'o meio ficheiro ficou no disco');
    }

    public function test_r2_med2_the_purge_sweeps_the_folder_of_a_failed_request_whose_cleanup_failed(): void
    {
        $ceo = $this->person('CEO');
        $studio = app(MarketingStudioService::class);
        $row = $studio->request($ceo, ['format' => 'post', 'prompt' => 'Disco cheio', 'variations' => 1]);
        $disk = $this->flakyDisk();
        $disk->failPut = true;
        $disk->failDelete = true;

        $studio->generate($row->id, $row->generation);
        $this->assertNotSame([], Storage::disk('private')->allFiles());

        $disk->failPut = false;
        $disk->failDelete = false;
        $this->artisan('marketing-studio:purge')->assertSuccessful();
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_r2_med3_deleting_an_account_removes_its_studio_rows_and_files_on_myisam(): void
    {
        $ceo = $this->person('CEO');
        $other = $this->person('CEO');
        // Como no DEV (dump de prod): MyISAM, sem FK, a cascata não existe.
        // Uma tabela temporária com o mesmo nome tapa a verdadeira nesta ligação.
        $ddl = (array) \Illuminate\Support\Facades\DB::selectOne('SHOW CREATE TABLE marketing_studio_generations');
        $ddl = preg_replace('/^\s*CONSTRAINT [^\n]*\n/m', '', (string) end($ddl));
        $ddl = preg_replace('/,\s*\)\s*ENGINE/', "\n) ENGINE", $ddl);
        $ddl = preg_replace('/ENGINE=\w+/', 'ENGINE=MyISAM', str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $ddl));
        \Illuminate\Support\Facades\DB::statement($ddl);
        $shown = (array) \Illuminate\Support\Facades\DB::selectOne('SHOW CREATE TABLE marketing_studio_generations');
        $this->assertStringContainsString('ENGINE=MyISAM', (string) end($shown));
        $this->assertStringNotContainsString('FOREIGN KEY', (string) end($shown));

        try {
            $mine = $this->ask($ceo, ['variations' => 2])->assertStatus(202)->json('id');
            $deleted = $this->ask($ceo)->json('id');
            $this->actingAs($ceo)->deleteJson(route('marketing-studio.destroy', $deleted))->assertOk();
            $theirs = $this->ask($other)->json('id');
            $theirFiles = MarketingStudioGeneration::findOrFail($theirs)->files;
            $this->assertCount(3, Storage::disk('private')->allFiles());

            $ceo->delete();

            $this->assertSame(0, MarketingStudioGeneration::withTrashed()->where('user_id', $ceo->id)->count());
            $this->assertSame([], Storage::disk('private')->allFiles('marketing-studio/'.$ceo->id));
            $this->assertFalse(Storage::disk('private')->exists('marketing-studio/'.$ceo->id));
            $this->assertNotNull(MarketingStudioGeneration::find($theirs));
            Storage::disk('private')->assertExists($theirFiles[0]);
            $this->assertNull(MarketingStudioGeneration::withTrashed()->find($mine));
        } finally {
            \Illuminate\Support\Facades\DB::statement('DROP TEMPORARY TABLE IF EXISTS marketing_studio_generations');
        }
    }

    // ------------------------------------------------------------ Azure (Http::fake)

    public function test_the_azure_generator_calls_generations_or_edits_and_maps_errors(): void
    {
        config(['services.marketing_studio.image' => [
            'endpoint' => 'https://studio.openai.azure.com/', 'api_key' => 'secret-key',
            'deployment' => 'gpt-image-1', 'api_version' => '2025-04-01-preview', 'quality' => 'medium', 'timeout' => 60,
        ]]);
        $png = base64_encode(self::png());
        Http::fake([
            'studio.openai.azure.com/openai/deployments/gpt-image-1/images/generations*' => Http::response(['data' => [['b64_json' => $png], ['b64_json' => $png]]]),
            'studio.openai.azure.com/openai/deployments/gpt-image-1/images/edits*' => Http::sequence()
                ->push(['data' => [['b64_json' => $png]]])
                ->push(['error' => ['code' => 'content_policy_violation']], 400)
                ->push([], 429),
        ]);
        $generator = new AzureOpenAIImageGenerator;

        $this->assertCount(2, $generator->generate('prompt', 2, '1024x1024'));
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/images/generations?api-version=2025-04-01-preview')
            && $r->header('api-key') === ['secret-key'] && $r['n'] === 2 && $r['size'] === '1024x1024' && $r['quality'] === 'medium');

        $reference = public_path(MarketingStudioService::MIDA_REFERENCE);
        $this->assertCount(1, $generator->generate('prompt', 1, '1024x1536', [$reference]));
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/images/edits') && $r->isMultipart());

        foreach ([AzureOpenAIImageGenerator::REFUSED_MESSAGE, AzureOpenAIImageGenerator::RATE_LIMITED_MESSAGE] as $message) {
            try {
                $generator->generate('prompt', 1, '1024x1536', [$reference]);
                $this->fail('expected a refusal');
            } catch (RuntimeException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function test_f2_f3_the_azure_generator_keeps_only_real_images_and_never_more_than_asked(): void
    {
        config(['services.marketing_studio.image' => [
            'endpoint' => 'https://studio.openai.azure.com/', 'api_key' => 'secret-key',
            'deployment' => 'gpt-image-1', 'api_version' => '2025-04-01-preview', 'quality' => 'medium', 'timeout' => 60,
        ]]);
        $png = base64_encode(self::png());
        Http::fake([
            'studio.openai.azure.com/*' => Http::sequence()
                ->push(['data' => [['b64_json' => base64_encode('not an image')]]])
                ->push(['data' => [['b64_json' => base64_encode('junk')], ['b64_json' => $png], ['b64_json' => $png], ['b64_json' => $png]]]),
        ]);
        $generator = new AzureOpenAIImageGenerator;

        try {
            $generator->generate('prompt', 1, '1024x1024');
            $this->fail('expected a failure');
        } catch (RuntimeException $e) {
            $this->assertSame(AzureOpenAIImageGenerator::FAILED_MESSAGE, $e->getMessage());
        }

        $this->assertSame([self::png(), self::png()], $generator->generate('prompt', 2, '1024x1024'));
    }

    // ------------------------------------------------- LF-101136 segunda via

    private function twoProviders(): void
    {
        config(['services.marketing_studio.image' => [
            'endpoint' => 'https://studio.openai.azure.com/', 'api_key' => 'secret-key',
            'deployment' => 'gpt-image-1-5', 'api_version' => '2025-04-01-preview', 'quality' => 'medium', 'timeout' => 60,
        ]]);
        config(['services.marketing_studio.image_fallback' => [
            'endpoint' => 'https://backup.services.ai.azure.com/', 'api_key' => 'backup-key',
            'deployment' => 'flux-2-pro', 'api_version' => '2025-04-01-preview', 'quality' => '', 'timeout' => 60, 'max_n' => 1,
        ]]);
    }

    private function realGenerator(): ImageGenerator
    {
        // O setUp liga um falso; aqui quer-se o que o AppServiceProvider liga.
        $this->app->forgetInstance(ImageGenerator::class);
        $this->app->offsetUnset(ImageGenerator::class);
        (new \App\Providers\AppServiceProvider($this->app))->register();

        return $this->app->make(ImageGenerator::class);
    }

    public function test_lf101136_without_a_fallback_deployment_the_studio_binds_todays_generator(): void
    {
        $this->assertSame('', config('services.marketing_studio.image_fallback.deployment'), 'the default is no second provider');
        $this->assertInstanceOf(AzureOpenAIImageGenerator::class, $this->realGenerator());

        $this->twoProviders();
        $this->assertInstanceOf(FallbackImageGenerator::class, $this->realGenerator());
    }

    public function test_lf101136_the_fallback_is_used_on_timeout_5xx_and_429(): void
    {
        $this->twoProviders();
        $png = base64_encode(self::png());
        $calls = 0;
        Http::fake([
            'studio.openai.azure.com/*' => function ($request) use (&$calls) {
                return match (++$calls) {
                    1 => Http::failedConnection('timed out')($request),
                    2 => Http::response(['error' => ['code' => 'server_error']], 503),
                    default => Http::response([], 429),
                };
            },
            'backup.services.ai.azure.com/openai/deployments/flux-2-pro/images/generations*' => Http::response(['data' => [['b64_json' => $png]]]),
        ]);
        $generator = $this->realGenerator();

        foreach (['timeout', '503', '429'] as $case) {
            $this->assertSame([self::png()], $generator->generate('prompt', 2, '1024x1024'), $case);
            $this->assertSame('flux-2-pro', $generator->lastModel(), $case);
        }

        // A segunda via: a sua chave, uma imagem por pedido, sem `quality`.
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'backup.services.ai.azure.com')
            && $r->header('api-key') === ['backup-key'] && $r['n'] === 1 && ! isset($r['quality']));
        Http::assertSentCount(6);
    }

    public function test_lf101136_the_fallback_is_not_used_when_the_primary_answers_or_refuses(): void
    {
        $this->twoProviders();
        $png = base64_encode(self::png());
        Http::fake([
            'studio.openai.azure.com/*' => Http::sequence()
                ->push(['data' => [['b64_json' => $png], ['b64_json' => $png]]])
                ->push(['error' => ['code' => 'content_policy_violation']], 400)
                ->push(['error' => ['code' => 'invalid_request']], 400),
            'backup.services.ai.azure.com/*' => Http::response(['data' => [['b64_json' => $png]]]),
        ]);
        $generator = $this->realGenerator();

        $this->assertCount(2, $generator->generate('prompt', 2, '1024x1024'));
        $this->assertSame('gpt-image-1-5', $generator->lastModel());

        foreach ([AzureOpenAIImageGenerator::REFUSED_MESSAGE, AzureOpenAIImageGenerator::FAILED_MESSAGE] as $message) {
            try {
                $generator->generate('prompt', 1, '1024x1024');
                $this->fail('expected '.$message);
            } catch (RuntimeException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }

        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'backup.services.ai.azure.com'));
    }

    public function test_lf101136_with_both_providers_down_the_fallback_message_reaches_the_screen(): void
    {
        $this->twoProviders();
        Http::fake([
            'studio.openai.azure.com/*' => Http::response([], 429),
            'backup.services.ai.azure.com/*' => Http::response([], 503),
        ]);

        try {
            $this->realGenerator()->generate('prompt', 1, '1024x1024');
            $this->fail('expected a failure');
        } catch (RuntimeException $e) {
            $this->assertSame(AzureOpenAIImageGenerator::FAILED_MESSAGE, $e->getMessage());
        }
        Http::assertSentCount(2);
    }

    public function test_lf101136_a_request_drawn_by_the_fallback_records_the_fallback_model(): void
    {
        $this->twoProviders();
        $png = base64_encode(self::png('1024x1024'));
        Http::fake([
            'studio.openai.azure.com/*' => Http::response(['error' => ['code' => 'server_error']], 500),
            'backup.services.ai.azure.com/*' => Http::response(['data' => [['b64_json' => $png]]]),
        ]);
        $this->realGenerator();
        $ceo = $this->person('CEO');

        $id = $this->ask($ceo)->assertStatus(202)->json('id');

        $row = MarketingStudioGeneration::findOrFail($id);
        $this->assertSame('completed', $row->status);
        $this->assertSame('flux-2-pro', $row->model);
        $this->assertCount(1, $row->files);
    }

    public function test_lf101136_an_unconfigured_primary_goes_straight_to_the_fallback(): void
    {
        $this->twoProviders();
        config(['services.marketing_studio.image.api_key' => '']);
        Http::fake(['backup.services.ai.azure.com/*' => Http::response(['data' => [['b64_json' => base64_encode(self::png())]]])]);
        $generator = $this->realGenerator();
        $this->assertTrue($generator->available());
        $this->assertSame('flux-2-pro', $generator->model(), 'the reservation names the model that will draw');
        $ceo = $this->person('CEO');

        $id = $this->ask($ceo)->assertStatus(202)->json('id');

        $row = MarketingStudioGeneration::findOrFail($id);
        $this->assertSame('completed', $row->status);
        $this->assertSame('flux-2-pro', $row->model, 'reserved and recorded under the model that can draw');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'studio.openai.azure.com'));
    }

    public function test_lf101136_a_fallback_without_a_key_leaves_the_primary_error_and_calls_nothing_else(): void
    {
        $this->twoProviders();
        config(['services.marketing_studio.image_fallback.api_key' => '']);
        Http::fake([
            'studio.openai.azure.com/*' => Http::response(['error' => ['code' => 'server_error']], 503),
            'backup.services.ai.azure.com/*' => Http::response(['data' => [['b64_json' => base64_encode(self::png())]]]),
        ]);

        try {
            $this->realGenerator()->generate('prompt', 1, '1024x1024');
            $this->fail('expected a failure');
        } catch (RuntimeException $e) {
            $this->assertSame(AzureOpenAIImageGenerator::FAILED_MESSAGE, $e->getMessage());
        }
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'backup.services.ai.azure.com'));
    }

    public function test_lf101136_the_time_limit_covers_both_providers(): void
    {
        $this->twoProviders();
        config(['services.marketing_studio.image.timeout' => 600, 'services.marketing_studio.image_fallback.timeout' => 400]);
        Http::fake(['studio.openai.azure.com/*' => Http::response(['data' => [['b64_json' => base64_encode(self::png())]]])]);
        $this->realGenerator();
        $ceo = $this->person('CEO');

        try {
            set_time_limit(30);
            $row = app(MarketingStudioService::class)->request($ceo, ['format' => 'post', 'prompt' => 'Com limite', 'variations' => 1]);
            app(MarketingStudioService::class)->generate($row->id, $row->generation);
            // 600 (primário) + 400 (segunda via) + 60
            $this->assertSame(1060, (int) ini_get('max_execution_time'));
        } finally {
            set_time_limit(0);
        }
    }

    // ------------------------------------------------- LF-101156 segunda via: custo, aviso, .env.example

    public function test_lf101156_a_request_drawn_by_the_fallback_costs_the_fallback_price(): void
    {
        $png = base64_encode(self::png('1024x1024'));
        foreach ([[0.5, 0.5], [0, 0.25]] as [$configured, $expected]) {
            $this->twoProviders();
            config(['services.marketing_studio.image_fallback.cost_per_image_eur' => $configured]);
            Http::fake([
                'studio.openai.azure.com/*' => Http::response(['error' => ['code' => 'server_error']], 503),
                'backup.services.ai.azure.com/*' => Http::response(['data' => [['b64_json' => $png]]]),
            ]);
            $this->realGenerator();

            $id = $this->ask($this->person('CEO'))->assertStatus(202)->json('id');

            $row = MarketingStudioGeneration::findOrFail($id);
            $this->assertSame('completed', $row->status);
            $this->assertSame('flux-2-pro', $row->model);
            // configurado = esse; vazio = o mais caro da tabela (high/portrait 0,25), nunca o medium do primário (0,042).
            $this->assertEqualsWithDelta($expected, (float) $row->estimated_cost_eur, 1e-9, "fallback price {$configured}");
        }
    }

    public function test_lf101156_a_request_drawn_by_the_primary_keeps_todays_price(): void
    {
        $this->twoProviders();
        config(['services.marketing_studio.image_fallback.cost_per_image_eur' => 0.5]);
        Http::fake(['studio.openai.azure.com/*' => Http::response(['data' => [['b64_json' => base64_encode(self::png('1024x1024'))]]])]);
        $this->realGenerator();

        $id = $this->ask($this->person('CEO'))->assertStatus(202)->json('id');

        $row = MarketingStudioGeneration::findOrFail($id);
        $this->assertSame('gpt-image-1-5', $row->model);
        $this->assertEqualsWithDelta(0.042, (float) $row->estimated_cost_eur, 1e-9, 'medium/square, as today');
    }

    public function test_lf101156_the_ceiling_reserves_the_dearer_provider_until_it_is_known_which_draws(): void
    {
        $this->twoProviders();
        config(['services.marketing_studio.image_fallback.cost_per_image_eur' => 0.5]);
        $studio = fn () => app(MarketingStudioService::class);

        $this->realGenerator();
        $this->assertEqualsWithDelta(1.0, $studio()->reservedCost('post', 2), 1e-9, 'max(2×0,042, 2×0,5)');

        config(['services.marketing_studio.image_fallback.cost_per_image_eur' => 0.01]);
        $this->assertEqualsWithDelta(0.084, $studio()->reservedCost('post', 2), 1e-9, 'a cheaper fallback never lowers the reservation');

        config(['services.marketing_studio.image.api_key' => '', 'services.marketing_studio.image_fallback.cost_per_image_eur' => 0.5]);
        $this->realGenerator();
        $this->assertEqualsWithDelta(1.0, $studio()->reservedCost('post', 2), 1e-9, 'only the fallback can draw: its price');

        // Sem segunda via: o de sempre.
        config(['services.marketing_studio.image_fallback.deployment' => '', 'services.marketing_studio.image.api_key' => 'secret-key']);
        $this->realGenerator();
        $this->assertEqualsWithDelta(0.084, $studio()->reservedCost('post', 2), 1e-9);

        // E o teto recusa o que só cabia com o preço do primário.
        config(['services.marketing_studio.image_fallback.deployment' => 'flux-2-pro']);
        $this->realGenerator();
        $this->setting(MarketingStudioAccess::BUDGET_KEY, '0.10', 'string');
        $this->ask($this->person('CEO'), ['variations' => 2])->assertStatus(422)->assertJsonPath('errors.studio.0', MarketingStudioService::BUDGET_MESSAGE);
        $this->assertSame(0, MarketingStudioGeneration::count());
    }

    public function test_lf101156_a_half_configured_fallback_is_logged_by_name_never_by_value(): void
    {
        $this->twoProviders();
        config(['services.marketing_studio.image_fallback.api_key' => '', 'services.marketing_studio.image_fallback.endpoint' => '']);
        Http::fake(['studio.openai.azure.com/*' => Http::response(['error' => ['code' => 'server_error']], 503)]);
        \Illuminate\Support\Facades\Log::spy();

        try {
            $this->realGenerator()->generate('prompt', 1, '1024x1024');
            $this->fail('expected the primary failure');
        } catch (RuntimeException $e) {
            $this->assertSame(AzureOpenAIImageGenerator::FAILED_MESSAGE, $e->getMessage(), 'the same error as before');
        }

        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
            return str_contains($message, 'fallback is not fully configured')
                && $context['missing'] === ['services.marketing_studio.image_fallback.endpoint', 'services.marketing_studio.image_fallback.api_key']
                && ! str_contains(json_encode($context), 'secret-key');
        })->once();
    }

    public function test_lf101156_env_example_lists_every_fallback_variable(): void
    {
        preg_match_all('/MARKETING_STUDIO_IMAGE_FALLBACK_[A-Z_]+/', file_get_contents(config_path('services.php')), $m);
        $keys = array_values(array_unique($m[0]));
        $this->assertCount(8, $keys, 'premise: the 7 of LF-101136 + the cost of LF-101156');
        $example = file_get_contents(base_path('.env.example'));
        foreach ($keys as $key) {
            $this->assertMatchesRegularExpression('/^#?\s*'.$key.'=/m', $example, $key.' missing from .env.example');
        }
    }
}
