<?php

namespace Tests\Feature;

use App\Models\BankContact;
use Database\Seeders\BancoMutuanteSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-1103 — BancoMutuanteSeeder must never leave a bank pointing at a logo file
 * that does not exist (UCI / Bankinter), and must heal rows an earlier run left
 * with those paths, without touching logos uploaded through the app.
 */
class BancoMutuanteSeederTest extends TestCase
{
    use RefreshDatabase;

    private function bank(string $shortCode): BankContact
    {
        return BankContact::whereRaw('LOWER(bank_name) = ?', [strtolower($shortCode)])->firstOrFail();
    }

    public function test_broken_logo_paths_are_healed_and_uploaded_logos_are_kept(): void
    {
        // The create_bank_contacts_table migration already inserted the short codes.
        $this->bank('UCI')->update(['logo' => '/img/bancos/uci.png']);
        $this->bank('BANKINTER')->update(['logo' => '/img/bancos/bankinter.png']);
        $this->bank('CGD')->update(['logo' => '/storage/bancos/uploaded.png']);

        (new BancoMutuanteSeeder())->run();

        $this->assertNull($this->bank('UCI')->logo);
        $this->assertNull($this->bank('Bankinter')->logo);
        $this->assertSame('/storage/bancos/uploaded.png', $this->bank('Caixa Geral de Depósitos')->logo);
        $this->assertSame('/img/bancos/bpi.jpg', $this->bank('Banco BPI')->logo);

        foreach (['uci.png', 'bankinter.png'] as $file) {
            $this->assertFileDoesNotExist(public_path('img/bancos/' . $file));
        }
        foreach (BankContact::whereNotNull('logo')->where('logo', 'like', '/img/%')->pluck('logo') as $path) {
            $this->assertFileExists(public_path(ltrim($path, '/')), "Seeded logo {$path} has no file");
        }
    }

    public function test_running_twice_does_not_duplicate_banks_or_rates(): void
    {
        (new BancoMutuanteSeeder())->run();
        $banks = BankContact::count();

        (new BancoMutuanteSeeder())->run();

        $this->assertSame($banks, BankContact::count());
        $this->assertSame(5, $this->bank('UCI')->rates()->count());
    }
}
