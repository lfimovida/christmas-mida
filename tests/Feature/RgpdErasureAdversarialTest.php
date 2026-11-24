<?php

namespace Tests\Feature;

use App\Http\Controllers\AcademyCandidatesController;
use App\Http\Controllers\LeadController;
use App\Models\AcademyCandidate;
use App\Models\AcademyEmailHistory;
use App\Models\CandidateNote;
use App\Models\House;
use App\Models\Lead;
use App\Models\MidaConversation;
use App\Models\MidaMemory;
use App\Models\MidaMessage;
use App\Models\RealEstateLead;
use App\Models\User;
use App\Services\LeadCaptureService;
use App\Services\Mida\MidaMemoryService;
use App\Services\Mida\MidaToolEvidence;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100644 — the five adversarial findings of the independent review of #916
 * (F1–F5), kept as regressions, plus the partial-failure, retry and
 * concurrency cases around each fix. Real writers, SQL, purgers and the real
 * reconciler; tables switched to MyISAM where DEV runs them that way.
 * The class leaves the schema mutated, so the next class migrates again.
 */
class RgpdErasureAdversarialTest extends TestCase
{
    use DatabaseTruncation;

    protected function beforeTruncatingDatabase(): void
    {
        \Tests\Support\MidaTestDatabase::confirm($this->app);
    }

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Role::findOrCreate('CEO', 'web');
    }

    private function user(): User
    {
        $u = User::factory()->create();
        $u->assignRole('CEO');

        return $u;
    }

    private function lead(User $u, array $a = []): Lead
    {
        return Lead::create($a + ['name' => 'Ana Silva', 'owner_id' => $u->id, 'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);
    }

    private function receipt(Lead $lead, User $u): string
    {
        return app(MidaToolEvidence::class)->captureRow('list_leads', ['id' => $lead->id, 'name' => $lead->name], [], $u);
    }

    /** A conversation of `$u` that read `$lead`, so names count in that account. */
    private function readLead(Lead $lead, User $u): MidaMessage
    {
        $chat = MidaConversation::create(['user_id' => $u->id, 'title' => 'Leads da semana']);

        return MidaMessage::create(['conversation_id' => $chat->id, 'role' => 'assistant', 'content' => 'Lida.', 'tool_calls' => ['tool_evidence' => [$this->receipt($lead, $u)], 'tool_lead_ids' => [$lead->id]]]);
    }

    private function failOnce(callable $matches, string $message = 'Synthetic failure'): \stdClass
    {
        $state = new \stdClass;
        $state->fired = false;
        DB::connection()->beforeExecuting(function ($sql) use ($matches, $state, $message) {
            if (! $state->fired && $matches($sql)) {
                $state->fired = true;
                throw new \RuntimeException($message);
            }
        });

        return $state;
    }

    private function myisam(string $table): void
    {
        foreach (DB::select('SELECT TABLE_NAME AS t, CONSTRAINT_NAME AS n FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND (TABLE_NAME = ? OR REFERENCED_TABLE_NAME = ?)', [$table, $table]) as $fk) {
            DB::statement("ALTER TABLE `{$fk->t}` DROP FOREIGN KEY `{$fk->n}`");
        }
        DB::statement("ALTER TABLE `{$table}` ENGINE=MyISAM");
        $this->assertSame('MyISAM', DB::selectOne('SELECT ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table])->e);
    }

    private function leadIdsOf(int $messageId): array
    {
        return json_decode((string) DB::table('mida_messages')->where('id', $messageId)->value('tool_calls'), true)['tool_lead_ids'] ?? [];
    }

    private function ageDeletion(int $leadId): void
    {
        DB::table('lead_deletions')->where('lead_id', $leadId)->update(['created_at' => now()->subMinutes(16)]);
    }

    // F1 — a partial message purge must keep enough state to retry ---------------

    public function test_partial_message_purge_must_leave_enough_state_to_retry_the_title(): void
    {
        $u = $this->user();
        $lead = $this->lead($u, ['phone' => '919990644']);
        $chat = MidaConversation::create(['user_id' => $u->id, 'title' => 'Ana Silva 919990644']);
        $msg = MidaMessage::create(['conversation_id' => $chat->id, 'role' => 'assistant', 'content' => 'Ana Silva 919990644', 'tool_calls' => ['tool_evidence' => [$this->receipt($lead, $u)], 'tool_lead_ids' => [$lead->id]]]);
        $fail = $this->failOnce(fn ($sql) => str_starts_with($sql, 'update') && str_contains($sql, 'mida_conversations') && str_contains($sql, 'title'), 'Synthetic failure before title update');

        $this->actingAs($u)->delete(route('leads.destroy', $lead->id))->assertRedirect();
        $this->assertTrue($fail->fired);
        // The receipt survives the failure: it is what the reconcile retries from.
        $this->assertContains($lead->id, $this->leadIdsOf($msg->id));

        $this->ageDeletion($lead->id);
        // First run purges; only a run that finds nothing left marks it complete.
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->assertNull(DB::table('lead_deletions')->where('lead_id', $lead->id)->value('mida_purged_at'));
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->assertNotNull(DB::table('lead_deletions')->where('lead_id', $lead->id)->value('mida_purged_at'));
        $this->assertSame('Removido', DB::table('mida_conversations')->where('id', $chat->id)->value('title'), 'Reconcile marked complete but personal title was orphaned from its evidence');
        $this->assertSame('Removido', DB::table('mida_messages')->where('id', $msg->id)->value('content'));
    }

    public static function legacyFailurePoints(): array
    {
        return [
            'before: title' => ['mida_conversations', 'title'],
            'during: body and receipt' => ['mida_messages', 'content'],
        ];
    }

    #[DataProvider('legacyFailurePoints')]
    public function test_a_failure_at_any_legacy_statement_is_retried_until_title_and_body_are_clean(string $table, string $column): void
    {
        $u = $this->user();
        $lead = $this->lead($u, ['phone' => '919990644']);
        $chat = MidaConversation::create(['user_id' => $u->id, 'title' => 'Ana Silva 919990644']);
        $msg = MidaMessage::create(['conversation_id' => $chat->id, 'role' => 'assistant', 'content' => 'Ana Silva 919990644', 'tool_calls' => ['tool_evidence' => [$this->receipt($lead, $u)], 'tool_lead_ids' => [$lead->id]]]);
        $fail = $this->failOnce(fn ($sql) => str_starts_with($sql, 'update') && str_contains($sql, $table) && str_contains($sql, $column));

        $this->actingAs($u)->delete(route('leads.destroy', $lead->id))->assertRedirect();
        $this->assertTrue($fail->fired);
        $this->assertContains($lead->id, $this->leadIdsOf($msg->id));

        // Inside the grace window: purges, but does not mark complete yet.
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->assertNull(DB::table('lead_deletions')->where('lead_id', $lead->id)->value('mida_purged_at'));
        $this->ageDeletion($lead->id);
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();

        $this->assertNotNull(DB::table('lead_deletions')->where('lead_id', $lead->id)->value('mida_purged_at'));
        $this->assertSame('Removido', DB::table('mida_conversations')->where('id', $chat->id)->value('title'));
        $this->assertSame('Removido', DB::table('mida_messages')->where('id', $msg->id)->value('content'));
        $this->assertNull(DB::table('mida_messages')->where('id', $msg->id)->value('tool_calls'));
    }

    public static function fragmentFailurePoints(): array
    {
        return [
            'before: title' => ['mida_conversations', 'title'],
            'during: fragment bytes' => ['mida_message_fragments', 'content'],
            'after: receipt metadata' => ['mida_messages', 'tool_calls'],
        ];
    }

    #[DataProvider('fragmentFailurePoints')]
    public function test_a_failure_at_any_fragment_statement_is_retried_and_keeps_the_other_lead(string $table, string $column): void
    {
        $u = $this->user();
        $erased = $this->lead($u, ['phone' => '919990644']);
        $kept = $this->lead($u, ['name' => 'Pessoa Viva', 'phone' => '919990645']);
        [$erasedReceipt, $keptReceipt] = [$this->receipt($erased, $u), $this->receipt($kept, $u)];
        $chat = MidaConversation::create(['user_id' => $u->id, 'title' => 'Ana Silva 919990644']);
        $msg = MidaMessage::create(['conversation_id' => $chat->id, 'role' => 'assistant', 'content_format' => 'fragments', 'tool_calls' => [
            'tool_evidence' => [$erasedReceipt, $keptReceipt], 'tool_lead_ids' => [$erased->id, $kept->id],
            'fragment_sources' => [0 => ['tool_evidence' => [$erasedReceipt]], 1 => ['tool_evidence' => [$keptReceipt]]],
        ]]);
        foreach (['Ana Silva 919990644', 'SYNTHETIC_KEPT'] as $position => $content) {
            DB::table('mida_message_fragments')->insert(['message_id' => $msg->id, 'position' => $position, 'content' => $content, 'state' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        $fail = $this->failOnce(fn ($sql) => str_starts_with($sql, 'update') && str_contains($sql, $table) && str_contains($sql, $column));

        $this->actingAs($u)->delete(route('leads.destroy', $erased->id))->assertRedirect();
        $this->assertTrue($fail->fired);
        $this->assertContains($erased->id, $this->leadIdsOf($msg->id));

        $this->ageDeletion($erased->id);
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();

        $this->assertNotNull(DB::table('lead_deletions')->where('lead_id', $erased->id)->value('mida_purged_at'));
        $this->assertSame('Removido', DB::table('mida_conversations')->where('id', $chat->id)->value('title'));
        $fragments = DB::table('mida_message_fragments')->where('message_id', $msg->id)->orderBy('position')->get();
        $this->assertNull($fragments[0]->content);
        $this->assertSame('purged', $fragments[0]->state);
        $this->assertSame('SYNTHETIC_KEPT', $fragments[1]->content);
        $this->assertSame([$kept->id], $this->leadIdsOf($msg->id));
    }

    // F2 — erased real-estate personal data must not come back -------------------

    /** @return array{0: User, 1: RealEstateLead, 2: Lead, 3: array} */
    private function realEstateLead(string $email = 'stale@invalid.example', string $phone = '919990644'): array
    {
        Role::findOrCreate('RealEstateAgent', 'web');
        $agent = User::factory()->create();
        $agent->assignRole('RealEstateAgent');
        $house = House::create(['title' => 'Casa sintetica', 'listing_type' => 'buy', 'location' => 'Rua Teste 1', 'city' => 'Braga', 'property_type' => 'apartment', 'price' => 250000, 'bedrooms' => 3, 'bathrooms' => 2, 'area' => 120, 'agent_id' => $agent->id, 'is_active' => true]);
        $payload = ['name' => 'Pessoa Sintetica', 'email' => $email, 'phone' => $phone, 'inquiry_date' => now()->toDateString(), 'status' => 'interested', 'notes' => 'Nota pessoal sintetica'];
        $source = RealEstateLead::create($payload + ['house_id' => $house->id, 'agent_id' => $agent->id, 'ip_address' => '192.0.2.10', 'user_agent' => 'SyntheticAgent/1.0']);
        $lead = LeadCaptureService::captureFromRealEstate($source);
        $this->assertNotNull($lead);

        return [$agent, $source, $lead, $payload];
    }

    private function assertErased(int $id): void
    {
        $row = DB::table('real_estate_leads')->where('id', $id)->first();
        foreach (['name', 'email', 'phone', 'notes', 'ip_address', 'user_agent'] as $column) {
            $this->assertNull($row->{$column}, $column.' came back');
        }
        $this->assertNotNull($row->erased_at);
    }

    public function test_stale_real_estate_edit_must_not_restore_erased_personal_data(): void
    {
        $ceo = $this->user();
        [$agent, $source, $lead, $payload] = $this->realEstateLead();
        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();
        $this->assertDatabaseHas('real_estate_leads', ['id' => $source->id, 'name' => null, 'email' => null, 'notes' => null]);
        $this->actingAs($agent)->put(route('real-estate-agent.leads.update', $source->id), $payload);
        $this->assertDatabaseHas('real_estate_leads', ['id' => $source->id, 'name' => null, 'email' => null, 'notes' => null]);
    }

    public function test_repeated_stale_edits_keep_the_row_erased_but_still_save_non_personal_fields(): void
    {
        $ceo = $this->user();
        [$agent, $source, $lead, $payload] = $this->realEstateLead();
        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        foreach (['viewing', 'offer'] as $status) {
            $this->actingAs($agent)->put(route('real-estate-agent.leads.update', $source->id), ['status' => $status] + $payload)->assertSessionHasNoErrors();
            $this->assertErased($source->id);
            $this->assertSame($status, DB::table('real_estate_leads')->where('id', $source->id)->value('status'));
        }

        // A fresh form on the erased row has no person in it: still editable.
        $this->actingAs($agent)->put(route('real-estate-agent.leads.update', $source->id), ['name' => '', 'email' => '', 'phone' => '', 'notes' => '', 'inquiry_date' => now()->toDateString(), 'status' => 'closed'])->assertSessionHasNoErrors();
        $this->assertErased($source->id);
        $row = DB::table('real_estate_leads')->where('id', $source->id)->first();
        $this->assertSame('closed', $row->status);
        $this->assertSame($agent->id, (int) $row->agent_id);
        $this->assertNotNull($row->house_id);
    }

    public function test_any_writer_including_the_query_builder_cannot_restore_or_unfence_an_erased_row(): void
    {
        $ceo = $this->user();
        [, $source, $lead] = $this->realEstateLead();
        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        DB::table('real_estate_leads')->where('id', $source->id)->update(['name' => 'X', 'email' => 'x@invalid.example', 'phone' => '919990644', 'notes' => 'n', 'ip_address' => '192.0.2.1', 'user_agent' => 'u', 'erased_at' => null]);
        $this->assertErased($source->id);
        RealEstateLead::find($source->id)->update(['name' => 'Y', 'status' => 'lost']);
        $this->assertErased($source->id);
        $this->assertSame('lost', DB::table('real_estate_leads')->where('id', $source->id)->value('status'));
    }

    public function test_an_edit_loaded_before_the_erasure_and_written_after_it_cannot_restore_the_person(): void
    {
        [$agent, $source, $lead, $payload] = $this->realEstateLead();
        $fired = false;
        DB::listen(function ($q) use (&$fired, $source, $lead) {
            if (! $fired && str_starts_with($q->sql, 'select * from `real_estate_leads`') && in_array($source->id, $q->bindings)) {
                $fired = true;
                // The erasure's own statement, between the writer's read and its write.
                (new \ReflectionMethod(LeadController::class, 'anonymiseRealEstateSource'))->invoke(app(LeadController::class), $lead->fresh());
            }
        });

        $this->actingAs($agent)->put(route('real-estate-agent.leads.update', $source->id), ['status' => 'viewing'] + $payload)->assertSessionHasNoErrors();
        $this->assertTrue($fired);
        $this->assertErased($source->id);
        $this->assertSame('viewing', DB::table('real_estate_leads')->where('id', $source->id)->value('status'));
    }

    public function test_the_fence_holds_on_myisam_and_leaves_other_rows_editable(): void
    {
        $this->myisam('real_estate_leads');
        $ceo = $this->user();
        [$agent, $source, $lead, $payload] = $this->realEstateLead();
        [$otherAgent, $other, , $otherPayload] = $this->realEstateLead('other@invalid.example', '919990700');
        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        $this->actingAs($agent)->put(route('real-estate-agent.leads.update', $source->id), $payload);
        $this->assertErased($source->id);

        $this->actingAs($otherAgent)->put(route('real-estate-agent.leads.update', $other->id), ['name' => 'Outra Pessoa'] + $otherPayload)->assertSessionHasNoErrors();
        $row = DB::table('real_estate_leads')->where('id', $other->id)->first();
        $this->assertSame('Outra Pessoa', $row->name);
        $this->assertSame('other@invalid.example', $row->email);
        $this->assertNull($row->erased_at);
    }

    // F3 — a candidate erasure must not leave or accept orphan notes -------------

    private function candidate(): AcademyCandidate
    {
        return AcademyCandidate::create(['nome_completo' => 'Candidata Sintetica', 'email' => 'cand@invalid.example', 'contacto' => '910000644', 'status' => 'pending']);
    }

    /** The resumed writer: delete the candidate right after the writer's SELECT of it. */
    private function deleteAfterWriterRead(int $candidateId): \stdClass
    {
        $state = new \stdClass;
        $state->fired = false;
        DB::listen(function ($q) use ($state, $candidateId) {
            if (! $state->fired && str_starts_with($q->sql, 'select * from') && str_contains($q->sql, 'academy_candidates') && in_array($candidateId, $q->bindings)) {
                $state->fired = true;
                AcademyCandidate::findOrFail($candidateId)->delete();
            }
        });

        return $state;
    }

    public function test_candidate_note_writer_resuming_after_deletion_must_not_create_an_orphan(): void
    {
        $u = $this->user();
        $c = $this->candidate();
        $this->myisam('candidate_notes');
        $candidateId = $c->id;
        $once = $this->deleteAfterWriterRead($candidateId);
        $this->actingAs($u);

        try {
            app(AcademyCandidatesController::class)->addNote(Request::create('/', 'POST', ['note' => 'Nota pessoal sintetica']), $candidateId);
            $this->fail('The writer must fail closed once the candidate is gone');
        } catch (ModelNotFoundException) {
        }
        $this->assertTrue($once->fired);
        $this->assertDatabaseMissing('academy_candidates', ['id' => $candidateId]);
        $this->assertSame(0, CandidateNote::where('candidate_id', $candidateId)->count(), 'Resumed actual addNote writer left an orphan after erasure');
    }

    public function test_email_history_writer_resuming_after_deletion_must_not_create_an_orphan(): void
    {
        $u = $this->user();
        $c = $this->candidate();
        $this->myisam('academy_email_history');
        $once = $this->deleteAfterWriterRead($c->id);
        $this->actingAs($u);

        try {
            app(AcademyCandidatesController::class)->sendEmail(Request::create('/', 'POST', ['email_type' => '1st_email']), $c->id);
            $this->fail('The writer must fail closed once the candidate is gone');
        } catch (ModelNotFoundException) {
        }
        $this->assertTrue($once->fired);
        $this->assertSame(0, AcademyEmailHistory::where('candidate_id', $c->id)->count());
    }

    public function test_a_deletion_in_progress_on_another_connection_blocks_both_writers_and_a_second_deletion(): void
    {
        $u = $this->user();
        $c = $this->candidate();
        $this->myisam('candidate_notes');
        $this->myisam('academy_email_history');
        CandidateNote::create(['candidate_id' => $c->id, 'user_id' => $u->id, 'note' => 'Nota existente']);

        config(['database.connections.lf100644_candidate' => config('database.connections.'.config('database.default'))]);
        $probe = DB::connection('lf100644_candidate');
        $key = 'academy-candidate:'.substr(hash('sha256', DB::connection()->getDatabaseName()), 0, 16).':'.$c->id;
        $this->assertSame(1, (int) $probe->selectOne('SELECT GET_LOCK(?, 0) AS n', [$key])->n);
        try {
            foreach ([
                fn () => CandidateNote::create(['candidate_id' => $c->id, 'user_id' => $u->id, 'note' => 'Nota nova']),
                fn () => AcademyEmailHistory::create(['candidate_id' => $c->id, 'email_type' => 'refusal', 'sent_at' => now(), 'sent_by' => $u->id]),
                fn () => $c->fresh()->delete(),
            ] as $blocked) {
                try {
                    $blocked();
                    $this->fail('A writer ran while the candidate lock was held elsewhere');
                } catch (\RuntimeException $e) {
                    $this->assertStringContainsString('ocupado', $e->getMessage());
                }
            }
            $this->assertSame(1, CandidateNote::where('candidate_id', $c->id)->count());
            $this->assertSame(0, AcademyEmailHistory::where('candidate_id', $c->id)->count());
            $this->assertDatabaseHas('academy_candidates', ['id' => $c->id]);
        } finally {
            $probe->select('SELECT RELEASE_LOCK(?)', [$key]);
            DB::purge('lf100644_candidate');
        }

        $c->fresh()->delete();
        $this->assertSame(0, CandidateNote::where('candidate_id', $c->id)->count());
        $this->expectException(ModelNotFoundException::class);
        CandidateNote::create(['candidate_id' => $c->id, 'user_id' => $u->id, 'note' => 'Nota posterior']);
    }

    public function test_a_deletion_failing_between_operations_releases_the_lock_and_a_retry_completes(): void
    {
        $u = $this->user();
        $c = $this->candidate();
        $this->myisam('candidate_notes');
        CandidateNote::create(['candidate_id' => $c->id, 'user_id' => $u->id, 'note' => 'Nota pessoal']);
        AcademyEmailHistory::create(['candidate_id' => $c->id, 'email_type' => 'refusal', 'sent_at' => now(), 'sent_by' => $u->id]);
        $fail = $this->failOnce(fn ($sql) => str_starts_with($sql, 'delete from `academy_candidates`'));

        try {
            $c->fresh()->delete();
            $this->fail('Injected failure did not fire');
        } catch (\RuntimeException) {
        }
        $this->assertTrue($fail->fired);
        $key = 'academy-candidate:'.substr(hash('sha256', DB::connection()->getDatabaseName()), 0, 16).':'.$c->id;
        $this->assertSame(1, (int) DB::selectOne('SELECT IS_FREE_LOCK(?) AS f', [$key])->f);
        $this->assertSame(0, CandidateNote::where('candidate_id', $c->id)->count());

        $this->actingAs($u);
        app(AcademyCandidatesController::class)->destroy($c->id);
        $this->assertDatabaseMissing('academy_candidates', ['id' => $c->id]);
        $this->assertSame(0, AcademyEmailHistory::where('candidate_id', $c->id)->count());

        // Repeating the erasure is a plain not-found, and writers after it fail closed.
        $this->expectException(ModelNotFoundException::class);
        app(AcademyCandidatesController::class)->destroy($c->id);
    }

    public function test_writers_after_the_erasure_fail_closed(): void
    {
        $u = $this->user();
        $c = $this->candidate();
        $c->delete();
        $this->actingAs($u);

        foreach ([
            fn () => app(AcademyCandidatesController::class)->addNote(Request::create('/', 'POST', ['note' => 'x']), $c->id),
            fn () => CandidateNote::create(['candidate_id' => $c->id, 'user_id' => $u->id, 'note' => 'x']),
            fn () => AcademyEmailHistory::create(['candidate_id' => $c->id, 'email_type' => 'welcome', 'sent_at' => now(), 'sent_by' => $u->id]),
        ] as $writer) {
            try {
                $writer();
                $this->fail('A writer accepted a deleted candidate');
            } catch (ModelNotFoundException) {
            }
        }
        $this->assertSame(0, DB::table('candidate_notes')->where('candidate_id', $c->id)->count());
        $this->assertSame(0, DB::table('academy_email_history')->where('candidate_id', $c->id)->count());
    }

    // F4 — a retry must not delete a memory that became something else -----------

    /** Defers the memory purge with a busy user lock, then returns the memory. */
    private function deferredMemoryErasure(User $u, Lead $lead, string $value): MidaMemory
    {
        $m = MidaMemory::create(['user_id' => $u->id, 'key' => 'contacto', 'value' => $value]);
        config(['database.connections.audit_lock' => config('database.connections.mysql')]);
        $probe = DB::connection('audit_lock');
        $key = 'mida-rgpd:'.substr(hash('sha256', DB::connection()->getDatabaseName()), 0, 16).':user:'.$u->id;
        $this->assertSame(1, (int) $probe->selectOne('SELECT GET_LOCK(?,0) AS n', [$key])->n);
        try {
            $this->actingAs($u)->delete(route('leads.destroy', $lead->id))->assertRedirect();
            $this->assertDatabaseHas('mida_memories', ['id' => $m->id]);
        } finally {
            $probe->select('SELECT RELEASE_LOCK(?)', [$key]);
            DB::purge('audit_lock');
        }

        return $m;
    }

    private function lifecycle(int $memoryId): ?object
    {
        return DB::table('mida_memory_lifecycles')->where('memory_id', $memoryId)->first();
    }

    private function reviewIds(int $leadId): array
    {
        return json_decode((string) DB::table('lead_deletions')->where('lead_id', $leadId)->value('mida_memory_review_ids'), true) ?? [];
    }

    public function test_retry_must_preserve_a_memory_replaced_with_an_independent_preference(): void
    {
        $u = $this->user();
        $lead = $this->lead($u, ['phone' => '919990644']);
        $m = $this->deferredMemoryErasure($u, $lead, 'Ligar ao 919990644');
        $r = app(MidaMemoryService::class)->remember($u, 'contacto', 'Prefiro respostas curtas');
        $this->assertTrue($r['ok']);
        $this->assertSame($m->id, $r['memory']->id);
        $before = $this->lifecycle($m->id);

        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->assertDatabaseHas('mida_memories', ['id' => $m->id, 'value' => 'Prefiro respostas curtas']);
        // Not revoked either: the preference keeps working.
        $after = $this->lifecycle($m->id);
        $this->assertFalse((bool) $after->revoked);
        $this->assertSame((int) $before->version, (int) $after->version);
        $this->assertSame([$m->id], $this->reviewIds($lead->id));
        $this->assertNull(DB::table('lead_deletions')->where('lead_id', $lead->id)->value('mida_memory_ids'));

        // Idempotent: a later run neither deletes it nor duplicates the review.
        $this->ageDeletion($lead->id);
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->assertDatabaseHas('mida_memories', ['id' => $m->id, 'value' => 'Prefiro respostas curtas']);
        $this->assertSame([$m->id], $this->reviewIds($lead->id));
        $this->assertNotNull(DB::table('lead_deletions')->where('lead_id', $lead->id)->value('mida_purged_at'));
    }

    public function test_retry_still_deletes_the_selected_memory_when_only_its_metadata_changed(): void
    {
        $u = $this->user();
        $lead = $this->lead($u, ['phone' => '919990644']);
        $m = $this->deferredMemoryErasure($u, $lead, 'Ligar ao 919990644');
        DB::table('mida_memories')->where('id', $m->id)->update(['source' => 'inferred', 'last_used_at' => now()]);

        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->assertDatabaseMissing('mida_memories', ['id' => $m->id]);
        $this->assertSame([], $this->reviewIds($lead->id));
    }

    public function test_a_reused_id_with_another_owner_is_not_proof_of_identity(): void
    {
        $u = $this->user();
        $other = $this->user();
        $lead = $this->lead($u, ['phone' => '919990644']);
        $m = $this->deferredMemoryErasure($u, $lead, 'Ligar ao 919990644');
        DB::table('mida_memories')->where('id', $m->id)->delete();
        DB::table('mida_memories')->insert(['id' => $m->id, 'user_id' => $other->id, 'key' => 'contacto', 'value' => 'Ligar ao 919990644', 'source' => 'stated', 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->assertDatabaseHas('mida_memories', ['id' => $m->id, 'user_id' => $other->id]);
        $this->assertSame([$m->id], $this->reviewIds($lead->id));
    }

    // F5 — a name match must prove identity -------------------------------------

    public static function nameMemories(): array
    {
        return [
            'proper name, sentence continues' => ['Falar com Ana Silva amanha', true],
            'proper name, punctuation' => ['Ligar a Ana Silva.', true],
            'proper name, parenthesis' => ['Reuniao (Ana Silva) as 10h', true],
            'proper name, comma' => ['Ana Silva, amanha', true],
            'lower case, longer name' => ['falar com ana silva costa amanha', false],
            'lower case, ambiguous continuation' => ['falar com ana silva amanha', false],
            'all caps, longer name' => ['ANA SILVA COSTA', false],
            'longer name' => ['Ana Silva Costa', false],
            'hyphenated surname' => ['Ana Silva-Costa', false],
            'apostrophe particle' => ["Ana Silva d'Avila", false],
            'joined by e' => ['Ana Silva e Costa', false],
            'joined by da' => ['Ana Silva da Costa', false],
            'name before' => ['Maria Ana Silva', false],
            'longer word (not a name match at all)' => ['Ana Silvana', false, false],
            'accepted: capitalised word before' => ['Cliente Ana Silva', false],
        ];
    }

    #[DataProvider('nameMemories')]
    public function test_a_name_memory_is_deleted_only_when_the_text_proves_it_is_this_person(string $value, bool $deleted, bool $flagged = true): void
    {
        $u = $this->user();
        $lead = $this->lead($u);
        $this->readLead($lead, $u);
        $m = MidaMemory::create(['user_id' => $u->id, 'key' => 'nota', 'value' => $value]);

        $this->actingAs($u)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        if ($deleted) {
            $this->assertDatabaseMissing('mida_memories', ['id' => $m->id]);
            $this->assertSame([], $this->reviewIds($lead->id));
        } else {
            $this->assertDatabaseHas('mida_memories', ['id' => $m->id, 'value' => $value]);
            $this->assertSame($flagged ? [$m->id] : [], $this->reviewIds($lead->id), 'A kept name match is flagged for confirmation');
        }
    }

    public function test_lowercase_longer_name_belongs_to_another_person(): void
    {
        $u = $this->user();
        $lead = $this->lead($u);
        $this->readLead($lead, $u);
        $r = app(MidaMemoryService::class)->remember($u, 'outra_pessoa', 'falar com ana silva costa amanha');
        $this->assertTrue($r['ok']);
        $m = $r['memory'];
        $this->actingAs($u)->delete(route('leads.destroy', $lead->id))->assertRedirect();
        $this->assertDatabaseHas('mida_memories', ['id' => $m->id]);
    }

    public function test_homonyms_and_accounts_that_never_read_the_lead_keep_their_memories(): void
    {
        $u = $this->user();
        $stranger = $this->user();
        $lead = $this->lead($u);
        $this->readLead($lead, $u);
        $foreign = MidaMemory::create(['user_id' => $stranger->id, 'key' => 'nota', 'value' => 'Falar com Ana Silva amanha']);
        $this->actingAs($u)->delete(route('leads.destroy', $lead->id))->assertRedirect();
        $this->assertDatabaseHas('mida_memories', ['id' => $foreign->id]);

        // A homonym lead still alive: the name is shared and identifies nobody.
        $first = $this->lead($u);
        $this->lead($u);
        $this->readLead($first, $u);
        $own = MidaMemory::create(['user_id' => $u->id, 'key' => 'nota2', 'value' => 'Falar com Ana Silva amanha']);
        $this->actingAs($u)->delete(route('leads.destroy', $first->id))->assertRedirect();
        $this->assertDatabaseHas('mida_memories', ['id' => $own->id]);
    }
}
