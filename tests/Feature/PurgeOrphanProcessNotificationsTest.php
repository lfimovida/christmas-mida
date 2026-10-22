<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Lead;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\Simulation;
use App\Models\User;
use App\Support\ProcessNotificationLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LF-100517: `notifications:purge-orphans` apaga os sinos de processos que já
 * não existem — e só esses. Um sino de uma Lead ou de uma Simulação com o MESMO
 * id numérico de um processo apagado não é desse processo e fica.
 */
class PurgeOrphanProcessNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->user = User::factory()->create();
    }

    private function makeProposal(): Proposal
    {
        $status = new ProposalStatus();
        $status->forceFill(['slug' => 'funding-pending-validation-' . uniqid(), 'name' => 'x', 'business_sector_id' => 2])->save();

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->user->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
        ]);
    }

    /** Uma linha de `notifications` com a forma que o BaseNotification::toArray() grava. */
    private function bell(string $type, ?string $relatedType, ?int $relatedId, array $payload = []): string
    {
        $id = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id'              => $id,
            'type'            => 'App\\Notifications\\X',
            'notifiable_type' => User::class,
            'notifiable_id'   => $this->user->id,
            'data'            => json_encode([
                'type'               => $type,
                'title'              => 'Processo LFS.10.001 — Ana Cliente',
                'data'               => $payload + ['client_name' => 'Ana Cliente'],
                'related_model_type' => $relatedType,
                'related_model_id'   => $relatedId,
            ]),
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        return $id;
    }

    /** @return array<string, string> o cenário: nome => id da linha */
    private function scenario(): array
    {
        $live = $this->makeProposal();
        $gone = $this->makeProposal();
        $goneId = $gone->id;
        // Apagado à mão, como as rotas de apagar faziam antes do #592: os sinos ficam.
        DB::table('proposals')->where('id', $goneId)->delete();

        return [
            'live_related'     => $this->bell('process_note_added', Proposal::class, $live->id),
            'live_payload'     => $this->bell('funding_documents_submitted', null, null, ['proposal_id' => $live->id]),
            'gone_related'     => $this->bell('process_note_added', Proposal::class, $goneId),
            'gone_payload'     => $this->bell('funding_documents_submitted', null, null, ['proposal_id' => $goneId]),
            'gone_payload_str' => $this->bell('rgpd_consent_confirmed', null, null, ['proposal_id' => (string) $goneId]),
            // Ligado aos dois: basta um deles já não existir.
            'mixed'            => $this->bell('process_note_added', Proposal::class, $live->id, ['proposal_id' => $goneId]),
            'lead_same_id'     => $this->bell('new_lead', Lead::class, $goneId),
            // Passa o pré-filtro (fala em «proposal»): é o tipo que o deixa ficar.
            'lead_with_word'   => $this->bell('new_lead', Lead::class, $goneId, ['note' => 'Lead convertida (proposal)']),
            'simulation_same'  => $this->bell('simulation_created', Simulation::class, $goneId),
            'unlinked'         => $this->bell('birthday_reminder', null, null),
        ];
    }

    private function exists(string $id): bool
    {
        return DB::table('notifications')->where('id', $id)->exists();
    }

    public function test_dry_run_counts_the_orphans_per_type_and_deletes_nothing(): void
    {
        $ids = $this->scenario();

        $this->artisan('notifications:purge-orphans')
            ->expectsOutputToContain('Sinos órfãos encontrados (antes): 4')
            ->expectsTable(['Tipo', 'Linhas'], [
                ['funding_documents_submitted', 1],
                ['process_note_added', 2],
                ['rgpd_consent_confirmed', 1],
            ])
            ->expectsOutputToContain('Dry-run: nada foi apagado')
            ->assertSuccessful();

        foreach ($ids as $name => $id) {
            $this->assertTrue($this->exists($id), "dry-run apagou {$name}");
        }
    }

    public function test_apply_deletes_only_the_bells_of_processes_that_no_longer_exist(): void
    {
        $ids = $this->scenario();

        $this->artisan('notifications:purge-orphans', ['--apply' => true])
            ->expectsOutputToContain('Sinos órfãos que restam (depois): 0')
            ->expectsOutputToContain('Apagadas 4 linha(s)')
            ->assertSuccessful();

        foreach (['gone_related', 'gone_payload', 'gone_payload_str', 'mixed'] as $name) {
            $this->assertFalse($this->exists($ids[$name]), "{$name} devia ter saído");
        }
        foreach (['live_related', 'live_payload', 'lead_same_id', 'lead_with_word', 'simulation_same', 'unlinked'] as $name) {
            $this->assertTrue($this->exists($ids[$name]), "{$name} devia ter ficado");
        }

        // Correr outra vez não apaga mais nada.
        $this->artisan('notifications:purge-orphans', ['--apply' => true])
            ->expectsOutputToContain('Nada a apagar')
            ->assertSuccessful();
        $this->assertSame(6, DB::table('notifications')->count());
    }

    public function test_an_empty_proposals_table_refuses_to_delete_anything(): void
    {
        $this->bell('process_note_added', Proposal::class, 999999);

        $this->artisan('notifications:purge-orphans', ['--apply' => true])
            ->expectsOutputToContain('A tabela proposals está vazia')
            ->assertFailed();

        $this->assertSame(1, DB::table('notifications')->count());
    }

    /**
     * A condição `related_model_type = Proposal` das formas de ligação (a que o
     * apagar do #592 e a retirada usam): um sino de Lead ou de Simulação com o
     * mesmo id do processo não é apanhado.
     */
    public function test_the_link_query_never_takes_a_lead_or_simulation_bell_with_the_same_id(): void
    {
        $proposal = $this->makeProposal();
        $mine    = $this->bell('process_note_added', Proposal::class, $proposal->id);
        $payload = $this->bell('funding_documents_submitted', null, null, ['proposal_id' => $proposal->id]);
        $lead    = $this->bell('new_lead', Lead::class, $proposal->id);
        $sim     = $this->bell('simulation_created', Simulation::class, $proposal->id);

        $found = ProcessNotificationLinks::whereLinkedTo(DB::table('notifications'), [$proposal->id])
            ->pluck('id')->sort()->values()->all();

        $this->assertSame(collect([$mine, $payload])->sort()->values()->all(), $found);
        $this->assertNotContains($lead, $found);
        $this->assertNotContains($sim, $found);
    }
}
