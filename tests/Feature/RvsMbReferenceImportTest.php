<?php

namespace Tests\Feature;

use App\Models\Policy;
use App\Models\RvsSnapshotReceipt;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use App\Services\Rvs\RvsSnapshotImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1140 — the Multibanco references of receipts in collection / in
 * cancellation, imported from the Real Vida exports and shown where the
 * consultant (and finance) can pass them to the client.
 *
 * Fixtures are INVENTED values in the real export's column layout (the header
 * row is the one every RVS receipts report carries). No sample file is read.
 *
 * Pinned here:
 *  - the importer stores only a complete, well-formed pair (5 + 9 digits);
 *    SDD zeros, half pairs and malformed values become «sem referência MB»,
 *    and malformed ones are reported back by receipt number;
 *  - a formula cell is never evaluated (WEBSERVICE() would be a server-side
 *    fetch from an uploaded file);
 *  - importing the same file twice leaves the same rows (idempotent);
 *  - the policy page lists the open receipts with their reference, to the
 *    owner only (IDOR: another consultant still gets 403 and no receipts);
 *  - the CEO/FD cancellation-debt page lists the agent's cancellation
 *    receipts; a consultant cannot open it;
 *  - Mida's at-risk tool carries the same pair the table shows.
 */
class RvsMbReferenceImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = [
        'Tomador', 'NIF', 'Modalidade', 'Versao', 'Apolice', 'Produto', 'Recibo', 'Espécie',
        'Prémio Total', 'Premio Comercial', 'Comissao', 'Data Emissao', 'Data Periodo De',
        'Data Periodo Ate', 'Data Cobranca', 'Data Vencimento', 'Data Anulacao', 'Situacao',
        'Cobrança', 'Posicao SDD', 'Entidade MB', 'Referencia MB', 'Canal', 'Area', 'Comercial',
        'Nivel 4', 'Cod. Agente',
    ];

    /** Column index (0-based) of the two MB columns in HEADER. */
    private const COL_ENTITY = 20;
    private const COL_REFERENCE = 21;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'FinancialDirector', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    /** One invented receipt row; $entity/$reference go in the MB columns as given. */
    private function row(string $receipt, $entity, $reference, string $apolice = '900001'): array
    {
        $row = [
            'Cliente Inventado', '999999990', '7', '1', $apolice, 'Vida Teste', $receipt, 'Recibo',
            '42,10', '40,00', '4,00', '01-01-2026', '01-01-2026',
            '31-01-2026', '', '01-02-2026', '', 'em processo de anulação',
            'MB', 'N', null, null, 'Canal', 'Area', 'Comercial', 'N4', 'A1',
        ];
        $row[self::COL_ENTITY] = $entity;
        $row[self::COL_REFERENCE] = $reference;

        return $row;
    }

    /** @param array<int,array> $rows */
    private function writeXlsx(array $rows, ?callable $tweak = null, bool $precalc = true): string
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->fromArray([self::HEADER, ...$rows], null, 'A1', true);
        // fromArray types "000000000" as the number 0 — set the MB cells as text,
        // the way the RVS exports carry them.
        foreach ($rows as $i => $r) {
            foreach ([self::COL_ENTITY, self::COL_REFERENCE] as $col) {
                if (is_string($r[$col]) && ! str_starts_with($r[$col], '=')) {
                    $sheet->setCellValueExplicit([$col + 1, $i + 2], $r[$col], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                }
            }
        }
        if ($tweak) {
            $tweak($sheet);
        }

        $path = tempnam(sys_get_temp_dir(), 'rvs1140') . '.xlsx';
        $writer = new Xlsx($book);
        $writer->setPreCalculateFormulas($precalc);
        $writer->save($path);

        return $path;
    }

    private function import(string $path): array
    {
        try {
            return app(RvsSnapshotImporter::class)->import($path, 'cancellation-process');
        } finally {
            @unlink($path);
        }
    }

    private function stored(string $receipt): RvsSnapshotReceipt
    {
        return RvsSnapshotReceipt::where('receipt_number', $receipt)->firstOrFail();
    }

    public function test_a_complete_pair_is_stored_and_sdd_zeros_or_half_pairs_are_not(): void
    {
        $result = $this->import($this->writeXlsx([
            $this->row('R-OK', '12345', '987654321'),
            $this->row('R-SPACES', ' 12345 ', '987 654 321'),
            $this->row('R-SDD', '0', '000000000'),
            $this->row('R-EMPTY', '', ''),
            $this->row('R-NO-REF', '12345', '000000000'),
            $this->row('R-NO-ENT', '', '987654321'),
        ]));

        $this->assertSame(['12345', '987654321'], [$this->stored('R-OK')->entity_mb, $this->stored('R-OK')->reference_mb]);
        $this->assertSame(['12345', '987654321'], [$this->stored('R-SPACES')->entity_mb, $this->stored('R-SPACES')->reference_mb]);

        foreach (['R-SDD', 'R-EMPTY', 'R-NO-REF', 'R-NO-ENT'] as $receipt) {
            $this->assertNull($this->stored($receipt)->entity_mb, "{$receipt}: entidade");
            $this->assertNull($this->stored($receipt)->reference_mb, "{$receipt}: referência");
        }

        // Zeros and blanks are "no reference issued", not malformed: not reported.
        $this->assertSame([], $result['mb_invalid']);
    }

    public function test_malformed_values_are_not_stored_and_are_reported_by_receipt(): void
    {
        $result = $this->import($this->writeXlsx([
            $this->row('R-LONG', '12345', '123456789012345'),
            $this->row('R-LETTERS', '12345', '12345678X'),
            $this->row('R-ENT6', '123456', '987654321'),
            $this->row('R-OK', '12345', '987654321'),
        ]));

        foreach (['R-LONG', 'R-LETTERS', 'R-ENT6'] as $receipt) {
            $this->assertNull($this->stored($receipt)->reference_mb, $receipt);
            $this->assertNull($this->stored($receipt)->entity_mb, $receipt);
        }
        $this->assertSame('987654321', $this->stored('R-OK')->reference_mb);

        $this->assertEqualsCanonicalizing(['R-LONG', 'R-LETTERS', 'R-ENT6'], $result['mb_invalid']);
    }

    public function test_numeric_cells_get_their_leading_zeros_back(): void
    {
        $this->import($this->writeXlsx([
            // Typed as numbers: Excel keeps 12345 and 87654321 (lost the 0).
            $this->row('R-NUM', 12345, 87654321),
        ]));

        $this->assertSame('12345', $this->stored('R-NUM')->entity_mb);
        $this->assertSame('087654321', $this->stored('R-NUM')->reference_mb);
    }

    public function test_a_formula_is_never_evaluated(): void
    {
        // Saved WITHOUT a cached result: the only way to get "12345" /
        // "987654321" out of these cells is to run the calculation engine.
        $path = $this->writeXlsx([$this->row('R-FX', null, null)], function ($sheet) {
            $sheet->setCellValue([self::COL_ENTITY + 1, 2], '=12000+345');
            $sheet->setCellValue([self::COL_REFERENCE + 1, 2], '=987654000+321');
            $sheet->setCellValue([1, 2], '=CONCAT("Avaliado","!")');
        }, precalc: false);

        $this->import($path);

        $receipt = $this->stored('R-FX');
        $this->assertNull($receipt->entity_mb, 'a fórmula foi avaliada');
        $this->assertNull($receipt->reference_mb, 'a fórmula foi avaliada');
        $this->assertNotSame('Avaliado!', $receipt->holder_name, 'a fórmula foi avaliada');
    }

    public function test_a_formula_reads_as_the_value_excel_saved_with_it(): void
    {
        // With a cached result (what Excel itself writes), the saved value is
        // read as data — still without running the formula here.
        $path = $this->writeXlsx([$this->row('R-CACHED', null, null)], function ($sheet) {
            $sheet->setCellValue([self::COL_ENTITY + 1, 2], '=12000+345');
            $sheet->setCellValue([self::COL_REFERENCE + 1, 2], '=987654000+321');
        }, precalc: true);

        $this->import($path);

        $this->assertSame('12345', $this->stored('R-CACHED')->entity_mb);
        $this->assertSame('987654321', $this->stored('R-CACHED')->reference_mb);
    }

    public function test_a_csv_cell_starting_with_equals_is_not_evaluated(): void
    {
        $lines = [self::HEADER, $this->row('R-CSV', '=12000+345', '=987654000+321')];
        $path = tempnam(sys_get_temp_dir(), 'rvs1140') . '.csv';
        $fh = fopen($path, 'w');
        foreach ($lines as $line) {
            fputcsv($fh, $line);
        }
        fclose($fh);

        $this->import($path);

        $this->assertNull($this->stored('R-CSV')->entity_mb);
        $this->assertNull($this->stored('R-CSV')->reference_mb);
    }

    public function test_importing_the_same_file_twice_is_idempotent(): void
    {
        $rows = [$this->row('R-1', '12345', '987654321'), $this->row('R-2', '0', '000000000', '900002')];

        $this->import($this->writeXlsx($rows));
        $first = RvsSnapshotReceipt::orderBy('receipt_number')->get(['receipt_number', 'entity_mb', 'reference_mb'])->toArray();

        $this->import($this->writeXlsx($rows));
        $second = RvsSnapshotReceipt::orderBy('receipt_number')->get(['receipt_number', 'entity_mb', 'reference_mb'])->toArray();

        $this->assertCount(2, $second);
        $this->assertSame($first, $second);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'can_access_insurance' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function policy(User $owner, string $number): Policy
    {
        \App\Models\BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        $type = \App\Models\InsuranceType::firstWhere('slug', 'vida-1140')
            ?? \App\Models\InsuranceType::forceCreate([
                'business_sector_id' => 1, 'name' => 'Vida 1140', 'slug' => 'vida-1140', 'rv_code' => 'V4',
            ]);
        $active = \App\Models\PolicyStatus::firstWhere('slug', 'active')
            ?? \App\Models\PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);

        return Policy::create([
            'number' => $number,
            'start_date' => now()->subMonth()->toDateString(),
            'is_reactivated' => false,
            'base_api' => 100,
            'complementary_api' => 0,
            'holder_name' => 'Cliente Inventado',
            'taxpayer_number' => '999999990',
            'insurance_type_id' => $type->id,
            'policy_status_id' => $active->id,
            'user_id' => $owner->id,
        ]);
    }

    private function snapshot(Policy $policy, string $report, string $receipt, ?string $entity, ?string $reference): void
    {
        DB::table('rvs_snapshot_receipts')->insert([
            'report' => $report,
            'receipt_number' => $receipt,
            'policy_number' => $policy->number,
            'policy_id' => $policy->id,
            'owner_user_id' => $policy->user_id,
            'holder_name' => 'Cliente Inventado',
            'premium_total' => 42.10,
            'days_overdue' => 35,
            'due_date' => '2026-02-01',
            'entity_mb' => $entity,
            'reference_mb' => $reference,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_the_policy_page_lists_open_receipts_with_their_reference_to_the_owner_only(): void
    {
        $owner = $this->user('Consultant');
        $stranger = $this->user('Consultant');
        $policy = $this->policy($owner, '07/114001');
        $other = $this->policy($stranger, '07/114002');

        $this->snapshot($policy, 'pending_cancellation', 'R-MB', '12345', '987654321');
        $this->snapshot($policy, 'overdue', 'R-SDD', null, null);
        $this->snapshot($policy, 'paid', 'R-PAID', '12345', '111111111');
        $this->snapshot($other, 'pending_cancellation', 'R-OTHER', '12345', '222222222');

        $props = $this->actingAs($owner)
            ->get(route('proposal.review-policy', ['id' => $policy->id]))
            ->assertOk()->viewData('page')['props'];

        $receipts = collect($props['mbReceipts'])->keyBy('receipt_number');
        $this->assertEqualsCanonicalizing(['R-MB', 'R-SDD'], $receipts->keys()->all(), 'só os recibos por pagar desta apólice');
        $this->assertSame('12345', $receipts['R-MB']['entity_mb']);
        $this->assertSame('987654321', $receipts['R-MB']['reference_mb']);
        $this->assertNull($receipts['R-SDD']['reference_mb'], '«sem referência MB»');
        $this->assertSame(42.1, $receipts['R-MB']['amount']);
        $this->assertSame('2026-02-01', $receipts['R-MB']['due_date']);

        // IDOR: the other consultant's policy id, typed by hand.
        $response = $this->actingAs($owner)->get(route('proposal.review-policy', ['id' => $other->id]));
        $response->assertForbidden();
        $this->assertStringNotContainsString('222222222', $response->getContent());
    }

    public function test_the_cancellation_debt_page_lists_the_agents_cancellation_receipts_for_ceo_only(): void
    {
        $ceo = $this->user('CEO');
        $agent = $this->user('Consultant');
        $otherAgent = $this->user('Consultant');
        $policy = $this->policy($agent, '07/114003');
        $foreign = $this->policy($otherAgent, '07/114004');

        $this->snapshot($policy, 'cancelled', 'R-CANC', '12345', '987654321');
        $this->snapshot($policy, 'pending_cancellation', 'R-PEND', null, null);
        $this->snapshot($policy, 'in_collection', 'R-COLL', '12345', '333333333');
        $this->snapshot($foreign, 'cancelled', 'R-FOREIGN', '12345', '444444444');

        $props = $this->actingAs($ceo)
            ->get(route('cancellation-debt.page', ['user' => $agent->id]))
            ->assertOk()->viewData('page')['props'];

        $rows = collect($props['mb_receipts'])->keyBy('receipt_number');
        $this->assertEqualsCanonicalizing(['R-CANC', 'R-PEND'], $rows->keys()->all());
        $this->assertSame('987654321', $rows['R-CANC']['reference_mb']);
        $this->assertSame('07/114003', $rows['R-CANC']['policy_number']);

        // The role middleware turns a consultant away (redirect) before the
        // controller runs: no receipts in what comes back.
        $refused = $this->actingAs($agent)->get(route('cancellation-debt.page', ['user' => $agent->id]));
        $this->assertContains($refused->getStatusCode(), [302, 403]);
        $this->assertStringNotContainsString('987654321', $refused->getContent());
    }

    public function test_mida_at_risk_rows_carry_the_same_pair(): void
    {
        $owner = $this->user('Consultant');
        $policy = $this->policy($owner, '07/114005');
        $this->snapshot($policy, 'pending_cancellation', 'R-MIDA', '12345', '987654321');
        $half = $this->policy($owner, '07/114006');
        $this->snapshot($half, 'pending_cancellation', 'R-HALF', null, '987654321');

        $raw = app(MidaToolRegistry::class)->execute('list_at_risk_policies', ['card' => 'pending_cancellation'], $owner);
        $this->assertTrue($raw['ok'], $raw['content'] ?? '');
        $rows = collect(json_decode($raw['content'], true)['policies'])->keyBy('policy_number');

        $this->assertSame('12345', $rows['07/114005']['mb_entity']);
        $this->assertSame('987654321', $rows['07/114005']['mb_reference']);
        $this->assertNull($rows['07/114006']['mb_entity'], 'meio par não se paga');
        $this->assertNull($rows['07/114006']['mb_reference'], 'meio par não se paga');
    }
}
