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
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * PR #186 fix round (LF-100072) — server-side guarantees for the auto-saving
 * Mapa de Simulações. These tests assert the fixes applied to
 * updateSimulationMap(): empty/unnamed-bank tolerance (BLOCKER-2), an atomic
 * delete+recreate (MED-5) and optimistic-concurrency 409s (MED-6).
 */
class SimMapAutoSaveTest extends TestCase
{
    use RefreshDatabase;

    private User $cm;

    protected function setUp(): void
    {
        parent::setUp();
        // The detail page walks the whole hierarchy, so seed every role rather
        // than the handful the save endpoint needs.
        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $r) {
            Role::findOrCreate($r, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->cm = User::factory()->create();
        $this->cm->assignRole('CreditManager');
    }

    private function makeProcess(): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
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
            'creator_id'         => $this->cm->id,
            'stage'              => 'Simulação banco',
            'priority'           => 'media',
            'number'             => 'TST-' . uniqid(),
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Habitação',
            'requested_capital' => 100000,
        ]);
        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name' => 'João Silva', 'email' => 'joao@teste.pt',
            'phone_number' => '912345678', 'first_holder' => true,
        ])->save();

        return $proposal->fresh();
    }

    /** One scenario / N banks, in exactly the shape buildSimMapPayload() emits. */
    private function payload(array $bankNames, string $prestacao = '350,00€', array $extra = []): array
    {
        return array_merge([
            'scenarios' => [[
                'name' => 'Cenário 1',
                'banks' => array_map(fn ($n) => [
                    'name' => $n,
                    'loan_amount' => '90000',
                    'expenses' => [
                        'valorAquisicao' => '100000', 'valorEmprestimo' => '90000',
                        'prestacao' => $prestacao, 'duracao' => '30',
                        'seguroVida' => '', 'multirriscos' => '',
                        'outrasObrigacoes' => '', 'custosOperacao' => '',
                        'despesasTotais' => '350,00€',
                    ],
                    'rates' => ['spread' => '1,00', 'euribor' => '2,00'],
                ], $bankNames),
            ]],
        ], $extra);
    }

    private function url(Proposal $p): string
    {
        return route('process.update-simulation-map', ['id' => $p->id]);
    }

    /**
     * BLOCKER-2 — the frontend drops the half-added, unnamed bank column before
     * sending, so the named banks still save. (This is the payload the fixed
     * buildSimMapPayload produces for "CGD" + an unnamed "+ Adicionar banco".)
     */
    public function test_named_banks_persist_when_the_unnamed_column_is_omitted(): void
    {
        $p = $this->makeProcess();

        $this->actingAs($this->cm)
            ->patchJson($this->url($p), $this->payload(['CGD']))
            ->assertOk();

        $names = FundingSimulationMap::where('proposal_id', $p->id)->pluck('bank_name')->all();
        $this->assertSame(['CGD'], $names);
    }

    /**
     * LF-100233 — o autosave é o ÚNICO caminho por onde o id da FINE de origem
     * chega à base de dados: se o controlador o deixar cair, o FineReportWriter
     * nunca vê um órfão e toda a funcionalidade morre em silêncio. Só um
     * inteiro positivo é guardado: "-5" ou "1e30" numa coluna UNSIGNED davam
     * um 500 no autosave.
     */
    public function test_the_source_fine_id_survives_the_autosave_and_garbage_is_dropped(): void
    {
        $p = $this->makeProcess();
        $payload = $this->payload(['CGD', 'BPI', 'NOVOBANCO', 'SANTANDER']);
        foreach (['42', '', '-5', '1e30'] as $i => $id) {
            $payload['scenarios'][0]['banks'][$i]['expenses']['sourceBankFineId'] = $id;
        }

        $this->actingAs($this->cm)->patchJson($this->url($p), $payload)->assertOk();

        $ids = FundingSimulationMap::where('proposal_id', $p->id)->pluck('source_bank_fine_id', 'bank_name')->map(fn ($v) => $v === null ? null : (int) $v)->all();
        // Âncora: o id válido chega mesmo à coluna.
        $this->assertSame(42, $ids['CGD']);
        $this->assertNull($ids['BPI']);
        $this->assertNull($ids['NOVOBANCO']);
        $this->assertNull($ids['SANTANDER']);
    }

    /**
     * BLOCKER-2 — a scenario momentarily left with zero named banks (every bank
     * dropped as unnamed) must NOT 422 the whole auto-save. `banks` is now
     * `present|array`, so an empty banks array is accepted (nothing persisted).
     */
    public function test_scenario_with_no_named_banks_does_not_422(): void
    {
        $p = $this->makeProcess();

        $this->actingAs($this->cm)
            ->patchJson($this->url($p), ['scenarios' => [['name' => 'Cenário 1', 'banks' => []]]])
            ->assertOk();

        $this->assertSame(0, FundingSimulationMap::where('proposal_id', $p->id)->count());
    }

    /**
     * MED-5 — the save is atomic: if an INSERT blows up after the DELETE, the
     * whole thing rolls back and the previously-saved map SURVIVES intact
     * (previously the DELETE was committed and the map was lost).
     */
    public function test_a_mid_save_insert_failure_rolls_back_the_delete(): void
    {
        $p = $this->makeProcess();

        $this->actingAs($this->cm)
            ->patchJson($this->url($p), $this->payload(['CGD', 'BPI']))
            ->assertOk();
        $this->assertSame(2, FundingSimulationMap::where('proposal_id', $p->id)->count());

        // Second bank carries an over-long value -> the INSERT fails after the
        // DELETE has already run inside the transaction.
        $bad = $this->payload(['CGD', 'BPI']);
        $bad['scenarios'][0]['banks'][1]['expenses']['prestacao'] = str_repeat('9', 5000);

        try {
            $this->withoutExceptionHandling()->actingAs($this->cm)->patchJson($this->url($p), $bad);
        } catch (\Throwable $e) {
            // expected — the query fails
        }

        // The transaction rolled back: the original two rows are still there.
        $this->assertSame(2, FundingSimulationMap::where('proposal_id', $p->id)->count(),
            'MED-5: the delete must roll back when a later insert fails');
        $names = FundingSimulationMap::where('proposal_id', $p->id)->pluck('bank_name')->sort()->values()->all();
        $this->assertSame(['BPI', 'CGD'], $names);
    }

    /** The success response carries a fresh, monotonic version token. */
    public function test_save_returns_a_version_token(): void
    {
        $p = $this->makeProcess();

        $first = $this->actingAs($this->cm)
            ->patchJson($this->url($p), $this->payload(['CGD'], '350,00€', ['base_version' => 0]))
            ->assertOk()->json();

        $this->assertArrayHasKey('version', $first);
        $this->assertGreaterThan(0, $first['version']);

        // A second save (with the correct token) advances the version.
        $second = $this->actingAs($this->cm)
            ->patchJson($this->url($p), $this->payload(['CGD'], '351,00€', ['base_version' => $first['version']]))
            ->assertOk()->json();

        $this->assertGreaterThan($first['version'], $second['version']);
    }

    /**
     * MED-6 — optimistic concurrency: a stale base_version is rejected with 409
     * instead of silently clobbering the other editor's map.
     */
    public function test_stale_base_version_is_rejected_409(): void
    {
        $p = $this->makeProcess();
        $other = User::factory()->create();
        $other->assignRole('CreditManager');

        // Editor A saves a two-bank map (from an empty map: base_version 0).
        $saved = $this->actingAs($this->cm)
            ->patchJson($this->url($p), $this->payload(['CGD', 'BPI'], '350,00€', ['base_version' => 0]))
            ->assertOk()->json();

        // Editor B, whose tab predates A's save, autosaves with the stale token 0.
        $this->actingAs($other)
            ->patchJson($this->url($p), $this->payload(['MONTEPIO'], '350,00€', ['base_version' => 0]))
            ->assertStatus(409)
            ->assertJson(['conflict' => true, 'current_version' => $saved['version']]);

        // A's map is intact — B did NOT overwrite it.
        $names = FundingSimulationMap::where('proposal_id', $p->id)->pluck('bank_name')->sort()->values()->all();
        $this->assertSame(['BPI', 'CGD'], $names);
    }

    /** MED-6 — the up-to-date editor still saves (no false conflict). */
    public function test_current_base_version_saves_successfully(): void
    {
        $p = $this->makeProcess();

        $saved = $this->actingAs($this->cm)
            ->patchJson($this->url($p), $this->payload(['CGD'], '350,00€', ['base_version' => 0]))
            ->assertOk()->json();

        $this->actingAs($this->cm)
            ->patchJson($this->url($p), $this->payload(['CGD', 'BPI'], '350,00€', ['base_version' => $saved['version']]))
            ->assertOk();

        $this->assertSame(2, FundingSimulationMap::where('proposal_id', $p->id)->count());
    }

    /**
     * Backward compatibility — a client that sends NO base_version (legacy /
     * beacon-less path) still saves; the concurrency check only engages when a
     * token is provided.
     */
    public function test_missing_base_version_still_saves(): void
    {
        $p = $this->makeProcess();

        $this->actingAs($this->cm)
            ->patchJson($this->url($p), $this->payload(['CGD']))
            ->assertOk();

        $this->assertSame(1, FundingSimulationMap::where('proposal_id', $p->id)->count());
    }

    /**
     * The detail page must ship WHEN the map was last written, not just its
     * version. Without a "Guardar" button the stamp is the GC's only cue, and a
     * client-only stamp disappears on every refresh — which reads as "nothing
     * was ever saved here" (PR #186 validation).
     */
    public function test_the_detail_page_exposes_when_the_map_was_last_saved(): void
    {
        $p = $this->makeProcess();

        $props = $this->actingAs($this->cm)
            ->get(route('process.detail', ['processId' => $p->id]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertNull($props['proposal']['simulationMapSavedAt'],
            'a map that was never saved must report no stamp at all.');

        $this->actingAs($this->cm)
            ->patchJson($this->url($p), $this->payload(['CGD']))
            ->assertOk();

        $props = $this->actingAs($this->cm)
            ->get(route('process.detail', ['processId' => $p->id]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertNotNull($props['proposal']['simulationMapSavedAt'],
            'once the map has been saved the page must carry the last-write time.');
        $this->assertSame(
            FundingSimulationMap::where('proposal_id', $p->id)->max('updated_at'),
            \Carbon\Carbon::parse($props['proposal']['simulationMapSavedAt'])->toDateTimeString(),
            'the stamp must be the map\'s real last-write time.'
        );
    }
}
