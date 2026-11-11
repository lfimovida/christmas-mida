<?php

namespace Tests\Feature;

use App\Models\Commission;
use App\Models\CommissionReceipt;
use App\Models\CommissionStatus;
use App\Models\Document;
use App\Models\User;
use App\Services\DocumentStorageService;
use Database\Seeders\CommissionStatusSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * LF-100733 (revisão do LF-100679): a biblioteca (admin/documentos) não lista
 * nem gere os recibos de comissões e de vencimentos. Antes, o CEO, SuperAdmin,
 * Diretor de Operações e Coordenador Administrativo apagavam por id o ficheiro
 * de um recibo, mesmo de uma comissão paga: commission_receipts ficava a
 * apontar para nada e a regra do recibo (o dono, DF ou CEO; nunca pago) era
 * contornada.
 */
class AdminDocumentsPayReceiptsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->seed(CommissionStatusSeeder::class);
        Storage::fake(DocumentStorageService::DISK);

        $this->owner = User::factory()->create();
        $this->owner->assignRole('Consultant');
    }

    private function admin(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function document(string $type, array $extra = []): Document
    {
        $path = 'private-documents/'.$type.'-'.uniqid().'.pdf';
        Storage::disk(DocumentStorageService::DISK)->put($path, 'cifrado');

        return Document::create(array_merge([
            'name' => $type.'.pdf', 'path' => $path, 'size' => 7, 'url' => null,
            'document_type' => $type, 'is_sensitive' => true, 'encrypted' => true,
        ], $extra));
    }

    /** @return array{0: Commission, 1: CommissionReceipt, 2: Document} */
    private function paidCommissionReceipt(): array
    {
        $commission = Commission::create([
            'year' => 2026, 'month' => 5, 'user_id' => $this->owner->id,
            'commission_status_id' => CommissionStatus::where('slug', 'paid')->value('id'),
            'total_api' => 1000, 'gross_commission' => 321.87, 'retention_fund' => 0, 'net_amount' => 321.87,
            'commission_refund_total' => 0, 'total_charged' => 0,
            'cancellation_debt_created' => 0, 'cancellation_debt_deducted' => 0,
        ]);
        $doc = $this->document('commission_receipt', ['commission_id' => $commission->id]);
        $receipt = CommissionReceipt::create([
            'commission_id' => $commission->id, 'user_id' => $this->owner->id, 'document_id' => $doc->id,
            'file_name' => 'recibo-verde.pdf', 'path' => $doc->path, 'bucket' => 'local',
        ]);

        return [$commission, $receipt, $doc];
    }

    public static function libraryRoles(): array
    {
        return [
            'CEO' => ['CEO'],
            'SuperAdmin' => ['SuperAdmin'],
            'OperationsDirector' => ['OperationsDirector'],
            'AdministrativeCoordinator' => ['AdministrativeCoordinator'],
        ];
    }

    /** @dataProvider libraryRoles */
    public function test_the_library_cannot_delete_a_paid_commissions_receipt(string $role): void
    {
        [$commission, $receipt, $doc] = $this->paidCommissionReceipt();

        $this->actingAs($this->admin($role))
            ->delete(route('documents.destroy', ['id' => $doc->id]))
            ->assertNotFound();

        $this->assertDatabaseHas('documents', ['id' => $doc->id]);
        Storage::disk(DocumentStorageService::DISK)->assertExists($doc->path);
        $this->assertSame($doc->id, (int) $receipt->fresh()->document_id);
        $this->assertSame('paid', $commission->fresh()->commissionStatus->slug);
    }

    /** @dataProvider libraryRoles */
    public function test_the_library_cannot_delete_a_salary_receipt(string $role): void
    {
        $doc = $this->document('salary_receipt');

        $this->actingAs($this->admin($role))
            ->delete(route('documents.destroy', ['id' => $doc->id]))
            ->assertNotFound();

        $this->assertDatabaseHas('documents', ['id' => $doc->id]);
        Storage::disk(DocumentStorageService::DISK)->assertExists($doc->path);
    }

    public function test_the_library_cannot_edit_replace_or_assign_a_receipt(): void
    {
        [, , $doc] = $this->paidCommissionReceipt();
        $admin = $this->admin('OperationsDirector');
        $reader = $this->admin('Consultant');
        $before = Storage::disk(DocumentStorageService::DISK)->get($doc->path);

        $this->actingAs($admin)->get(route('documents.edit', ['id' => $doc->id]))->assertNotFound();
        $this->actingAs($admin)->patch(route('documents.update', ['id' => $doc->id]), [
            'name' => 'outro', 'file' => UploadedFile::fake()->createWithContent('novo.pdf', '%PDF-1.4 em claro'),
        ])->assertNotFound();
        $this->actingAs($admin)->post(route('documents.assign', ['id' => $doc->id]), ['user_ids' => [$reader->id]])->assertNotFound();

        $fresh = $doc->fresh();
        $this->assertSame($doc->path, $fresh->path);
        $this->assertSame('commission_receipt.pdf', $fresh->name);
        $this->assertSame($before, Storage::disk(DocumentStorageService::DISK)->get($doc->path));
        $this->assertSame(0, $doc->assignedUsers()->count());
    }

    public function test_the_library_list_hides_receipts_and_keeps_its_own_documents(): void
    {
        [, , $commissionDoc] = $this->paidCommissionReceipt();
        $salaryDoc = $this->document('salary_receipt');
        $library = Document::create(['name' => 'manual-interno.pdf', 'path' => 'documents/manual.pdf', 'size' => 1, 'url' => '', 'is_public' => false]);
        $typed = Document::create(['name' => 'regulamento.pdf', 'path' => 'documents/reg.pdf', 'size' => 1, 'url' => '', 'is_public' => false, 'document_type' => 'other']);

        $this->actingAs($this->admin('AdministrativeCoordinator'))->get(route('documents.manage'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->where('documents', function ($docs) use ($library, $typed, $commissionDoc, $salaryDoc) {
                    $ids = collect($docs)->pluck('id');

                    return $ids->contains($library->id) && $ids->contains($typed->id)
                        && ! $ids->contains($commissionDoc->id) && ! $ids->contains($salaryDoc->id);
                }));
    }

    public function test_a_receipt_row_without_its_type_is_still_refused_and_hidden(): void
    {
        [$commission] = $this->paidCommissionReceipt();
        $untyped = $this->document('other', ['document_type' => null, 'commission_id' => $commission->id]);
        $admin = $this->admin('OperationsDirector');

        $this->actingAs($admin)->delete(route('documents.destroy', ['id' => $untyped->id]))->assertNotFound();
        $this->assertDatabaseHas('documents', ['id' => $untyped->id]);
        $this->actingAs($admin)->get(route('documents.manage'))
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->where('documents', fn ($docs) => ! collect($docs)->pluck('id')->contains($untyped->id)));
    }

    public function test_a_library_document_can_still_be_deleted(): void
    {
        $library = $this->document('other');

        $this->actingAs($this->admin('AdministrativeCoordinator'))
            ->delete(route('documents.destroy', ['id' => $library->id]))
            ->assertRedirect(route('documents.manage'));

        $this->assertDatabaseMissing('documents', ['id' => $library->id]);
    }
}
