<?php

namespace Database\Seeders;

use App\Models\BankContact;
use Illuminate\Database\Seeder;

/**
 * Upgrades the six default banks into full "Bancos Mutuantes" records for the
 * Gestão dos Bancos Mutuantes grid. The create_bank_contacts_table migration
 * already seeds short codes (CGD, BPI, SANTANDER, UCI, CA, BANKINTER); this
 * seeder matches those in place — giving each the display name, logo path and
 * standard rate rows — so it never duplicates the migration's rows. Idempotent.
 *
 * Logo files live at public/img/bancos/{slug}.png; until they exist the frontend
 * renders a brand-coloured wordmark fallback.
 */
class BancoMutuanteSeeder extends Seeder
{
    private const RATE_ROWS = [
        ['tipo' => 'TAN Fixa', 'anos' => '2 anos'],
        ['tipo' => 'TAN Fixa', 'anos' => '5 anos'],
        ['tipo' => 'TAN Fixa', 'anos' => '10 anos'],
        ['tipo' => 'TAN Variável', 'anos' => ''],
        ['tipo' => 'TAEG', 'anos' => ''],
    ];

    /**
     * migration short code => [display name, logo path]
     *
     * UCI and Bankinter have no logo file in public/img/bancos, so they seed
     * with a null logo and the frontend renders the wordmark fallback (LF-1103).
     */
    private const BANKS = [
        'CGD' => ['Caixa Geral de Depósitos', '/img/bancos/cgd.png'],
        'BPI' => ['Banco BPI', '/img/bancos/bpi.jpg'],
        'SANTANDER' => ['Santander', '/img/bancos/santander.png'],
        'UCI' => ['UCI', null],
        'CA' => ['Crédito Agrícola', '/img/bancos/credito-agricola.png'],
        'BANKINTER' => ['Bankinter', null],
    ];

    /** Logo paths a previous seeder run may have stored but whose files never existed. */
    private const BROKEN_LOGOS = [
        '/img/bancos/uci.png',
        '/img/bancos/bankinter.png',
    ];

    public function run(): void
    {
        foreach (self::BANKS as $code => [$displayName, $logo]) {
            // Match the migration's short code (case-insensitive) or the display
            // name already applied by a previous run of this seeder.
            $bank = BankContact::whereRaw('LOWER(bank_name) = ?', [strtolower($code)])
                ->orWhereRaw('LOWER(bank_name) = ?', [strtolower($displayName)])
                ->first();

            if (!$bank) {
                $bank = new BankContact();
            }

            $bank->bank_name = $displayName;
            if (in_array($bank->logo, self::BROKEN_LOGOS, true)) {
                $bank->logo = null; // heal paths seeded before LF-1103 whose files never existed
            }
            if (empty($bank->logo) && $logo !== null) {
                $bank->logo = $logo;
            }
            $bank->save();

            if ($bank->rates()->count() === 0) {
                foreach (self::RATE_ROWS as $i => $row) {
                    $bank->rates()->create([
                        'order' => $i,
                        'tipo' => $row['tipo'],
                        'anos' => $row['anos'],
                    ]);
                }
            }
        }
    }
}
