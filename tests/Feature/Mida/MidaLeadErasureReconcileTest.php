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

    private function recordDeletion(int $leadId, User $user): void
    {
        DB::table('lead_deletions')->insert(['lead_id' => $leadId, 'lead_email_masked' => null, 'lead_created_at' => now(),
            'deleted_by' => $user->id, 'deleted_by_name' => 'Sintético', 'reason' => null, 'created_at' => now()]);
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

        config(['database.connections.lf100644_lock' => config('database.connections.'.config('database.default'))]);
        $probe = DB::connection('lf100644_lock');
        $key = 'mida-rgpd:'.substr(hash('sha256', DB::connection()->getDatabaseName()), 0, 16).':lead:'.$leadId;
        $this->assertSame(1, (int) $probe->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$key])->acquired);
        try {
            $this->artisan('mida:reconcile-erasures')
                ->expectsOutput('Erased leads with Mida text: 1; purged: 0; retry: 1.')->assertFailed();
            $this->assertSame('SYNTHETIC_ERASED', $this->content($left));
        } finally {
            $probe->select('SELECT RELEASE_LOCK(?)', [$key]);
            DB::purge('lf100644_lock');
        }

        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->assertSame('Removido', $this->content($left));
    }
}
