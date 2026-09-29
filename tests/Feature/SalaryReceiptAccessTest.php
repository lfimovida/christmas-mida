<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\SalaryPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-286 — a payslip is the most personal document the platform holds, and the
 * self-service routes (`api/my-salaries/...`) carry NO role middleware: the
 * only thing between an authenticated user and a colleague's payslip PDF is
 * the `where('user_id', Auth::id())` in myPayments() and downloadOwnReceipt().
 *
 * Every fixture here holds TWO users' payroll on purpose. A single-tenant
 * fixture cannot tell a scoped query apart from an unscoped one — drop the
 * filter and the same rows come back — so it would pass just as happily
 * against a controller that leaks the whole company's payroll.
 */
class SalaryReceiptAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'FinancialDirector', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        Storage::fake('private');
    }

    private function makeUser(?string $role = null): User
    {
        $user = User::factory()->create();
        if ($role !== null) {
            $user->assignRole($role);
        }

        return $user;
    }

    /**
     * A salary payment for $owner with a real (unencrypted) receipt file on the
     * faked private disk, so the happy path streams a genuine response body
     * rather than being short-circuited by a missing file.
     */
    private function makePaymentWithReceipt(User $owner, User $creator, float $amount, int $month = 3): SalaryPayment
    {
        $payment = SalaryPayment::create([
            'user_id' => $owner->id,
            'month' => $month,
            'year' => 2025,
            'amount' => $amount,
            'is_paid' => true,
            'created_by' => $creator->id,
        ]);

        $path = "salary-receipts/{$payment->id}.pdf";
        Storage::disk('private')->put($path, "recibo-{$owner->id}");

        $document = Document::create([
            'name' => "recibo-{$owner->id}.pdf",
            'path' => $path,
            'size' => 12,
            'url' => null,
            'salary_payment_id' => $payment->id,
            'document_type' => 'salary_receipt',
            'is_sensitive' => true,
            'encrypted' => false,
            'created_by' => $creator->id,
        ]);

        $payment->document_id = $document->id;
        $payment->save();

        return $payment->fresh();
    }

    // ---- downloadOwnReceipt() ---------------------------------------------

    public function test_the_owner_downloads_their_own_receipt_and_a_colleague_gets_404(): void
    {
        $financial = $this->makeUser('FinancialDirector');
        $mine = $this->makeUser('Consultant');
        $theirs = $this->makeUser('Consultant');

        $minePayment = $this->makePaymentWithReceipt($mine, $financial, 1500.00);
        $this->makePaymentWithReceipt($theirs, $financial, 2500.00);

        // Âncora positiva: o dono recebe o SEU ficheiro.
        $this->actingAs($mine)
            ->get("/api/my-salaries/{$minePayment->id}/receipt/download")
            ->assertOk()
            ->assertSee("recibo-{$mine->id}", false);

        // Um colega recebe 404 — nem confirma que o pagamento existe.
        $this->actingAs($theirs)
            ->get("/api/my-salaries/{$minePayment->id}/receipt/download")
            ->assertNotFound();
    }

    /**
     * O pagamento aponta para um Document que já não existe (numa tabela MyISAM,
     * como no dump de produção, a FK «set null» não actua). hasReceipt() continua
     * a dizer que sim; sem a guarda, getFileStream(null) lança um TypeError que o
     * catch (\Exception) não apanha e a resposta é um 500 genérico.
     */
    public function test_a_receipt_whose_document_row_is_gone_answers_404(): void
    {
        $financial = $this->makeUser('FinancialDirector');
        $mine = $this->makeUser('Consultant');
        $minePayment = $this->makePaymentWithReceipt($mine, $financial, 1500.00);

        // Âncora positiva: com o documento presente, o dono descarrega-o.
        $this->actingAs($mine)
            ->get("/api/my-salaries/{$minePayment->id}/receipt/download")
            ->assertOk()
            ->assertSee("recibo-{$mine->id}", false);

        Schema::disableForeignKeyConstraints();
        DB::table('documents')->where('id', $minePayment->document_id)->delete();
        Schema::enableForeignKeyConstraints();

        $this->assertTrue($minePayment->fresh()->hasReceipt(), 'O document_id tem de continuar preenchido para o teste ter sentido.');

        $this->actingAs($mine)
            ->get("/api/my-salaries/{$minePayment->id}/receipt/download")
            ->assertNotFound();
    }

    public function test_the_financial_director_routes_stay_closed_to_the_owner(): void
    {
        $financial = $this->makeUser('FinancialDirector');
        $mine = $this->makeUser('Consultant');
        $minePayment = $this->makePaymentWithReceipt($mine, $financial, 1500.00);

        $this->actingAs($financial)
            ->get("/api/salaries/{$minePayment->id}/receipt/download")
            ->assertOk();
        $this->actingAs($mine)
            ->get("/api/salaries/{$minePayment->id}/receipt/download")
            ->assertForbidden();
    }

    public function test_my_receipts_page_renders_for_any_authenticated_user(): void
    {
        $this->actingAs($this->makeUser('Consultant'))
            ->get('/pagamentos/meus-recibos')
            ->assertOk();
    }

    // ---- myPayments(): the ->where('user_id', Auth::id()) scope ----------

    public function test_my_payments_returns_only_my_own(): void
    {
        $financial = $this->makeUser('FinancialDirector');
        $mine = $this->makeUser('Consultant');
        $theirs = $this->makeUser('Consultant');

        // Two months for me, two for a colleague. Without the colleague's rows
        // the assertion below could not distinguish a scoped query from an
        // unscoped one.
        $mineMarch = $this->makePaymentWithReceipt($mine, $financial, 1500.00, 3);
        $mineApril = $this->makePaymentWithReceipt($mine, $financial, 1600.00, 4);
        $theirsMarch = $this->makePaymentWithReceipt($theirs, $financial, 2500.00, 3);
        $theirsApril = $this->makePaymentWithReceipt($theirs, $financial, 2600.00, 4);

        $payments = $this->actingAs($mine)
            ->getJson('/api/my-salaries')
            ->assertOk()
            ->json('data');

        $this->assertCount(2, $payments, 'Only the authenticated user\'s own payments may be listed.');

        $ids = collect($payments)->pluck('id')->all();
        sort($ids);
        $expected = [$mineMarch->id, $mineApril->id];
        sort($expected);
        $this->assertSame($expected, $ids);

        $this->assertNotContains($theirsMarch->id, $ids, 'A colleague\'s payslip row leaked into my list.');
        $this->assertNotContains($theirsApril->id, $ids, 'A colleague\'s payslip row leaked into my list.');

        // The amounts are the payload that matters: a dropped scope publishes
        // the whole company's payroll.
        $amounts = collect($payments)->pluck('amount')->map(fn ($a) => (float) $a)->sort()->values()->all();
        $this->assertSame([1500.0, 1600.0], $amounts);
        $this->assertNotContains(2500.0, $amounts);
        $this->assertNotContains(2600.0, $amounts);
    }
}
