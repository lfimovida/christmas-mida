<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100468 / LF-100471 / LF-100474 — o Mapa de Simulações e as páginas públicas
 * deixam de dar 500 com entradas más (nome de banco repetido, textos enormes,
 * células que são arrays, ano 9999, ids não numéricos) e passam a responder 422/404;
 * e a gravação do mapa verifica a versão debaixo do bloqueio da linha.
 */
class SimulationMapLimitsTest extends TestCase
{
    use RefreshDatabase;

    private User $gc;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $this->gc = User::factory()->create();
        $this->gc->assignRole('CreditManager');
    }

    private function process(): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2])->save();
        }
        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $status->id, 'creator_id' => $this->gc->id,
            'stage' => 'Simulação banco', 'priority' => 'media', 'number' => 'L-' . Str::random(6),
            'rgpd_consent_flow_exempt' => true,
            'docs_request_token' => Str::random(64), 'bank_choice_token' => Str::random(64),
        ]);
        $details = FundingProposal::create(['proposal_id' => $proposal->id, 'financing_type' => 'Nova Aquisição', 'requested_capital' => 100000]);
        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id, 'name' => 'Joao Limites', 'email' => 'joao.limites@invalid.example',
            'phone_number' => '912345678', 'first_holder' => true,
        ])->save();

        return $proposal->fresh();
    }

    private function bank(string $name = 'CGD', array $expenses = [], array $rates = []): array
    {
        return ['name' => $name, 'expenses' => $expenses + ['prestacao' => '750,00€'], 'rates' => $rates + ['spread' => '1,2']];
    }

    private function save(Proposal $p, array $scenarios, array $extra = [])
    {
        return $this->actingAs($this->gc)->patchJson(
            route('process.update-simulation-map', $p->id),
            ['scenarios' => $scenarios] + $extra
        );
    }

    // -- 500 -> 422 ------------------------------------------------------

    public function test_a_valid_map_saves(): void
    {
        $p = $this->process();

        $this->save($p, [['name' => 'Cenário 1', 'banks' => [$this->bank('CGD'), $this->bank('BPI')]]])
            ->assertOk()->assertJson(['success' => true]);

        $this->assertSame(2, FundingSimulationMap::where('proposal_id', $p->id)->count());
    }

    public function test_the_same_bank_twice_in_one_scenario_is_a_422_not_a_500(): void
    {
        $p = $this->process();
        // Âncora: o mesmo banco em DOIS cenários é válido.
        $this->save($p, [['banks' => [$this->bank('CGD')]], ['banks' => [$this->bank('CGD')]]])->assertOk();

        $this->save($p, [['banks' => [$this->bank('CGD'), $this->bank('cgd ')]]])->assertStatus(422)->assertJsonValidationErrors('scenarios');
    }

    public function test_oversize_strings_and_array_cells_are_422(): void
    {
        $p = $this->process();
        $this->save($p, [['name' => str_repeat('n', 255), 'banks' => [$this->bank(str_repeat('b', 255), ['prestacao' => str_repeat('9', 255)])]]])
            ->assertOk();

        $bad = [
            'bank name 400' => [['banks' => [$this->bank(str_repeat('b', 400))]]],
            'scenario name 70k' => [['name' => str_repeat('n', 70000), 'banks' => [$this->bank()]]],
            'cell 70k' => [['banks' => [$this->bank('CGD', ['prestacao' => str_repeat('9', 70000)])]]],
            'rate cell 256' => [['banks' => [$this->bank('CGD', [], ['spread' => str_repeat('9', 256)])]]],
            'array cell' => [['banks' => [$this->bank('CGD', ['prestacao' => ['a', 'b']])]]],
            'array rate cell' => [['banks' => [$this->bank('CGD', [], ['euribor' => ['x' => 1]])]]],
            'fonte 33' => [['banks' => [$this->bank('CGD', ['seguroVidaFonte' => str_repeat('f', 33)])]]],
            '21 scenarios' => array_fill(0, 21, ['banks' => [$this->bank()]]),
            '31 banks' => [['banks' => array_map(fn ($i) => $this->bank('B' . $i), range(1, 31))]],
        ];
        foreach ($bad as $label => $scenarios) {
            $this->save($p, $scenarios)->assertStatus(422);
            $this->assertNotSame(500, $this->save($p, $scenarios)->status(), $label);
        }
    }

    public function test_a_schedule_at_year_9999_is_a_422_not_a_500(): void
    {
        $p = $this->process();
        $payload = ['note' => 'Segue.', 'recipients' => [['bank_name' => 'BPI', 'email' => 'gestor@bpi-teste.pt']]];
        $url = "/processos/{$p->id}/enviar-aos-bancos/agendar";

        $this->actingAs($this->gc)->post($url, $payload + ['scheduled_at' => now()->addDay()->toDateTimeString()])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->gc)->post($url, $payload + ['scheduled_at' => '9999-12-31 23:59:59'])
            ->assertSessionHasErrors('scheduled_at');
    }

    // -- ids não numéricos nas páginas públicas ---------------------------

    public function test_non_numeric_or_huge_ids_on_public_pages_are_404(): void
    {
        $p = $this->process();

        foreach (['abc', '99999999999999999999999', '1e30'] as $bad) {
            $this->get("/publico/docs/{$p->docs_request_token}/ver/{$bad}")->assertNotFound();
            $this->get("/publico/escolha/{$p->bank_choice_token}/fine/{$bad}")->assertNotFound();
        }
        // Âncora: um id numérico que não existe também dá 404, mas pelo controlador.
        $this->get("/publico/docs/{$p->docs_request_token}/ver/123456")->assertNotFound();
    }

    // -- LF-100474: corrida na gravação do mapa ---------------------------

    public function test_a_second_save_with_the_same_base_version_is_refused(): void
    {
        $p = $this->process();
        $version = $this->save($p, [['banks' => [$this->bank()]]], ['base_version' => 0])->assertOk()->json('version');
        $this->assertGreaterThan(0, $version);

        $this->save($p, [['banks' => [$this->bank('BPI')]]], ['base_version' => 0])
            ->assertStatus(409)->assertJson(['conflict' => true, 'current_version' => $version]);
        $this->assertSame('CGD', FundingSimulationMap::where('proposal_id', $p->id)->value('bank_name'));
        $this->save($p, [['banks' => [$this->bank('BPI')]]], ['base_version' => $version])->assertOk();
    }

    /**
     * Não há concorrência real num teste de um só processo, por isso verifica-se
     * a CAUSA do defeito: a leitura da versão tem de acontecer dentro da
     * transação e depois do bloqueio da linha do processo — senão dois pedidos
     * leem a mesma versão antes de qualquer um escrever.
     */
    public function test_the_version_is_read_inside_the_transaction_after_the_row_lock(): void
    {
        $p = $this->process();
        $log = [];
        DB::listen(function ($q) use (&$log) {
            $log[] = ['sql' => strtolower($q->sql), 'level' => DB::transactionLevel()];
        });

        $this->save($p, [['banks' => [$this->bank()]]], ['base_version' => 0])->assertOk();

        $lock = null;
        $versionRead = null;
        foreach ($log as $i => $entry) {
            if ($lock === null && str_contains($entry['sql'], 'from `proposals`') && str_contains($entry['sql'], 'for update')) {
                $lock = $i;
            }
            if ($versionRead === null && str_contains($entry['sql'], 'max(`id`)') && str_contains($entry['sql'], 'funding_simulation_maps')) {
                $versionRead = $i;
            }
        }
        $this->assertNotNull($lock, 'âncora: o bloqueio da linha do processo existe');
        $this->assertNotNull($versionRead, 'âncora: a versão é lida');
        $this->assertGreaterThan($lock, $versionRead, 'a versão tem de ser lida depois do bloqueio');
        $this->assertGreaterThan(0, $log[$versionRead]['level'], 'a versão tem de ser lida dentro da transação');
        // A primeira leitura da versão (a que decide o 409) não pode estar antes do bloqueio.
        $this->assertSame($versionRead, array_key_first(array_filter($log, fn ($e) => str_contains($e['sql'], 'max(`id`)') && str_contains($e['sql'], 'funding_simulation_maps'))));
    }

    public function test_a_save_without_base_version_is_still_accepted(): void
    {
        $p = $this->process();
        $this->save($p, [['banks' => [$this->bank()]]])->assertOk();
        $this->save($p, [['banks' => [$this->bank('BPI')]]])->assertOk();
    }

    // -- achados da revisão ------------------------------------------------

    public function test_a_bank_repeated_with_other_accents_is_a_422_not_a_500(): void
    {
        $p = $this->process();
        // Âncora: nomes realmente diferentes no mesmo cenário são válidos.
        $this->save($p, [['banks' => [$this->bank('Crédito Agrícola'), $this->bank('Santander')]]])->assertOk();

        // A colagem do índice único ignora acentos; a comparação em PHP não.
        $this->save($p, [['banks' => [$this->bank('Crédito Agrícola'), $this->bank('Credito Agricola')]]])
            ->assertStatus(422)->assertJsonValidationErrors('scenarios');
        $this->assertSame(2, FundingSimulationMap::where('proposal_id', $p->id)->count(), 'o mapa anterior não foi tocado');
    }

    public function test_scenarios_must_be_a_list(): void
    {
        $p = $this->process();
        $this->save($p, [['banks' => [$this->bank()]]])->assertOk();

        foreach ([['a' => ['banks' => [$this->bank()]]], ['-1' => ['banks' => [$this->bank()]]], ['5000000000' => ['banks' => [$this->bank()]]]] as $object) {
            $this->save($p, $object)->assertStatus(422);
        }
    }

    public function test_a_numeric_bank_level_loan_amount_is_still_accepted(): void
    {
        $p = $this->process();

        $bank = $this->bank() + ['loan_amount' => 150000];
        $this->save($p, [['banks' => [$bank]]])->assertOk();
        $this->assertSame('150000', FundingSimulationMap::where('proposal_id', $p->id)->value('loan_amount'));
    }

    public function test_the_draft_schedule_date_has_the_same_ceiling(): void
    {
        $p = $this->process();
        $url = "/processos/{$p->id}/enviar-aos-bancos/rascunho";

        $this->actingAs($this->gc)->post($url, ['note' => 'x', 'scheduled_at' => now()->addDay()->toDateTimeString()])->assertSessionHasNoErrors();
        $this->actingAs($this->gc)->post($url, ['note' => 'x', 'scheduled_at' => '9999-12-31 23:59:59'])->assertSessionHasErrors('scheduled_at');
    }
}
