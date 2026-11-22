<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\MidaFragmentStore;
use App\Services\Mida\MidaToolEvidence;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Support\MidaTestDatabase;
use Tests\TestCase;

class MidaIntegrationWithdrawalReceiptTest extends TestCase
{
    use DatabaseTruncation, MakesProcessEmailFixtures;

    private bool $isolatedDatabaseConfirmed = false;

    protected function beforeTruncatingDatabase(): void
    {
        MidaTestDatabase::confirm(app());
        $this->isolatedDatabaseConfirmed = true;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['process_email.enabled' => false]);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Storage::fake('private');
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('receipt_withdrawal_blocker');
            DB::disconnect('mida_lifecycle_gate');
            if ($this->isolatedDatabaseConfirmed) {
                $this->truncateTablesForAllConnections();
            }
        } finally {
            // Truncation removes migration-owned singleton state. Force the
            // next test to rebuild it before using RefreshDatabase.
            RefreshDatabaseState::$migrated = false;
            parent::tearDown();
        }
    }

    public static function ownerContention(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('ownerContention')]
    public function test_primary_withdrawal_keeps_old_argument_receipt_revoked_after_recovery_completes(bool $contended): void
    {
        $owner = $this->staff('CEO', 'receipt-integration@synthetic.test');
        [$proposal, , $consent] = $this->creditProcess($owner, 'LF-RECEIPT-INTEGRATION', 'Synthetic Integrated Holder');
        $evidence = app(MidaToolEvidence::class);
        $receipt = $evidence->capture('search_user_manual', ['query' => 'Synthetic Integrated Holder'],
            ['ok' => true, 'content' => '{"passages":[]}'], $owner, $evidence->manualStamp());
        $independent = $evidence->capture('search_user_manual', ['query' => 'Synthetic Unrelated Person'],
            ['ok' => true, 'content' => '{"passages":[]}'], $owner, $evidence->manualStamp());
        $this->assertTrue($evidence->valid([$receipt], $owner));
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Nova conversa']);
        $message = $chat->messages()->create(['role' => 'assistant', 'content' => 'SYNTHETIC_RECEIPT_BYTES',
            'tool_calls' => ['tool_evidence' => [$receipt]]]);
        $store = app(MidaFragmentStore::class);
        config(['database.connections.receipt_withdrawal_blocker' => array_replace(DB::connection()->getConfig(), ['name' => 'receipt_withdrawal_blocker'])]);
        $blocker = DB::connection('receipt_withdrawal_blocker');
        $lock = 'mida-rgpd:'.substr(hash('sha256', $blocker->getDatabaseName()), 0, 16).':user:'.$owner->id;
        if ($contended) {
            $this->assertSame(1, (int) $blocker->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lock])->acquired);
        }
        try {
            $this->confirmRgpdWithdrawalWithNif();
            $this->post(route('public.rgpd.reject', $consent->token), ['nif' => $consent->client_nif])->assertRedirect();
            $this->assertNotNull($consent->fresh()->rejected_at);
            $this->assertFalse($evidence->valid([$receipt], $owner));
            if ($contended) {
                $this->assertDatabaseHas('rgpd_withdrawal_erasures', ['proposal_id' => $proposal->id]);
                $this->assertNotNull($store->lifecycleConnection()->table('mida_process_lifecycles')
                    ->where('proposal_id', $proposal->id)->value('pending_erasure'));
            }
        } finally {
            if ($contended) {
                $blocker->select('SELECT RELEASE_LOCK(?)', [$lock]);
            }
        }
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->assertDatabaseMissing('rgpd_withdrawal_erasures', ['proposal_id' => $proposal->id]);
        $lifecycle = $store->lifecycleConnection()->table('mida_process_lifecycles')->where('proposal_id', $proposal->id)->first();
        $this->assertNull($lifecycle->pending_erasure);
        $this->assertContains(hash('sha256', $receipt), json_decode($lifecycle->revoked_receipts, true, flags: JSON_THROW_ON_ERROR));
        $this->assertDatabaseHas('mida_messages', ['id' => $message->id, 'content' => 'Removido', 'tool_calls' => null]);
        app()->instance(MidaFragmentStore::class, new MidaFragmentStore);
        $this->assertFalse($evidence->valid([$receipt], $owner), 'A completed primary intent must never reauthorize an old argument receipt.');
        $this->assertTrue($evidence->valid([$independent], $owner));
        Http::assertNothingSent();
    }
}
