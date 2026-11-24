<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\DocumentStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-101118 (weekly re-audit 22/11) — replacing an identity document.
 *
 * The old file used to be deleted first and the result ignored: a disk that
 * refused the delete (disks return false, they do not throw) left the old
 * image on disk with no row pointing at it, out of reach of every later
 * delete and RGPD purge. Now the new file is stored first, then the old one
 * is deleted; a refused delete undoes the replacement, so the row keeps
 * pointing at the old image.
 */
class IdentityDocumentReplaceDeleteTest extends TestCase
{
    use RefreshDatabase;

    private const OLD_PATH = 'proposals/1/titulars/account_holder/1/identity-documents/cc_front_20260101000000.jpg';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
        $this->seed(\Database\Seeders\RolesSeeder::class);
        Role::findOrCreate('CreditManager', 'web');
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        Storage::fake('private');
        Storage::fake('public');
    }

    public function test_a_replacement_deletes_the_old_file_and_points_at_the_new_one(): void
    {
        $doc = $this->plantIdentityDocument();

        $replaced = DocumentStorageService::replaceIdentityDocument($doc, UploadedFile::fake()->image('novo.jpg'));

        $this->assertNotSame(self::OLD_PATH, $replaced->path);
        Storage::disk('private')->assertMissing(self::OLD_PATH);
        Storage::disk('private')->assertExists($replaced->path);
        $this->assertSame([$replaced->path], Storage::disk('private')->allFiles('proposals'));
    }

    public function test_a_refused_delete_keeps_the_old_file_as_the_documents_file(): void
    {
        $doc = $this->plantIdentityDocument();

        $realDisk = Storage::disk('private');
        $disk = Mockery::mock($realDisk)->makePartial();
        $disk->shouldReceive('delete')->andReturnUsing(
            fn ($path) => $path === self::OLD_PATH ? false : $realDisk->delete($path)
        );
        Storage::set('private', $disk);

        try {
            DocumentStorageService::replaceIdentityDocument($doc, UploadedFile::fake()->image('novo.jpg'));
            $this->fail('A replacement whose old file could not be deleted must not happen.');
        } catch (\Exception $e) {
            $this->assertSame(DocumentStorageService::REPLACE_NOT_DELETED_MESSAGE, $e->getMessage());
        } finally {
            Storage::set('private', $realDisk);
        }

        // The row still points at the old image, which is still on disk: it is
        // the document's file, reached by every later delete and RGPD purge.
        $this->assertSame(self::OLD_PATH, $doc->fresh()->path);
        Storage::disk('private')->assertExists(self::OLD_PATH);
        // …and the new file did not stay behind as an orphan.
        $this->assertSame([self::OLD_PATH], Storage::disk('private')->allFiles('proposals'));
    }

    public function test_the_old_cc_replace_path_follows_the_same_rule(): void
    {
        $doc = $this->plantIdentityDocument();

        $realDisk = Storage::disk('private');
        $disk = Mockery::mock($realDisk)->makePartial();
        $disk->shouldReceive('delete')->andReturnUsing(
            fn ($path) => $path === self::OLD_PATH ? false : $realDisk->delete($path)
        );
        Storage::set('private', $disk);

        try {
            DocumentStorageService::replaceCCDocument($doc, UploadedFile::fake()->image('novo.jpg'));
            $this->fail('A replacement whose old file could not be deleted must not happen.');
        } catch (\Exception $e) {
            $this->assertSame(DocumentStorageService::REPLACE_NOT_DELETED_MESSAGE, $e->getMessage());
        } finally {
            Storage::set('private', $realDisk);
        }

        $this->assertSame(self::OLD_PATH, $doc->fresh()->path);
        $this->assertSame([self::OLD_PATH], Storage::disk('private')->allFiles('proposals'));
    }

    private function plantIdentityDocument(): Document
    {
        $status = new ProposalStatus();
        $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2])->save();

        $creator = User::factory()->create();
        $creator->assignRole('CreditManager');

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => $creator->id,
            'stage' => 'Simulação banco',
            'priority' => 'media',
            'number' => '9301',
        ]);
        $details = FundingProposal::create([
            'proposal_id' => $proposal->id,
            'financing_type' => 'Crédito Habitação',
            'requested_capital' => 100000,
        ]);
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name' => 'Titular Teste',
            'email' => 'titular@teste.invalid',
            'phone_number' => '910000000',
            'first_holder' => true,
        ]);
        $holder->save();

        $doc = Document::create([
            'name' => 'cc.jpg',
            'path' => self::OLD_PATH,
            'size' => 12,
            'url' => null,
            'proposal_id' => $proposal->id,
            'account_holder_id' => $holder->id,
            'document_type' => 'cc',
            'identity_document_type' => 'cc',
            'is_sensitive' => true,
            'encrypted' => true,
            'cc_side' => 'front',
            'document_side' => 'front',
        ]);
        Storage::disk('private')->put(self::OLD_PATH, 'old-ciphertext');

        return $doc;
    }
}
