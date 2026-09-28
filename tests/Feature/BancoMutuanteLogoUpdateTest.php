<?php

namespace Tests\Feature;

use App\Models\BankContact;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1103 — changing a bank's logo from the edit form.
 *
 * The form used a real PATCH; with a file picked Inertia sends multipart, which
 * PHP does not parse on PATCH, so the request arrived empty ("bank name é
 * obrigatório") and nothing was saved — not the logo, not the other fields —
 * with no error on screen. The form now POSTs with `_method=patch`.
 */
class BancoMutuanteLogoUpdateTest extends TestCase
{
    use RefreshDatabase;

    private const PAGE = 'resources/js/Pages/BancosMutuantes/Index.jsx';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolesSeeder::class);
        Role::findOrCreate('CreditManager', 'web');
    }

    private function creditManager(): User
    {
        $user = User::factory()->create();
        $user->assignRole('CreditManager');
        return $user;
    }

    public function test_logo_picked_in_the_edit_form_is_saved_together_with_the_other_fields(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('bancos/old.png', 'old');

        $bank = BankContact::create(['bank_name' => 'Banco Teste', 'logo' => '/storage/bancos/old.png']);

        $this->actingAs($this->creditManager())
            ->post(route('bancos-mutuantes.update', $bank->id), [
                '_method' => 'patch',
                'bank_name' => 'Banco Teste',
                'gestor_nome' => 'Gestor Novo',
                'horario' => ['diaDe' => 'segunda-feira', 'horaDe1' => '09:00:00'],
                'rates' => [['tipo' => 'TAN Fixa', 'anos' => '2 anos', 'valor' => '3,1%']],
                'logo' => UploadedFile::fake()->image('novo.png', 200, 200),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('bancos-mutuantes.index'));

        $bank->refresh();
        $this->assertSame('Gestor Novo', $bank->gestor_nome);
        $this->assertStringStartsWith('/storage/bancos/', $bank->logo);
        $this->assertNotSame('/storage/bancos/old.png', $bank->logo);
        Storage::disk('public')->assertExists(str_replace('/storage/', '', $bank->logo));
        Storage::disk('public')->assertMissing('bancos/old.png');
        $this->assertSame(['TAN Fixa'], $bank->rates()->pluck('tipo')->all());
    }

    public function test_edit_form_submits_as_post_with_method_spoofing_so_the_file_is_parsed(): void
    {
        // Tripwire for the frontend half: the HTTP test above passes whatever
        // verb the page uses, because the test client never goes through PHP's
        // multipart parser. Walked in the browser on 11/09 (before: silent
        // validation error; after: saved).
        $source = file_get_contents(base_path(self::PAGE));

        $this->assertStringContainsString('_method: "patch"', $source);
        $this->assertMatchesRegularExpression(
            '/post\(route\("bancos-mutuantes\.update", bank\.id\), \{[^}]*forceFormData: true/',
            $source
        );
        $this->assertStringNotContainsString('patch(route("bancos-mutuantes.update"', $source);
    }
}
