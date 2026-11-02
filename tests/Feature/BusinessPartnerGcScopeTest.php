<?php

namespace Tests\Feature;

use App\Models\BusinessPartner;
use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * LF-1106 — reunião de 27/08, decisão de 28/08: cada Gestora de Crédito vê só
 * os Parceiros de Negócio que criou ou associou (ou que estão nos processos
 * dela); a Super Gestora e o CEO veem todos. O parceiro já associado a um
 * processo continua visível no detalhe desse processo, e não há fuga pelo
 * endpoint de associação (um id de um contacto de outra GC é recusado como
 * se não existisse).
 */
class BusinessPartnerGcScopeTest extends TestCase
{
    use RefreshDatabase;

    private User $gcAna;
    private User $gcBeatriz;
    private BusinessPartner $partnerOfAna;
    private BusinessPartner $partnerOfBeatriz;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Mail::fake();
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $this->gcAna = $this->user('CreditTeamManager', 'Ana GC');
        $this->gcBeatriz = $this->user('CreditTeamManager', 'Beatriz GC');

        $this->partnerOfAna = BusinessPartner::create(['name' => 'Imobiliária da Ana', 'email' => 'ana-parceiro@example.invalid', 'phone' => '911111111']);
        $this->partnerOfAna->grantTo($this->gcAna->id);
        $this->partnerOfBeatriz = BusinessPartner::create(['name' => 'Imobiliária da Beatriz', 'email' => 'beatriz-parceiro@example.invalid', 'phone' => '922222222']);
        $this->partnerOfBeatriz->grantTo($this->gcBeatriz->id);
    }

    private function user(string $role, string $name): User
    {
        return tap(User::factory()->create(['name' => $name]))->assignRole($role);
    }

    private function process(User $gc, ?BusinessPartner $partner = null): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first()
            ?? tap((new ProposalStatus())->forceFill([
                'slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2,
            ]))->save();
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();

        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $status->id,
            'creator_id' => $gc->id, 'stage' => 'Novo', 'priority' => 'media',
        ]);
        $proposal->forceFill(['credit_manager_id' => $gc->id, 'business_partner_id' => $partner?->id])->save();

        return $proposal;
    }

    /** @return array{options: list<string>, partner: ?string} names in the picker, and the process's partner card */
    private function detail(User $viewer, Proposal $proposal): array
    {
        $props = $this->actingAs($viewer)->get(route('process.detail', ['processId' => $proposal->id]))
            ->assertOk()->viewData('page')['props'];
        $this->assertTrue($props['permissions']['canAssignPartner'] ?? false, 'the viewer cannot associate a partner here');

        return [
            'options' => collect($props['partnerOptions'])->pluck('name')->sort()->values()->all(),
            'partner' => $props['proposal']['businessPartner']['name'] ?? null,
        ];
    }

    private function associate(User $actor, Proposal $proposal, array $payload)
    {
        return $this->actingAs($actor)->post("/processos/{$proposal->id}/parceiro-negocio", $payload);
    }

    public function test_a_gc_picker_lists_only_her_own_partners(): void
    {
        $this->assertSame(['Imobiliária da Ana'], $this->detail($this->gcAna, $this->process($this->gcAna))['options']);
        $this->assertSame(['Imobiliária da Beatriz'], $this->detail($this->gcBeatriz, $this->process($this->gcBeatriz))['options']);
    }

    public function test_the_super_gc_and_the_ceo_see_every_partner(): void
    {
        $all = ['Imobiliária da Ana', 'Imobiliária da Beatriz'];
        $proposal = $this->process($this->gcAna);
        foreach (['CreditManager', 'CEO'] as $role) {
            $this->assertSame($all, $this->detail($this->user($role, $role), $proposal)['options'], $role);
        }
    }

    public function test_the_partner_on_a_process_stays_visible_there_and_in_its_picker(): void
    {
        // Beatriz's partner was associated (by the SGC, say) on a process Ana now holds.
        $proposal = $this->process($this->gcAna, $this->partnerOfBeatriz);

        $detail = $this->detail($this->gcAna, $proposal);
        $this->assertSame('Imobiliária da Beatriz', $detail['partner']);
        $this->assertSame(['Imobiliária da Ana', 'Imobiliária da Beatriz'], $detail['options']);

        // …but only on that process.
        $this->assertSame(['Imobiliária da Ana'], $this->detail($this->gcAna, $this->process($this->gcAna))['options']);
    }

    public function test_a_gc_cannot_associate_another_gcs_partner_by_id(): void
    {
        $proposal = $this->process($this->gcAna);

        $this->associate($this->gcAna, $proposal, ['business_partner_id' => $this->partnerOfBeatriz->id])
            ->assertSessionHasErrors(['business_partner_id' => 'O contacto selecionado não existe.']);
        $this->assertNull($proposal->fresh()->business_partner_id);

        // Same answer as an id that does not exist: no oracle.
        $this->associate($this->gcAna, $proposal, ['business_partner_id' => 999999])
            ->assertSessionHasErrors(['business_partner_id' => 'O contacto selecionado não existe.']);

        $this->associate($this->gcAna, $proposal, ['business_partner_id' => $this->partnerOfAna->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->partnerOfAna->id, $proposal->fresh()->business_partner_id);
    }

    public function test_a_partner_the_gc_creates_becomes_hers_and_only_hers(): void
    {
        $proposal = $this->process($this->gcAna);

        $this->associate($this->gcAna, $proposal, ['new_partner' => ['name' => 'Nova Imobiliária', 'email' => 'nova@example.invalid']])
            ->assertSessionHasNoErrors();

        $this->assertSame(['Imobiliária da Ana', 'Nova Imobiliária'], $this->detail($this->gcAna, $this->process($this->gcAna))['options']);
        $this->assertSame(['Imobiliária da Beatriz'], $this->detail($this->gcBeatriz, $this->process($this->gcBeatriz))['options']);

        // Beatriz creates one on a process held by Ana: it is hers (she
        // created it) and Ana's (her process).
        $this->associate($this->gcBeatriz, $proposal, ['new_partner' => ['name' => 'Outra Imobiliária', 'email' => 'outra@example.invalid']])
            ->assertSessionHasNoErrors();
        $this->assertSame(['Imobiliária da Beatriz', 'Outra Imobiliária'], $this->detail($this->gcBeatriz, $this->process($this->gcBeatriz))['options']);
        $this->assertSame(['Imobiliária da Ana', 'Nova Imobiliária', 'Outra Imobiliária'], $this->detail($this->gcAna, $this->process($this->gcAna))['options']);
    }

    public function test_a_partner_the_super_gc_associates_on_a_gc_process_becomes_that_gcs(): void
    {
        $sgc = $this->user('CreditManager', 'Super GC');
        $proposal = $this->process($this->gcAna);

        $this->associate($sgc, $proposal, ['business_partner_id' => $this->partnerOfBeatriz->id])->assertSessionHasNoErrors();

        $this->assertSame(['Imobiliária da Ana', 'Imobiliária da Beatriz'], $this->detail($this->gcAna, $this->process($this->gcAna))['options']);
    }

    /**
     * Review of #812 (MED): «Novo contacto» with the email of another GC's
     * contact used to reuse it — her phone showed on Ana's process, it joined
     * Ana's picker, and Ana's typed name renamed Beatriz's contact everywhere.
     */
    public function test_creating_a_partner_with_another_gcs_email_gives_her_her_own_contact_and_reveals_nothing(): void
    {
        $proposal = $this->process($this->gcAna);

        $response = $this->associate($this->gcAna, $proposal, ['new_partner' => ['name' => 'Nome da Ana', 'email' => 'Beatriz-Parceiro@example.invalid']]);

        // The same answer as for an email nobody has.
        $response->assertSessionHasNoErrors()->assertSessionHas('success', 'Parceiro de Negócio associado: Nome da Ana.');

        // Beatriz's contact is untouched…
        $this->assertSame('Imobiliária da Beatriz', $this->partnerOfBeatriz->fresh()->name);
        $this->assertSame('922222222', $this->partnerOfBeatriz->fresh()->phone);
        $this->assertNotSame($this->partnerOfBeatriz->id, $proposal->fresh()->business_partner_id);

        // …and Ana sees only what she typed.
        $props = $this->actingAs($this->gcAna)->get(route('process.detail', ['processId' => $proposal->id]))->viewData('page')['props'];
        $this->assertSame('Nome da Ana', $props['proposal']['businessPartner']['name']);
        $this->assertNull($props['proposal']['businessPartner']['phone']);
        $this->assertSame(['Imobiliária da Ana', 'Nome da Ana'], $this->detail($this->gcAna, $this->process($this->gcAna))['options']);
        $this->assertSame(['Imobiliária da Beatriz'], $this->detail($this->gcBeatriz, $this->process($this->gcBeatriz))['options']);

        // Her own contact is still reused by email.
        $this->associate($this->gcAna, $this->process($this->gcAna), ['new_partner' => ['name' => 'Nome da Ana', 'email' => 'beatriz-parceiro@example.invalid', 'phone' => '933333333']])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, BusinessPartner::where('email', 'beatriz-parceiro@example.invalid')->where('name', 'Nome da Ana')->count());
        $this->assertSame('922222222', $this->partnerOfBeatriz->fresh()->phone);
    }

    public function test_a_gc_newly_assigned_to_a_process_gets_its_partner(): void
    {
        $sgc = $this->user('CreditManager', 'Super GC');
        $proposal = $this->process($this->gcAna, $this->partnerOfAna);

        $this->actingAs($sgc)->post("/processos/{$proposal->id}/gestora-credito", ['credit_manager_id' => $this->gcBeatriz->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->gcBeatriz->id, $proposal->fresh()->credit_manager_id);

        $this->assertSame(['Imobiliária da Ana', 'Imobiliária da Beatriz'], $this->detail($this->gcBeatriz, $this->process($this->gcBeatriz))['options']);
    }

    /** Review of #812 (LOW): more pairs than one chunk, none skipped. */
    public function test_the_backfill_grants_every_pair_across_chunks(): void
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first()
            ?? tap((new ProposalStatus())->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2]))->save();
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        $now = now();
        DB::table('business_partners')->insert(collect(range(1, 1100))->map(fn ($i) => [
            'name' => "P{$i}", 'email' => "p{$i}@example.invalid", 'created_at' => $now, 'updated_at' => $now,
        ])->all());
        $ids = DB::table('business_partners')->where('email', 'like', 'p%@example.invalid')->pluck('id');
        $this->assertCount(1100, $ids);
        foreach ($ids->chunk(500) as $chunk) {
            DB::table('proposals')->insert($chunk->map(fn ($id) => [
                'business_sector_id' => 2, 'proposal_status_id' => $status->id, 'stage' => 'Novo', 'priority' => 'media',
                'creator_id' => $this->gcAna->id, 'credit_manager_id' => $this->gcBeatriz->id, 'business_partner_id' => $id,
                'created_at' => $now, 'updated_at' => $now,
            ])->values()->all());
        }
        DB::table('business_partner_user')->delete();

        $migration = require database_path('migrations/2026_10_31_120000_create_business_partner_user_table.php');
        $migration->up();

        $this->assertSame(1100, DB::table('business_partner_user')->where('user_id', $this->gcAna->id)->whereIn('business_partner_id', $ids)->count());
        $this->assertSame(1100, DB::table('business_partner_user')->where('user_id', $this->gcBeatriz->id)->whereIn('business_partner_id', $ids)->count());
    }

    public function test_the_migration_gives_existing_partners_to_the_gc_and_creator_of_their_processes(): void
    {
        $consultant = $this->user('Consultant', 'Consultor');
        $legacy = BusinessPartner::create(['name' => 'Parceiro Antigo', 'email' => 'antigo@example.invalid']);
        $orphan = BusinessPartner::create(['name' => 'Sem Processo', 'email' => 'orfao@example.invalid']);
        $proposal = $this->process($this->gcBeatriz, $legacy);
        $proposal->forceFill(['creator_id' => $consultant->id])->save();
        DB::table('business_partner_user')->delete();

        $migration = require database_path('migrations/2026_10_31_120000_create_business_partner_user_table.php');
        $migration->up();

        $owners = fn (BusinessPartner $p) => DB::table('business_partner_user')->where('business_partner_id', $p->id)->orderBy('user_id')->pluck('user_id')->all();
        $this->assertSame(collect([$this->gcBeatriz->id, $consultant->id])->sort()->values()->all(), $owners($legacy));
        $this->assertSame([], $owners($orphan));
        $this->assertFalse($legacy->isVisibleTo($this->gcAna));
        $this->assertTrue($orphan->isVisibleTo($this->user('CEO', 'CEO')));
    }
}
