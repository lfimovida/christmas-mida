<?php

namespace Tests\Feature;

use App\Models\RvsSnapshotReceipt;
use App\Models\User;
use App\Services\Rvs\RvsSnapshotImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The Multibanco reference a client needs in order to pay (LF-100229).
 *
 * It was in every Real Vida export all along and was being dropped on import,
 * so the pop-up shown at the second month of arrears displayed a payment box
 * with two empty fields. These tests pin the whole path: the export's columns →
 * the snapshot row → the homepage props the pop-up renders.
 */
class RvsMbReferenceTest extends TestCase
{
    use RefreshDatabase;

    /** A spreadsheet with the real RVS header row, including the MB columns. */
    private function writeExport(string $situacao, string $entity, string $reference): string
    {
        $header = [
            'Tomador', 'NIF', 'Modalidade', 'Versao', 'Apolice', 'Produto', 'Recibo', 'Espécie',
            'Prémio Total', 'Premio Comercial', 'Comissao', 'Data Emissao', 'Data Periodo De',
            'Data Periodo Ate', 'Data Cobranca', 'Data Vencimento', 'Dias Em Atraso', 'Situacao',
            'Cobrança', 'Posicao SDD', 'Entidade MB', 'Referencia MB', 'Canal', 'Area', 'Comercial',
        ];
        $row = [
            'Cliente De Teste', '999999999', '12', '1', '34567', 'Vida', 'R1', 'Recibo',
            '120,50', '100,00', '10,00', '01-01-2026', '01-01-2026',
            '31-12-2026', '', '01-02-2026', '40', $situacao,
            'MB', 'N', $entity, $reference, 'Canal', 'Area', 'Comercial',
        ];

        $sheet = new Spreadsheet();
        $sheet->getActiveSheet()->fromArray([$header, $row], null, 'A1');

        $path = tempnam(sys_get_temp_dir(), 'rvs') . '.xlsx';
        (new Xlsx($sheet))->save($path);

        return $path;
    }

    public function test_the_importer_stores_the_mb_entity_and_reference(): void
    {
        // LF-1140: a Multibanco reference is 9 digits (it was a 15-digit
        // placeholder here, which the importer now rejects as malformed).
        $path = $this->writeExport('em cobrança', '21800', '123456789');

        app(RvsSnapshotImporter::class)->import($path, 'cancellation-process');

        $receipt = RvsSnapshotReceipt::firstOrFail();
        $this->assertSame('21800', $receipt->entity_mb);
        $this->assertSame('123456789', $receipt->reference_mb);

        @unlink($path);
    }

    public function test_an_entity_of_zero_is_stored_as_no_entity(): void
    {
        // A Real Vida escreve "0" na entidade dos recibos de débito direto:
        // não é uma entidade, e o cliente não pode marcá-la no multibanco.
        $path = $this->writeExport('em cobrança', '0', '123456789');

        app(RvsSnapshotImporter::class)->import($path, 'cancellation-process');

        $receipt = RvsSnapshotReceipt::firstOrFail();
        $this->assertNull($receipt->entity_mb);

        @unlink($path);
    }

    public function test_the_reference_reaches_the_popup_props(): void
    {
        foreach (['CEO', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $ceo = User::factory()->create(['email_verified_at' => now()]);
        $ceo->assignRole('CEO');
        $consultant = User::factory()->create(['email_verified_at' => now()]);
        $consultant->assignRole('Consultant');

        DB::table('rvs_snapshot_receipts')->insert([
            'report' => 'pending_cancellation',
            'policy_number' => 'POL-MB',
            'owner_user_id' => $consultant->id,
            'holder_name' => 'Cliente Em Risco',
            'premium_total' => 120.50,
            'days_overdue' => 40,
            'entity_mb' => '21800',
            'reference_mb' => '123456789012345',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Seen through the DEV simulator, which is how a CEO reaches the pop-up.
        $this->actingAs($ceo)->post(route('dev.popups.apply'), ['viewer_user_id' => $consultant->id]);

        $props = $this->actingAs($ceo)->get(route('homepage'))->assertOk()->viewData('page')['props'];

        $policy = collect($props['atRiskPolicies'])->firstWhere('number', 'POL-MB');

        $this->assertSame(4, $policy['level'], 'pré-condição: é o nível que desenha a caixa MB');
        $this->assertSame('21800', $policy['entity']);
        $this->assertSame('123456789012345', $policy['reference']);
    }

    public function test_a_receipt_without_a_reference_passes_null_rather_than_an_empty_string(): void
    {
        foreach (['CEO', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $ceo = User::factory()->create(['email_verified_at' => now()]);
        $ceo->assignRole('CEO');
        $consultant = User::factory()->create(['email_verified_at' => now()]);
        $consultant->assignRole('Consultant');

        DB::table('rvs_snapshot_receipts')->insert([
            'report' => 'pending_cancellation',
            'policy_number' => 'POL-SEM-MB',
            'owner_user_id' => $consultant->id,
            'holder_name' => 'Cliente Sem Referência',
            'premium_total' => 80,
            'days_overdue' => 40,
            'entity_mb' => null,
            'reference_mb' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($ceo)->post(route('dev.popups.apply'), ['viewer_user_id' => $consultant->id]);

        $props = $this->actingAs($ceo)->get(route('homepage'))->assertOk()->viewData('page')['props'];
        $policy = collect($props['atRiskPolicies'])->firstWhere('number', 'POL-SEM-MB');

        // The pop-up drops the whole box on a falsy reference, so null is the
        // signal it needs — an empty string would read the same, but only by
        // luck, and it would print an empty box the day the check changes.
        $this->assertNull($policy['reference']);
        $this->assertNull($policy['entity']);
    }
}
