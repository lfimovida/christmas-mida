<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\CreditSimulatorSettings;
use App\Services\Fine\FineExtractionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100232 — each bank bundles different costs into the Mapa de Simulações
 * "DPA" row (UCI: solicitadoria + Casa Pronta; Santander: five registos…).
 *
 * What these tests pin:
 *  - the five compositions L&F gave ship as defaults, keyed by canonical bank;
 *  - L&F edits them in the simulator settings page (and a form without the
 *    section does not wipe them);
 *  - the process detail page receives them for the DPA cell hint;
 *  - the FINE extraction prompt asks for the DPA parts, without the bank lists.
 */
class DpaCompositionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function admin(string $role = 'CEO'): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function settingsPayload(array $overrides = []): array
    {
        $defaults = CreditSimulatorSettings::defaults();

        return array_merge([
            'imt_hpp_continente' => $defaults['imt_hpp_continente'],
            'imt_confirmed' => false,
            'imt_confirmed_at' => null,
            'selo' => $defaults['selo'],
            'taeg_enabled' => $defaults['taeg_enabled'],
            'taeg_charges' => $defaults['taeg_charges'],
            'taeg_exemplo_representativo' => '',
            'show_total_cost_public' => true,
            'simulador_publico_ativo' => $defaults['simulador_publico_ativo'],
            'version' => CreditSimulatorSettings::version(),
        ], $overrides);
    }

    public function test_the_known_compositions_ship_as_defaults_keyed_by_canonical_bank(): void
    {
        $byBank = CreditSimulatorSettings::dpaCompositionsByBank();

        $this->assertSame(['CGD', 'BPI', 'SANTANDER', 'UCI', 'NOVOBANCO'], array_keys($byBank));
        $this->assertSame(['DPA'], $byBank['CGD']);
        $this->assertSame(['Serviço de solicitadoria', 'Casa Pronta'], $byBank['UCI']);
        $this->assertSame(['Formalização de escritura', 'Ortogra', 'DPA'], $byBank['NOVOBANCO']);
        $this->assertCount(5, $byBank['SANTANDER']);
        // Banks L&F has not described yet keep the generic DPA row.
        $this->assertArrayNotHasKey('CA', $byBank);
        $this->assertArrayNotHasKey('BANKINTER', $byBank);
    }

    public function test_the_ceo_edits_the_composition_and_it_is_matched_by_canonical_bank(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'dpa_composicao' => [
                    ['bank' => ' Novo Banco ', 'parts' => ['Formalização de escritura', ' Ortografia ', 'DPA']],
                    ['bank' => 'Crédito Agrícola', 'parts' => ['Registo predial']],
                ],
            ]))
            ->assertSessionHasNoErrors();

        $byBank = CreditSimulatorSettings::dpaCompositionsByBank();

        $this->assertSame(['NOVOBANCO', 'CA'], array_keys($byBank));
        $this->assertSame(['Formalização de escritura', 'Ortografia', 'DPA'], $byBank['NOVOBANCO']);
        $this->assertSame(['Registo predial'], $byBank['CA']);
        $this->assertSame('Novo Banco', CreditSimulatorSettings::all()['dpa_composicao'][0]['bank']);
    }

    public function test_a_form_without_the_section_keeps_the_stored_composition(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)
            ->post(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'dpa_composicao' => [['bank' => 'UCI', 'parts' => ['Casa Pronta']]],
            ]))
            ->assertSessionHasNoErrors();

        // An older cached form (no dpa_composicao key) saves the other sections.
        $this->actingAs($admin)
            ->post(route('admin.credit-simulator-settings.update'), $this->settingsPayload(['taeg_exemplo_representativo' => 'x']))
            ->assertSessionHasNoErrors();

        $this->assertSame(['UCI' => ['Casa Pronta']], CreditSimulatorSettings::dpaCompositionsByBank());
    }

    public function test_a_cached_form_without_the_section_does_not_freeze_the_defaults(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.credit-simulator-settings.update'), $this->settingsPayload(['taeg_exemplo_representativo' => 'x']))
            ->assertSessionHasNoErrors();

        // Nobody chose a list, so a later config change (e.g. fixing "Ortogra") must still apply.
        $this->assertFalse(
            \App\Models\CreditSimulatorSetting::where('key', 'dpa_composicao')->exists()
        );
    }

    public function test_the_page_sends_the_parts_as_text_and_they_are_split_on_the_server(): void
    {
        // What the settings page actually posts: useForm's transform() is not
        // reliable in @inertiajs/react 1.2, so the "a + b" text reaches the server.
        $this->actingAs($this->admin())
            ->post(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'dpa_composicao' => [
                    ['bank' => 'UCI', 'parts' => 'Serviço de solicitadoria + Casa Pronta'],
                    ['bank' => 'Crédito Agrícola', 'parts' => ' Registo predial ++ Casa Pronta '],
                ],
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame([
            'UCI' => ['Serviço de solicitadoria', 'Casa Pronta'],
            'CA' => ['Registo predial', 'Casa Pronta'],
        ], CreditSimulatorSettings::dpaCompositionsByBank());
    }

    public function test_blank_parts_text_is_refused(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'dpa_composicao' => [['bank' => 'UCI', 'parts' => ' + ']],
            ]))
            ->assertSessionHasErrors('dpa_composicao.0.parts');
    }

    public function test_saving_the_current_form_with_the_factory_list_does_not_freeze_it(): void
    {
        // The current page always sends the list it was given — the defaults
        // while nothing is stored. Saving another section must not store them.
        $factory = array_map(
            fn (array $row) => ['bank' => $row['bank'], 'parts' => implode(' + ', $row['parts'])],
            CreditSimulatorSettings::all()['dpa_composicao']
        );

        $this->actingAs($this->admin())
            ->post(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'taeg_exemplo_representativo' => 'x',
                'dpa_composicao' => $factory,
            ]))
            ->assertSessionHasNoErrors();

        $this->assertFalse(
            \App\Models\CreditSimulatorSetting::where('key', 'dpa_composicao')->exists()
        );
        $this->assertSame('x', CreditSimulatorSettings::all()['taeg_exemplo_representativo']);
    }

    public function test_a_bank_name_that_is_only_noise_is_refused(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'dpa_composicao' => [['bank' => 'Banco', 'parts' => ['DPA']]],
            ]))
            ->assertSessionHasErrors('dpa_composicao.0.bank');

        $this->assertFalse(
            \App\Models\CreditSimulatorSetting::where('key', 'dpa_composicao')->exists()
        );
    }

    public function test_two_rows_for_the_same_bank_are_refused(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'dpa_composicao' => [
                    ['bank' => 'NOVOBANCO', 'parts' => ['DPA']],
                    ['bank' => 'Novo Banco', 'parts' => ['Ortogra']],
                ],
            ]))
            ->assertSessionHasErrors('dpa_composicao.1.bank');

        $this->assertSame(['DPA'], CreditSimulatorSettings::dpaCompositionsByBank()['CGD']);
    }

    public function test_a_bank_without_parts_is_refused(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'dpa_composicao' => [['bank' => 'UCI', 'parts' => []]],
            ]))
            ->assertSessionHasErrors('dpa_composicao.0.parts');
    }

    public function test_a_credit_manager_cannot_change_the_composition(): void
    {
        $this->actingAs($this->admin('CreditManager'))
            ->post(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'dpa_composicao' => [['bank' => 'UCI', 'parts' => ['Outra coisa']]],
            ]));

        $this->assertSame(['Serviço de solicitadoria', 'Casa Pronta'], CreditSimulatorSettings::dpaCompositionsByBank()['UCI']);
    }

    public function test_the_process_detail_page_receives_the_compositions(): void
    {
        $this->seed(\Database\Seeders\RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $manager = $this->admin('CreditManager');

        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug' => 'funding-pending-validation',
                'name' => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }
        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => $manager->id,
            'stage' => 'Documentos Aprovados',
            'priority' => 'media',
            'number' => 'TST-'.uniqid(),
        ]);
        $details = FundingProposal::create([
            'proposal_id' => $proposal->id,
            'financing_type' => 'Aquisição',
            'requested_capital' => 180000,
        ]);
        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name' => 'João Silva',
            'email' => 'joao@teste.pt',
            'phone_number' => '912345678',
            'first_holder' => true,
        ])->save();

        $props = $this->actingAs($manager)
            ->get(route('process.detail', ['processId' => $proposal->id]))
            ->assertOk()
            ->viewData('page')['props'];

        $compositions = (array) $props['dpaCompositions'];
        $this->assertSame(['Serviço de solicitadoria', 'Casa Pronta'], $compositions['UCI']);
        $this->assertArrayNotHasKey('CA', $compositions);
    }

    /**
     * The FINE prompt asks for the DPA parts generically and does NOT carry the
     * per-bank lists: with every configured bank in the prompt, a real Bankinter
     * FINE (unlisted) came back with an empty DPA in 2 of 4 runs and once
     * truncated, where main read 375 € in 3 of 3 (15/09/2026).
     */
    public function test_the_fine_prompt_asks_for_dpa_parts_without_the_bank_lists(): void
    {
        CreditSimulatorSettings::put([
            'dpa_composicao' => [['bank' => 'UCI', 'parts' => ['Serviço de solicitadoria', 'Casa Pronta']]],
        ], null);

        $prompt = (new \ReflectionMethod(FineExtractionService::class, 'systemPrompt'))
            ->invoke(app(FineExtractionService::class));

        $this->assertStringContainsString('Despesas da escritura (DPA)', $prompt);
        $this->assertStringContainsString('NÃO somes tu — junta a chave "parcelas" com o valor de cada parcela', $prompt);
        $this->assertStringContainsString('Comissões iniciais: da mesma forma', $prompt);
        $this->assertStringNotContainsString('Serviço de solicitadoria', $prompt);
        $this->assertStringNotContainsString('Molduramento de hipoteca', $prompt);
    }
}
