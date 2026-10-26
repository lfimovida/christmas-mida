<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1493 — cartão de visita do agente: disco privado, nome aleatório, rota
 * autenticada; vê-o o próprio e quem abre a ficha (DE/DDJ só na sua equipa).
 */
class BusinessCardTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\xf8\xff\xff?\x00\x05\xfe\x02\xfe\xa7\x9a\xa0\xa0\x00\x00\x00\x00IEND\xaeB`\x82";

    private User $ceo;
    private User $de;
    private User $mine;
    private User $peer;
    private User $otherDe;
    private User $theirs;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        foreach (array_merge(['TeamDirector', 'SuperAdmin'], array_keys(\App\Http\Controllers\StaffController::ROLE_RANKS)) as $r) {
            Role::findOrCreate($r, 'web');
        }
        $this->ceo = $this->person('CEO');
        $this->de = $this->person('TeamDirector');
        $this->mine = $this->person('Consultant', $this->de);
        $this->peer = $this->person('Consultant', $this->de);
        $this->otherDe = $this->person('TeamDirector');
        $this->theirs = $this->person('Consultant', $this->otherDe);
    }

    private function person(string $role, ?User $sup = null): User
    {
        $u = User::factory()->create();
        $u->forceFill(['supervisor_id' => $sup?->id])->save();
        $u->assignRole($role);

        return $u->fresh();
    }

    private function png(string $name = 'c.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, self::PNG);
    }

    public function test_owner_uploads_and_file_is_private_with_random_name(): void
    {
        $this->actingAs($this->mine)->post(route('business-card.store', $this->mine->id), ['business_card' => $this->png('o-meu-nome.png')])
            ->assertSessionHasNoErrors();

        $path = $this->mine->fresh()->business_card_path;
        $this->assertStringStartsWith('business-cards/', $path);
        $this->assertStringNotContainsString('o-meu-nome', $path);
        Storage::disk('private')->assertExists($path);
        $this->assertFalse(Storage::disk('public')->exists($path));

        $this->actingAs($this->mine)->get(route('business-card.show', $this->mine->id))
            ->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_content_is_checked_by_bytes_not_extension(): void
    {
        $fake = UploadedFile::fake()->createWithContent('falso.png', '<?php echo 1;');
        $this->actingAs($this->mine)->post(route('business-card.store', $this->mine->id), ['business_card' => $fake])
            ->assertSessionHasErrors('business_card');
        $svg = UploadedFile::fake()->createWithContent('x.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>');
        $this->actingAs($this->mine)->post(route('business-card.store', $this->mine->id), ['business_card' => $svg])
            ->assertSessionHasErrors('business_card');
        $this->assertNull($this->mine->fresh()->business_card_path);
    }

    public function test_pdf_is_accepted_and_oversize_refused(): void
    {
        $pdf = UploadedFile::fake()->createWithContent('c.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        $this->actingAs($this->mine)->post(route('business-card.store', $this->mine->id), ['business_card' => $pdf])
            ->assertSessionHasNoErrors();
        $this->assertStringEndsWith('.pdf', $this->mine->fresh()->business_card_path);

        $big = UploadedFile::fake()->createWithContent('g.png', self::PNG.str_repeat('0', 6 * 1024 * 1024));
        $this->actingAs($this->mine)->post(route('business-card.store', $this->mine->id), ['business_card' => $big])
            ->assertSessionHasErrors('business_card');
    }

    public function test_replacing_removes_the_old_file(): void
    {
        $this->actingAs($this->mine)->post(route('business-card.store', $this->mine->id), ['business_card' => $this->png()]);
        $old = $this->mine->fresh()->business_card_path;
        $this->actingAs($this->mine)->post(route('business-card.store', $this->mine->id), ['business_card' => $this->png()]);
        $new = $this->mine->fresh()->business_card_path;
        $this->assertNotSame($old, $new);
        Storage::disk('private')->assertMissing($old);
        Storage::disk('private')->assertExists($new);
    }

    public function test_deleting_the_user_removes_the_file(): void
    {
        $this->actingAs($this->mine)->post(route('business-card.store', $this->mine->id), ['business_card' => $this->png()]);
        $path = $this->mine->fresh()->business_card_path;
        $this->mine->fresh()->delete();
        Storage::disk('private')->assertMissing($path);
    }

    public function test_remove_clears_column_and_file(): void
    {
        $this->actingAs($this->mine)->post(route('business-card.store', $this->mine->id), ['business_card' => $this->png()]);
        $path = $this->mine->fresh()->business_card_path;
        $this->actingAs($this->mine)->delete(route('business-card.destroy', $this->mine->id))->assertSessionHasNoErrors();
        $this->assertNull($this->mine->fresh()->business_card_path);
        Storage::disk('private')->assertMissing($path);
    }

    public function test_who_sees_it(): void
    {
        $this->actingAs($this->mine)->post(route('business-card.store', $this->mine->id), ['business_card' => $this->png()]);
        $url = route('business-card.show', $this->mine->id);

        $this->actingAs($this->peer)->get($url)->assertForbidden();   // outro consultor
        $this->actingAs($this->otherDe)->get($url)->assertForbidden(); // DE de fora da equipa
        $this->actingAs($this->de)->get($url)->assertOk();            // DE da equipa
        $this->actingAs($this->ceo)->get($url)->assertOk();
        $this->actingAs($this->person('CreditTeamManager'))->get($url)->assertForbidden();
        $ctmDe = $this->person('CreditTeamManager');
        $ctmDe->assignRole('TeamDirector');
        $this->mine->forceFill(['supervisor_id' => $ctmDe->id])->save();
        $this->actingAs($ctmDe)->get($url)->assertForbidden();        // CTM+DE: a ficha também lhe está fechada
        $this->actingAs($this->person('SuperAdmin'))->get($url)->assertForbidden(); // sem papel de gestão não abre a ficha
        auth()->logout();
        $this->get($url)->assertRedirect();                          // anónimo
    }

    public function test_only_owner_or_ceo_can_change(): void
    {
        $post = fn (User $as) => $this->actingAs($as)->post(route('business-card.store', $this->mine->id), ['business_card' => $this->png()]);
        $post($this->peer)->assertForbidden();
        $post($this->de)->assertForbidden();
        $post($this->ceo)->assertSessionHasNoErrors();
        $this->assertNotNull($this->mine->fresh()->business_card_path);
        $this->actingAs($this->peer)->delete(route('business-card.destroy', $this->mine->id))->assertForbidden();
    }

    public function test_missing_file_is_404_and_unreadable_is_logged_500(): void
    {
        $this->actingAs($this->mine)->get(route('business-card.show', $this->mine->id))->assertNotFound();

        $this->mine->forceFill(['business_card_path' => 'business-cards/desaparecido.png'])->save();
        $this->actingAs($this->mine)->get(route('business-card.show', $this->mine->id))->assertNotFound();

        $this->actingAs($this->mine)->post(route('business-card.store', $this->mine->id), ['business_card' => $this->png()]);
        $path = $this->mine->fresh()->business_card_path;
        $disk = \Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class);
        $disk->shouldReceive('exists')->andReturn(true);
        $disk->shouldReceive('readStream')->andReturn(false);
        Storage::shouldReceive('disk')->with('private')->andReturn($disk);
        \Illuminate\Support\Facades\Log::shouldReceive('error')->once();
        $this->actingAs($this->mine)->get(route('business-card.show', $this->mine->id))->assertStatus(500);
    }

    public function test_path_is_never_in_the_ficha_payload(): void
    {
        $this->actingAs($this->mine)->post(route('business-card.store', $this->mine->id), ['business_card' => $this->png()]);
        $path = $this->mine->fresh()->business_card_path;
        $res = $this->actingAs($this->ceo)->get(route('staff.edit', $this->mine->id))->assertOk();
        $this->assertStringNotContainsString($path, $res->getContent());
        $res->assertSee('has_business_card', false);
    }
}
