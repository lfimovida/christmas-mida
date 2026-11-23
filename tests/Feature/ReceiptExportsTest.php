<?php

namespace Tests\Feature;

use App\Models\Commission;
use App\Models\CommissionReceipt;
use App\Models\CommissionStatus;
use App\Models\Document;
use App\Models\SalaryPayment;
use App\Models\User;
use App\Support\ReceiptZip;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use ZipArchive;

/**
 * LF-100891 — the receipts ZIP exports (commissions and salaries).
 *
 * The commission screen sends `receipt_status` only for «com recibo», and
 * the export read it without isset: every other export was a 500. Entry
 * names kept «/» and «..» from the person's name, two receipts of one
 * person and month overwrote each other, the temporary file had a
 * per-second name, and no export said `no-store`.
 */
class ReceiptExportsTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CEO', 'FinancialDirector', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        foreach (['pending-receipt' => 'Pendente de Recibo', 'pending-payment' => 'Pendente de Pagamento', 'paid' => 'Pago'] as $slug => $name) {
            CommissionStatus::firstWhere('slug', $slug) ?? CommissionStatus::forceCreate(['name' => $name, 'slug' => $slug]);
        }
        Storage::fake('private');
        $this->ceo = User::factory()->create();
        $this->ceo->assignRole('CEO');
    }

    private function agent(string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole('Consultant');

        return $user;
    }

    private function document(string $name, string $contents, array $extra = []): Document
    {
        $path = 'receipts/'.uniqid('', true).'.pdf';
        Storage::disk('private')->put($path, $contents);

        return Document::create([
            'name' => $name, 'path' => $path, 'size' => strlen($contents), 'url' => null,
            'is_sensitive' => true, 'encrypted' => false, 'created_by' => $this->ceo->id,
        ] + $extra);
    }

    private function commissionWithReceipt(User $user, int $month, string $contents, string $fileName = 'recibo.pdf'): Commission
    {
        $commission = Commission::create([
            'year' => 2026, 'month' => $month, 'user_id' => $user->id,
            'commission_status_id' => CommissionStatus::firstWhere('slug', 'pending-payment')->id,
            'total_api' => 1000, 'gross_commission' => 100, 'retention_fund' => 0, 'net_amount' => 100,
            'commission_refund_total' => 0, 'total_charged' => 0, 'cancellation_debt_created' => 0, 'cancellation_debt_deducted' => 0,
        ]);
        CommissionReceipt::create([
            'commission_id' => $commission->id, 'user_id' => $user->id, 'file_name' => $fileName,
            'path' => 'commission-receipts/'.$fileName, 'bucket' => 'local',
            'document_id' => $this->document($fileName, $contents)->id,
        ]);

        return $commission;
    }

    private function salaryWithReceipt(User $user, int $month, string $contents, string $docName = 'recibo.pdf'): SalaryPayment
    {
        $payment = SalaryPayment::create([
            'user_id' => $user->id, 'month' => $month, 'year' => 2026, 'amount' => 900, 'is_paid' => true, 'created_by' => $this->ceo->id,
        ]);
        $payment->document_id = $this->document($docName, $contents, ['salary_payment_id' => $payment->id, 'document_type' => 'salary_receipt'])->id;
        $payment->save();

        return $payment;
    }

    /** @return array<string, string> entry name => contents */
    private function entries($response): array
    {
        $file = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file) === true);
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();

        return $entries;
    }

    private function assertSafeDownload($response): void
    {
        $response->assertOk();
        $this->assertSame('application/zip', $response->headers->get('Content-Type'));
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $file = $response->baseResponse->getFile();
        $this->assertSame(0600, $file->getPerms() & 0777, 'the temporary ZIP is readable by the app only');
        $this->assertMatchesRegularExpression('/^(salary_)?receipts_[0-9a-f]{32}\.zip$/', $file->getFilename(), 'random temporary name');
    }

    public function test_a_commission_export_without_receipt_status_answers_the_zip(): void
    {
        $agent = $this->agent('Ana / ../Silva');
        $commission = $this->commissionWithReceipt($agent, 3, 'RECIBO-MARCO');

        $response = $this->actingAs($this->ceo)->get('/api/commissions/export-receipts');

        $this->assertSafeDownload($response);
        $this->assertSame([ReceiptZip::entryName('Ana / ../Silva', $agent->id, 3, 2026, $commission->id, 'pdf') => 'RECIBO-MARCO'], $this->entries($response));
        $this->assertSame("ana-silva_u{$agent->id}_03_2026_r{$commission->id}_receipt.pdf", array_key_first($this->entries($response)));
    }

    public function test_receipts_of_namesakes_never_overwrite_each_other(): void
    {
        // Same name, same month: the old names collided and one receipt was lost.
        $a = $this->agent('Rui Costa');
        $b = $this->agent('Rui Costa');
        $this->salaryWithReceipt($a, 5, 'RECIBO-A');
        $this->salaryWithReceipt($b, 5, 'RECIBO-B');

        $response = $this->actingAs($this->ceo)->get('/api/salaries/export-receipts');

        $this->assertSafeDownload($response);
        $entries = $this->entries($response);
        $this->assertCount(2, $entries);
        $this->assertEqualsCanonicalizing(['RECIBO-A', 'RECIBO-B'], array_values($entries));
        foreach (array_keys($entries) as $name) {
            $this->assertStringNotContainsString('/', $name);
            $this->assertStringNotContainsString('..', $name);
        }
    }

    public function test_an_export_with_nothing_to_send_says_so_and_leaves_no_file(): void
    {
        $before = glob(storage_path('app/temp/*receipts_*.zip')) ?: [];

        foreach (['/api/commissions/export-receipts?receipt_status=with_receipt', '/api/salaries/export-receipts'] as $url) {
            $response = $this->actingAs($this->ceo)->get($url);
            $response->assertNotFound();
            $this->assertSame('Não há recibos para exportar com estes filtros.', $response->getContent());
        }

        $this->assertSame($before, glob(storage_path('app/temp/*receipts_*.zip')) ?: []);
    }

    public function test_only_finance_exports_receipts(): void
    {
        $agent = $this->agent('Joana');
        $this->commissionWithReceipt($agent, 3, 'X');
        $this->actingAs($agent)->get('/api/commissions/export-receipts')->assertForbidden();
        $this->actingAs($agent)->get('/api/salaries/export-receipts')->assertForbidden();
    }

    public function test_entry_names_are_flat_and_the_extension_is_vetted(): void
    {
        $this->assertSame('sem-nome_u1_01_2026_r9_receipt.pdf', ReceiptZip::entryName(null, 1, 1, 2026, 9, null));
        $this->assertSame('sem-nome_u1_01_2026_r9_receipt.pdf', ReceiptZip::entryName('../..', 1, 1, 2026, 9, 'pdf/../x'));
        $this->assertSame('joao-sa_u2_12_2025_r3_receipt.jpeg', ReceiptZip::entryName('João Sá', 2, 12, 2025, 3, 'JPEG'));
        $this->assertSame('a_u2_12_2025_r3_receipt.pdf', ReceiptZip::entryName('a', 2, 12, 2025, 3, 'averyverylongext'));
    }
}
