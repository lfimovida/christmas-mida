<?php

namespace Tests\Feature;

use App\Models\BankContact;
use App\Support\BankNameMatcher;
use App\Support\CreditIntermediary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * LF-100167 — the credit-intermediary legal disclosure has ONE source.
 *
 * The sentence naming the mutuantes L&F holds a contrato de vinculação with is
 * a statement registered with the Banco de Portugal under n.º 0007611. It used
 * to be typed by hand in three unrelated files — the public footer, the
 * "Informação ao Consumidor" box and the email footer — and it drifted twice:
 * Novo Banco was missing from all three while the site advertised a product
 * sold exclusively through it, and the platform's own bank registry spelled
 * Bankinter three different ways.
 *
 * What made that dangerous was not the copying, it was the silence. Nothing
 * compared the three surfaces, so the only way to notice was to read them side
 * by side. These tests are the comparison.
 *
 * The direction of the registry check is deliberate and asymmetric: every
 * disclosed lender must exist in the operational registry, but a registered
 * bank absent from the disclosure is NOT an error. Eurobic/Abanca sits in the
 * `banks` table and is not a mutuante; whether it should be is a question for
 * L&F, not something a test should decide.
 */
class CreditIntermediaryDisclosureTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The public pages that render GuestFooter and therefore need the shared
     * prop. Token-gated public pages (the docs upload and the bank choice) also
     * render it, but they need a whole proposal fixture to reach; the risk this
     * covers — a controller that passes no props of its own — is identical on
     * the routes below, which is why they are the ones enumerated.
     *
     * @return array<string, array{string}>
     */
    public static function publicRouteProvider(): array
    {
        return [
            'homepage' => ['welcome'],
            'financiamento' => ['financiamento'],
            'sobre' => ['about'],
            'recrutamento' => ['recrutamento'],
            'condições gerais' => ['terms-of-use'],
            'política de privacidade' => ['privacy-policy'],
            'cookies' => ['cookies'],
            'imobiliário' => ['real-estate'],
            'simulador' => ['simulate'],
        ];
    }

    /**
     * The guard the card exists for: the site and the emails must make the same
     * declaration. Before this, the two strings were maintained independently
     * and were only "identical" by hand.
     */
    public function test_the_site_and_the_email_disclose_the_same_lenders(): void
    {
        $sentence = CreditIntermediary::lendersSentence();
        $this->assertNotSame('', $sentence, 'The lender list is empty — the disclosure would render blank.');

        $email = View::make('emails.password-reset', [
            'user' => (object) ['name' => 'Ana', 'email' => 'ana@example.com'],
            'url' => 'https://app.example.com/reset/abc',
        ])->render();

        $this->assertStringContainsString($sentence, $email);
        $this->assertStringContainsString(config('credit_intermediary.bdp_registration_number'), $email);
        $this->assertStringContainsString(config('credit_intermediary.nif'), $email);
        $this->assertStringContainsString(config('credit_intermediary.address'), $email);

        // The site side is a React component, so what is assertable server-side
        // is that it receives exactly the same values the email rendered.
        $this->get(route('financiamento'))->assertInertia(
            fn (AssertableInertia $page) => $page
                ->where('creditIntermediary.lendersSentence', $sentence)
                ->where('creditIntermediary.bdpRegistrationNumber', config('credit_intermediary.bdp_registration_number'))
                ->where('creditIntermediary.nif', config('credit_intermediary.nif'))
                ->where('creditIntermediary.address', config('credit_intermediary.address'))
                ->where('creditIntermediary.addressFull', config('credit_intermediary.address_full'))
        );
    }

    /**
     * Every disclosed lender must be a bank the platform can actually reach.
     *
     * This is what would have caught the Novo Banco drift from the other side:
     * it was named in the disclosure as a mutuante while not existing in
     * bank_contacts at all, so no process could be sent to it.
     *
     * Comparison goes through BankNameMatcher because the two vocabularies
     * never agreed — the disclosure says "Caixa Central – Caixa Central de
     * Crédito Agrícola Mútuo, C.R.L." and the registry says "CA".
     */
    public function test_every_disclosed_lender_exists_in_the_operational_registry(): void
    {
        $registry = BankContact::query()
            ->pluck('bank_name')
            ->map(fn (?string $name) => BankNameMatcher::canonical($name))
            ->filter()
            ->unique()
            ->all();

        $this->assertNotEmpty($registry, 'bank_contacts is empty — the check below would pass vacuously.');

        foreach (CreditIntermediary::lenders() as $lender) {
            $code = BankNameMatcher::canonical($lender);

            $this->assertContains(
                $code,
                $registry,
                "The disclosure names «{$lender}» as a mutuante, but no bank in bank_contacts resolves to {$code}. "
                . 'Either the contrato de vinculação is not reflected in the platform, or the lender was removed '
                . 'from the registry without being removed from the legal list.'
            );
        }
    }

    /**
     * A lender whose registered legal name the matcher cannot resolve would
     * fall back to its own normalised name and silently never match anything —
     * the check above would still pass for the others and hide it. Crédito
     * Agrícola was exactly this case: its registered name repeats "Caixa
     * Central" and matched none of the everyday aliases.
     */
    public function test_every_disclosed_lender_resolves_to_a_known_bank_code(): void
    {
        $known = array_keys(BankNameMatcher::ALIASES);

        foreach (CreditIntermediary::lenders() as $lender) {
            $this->assertContains(
                BankNameMatcher::canonical($lender),
                $known,
                "BankNameMatcher does not recognise «{$lender}» by its registered legal name. "
                . 'Add it to the aliases of the bank it belongs to, or comparisons against it will never match.'
            );
        }
    }

    /**
     * The disclosure must reach every public page that renders the footer.
     *
     * There is deliberately no fallback copy in the JSX — a default list in a
     * component is the duplication this card removed — so a page that does not
     * receive the prop renders no disclosure at all. This is the net under that
     * decision.
     */
    #[DataProvider('publicRouteProvider')]
    public function test_public_pages_receive_the_disclosure(string $routeName): void
    {
        $this->get(route($routeName))
            ->assertSuccessful()
            ->assertInertia(
                fn (AssertableInertia $page) => $page
                    ->where('creditIntermediary.lendersSentence', CreditIntermediary::lendersSentence())
            );
    }

    /**
     * The public 404 renders the footer too, and it is rendered from the
     * exception handler in bootstrap/app.php — OUTSIDE the Inertia middleware,
     * so it receives none of the shared props and has to be passed the
     * disclosure explicitly (the same reason Private404 re-passes `auth`).
     *
     * Measured while writing this: before that was fixed, every Public404
     * response carried "props": [].
     */
    public function test_the_public_404_receives_the_disclosure(): void
    {
        $this->get('/uma-rota-que-nao-existe')
            ->assertNotFound()
            ->assertInertia(
                fn (AssertableInertia $page) => $page
                    ->component('Errors/Public404')
                    ->where('creditIntermediary.lendersSentence', CreditIntermediary::lendersSentence())
            );
    }

    /**
     * The fourth copy of this list, in short-code form.
     *
     * resources/js/lib/simulationMap.js calls SIM_DEFAULT_BANKS "os mutuantes
     * com quem a L&F tem contrato de vinculação" and uses it for the columns a
     * new simulation scenario starts with. It is not fed from the config —
     * legal text should not silently re-shape a gestor's working screen — but
     * if the two ever disagree, one of them is lying about what a mutuante is.
     */
    public function test_the_simulation_map_default_columns_are_all_disclosed_lenders(): void
    {
        $js = file_get_contents(resource_path('js/lib/simulationMap.js'));
        $this->assertIsString($js);

        preg_match('/export const SIM_DEFAULT_BANKS\s*=\s*\[(.*?)\]/s', $js, $m);
        $this->assertNotEmpty($m, 'SIM_DEFAULT_BANKS not found — this test needs updating, not deleting.');

        preg_match_all('/"([^"]+)"|\'([^\']+)\'/', $m[1], $codes);
        $columns = array_values(array_filter(array_merge($codes[1], $codes[2])));
        $this->assertNotEmpty($columns);

        $lenders = CreditIntermediary::canonicalLenderCodes();

        foreach ($columns as $column) {
            $this->assertContains(
                BankNameMatcher::canonical($column),
                $lenders,
                "SIM_DEFAULT_BANKS offers «{$column}» as a default simulation column, but it is not in the "
                . 'legal list of mutuantes. Either a contrato de vinculação ended and the disclosure was updated '
                . 'without the simulation map, or the column should not be there.'
            );
        }
    }

    /**
     * No hand-typed copy of the lender list may exist in the front end.
     *
     * This card removed three copies and put them behind one config. A fourth
     * appeared the very next day, in the Mapa de Simulações PDF (#218), already
     * missing Novo Banco — on a document that goes to the client, whose only
     * table column, in a Crédito ao Consumo, is NOVOBANCO. Nothing caught it:
     * the tests above are PHP and the copy was a JSX constant.
     *
     * So the guard is a grep. Any JS file naming a registered lender is either
     * reading the shared `creditIntermediary` prop — in which case it does not
     * need the name — or it is the next divergence.
     */
    public function test_no_javascript_file_hardcodes_the_lender_list(): void
    {
        // Two lenders are enough to identify the sentence and cheap to scan for;
        // the registered legal names appear nowhere else in the front end.
        $needles = ['Caixa Geral de Depósitos, S.A.', 'Unión de Créditos Inmobiliarios'];

        $offenders = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('js'), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            if (! in_array($file->getExtension(), ['js', 'jsx'], true)) {
                continue;
            }
            $contents = file_get_contents($file->getPathname());
            foreach ($needles as $needle) {
                if (str_contains($contents, $needle)) {
                    $offenders[] = str_replace(resource_path('js') . '/', '', $file->getPathname());
                    break;
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "A lista de mutuantes está escrita à mão em: " . implode(', ', $offenders)
            . '. É uma declaração registada no Banco de Portugal e tem de vir da prop partilhada '
            . '`creditIntermediary` (config/credit_intermediary.php), não de uma constante no componente.'
        );
    }
}
