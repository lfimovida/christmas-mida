<?php

namespace Tests\Feature\Mida;

use App\Models\MidaDataSource;
use App\Models\MidaDataSourceAudit;
use App\Services\Mida\External\MidaExternalPdfExtractor;
use App\Services\Mida\MidaEmbedder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Mockery;
use App\Models\MidaInternalDocument;
use Spatie\Permission\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MidaDataSourcesAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $ceo;
    private User $consultant;
    private MidaDataSource $internal;
    private MidaDataSource $official;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        foreach (['SuperAdmin', 'CEO', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->admin = User::factory()->create();
        $this->admin->assignRole('SuperAdmin');
        $this->ceo = User::factory()->create();
        $this->ceo->assignRole('CEO');
        $this->consultant = User::factory()->create();
        $this->consultant->assignRole('Consultant');

        MidaDataSource::bootstrapKnownSources();
        $this->official = MidaDataSource::where('key', 'dre')->firstOrFail();
        $this->internal = MidaDataSource::create([
            'key' => 'internal-test', 'name' => 'Regulamentos', 'type' => 'internal_document',
            'enabled' => true, 'configuration' => [], 'status' => 'never_run',
        ]);
    }

    public function test_superadmin_can_list_show_create_and_update_a_source_and_audit_changes(): void
    {
        $this->actingAs($this->admin)->get(route('admin.mida.sources.index'))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.mida.sources.show', $this->internal))->assertOk();

        $this->actingAs($this->admin)->post(route('admin.mida.sources.store'), [
            'name' => 'Procedimentos', 'description' => 'Internos', 'type' => 'internal_document', 'enabled' => true,
        ])->assertRedirect();
        $created = MidaDataSource::where('name', 'Procedimentos')->firstOrFail();
        $this->assertDatabaseHas('mida_data_source_audits', ['source_id' => $created->id, 'action' => 'created', 'actor_id' => $this->admin->id]);

        $this->actingAs($this->admin)->put(route('admin.mida.sources.update', $created), [
            'name' => 'Procedimentos Atualizados', 'description' => 'Revistos', 'enabled' => false,
        ])->assertRedirect();
        $this->assertDatabaseHas('mida_data_sources', ['id' => $created->id, 'name' => 'Procedimentos Atualizados', 'enabled' => 0]);
        $this->assertDatabaseHas('mida_data_source_audits', ['source_id' => $created->id, 'action' => 'updated', 'actor_id' => $this->admin->id]);
    }

    public function test_non_superadmins_and_guests_are_denied_on_every_endpoint(): void
    {
        $requests = function (?User $user = null) {
            if ($user) $this->actingAs($user);
            return [
                $this->get(route('admin.mida.sources.index')),
                $this->get(route('admin.mida.sources.show', $this->internal)),
                $this->post(route('admin.mida.sources.store'), ['name' => 'x', 'type' => 'internal_document']),
                $this->put(route('admin.mida.sources.update', $this->internal), ['name' => 'x', 'description' => '', 'enabled' => true]),
                $this->post(route('admin.mida.sources.documents.store', $this->internal), []),
                $this->delete(route('admin.mida.sources.documents.destroy', [$this->internal, 999999])),
                $this->get(route('admin.mida.sources.documents.download', [$this->internal, 999999])),
            ];
        };
        foreach ([$this->ceo, $this->consultant] as $user) {
            foreach ($requests($user) as $response) {
                $this->assertContains($response->status(), [302, 403], "Role {$user->getRoleNames()->first()} reached a source route.");
            }
        }
        auth()->logout();
        foreach ($requests() as $response) {
            $this->assertContains($response->status(), [302, 401]);
        }
    }

    public function test_forged_provider_url_configuration_and_official_rename_are_rejected(): void
    {
        $this->actingAs($this->admin)->post(route('admin.mida.sources.store'), [
            'name' => 'Forged', 'type' => 'dre', 'provider' => 'evil', 'url' => 'http://evil', 'configuration' => ['url' => 'http://evil'],
        ])->assertSessionHasErrors('type');

        $this->actingAs($this->admin)->put(route('admin.mida.sources.update', $this->official), [
            'name' => 'Altered DRE', 'description' => 'forged', 'enabled' => false,
        ])->assertSessionHasErrors('name');
        $this->assertSame('Diário da República', $this->official->fresh()->name);
    }

    public function test_official_source_accepts_only_an_enabled_toggle(): void
    {
        $this->actingAs($this->admin)->put(route('admin.mida.sources.update', $this->official), ['enabled' => false])
            ->assertRedirect();
        $this->assertFalse($this->official->fresh()->enabled);
    }

    public function test_internal_source_rejects_each_unsupported_configuration_field(): void
    {
        foreach (['provider' => 'evil', 'url' => 'https://evil.test', 'configuration' => ['url' => 'https://evil.test'], 'type' => 'dre'] as $field => $value) {
            $payload = ['name' => 'Forged', 'type' => 'internal_document', $field => $value];
            $this->actingAs($this->admin)->post(route('admin.mida.sources.store'), $payload)->assertSessionHasErrors($field);
        }
    }

    public function test_document_routes_cannot_cross_source_boundaries(): void
    {
        $other = MidaDataSource::create(['key' => 'other', 'name' => 'Other', 'type' => 'internal_document', 'enabled' => true, 'configuration' => [], 'status' => 'never_run']);
        $this->actingAs($this->admin)->get(route('admin.mida.sources.show', $other))->assertOk();
        $document = MidaInternalDocument::create([
            'source_id' => $other->id, 'title' => 'Other', 'filename' => 'other.pdf', 'path' => 'mida/internal/other/other.pdf',
            'checksum' => hash('sha256', 'other'), 'status' => 'success', 'chunk_count' => 0,
        ]);
        $this->actingAs($this->admin)->delete(route('admin.mida.sources.documents.destroy', [$this->internal, $document->id]))->assertNotFound();
        $this->actingAs($this->admin)->get(route('admin.mida.sources.documents.download', [$this->internal, $document->id]))->assertNotFound();
        $this->assertDatabaseHas('mida_internal_documents', ['id' => $document->id, 'source_id' => $other->id]);
    }

    public function test_superadmin_can_upload_download_and_remove_a_private_document_over_http(): void
    {
        config(['services.mida.enabled' => true]);
        Storage::fake('private');
        $extractor = Mockery::mock(MidaExternalPdfExtractor::class);
        $extractor->shouldReceive('extract')->once()->andReturn(['text' => 'O regulamento interno estabelece sete dias úteis para rever o pedido de crédito.', 'page_count' => 1]);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embed')->once()->andReturn([[1.0, 0.0]]);
        $this->app->instance(MidaExternalPdfExtractor::class, $extractor);
        $this->app->instance(MidaEmbedder::class, $embedder);
        $this->actingAs($this->admin)->post(route('admin.mida.sources.documents.store', $this->internal), [
            'title' => 'Regulamento de Crédito',
            'document' => UploadedFile::fake()->createWithContent('credito.pdf', "%PDF-1.4\nsynthetic\n%%EOF"),
        ])->assertRedirect()->assertSessionHas('success');
        $document = $this->internal->documents()->sole();
        $this->assertSame('success', $document->status);
        Storage::disk('private')->assertExists($document->path);
        $this->get(route('admin.mida.sources.documents.download', [$this->internal, $document->id]))
            ->assertOk()->assertDownload('credito.pdf');
        $this->delete(route('admin.mida.sources.documents.destroy', [$this->internal, $document->id]))->assertRedirect();
        $this->assertDatabaseMissing('mida_internal_documents', ['id' => $document->id]);
        $this->assertDatabaseMissing('mida_internal_document_chunks', ['document_id' => $document->id]);
        Storage::disk('private')->assertMissing($document->path);
    }
}
