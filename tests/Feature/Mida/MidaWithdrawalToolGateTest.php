<?php

namespace Tests\Feature\Mida;

use App\Models\Lead;
use App\Models\ProcessNote;
use App\Services\Mida\MidaFragmentStore;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaWithdrawalToolGateTest extends TestCase
{
    use DatabaseTruncation, MakesProcessEmailFixtures;

    private bool $isolatedDatabaseConfirmed = false;

    protected function beforeTruncatingDatabase(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertFalse(app()->configurationIsCached());
        \Tests\Support\MidaTestDatabase::confirm(app());
        $this->isolatedDatabaseConfirmed = true;
    }

    protected function tearDown(): void
    {
        try {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if ($this->isolatedDatabaseConfirmed) {
                $this->truncateTablesForAllConnections();
            }
        } finally {
            RefreshDatabaseState::$migrated = false;
            parent::tearDown();
        }
    }

    private function scenario(): array
    {
        $this->setUpProcessEmail();
        config(['process_email.enabled' => false]);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Storage::fake('private');
        Storage::fake('public');
        $owner = $this->staff('CEO', 'tool-gate@synthetic.test');
        [$a] = $this->creditProcess($owner, 'LF-REVOKED-TOOL-A', 'Synthetic Tool Alpha');
        [$b] = $this->creditProcess($owner, 'LF-INDEPENDENT-TOOL-B', 'Synthetic Tool Beta');
        foreach ([$a->id => 'REVOKED_PRIVATE_NOTE', $b->id => 'INDEPENDENT_PRIVATE_NOTE'] as $id => $note) {
            ProcessNote::create(['proposal_id' => $id, 'user_id' => $owner->id, 'note' => $note]);
        }
        $store = app(MidaFragmentStore::class);
        $versions = $store->snapshot([$a->id, $b->id], $owner);

        return [$owner, $a, $b, $store, $versions];
    }

    public function test_withdrawal_gate_overrides_an_old_repeatable_read_snapshot_for_all_tool_paths(): void
    {
        [$owner, $a, $b, $store] = $this->scenario();
        $linked = Lead::create(['name' => 'REVOKED_LINKED_LEAD', 'owner_id' => $owner->id, 'proposal_id' => $a->id, 'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);
        $convertedLater = Lead::create(['name' => 'REVOKED_LATE_LINK_LEAD', 'owner_id' => $owner->id, 'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);
        $independent = Lead::create(['name' => 'INDEPENDENT_LEAD', 'owner_id' => $owner->id, 'proposal_id' => $b->id, 'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);
        foreach ([$a->id => 'REVOKED_NOTIFICATION', $b->id => 'INDEPENDENT_NOTIFICATION'] as $id => $marker) {
            $owner->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'SyntheticToolNotification', 'data' => ['proposal_id' => $id, 'message' => $marker]]);
        }
        $leadNotification = (string) Str::uuid();
        $owner->notifications()->create(['id' => $leadNotification, 'type' => 'SyntheticLeadNotification', 'data' => [
            'related_model_type' => Lead::class, 'related_model_id' => $convertedLater->id, 'message' => 'REVOKED_LEAD_NOTIFICATION',
        ]]);
        $owner->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'SyntheticGeneralNotification', 'data' => ['message' => 'GENERAL_NOTIFICATION']]);
        DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::beginTransaction();
        $oldStage = DB::table('proposals')->where('id', $a->id)->value('stage');
        $this->assertNull(DB::table('leads')->where('id', $convertedLater->id)->value('proposal_id'));
        $gate = DB::connection('mida_lifecycle_gate');
        $this->assertNotSame((int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id, (int) $gate->selectOne('SELECT CONNECTION_ID() AS id')->id);
        $gate->table('proposals')->where('id', $a->id)->update(['stage' => 'Recusado RGPD']);
        $gate->table('leads')->where('id', $convertedLater->id)->update(['proposal_id' => $a->id]);
        $store->beginWithdrawal($a->id, ['lead_ids' => [$linked->id, $convertedLater->id]]);
        $this->assertSame($oldStage, DB::table('proposals')->where('id', $a->id)->value('stage'));
        $this->assertNull(DB::table('leads')->where('id', $convertedLater->id)->value('proposal_id'));
        $registry = app(MidaToolRegistry::class);

        $this->assertFalse($registry->canReadProcess($owner, $a->id));
        $this->assertTrue($registry->canReadProcess($owner, $b->id));
        $this->assertSame([$b->id], $registry->readableProcessIds($owner, [$a->id, $b->id]));
        foreach ([
            ['get_process', ['id' => $a->id]],
            ['get_process', ['process_number' => $a->number]],
            ['get_process_documents_status', ['process_id' => $a->id]],
            ['get_fine_summary', ['process_id' => $a->id]],
            ['add_process_note', ['process_id' => $a->id, 'note' => 'NEW_REVOKED_NOTE', 'dry_run' => false]],
            ['update_process_priority', ['process_id' => $a->id, 'priority' => 'alta', 'dry_run' => true]],
            ['add_lead_note', ['lead_id' => $linked->id, 'note' => 'REVOKED_LEAD_NOTE', 'dry_run' => false]],
            ['update_lead_status', ['lead_id' => $convertedLater->id, 'status' => 'ganho', 'dry_run' => true]],
            ['record_lead_contact_attempt', ['lead_id' => $convertedLater->id, 'outcome' => 'atendeu', 'dry_run' => false]],
            ['claim_lead', ['lead_id' => $convertedLater->id, 'dry_run' => true]],
            ['convert_lead', ['lead_id' => $convertedLater->id, 'dry_run' => true]],
        ] as [$tool, $args]) {
            foreach (['execute', 'executeForChat'] as $method) {
                $result = $registry->{$method}($tool, $args, $owner);
                $this->assertFalse($result['ok'], $method.' '.$tool);
                $this->assertStringNotContainsString('REVOKED_', $result['content']);
                $this->assertStringNotContainsString('Synthetic Tool Alpha', $result['content']);
            }
        }
        $this->assertSame(0, DB::table('process_notes')->where('note', 'NEW_REVOKED_NOTE')->count());
        $this->assertSame(0, DB::table('lead_activities')->where('note', 'REVOKED_LEAD_NOTE')->count());
        $allowed = $registry->executeForChat('get_process', ['id' => $b->id], $owner);
        $this->assertTrue($allowed['ok']);
        $this->assertStringContainsString('INDEPENDENT_PRIVATE_NOTE', $allowed['content']);
        $processes = $registry->executeForChat('list_processes', [], $owner);
        $this->assertTrue($processes['ok']);
        $this->assertSame([$b->id], array_column(json_decode($processes['content'], true)['processes'], 'id'));
        $this->assertGreaterThan(0, $processes['process_versions'][$b->id]);
        $leads = $registry->executeForChat('list_leads', [], $owner);
        $this->assertTrue($leads['ok']);
        $this->assertSame([$independent->id], array_column(json_decode($leads['content'], true)['leads'], 'id'));
        $this->assertNull($registry->evidenceReadRow('list_leads', (string) $convertedLater->id, $owner));
        $counts = $registry->execute('get_leads_pipeline_counts', [], $owner);
        $this->assertTrue($counts['ok']);
        $this->assertSame(1, json_decode($counts['content'], true)['total']);
        $notifications = $registry->executeForChat('list_notifications', [], $owner);
        $this->assertTrue($notifications['ok']);
        $this->assertStringNotContainsString('REVOKED_NOTIFICATION', $notifications['content']);
        $this->assertStringNotContainsString('REVOKED_LEAD_NOTIFICATION', $notifications['content']);
        $this->assertStringContainsString('INDEPENDENT_NOTIFICATION', $notifications['content']);
        $this->assertStringContainsString('GENERAL_NOTIFICATION', $notifications['content']);
        $this->assertNull($registry->evidenceReadRow('list_notifications', $leadNotification, $owner));
        DB::rollBack();
    }

    /**
     * LF-100849 (mutant W2) — the process pipeline counts read through
     * visibleProposalsQuery() alone (no per-process snapshot version), so the
     * withdrawn-process filter is what keeps a withdrawn process out of them.
     * Without it the withdrawn id reaches the source check and the whole answer
     * is refused for everyone who can see one withdrawn process. Every other
     * tool has a second guard, which is why dropping the filter left the
     * suite green.
     */
    public function test_process_pipeline_counts_leave_a_withdrawn_process_out_and_still_answer(): void
    {
        [$owner, $a, $b, $store] = $this->scenario();
        $store->beginWithdrawal($a->id, []);
        $registry = app(MidaToolRegistry::class);

        $counts = $registry->execute('get_process_pipeline_counts', [], $owner);

        $this->assertTrue($counts['ok'], 'one withdrawn process must not refuse the counts of the rest: '.$counts['content']);
        $body = json_decode($counts['content'], true);
        $this->assertSame(1, $body['total']);
        $this->assertSame(['Simulação banco' => 1], $body['by_stage']);
    }

    public function test_revocation_while_notes_are_materialized_discards_the_result_before_returning_bytes(): void
    {
        [$owner, $a, $b, $store] = $this->scenario();
        $armed = true;
        DB::listen(function ($query) use ($a, $store, &$armed): void {
            if ($armed && str_contains($query->sql, 'from `process_notes`')) {
                $armed = false;
                $store->beginWithdrawal($a->id, []);
            }
        });
        $registry = app(MidaToolRegistry::class);
        $result = $registry->execute('get_process', ['id' => $a->id], $owner);
        $this->assertFalse($armed, 'The source must change during the private payload read.');
        $this->assertFalse($result['ok']);
        $this->assertStringNotContainsString('REVOKED_PRIVATE_NOTE', $result['content']);
        $allowed = $registry->execute('get_process', ['id' => $b->id], $owner);
        $this->assertTrue($allowed['ok']);
        $this->assertStringContainsString('INDEPENDENT_PRIVATE_NOTE', $allowed['content']);
    }

    public function test_completed_cleanup_and_deleted_leads_cannot_reappear_from_an_old_snapshot_while_own_inserts_stay_usable(): void
    {
        [$owner, $a, , $store] = $this->scenario();
        $leads = [];
        foreach (['REVOKED_LATER_CONVERTED', 'REVOKED_PURGED_UNLINKED', 'REVOKED_DELETED', 'INDEPENDENT_UNLINKED'] as $name) {
            $leads[] = Lead::create(['name' => $name, 'owner_id' => $owner->id, 'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);
        }
        $notificationId = (string) Str::uuid();
        $owner->notifications()->create(['id' => $notificationId, 'type' => 'SyntheticLeadNotification', 'data' => [
            'related_model_type' => Lead::class, 'related_model_id' => $leads[0]->id, 'message' => 'REVOKED_OLD_LEAD_NOTIFICATION',
        ]]);
        DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::beginTransaction();
        $this->assertCount(4, Lead::all());
        $gate = DB::connection('mida_lifecycle_gate');
        $gate->table('leads')->where('id', $leads[0]->id)->update(['proposal_id' => $a->id]);
        $store->beginWithdrawal($a->id, ['lead_ids' => [$leads[0]->id]]);
        // Reproduce the committed terminal state of a cleanup on another
        // connection. The old reader must stay closed after the pending plan
        // and the original row bytes are gone, without a new lead tombstone.
        $gate->table('leads')->where('id', $leads[1]->id)->update(['name' => 'Removido', 'email' => null, 'phone' => null]);
        $gate->table('leads')->where('id', $leads[2]->id)->delete();
        $gate->table('mida_process_lifecycles')->where('proposal_id', $a->id)->update(['pending_erasure' => null]);
        $this->assertSame([], $store->pendingWithdrawalLeadIds());
        $this->assertSame('REVOKED_PURGED_UNLINKED', Lead::findOrFail($leads[1]->id)->name);
        $this->assertNotNull(Lead::find($leads[2]->id), 'The old RR snapshot still contains the deleted source.');
        $own = Lead::create(['name' => 'OWN_UNCOMMITTED_INSERT', 'owner_id' => $owner->id, 'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);
        $this->assertFalse($gate->table('leads')->where('id', $own->id)->exists());
        $registry = app(MidaToolRegistry::class);
        $result = $registry->executeForChat('list_leads', [], $owner);
        $this->assertTrue($result['ok']);
        $this->assertStringNotContainsString('REVOKED_', $result['content']);
        $this->assertEqualsCanonicalizing([$leads[3]->id, $own->id], array_column(json_decode($result['content'], true)['leads'], 'id'));
        foreach (array_slice($leads, 0, 3) as $revoked) {
            $this->assertNull($registry->evidenceReadRow('list_leads', (string) $revoked->id, $owner));
            $this->assertFalse($registry->execute('add_lead_note', ['lead_id' => $revoked->id, 'note' => 'PRIVATE_ARG', 'dry_run' => true], $owner)['ok']);
        }
        $this->assertTrue($registry->execute('add_lead_note', ['lead_id' => $own->id, 'note' => 'OWN_NOTE', 'dry_run' => true], $owner)['ok']);
        $counts = $registry->execute('get_leads_pipeline_counts', [], $owner);
        $this->assertTrue($counts['ok']);
        $this->assertSame(2, json_decode($counts['content'], true)['total']);
        $notifications = $registry->executeForChat('list_notifications', [], $owner);
        $this->assertTrue($notifications['ok']);
        $this->assertStringNotContainsString('REVOKED_OLD_LEAD_NOTIFICATION', $notifications['content']);
        $this->assertNull($registry->evidenceReadRow('list_notifications', $notificationId, $owner));
        DB::rollBack();
    }
}
