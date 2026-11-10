<?php

namespace Tests\Feature\Mida;

use App\Models\Lead;
use App\Models\MidaConversation;
use App\Models\MidaMessage;
use App\Models\User;
use App\Services\Mida\MidaToolEvidence;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100644 — o mida:reconcile-erasures repete o expurgo do texto da Mida a
 * partir de lead_deletions. O comando recusa transações do chamador, por isso
 * as linhas são confirmadas e limpas por truncate, como no
 * MidaErasureRecoveryCommandTest.
 */
class MidaLeadErasureReconcileTest extends TestCase
{
    use DatabaseTruncation;

    private bool $isolatedDatabaseConfirmed = false;

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    protected function beforeTruncatingDatabase(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame(DB::connection()->getConfig('database'), DB::selectOne('SELECT DATABASE() AS db')->db);
        $this->isolatedDatabaseConfirmed = true;
    }

    protected function tearDown(): void
    {
        try {
            if ($this->isolatedDatabaseConfirmed) {
                DB::disconnect('mida_lifecycle_gate');
                $this->truncateTablesForAllConnections();
            }
        } finally {
            parent::tearDown();
        }
    }

    private function user(): User
    {
        Role::findOrCreate('CEO', 'web');
        $user = User::factory()->create();
        $user->assignRole('CEO');

        return $user;
    }

    private function lead(User $user, string $name): Lead
    {
        return Lead::create(['name' => $name, 'owner_id' => $user->id, 'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);
    }

    private function messageAbout(Lead $lead, User $user, string $content): MidaMessage
    {
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Leads da semana']);

        return MidaMessage::create(['conversation_id' => $chat->id, 'role' => 'assistant', 'content' => $content, 'tool_calls' => [
            'tool_evidence' => [app(MidaToolEvidence::class)->captureRow('list_leads', ['id' => $lead->id, 'name' => $lead->name], [], $user)],
            'tool_lead_ids' => [$lead->id],
        ]]);
    }

    private function recordDeletion(int $leadId, User $user, ?\DateTimeInterface $at = null): void
    {
        DB::table('lead_deletions')->insert(['lead_id' => $leadId, 'lead_email_masked' => null, 'lead_created_at' => now(),
            'deleted_by' => $user->id, 'deleted_by_name' => 'Sintético', 'reason' => null, 'created_at' => $at ?? now()]);
    }

    /** Uma lead já apagada, com a linha em lead_deletions e o texto da Mida ainda guardado. */
    private function erasedLeadWithText(User $user, string $content, ?\DateTimeInterface $at = null): MidaMessage
    {
        $lead = $this->lead($user, 'Pessoa Apagada');
        $message = $this->messageAbout($lead, $user, $content);
        $this->recordDeletion($lead->id, $user, $at);
        $lead->delete();

        return $message;
    }

    /** @return array{0: \Illuminate\Database\Connection, 1: string} */
    private function holdLock(string $resource): array
    {
        config(['database.connections.lf100644_lock' => config('database.connections.'.config('database.default'))]);
        $probe = DB::connection('lf100644_lock');
        $key = 'mida-rgpd:'.substr(hash('sha256', DB::connection()->getDatabaseName()), 0, 16).':'.$resource;
        $this->assertSame(1, (int) $probe->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$key])->acquired);

        return [$probe, $key];
    }

    private function releaseLock(array $held): void
    {
        $held[0]->select('SELECT RELEASE_LOCK(?)', [$held[1]]);
        DB::purge('lf100644_lock');
    }

    private function content(MidaMessage $message): ?string
    {
        return DB::table('mida_messages')->where('id', $message->id)->value('content');
    }

    public function test_text_left_about_an_erased_lead_is_purged_and_nothing_else(): void
    {
        $user = $this->user();
        $erased = $this->lead($user, 'Pessoa Apagada');
        $left = $this->messageAbout($erased, $user, 'SYNTHETIC_ERASED');
        $unrelated = $this->messageAbout($this->lead($user, 'Pessoa Viva'), $user, 'SYNTHETIC_LIVE');
        $reused = $this->lead($user, 'Id Repetido');
        $reusedMessage = $this->messageAbout($reused, $user, 'SYNTHETIC_REUSED');
        $this->recordDeletion($reused->id, $user);
        $this->recordDeletion($erased->id, $user);
        $erased->delete();

        $this->artisan('mida:reconcile-erasures --dry-run')
            ->expectsOutput('[dry-run] Erased leads with Mida text: 1; purged: 0; retry: 0.')->assertSuccessful();
        $this->assertSame('SYNTHETIC_ERASED', $this->content($left));

        $this->artisan('mida:reconcile-erasures')
            ->expectsOutput('Erased leads with Mida text: 1; purged: 1; retry: 0.')->assertSuccessful();

        $this->assertSame('Removido', $this->content($left));
        $this->assertSame('SYNTHETIC_LIVE', $this->content($unrelated));
        $this->assertSame('SYNTHETIC_REUSED', $this->content($reusedMessage));

        // Já não há nada a fazer: a corrida seguinte não encontra esta lead.
        $this->artisan('mida:reconcile-erasures')
            ->doesntExpectOutputToContain('Erased leads with Mida text')->assertSuccessful();
    }

    public function test_a_busy_lead_lock_is_reported_and_retried_on_the_next_run(): void
    {
        $user = $this->user();
        $erased = $this->lead($user, 'Pessoa Apagada');
        $left = $this->messageAbout($erased, $user, 'SYNTHETIC_ERASED');
        $this->recordDeletion($erased->id, $user);
        $leadId = $erased->id;
        $erased->delete();

        $held = $this->holdLock('lead:'.$leadId);
        try {
            $this->artisan('mida:reconcile-erasures')
                ->expectsOutput('Erased leads with Mida text: 1; purged: 0; retry: 1.')->assertFailed();
            $this->assertSame('SYNTHETIC_ERASED', $this->content($left));
        } finally {
            $this->releaseLock($held);
        }

        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->assertSame('Removido', $this->content($left));
    }

    public function test_a_row_is_marked_only_when_a_scan_finds_nothing_and_the_margin_has_passed(): void
    {
        $user = $this->user();
        $old = $this->erasedLeadWithText($user, 'SYNTHETIC_OLD', now()->subMinutes(16));
        $this->erasedLeadWithText($user, 'SYNTHETIC_RECENT');

        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->assertSame('Removido', $this->content($old));
        // O expurgo desta corrida ainda não prova que não há mais nada.
        $this->assertSame(2, DB::table('lead_deletions')->whereNull('mida_purged_at')->count());

        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->assertSame(1, DB::table('lead_deletions')->whereNull('mida_purged_at')->count());
        $this->assertNull(DB::table('lead_deletions')->where('created_at', '>', now()->subMinutes(15))->value('mida_purged_at'));
    }

    public function test_a_message_without_a_receipt_cannot_keep_a_row_open_forever(): void
    {
        $user = $this->user();
        $lead = $this->lead($user, 'Pessoa Apagada');
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Leads da semana']);
        MidaMessage::create(['conversation_id' => $chat->id, 'role' => 'assistant', 'content' => 'SYNTHETIC', 'tool_calls' => ['tool_lead_ids' => [$lead->id]]]);
        $this->recordDeletion($lead->id, $user, now()->subMinutes(16));
        $lead->delete();

        $this->artisan('mida:reconcile-erasures')->assertSuccessful();

        $this->assertSame(0, DB::table('lead_deletions')->whereNull('mida_purged_at')->count());
    }

    /** A migração real: um deploy não toca em texto de apagamentos anteriores. */
    public function test_after_the_migration_a_normal_run_touches_no_old_text_until_the_backlog_is_asked_for(): void
    {
        $user = $this->user();
        $migration = require database_path('migrations/2026_11_06_100000_add_mida_purge_state_to_lead_deletions.php');
        $message = $this->erasedLeadWithText($user, 'SYNTHETIC_OLD_ERASURE', now()->subYear());
        DB::table('lead_deletions')->update(['mida_purged_at' => null]);
        $migration->down();
        $migration->up();

        $this->assertSame(0, DB::table('lead_deletions')->whereNull('mida_purged_at')->count());
        $this->artisan('mida:reconcile-erasures')->doesntExpectOutputToContain('Erased leads')->assertSuccessful();
        $this->assertSame('SYNTHETIC_OLD_ERASURE', $this->content($message));

        $this->artisan('mida:reconcile-erasures --backlog --dry-run')
            ->expectsOutput('[dry-run] Backlog: erased leads with Mida text: 1; messages: 1.')->assertSuccessful();
        $this->assertSame('SYNTHETIC_OLD_ERASURE', $this->content($message));
        $this->assertSame(0, DB::table('lead_deletions')->whereNull('mida_purged_at')->count());

        $this->artisan('mida:reconcile-erasures --backlog')
            ->expectsOutput('Backlog: 1 erased leads queued.')
            ->expectsOutput('Erased leads with Mida text: 1; purged: 1; retry: 0.')->assertSuccessful();
        $this->assertSame('Removido', $this->content($message));
    }

    public function test_a_failed_memory_delete_is_kept_as_ids_and_a_later_run_completes_it(): void
    {
        $user = $this->user();
        $lead = Lead::create(['name' => 'Pessoa Apagada', 'phone' => '919990644', 'owner_id' => $user->id, 'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);
        $memory = \App\Models\MidaMemory::create(['user_id' => $user->id, 'key' => 'contacto', 'value' => 'Ligar ao 919990644']);
        $leadId = $lead->id;

        $held = $this->holdLock('user:'.$user->id);
        try {
            // O lock ocupado não vira um erro para quem apaga: a lead sai na mesma.
            $this->actingAs($user)->delete(route('leads.destroy', $leadId))->assertRedirect();
            $this->assertDatabaseMissing('leads', ['id' => $leadId]);
            $this->assertDatabaseHas('mida_memories', ['id' => $memory->id]);
            $stored = DB::table('lead_deletions')->where('lead_id', $leadId)->value('mida_memory_ids');
            $this->assertSame([$memory->id], array_keys(json_decode($stored, true)));

            $this->artisan('mida:reconcile-erasures')
                ->expectsOutput('Erased leads with Mida text: 0; purged: 0; retry: 1.')->assertFailed();
            $this->assertDatabaseHas('mida_memories', ['id' => $memory->id]);
        } finally {
            $this->releaseLock($held);
        }

        DB::table('lead_deletions')->where('lead_id', $leadId)->update(['created_at' => now()->subMinutes(16)]);
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();

        $this->assertDatabaseMissing('mida_memories', ['id' => $memory->id]);
        $row = DB::table('lead_deletions')->where('lead_id', $leadId)->first();
        $this->assertNull($row->mida_memory_ids);
        $this->assertNotNull($row->mida_purged_at);
    }

    public function test_a_busy_lead_lock_does_not_fail_the_erasure_and_the_text_goes_on_a_later_run(): void
    {
        $user = $this->user();
        $lead = $this->lead($user, 'Pessoa Apagada');
        $message = $this->messageAbout($lead, $user, 'SYNTHETIC_ERASED');
        $leadId = $lead->id;

        $held = $this->holdLock('lead:'.$leadId);
        try {
            $this->actingAs($user)->delete(route('leads.destroy', $leadId))->assertRedirect();
            $this->assertDatabaseMissing('leads', ['id' => $leadId]);
            $this->assertSame('SYNTHETIC_ERASED', $this->content($message));
        } finally {
            $this->releaseLock($held);
        }

        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->assertSame('Removido', $this->content($message));
    }

    public function test_the_sweep_purges_only_the_fragments_of_the_erased_lead(): void
    {
        $user = $this->user();
        $erased = $this->lead($user, 'Pessoa Apagada');
        $kept = $this->lead($user, 'Pessoa Viva');
        $evidence = app(MidaToolEvidence::class);
        $receipt = fn (Lead $lead) => $evidence->captureRow('list_leads', ['id' => $lead->id, 'name' => $lead->name], [], $user);
        [$erasedReceipt, $keptReceipt] = [$receipt($erased), $receipt($kept)];
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Leads da semana']);
        $message = MidaMessage::create(['conversation_id' => $chat->id, 'role' => 'assistant', 'content_format' => 'fragments', 'tool_calls' => [
            'tool_evidence' => [$erasedReceipt, $keptReceipt],
            'tool_lead_ids' => [$erased->id, $kept->id],
            'fragment_sources' => [0 => ['tool_evidence' => [$erasedReceipt]], 1 => ['tool_evidence' => [$keptReceipt]]],
        ]]);
        foreach (['SYNTHETIC_ERASED', 'SYNTHETIC_KEPT'] as $position => $content) {
            DB::table('mida_message_fragments')->insert(['message_id' => $message->id, 'position' => $position, 'content' => $content, 'state' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->recordDeletion($erased->id, $user);
        $erasedId = $erased->id;
        $erased->delete();

        $this->artisan('mida:reconcile-erasures')->assertSuccessful();

        $fragments = DB::table('mida_message_fragments')->where('message_id', $message->id)->orderBy('position')->get();
        $this->assertNull($fragments[0]->content);
        $this->assertSame('purged', $fragments[0]->state);
        $this->assertSame('SYNTHETIC_KEPT', $fragments[1]->content);
        $this->assertSame('active', $fragments[1]->state);
        $ids = json_decode(DB::table('mida_messages')->where('id', $message->id)->value('tool_calls'), true)['tool_lead_ids'];
        $this->assertNotContains($erasedId, $ids);
        $this->assertContains($kept->id, $ids);
    }

    public function test_a_run_handles_at_most_the_limit_and_the_rest_follows(): void
    {
        $user = $this->user();
        $long = now()->subHour();
        $messages = [];
        for ($i = 0; $i < 101; $i++) {
            $messages[] = $this->erasedLeadWithText($user, 'SYNTHETIC_'.$i, $long);
        }

        $this->artisan('mida:reconcile-erasures --limit=100')
            ->expectsOutput('Erased leads with Mida text: 100; purged: 100; retry: 0.')->assertSuccessful();
        $this->assertSame('Removido', $this->content($messages[99]));
        $this->assertSame('SYNTHETIC_100', $this->content($messages[100]));

        // A corrida seguinte marca as 100 sem texto; a outra trata a que faltava.
        $this->artisan('mida:reconcile-erasures --limit=100')->assertSuccessful();
        $this->assertSame(100, DB::table('lead_deletions')->whereNotNull('mida_purged_at')->count());
        $this->artisan('mida:reconcile-erasures --limit=100')->assertSuccessful();
        $this->assertSame('Removido', $this->content($messages[100]));
    }

    /** Revisão #65 — o pedido de outra pessoa com o mesmo telefone sobrevive ao apagamento e às corridas seguintes. */
    public function test_reconcile_after_an_erasure_keeps_another_persons_enquiry_with_the_same_phone(): void
    {
        $user = $this->user();
        Role::findOrCreate('RealEstateAgent', 'web');
        $agent = User::factory()->create();
        $agent->assignRole('RealEstateAgent');
        $house = \App\Models\House::create(['title' => 'Casa sintética', 'listing_type' => 'buy', 'location' => 'Rua Teste 1', 'city' => 'Braga',
            'property_type' => 'apartment', 'price' => 250000, 'bedrooms' => 3, 'bathrooms' => 2, 'area' => 120, 'agent_id' => $agent->id, 'is_active' => true]);
        $enquiry = fn (string $name, string $email) => \App\Models\RealEstateLead::create(['house_id' => $house->id, 'agent_id' => $agent->id,
            'name' => $name, 'email' => $email, 'phone' => '919990644', 'inquiry_date' => now()->toDateString(), 'status' => 'interested']);
        $own = $enquiry('Pessoa Sintética', 'lf100644@invalid.example');
        $lead = \App\Services\LeadCaptureService::captureFromRealEstate($own);
        $other = $enquiry('Outra Pessoa', 'outra100644@invalid.example');
        $this->assertSame($lead->id, \App\Services\LeadCaptureService::captureFromRealEstate($other)->id);

        $this->actingAs($user)->delete(route('leads.destroy', $lead->id))->assertRedirect();
        $erasedAt = DB::table('real_estate_leads')->where('id', $own->id)->value('erased_at');
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();

        $this->assertNotNull($erasedAt);
        $this->assertSame($erasedAt, DB::table('real_estate_leads')->where('id', $own->id)->value('erased_at'));
        $this->assertNull(DB::table('real_estate_leads')->where('id', $own->id)->value('email'));
        $this->assertDatabaseHas('real_estate_leads', ['id' => $other->id, 'name' => 'Outra Pessoa',
            'email' => 'outra100644@invalid.example', 'phone' => '919990644', 'erased_at' => null]);
    }
}
