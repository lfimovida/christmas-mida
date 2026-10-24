<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Lead;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100376 — duas lacunas depois da retirada de consentimento:
 *  - a lead de um processo «Recusado RGPD» (expurgada pela retirada) não se
 *    edita: voltava a gravar o nome, o email e o telefone da pessoa;
 *  - os ficheiros temporários (CC, documento importante) de um assistente de
 *    criação abandonado saem do disco ao fim de 24 h.
 */
class RgpdWithdrawnLeadAndWizardUploadsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CEO', 'Consultant'] as $r) {
            Role::findOrCreate($r, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function user(string $role): User
    {
        $u = User::factory()->create();
        $u->assignRole($role);

        return $u;
    }

    private function leadOnProcess(string $stage, User $owner): Lead
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2])->save();
        }
        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $status->id,
            'creator_id' => $owner->id, 'stage' => $stage, 'priority' => 'media',
        ]);

        return Lead::create([
            'source' => 'centro_lf',
            'name' => '[expurgado]',
            'interest' => 'financiamento',
            'status' => 'proposta',
            'owner_id' => $owner->id,
            'proposal_id' => $proposal->id,
        ]);
    }

    private function editPayload(): array
    {
        return [
            'name' => 'Joana Reposta', 'email' => 'joana@example.test', 'phone' => '912345678',
            'source' => 'centro_lf', 'interest' => 'financiamento', 'status' => 'proposta',
            'notes' => 'nota com dados da cliente',
        ];
    }

    public function test_a_withdrawn_process_lead_refuses_the_edit_and_keeps_nothing(): void
    {
        $ceo = $this->user('CEO');
        $lead = $this->leadOnProcess('Recusado RGPD', $ceo);

        // A frase chega ao ecrã (marcada com X-Refusal-Reason), não a genérica.
        $res = $this->actingAs($ceo)
            ->putJson(route('leads.update', $lead->id), $this->editPayload())
            ->assertStatus(403);
        $this->assertStringContainsString('Recusado RGPD', (string) $res->json('message'));

        $lead->refresh();
        $this->assertSame('[expurgado]', $lead->name);
        $this->assertNull($lead->email);
        $this->assertNull($lead->phone);
        $this->assertNull($lead->notes);
    }

    public function test_a_lead_on_a_live_process_is_still_editable(): void
    {
        $ceo = $this->user('CEO');
        $lead = $this->leadOnProcess('Novo', $ceo);

        $this->actingAs($ceo)
            ->put(route('leads.update', $lead->id), $this->editPayload())
            ->assertRedirect();

        $this->assertSame('Joana Reposta', $lead->fresh()->name);
    }

    public function test_internal_notes_stay_allowed_on_a_withdrawn_lead_as_on_the_process(): void
    {
        $ceo = $this->user('CEO');
        $lead = $this->leadOnProcess('Recusado RGPD', $ceo);

        $this->actingAs($ceo)
            ->post(route('leads.note', $lead->id), ['note' => 'Cliente pediu para ser esquecido.'])
            ->assertRedirect();
    }

    private function putAged(string $path, int $hoursAgo): void
    {
        Storage::disk('local')->put($path, '%PDF CC');
        touch(Storage::disk('local')->path($path), now()->subHours($hoursAgo)->getTimestamp());
    }

    public function test_the_sweep_deletes_abandoned_wizard_uploads_and_keeps_fresh_ones(): void
    {
        Storage::fake('local');
        config(['session.lifetime' => 480]);

        $this->putAged('temp/identity-documents/old-cc.jpg', 25);
        $this->putAged('temp/important-documents/old-doc.pdf', 30);
        $this->putAged('temp/old-report-map.pdf', 48);
        $this->putAged('temp/identity-documents/fresh-cc.jpg', 2);
        $this->putAged('temp/important-documents/.gitignore', 100);
        // Fora de temp/: nunca tocado.
        $this->putAged('documents/kept.pdf', 100);

        $this->artisan('proposals:purge-abandoned-uploads')->assertSuccessful();

        $disk = Storage::disk('local');
        $this->assertFalse($disk->exists('temp/identity-documents/old-cc.jpg'));
        $this->assertFalse($disk->exists('temp/important-documents/old-doc.pdf'));
        $this->assertFalse($disk->exists('temp/old-report-map.pdf'));
        $this->assertTrue($disk->exists('temp/identity-documents/fresh-cc.jpg'));
        $this->assertTrue($disk->exists('temp/important-documents/.gitignore'));
        $this->assertTrue($disk->exists('documents/kept.pdf'));
    }

    public function test_a_longer_session_lifetime_widens_the_window(): void
    {
        Storage::fake('local');
        config(['session.lifetime' => 72 * 60]);

        $this->putAged('temp/identity-documents/two-days.jpg', 48);

        $this->artisan('proposals:purge-abandoned-uploads')->assertSuccessful();

        $this->assertTrue(Storage::disk('local')->exists('temp/identity-documents/two-days.jpg'));
    }

    public function test_dry_run_deletes_nothing(): void
    {
        Storage::fake('local');
        $this->putAged('temp/identity-documents/old-cc.jpg', 25);

        $this->artisan('proposals:purge-abandoned-uploads', ['--dry-run' => true])
            ->expectsOutputToContain('would purge: 1')
            ->assertSuccessful();

        $this->assertTrue(Storage::disk('local')->exists('temp/identity-documents/old-cc.jpg'));
    }

    public function test_the_sweep_is_scheduled_daily(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'proposals:purge-abandoned-uploads'));

        $this->assertCount(1, $events);
        $this->assertSame('55 6 * * *', $events->first()->expression);
    }
}
