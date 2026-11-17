<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\MidaFragmentStore;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaLegacyRevocationReadTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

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

    public static function revocations(): array
    {
        return [
            'purge raw' => ['purge', false],
            'purge prepared' => ['purge', true],
            'withdraw raw' => ['withdraw', false],
            'withdraw prepared' => ['withdraw', true],
            'hard delete raw' => ['hard-delete', false],
            'hard delete prepared' => ['hard-delete', true],
        ];
    }

    #[DataProvider('revocations')]
    public function test_loaded_legacy_content_cannot_survive_source_revocation(string $operation, bool $prepared): void
    {
        $owner = $this->staff('CEO', 'legacy-read@synthetic.test');
        [$proposal, , $consent] = $this->creditProcess($owner, 'LF-LEGACY-READ-A', 'Synthetic Legacy Alpha');
        [$other] = $this->creditProcess($owner, 'LF-LEGACY-READ-B', 'Synthetic Legacy Beta');
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Consulta de processos']);
        $message = $chat->messages()->create(['role' => 'assistant', 'content' => 'PRIVATE_LEGACY_A']);
        $independent = $chat->messages()->create(['role' => 'assistant', 'content' => 'INDEPENDENT_B']);
        DB::table('mida_message_proposals')->insert([
            ['mida_message_id' => $message->id, 'proposal_id' => $proposal->id],
            ['mida_message_id' => $independent->id, 'proposal_id' => $other->id],
        ]);
        $store = app(MidaFragmentStore::class);
        $store->snapshot([$proposal->id, $other->id], $owner);
        $stale = $message->fresh();
        if ($prepared) {
            $store->prepareMessages(new Collection([$stale]));
            $this->assertSame('PRIVATE_LEGACY_A', $stale->content);
        }

        if ($operation === 'purge') {
            $store->purge($proposal->id);
        } elseif ($operation === 'withdraw') {
            RgpdConsentWithdrawalService::withdraw($consent, $consent->client_nif, Request::create('/', 'POST'));
        } else {
            Schema::disableForeignKeyConstraints();
            try {
                $this->actingAs($owner)->delete(route('process.delete', $proposal->id))->assertSuccessful();
            } finally {
                Schema::enableForeignKeyConstraints();
            }
        }

        $this->assertDatabaseMissing('mida_message_proposals', ['mida_message_id' => $message->id, 'proposal_id' => $proposal->id]);
        $this->assertSame('Removido', $stale->content);
        $this->assertSame('Removido', $stale->toArray()['content']);
        $this->assertSame('INDEPENDENT_B', $independent->fresh()->content);
    }

    public function test_loaded_legacy_content_is_revalidated_after_owner_loses_process_access(): void
    {
        $owner = $this->staff('CEO', 'legacy-access@synthetic.test');
        [$proposal] = $this->creditProcess($owner, 'LF-LEGACY-ACCESS-A', 'Synthetic Access Alpha');
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Consulta de processos']);
        $message = $chat->messages()->create(['role' => 'assistant', 'content' => 'PRIVATE_LEGACY_ACCESS']);
        DB::table('mida_message_proposals')->insert(['mida_message_id' => $message->id, 'proposal_id' => $proposal->id]);
        $store = app(MidaFragmentStore::class);
        $store->snapshot([$proposal->id], $owner);
        $store->prepareMessages(new Collection([$message]));
        $this->assertSame('PRIVATE_LEGACY_ACCESS', $message->content);

        $owner->syncRoles(['Inactive']);

        $this->assertSame('Removido', $message->content);
        $this->assertDatabaseHas('mida_messages', ['id' => $message->id, 'content' => 'PRIVATE_LEGACY_ACCESS']);
    }
}
