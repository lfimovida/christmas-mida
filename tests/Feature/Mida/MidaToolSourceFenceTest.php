<?php

namespace Tests\Feature\Mida;

use App\Models\AccountHolder;
use App\Models\FineExtraction;
use App\Models\Lead;
use App\Models\MidaConversation;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaFragmentStore;
use App\Services\Mida\MidaToolRegistry;
use App\Services\SecondHolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

class MidaToolSourceFenceTest extends TestCase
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

    public static function sourceTools(): array
    {
        return [
            ['get_process', false], ['get_process', true],
            ['list_leads', false], ['list_leads', true],
            ['list_notifications', false], ['list_notifications', true],
            ['list_processes', false], ['list_processes', true],
            ['get_fine_summary', false], ['get_fine_summary', true],
        ];
    }

    #[DataProvider('sourceTools')]
    public function test_a_tool_payload_cannot_adopt_the_version_restored_after_holder_removal(string $tool, bool $stream): void
    {
        $owner = $this->staff('CEO', 'tool-fence@synthetic.test');
        [$proposal, $first] = $this->creditProcess($owner, 'LF-TOOL-FENCE', 'Synthetic First');
        $holder = new AccountHolder;
        $holder->forceFill([
            'funding_proposal_id' => $first->funding_proposal_id,
            'name' => 'Synthetic Second', 'email' => 'second-fence@synthetic.test',
            'phone_number' => '000 000 000', 'first_holder' => false,
            'added_at' => now(), 'added_by_user_id' => $owner->id,
        ])->save();
        Lead::create([
            'source' => 'manual', 'name' => $holder->name, 'email' => $holder->email,
            'interest' => 'financiamento', 'proposal_id' => $proposal->id,
        ]);
        if ($tool === 'get_fine_summary') {
            FineExtraction::create([
                'proposal_id' => $proposal->id, 'scenario_index' => 0, 'bank_name' => 'BPI',
                'original_filename' => 'FINE Synthetic Second.pdf', 'status' => 'completed',
                'extracted' => ['valor_imovel' => 187500],
                'scenarios' => [['montante_credito' => 120000, 'prazo_meses' => 360]],
                'created_by' => $owner->id,
            ]);
        }
        $notificationId = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $notificationId, 'type' => 'App\\Notifications\\RgpdConsentExpiredNotification',
            'notifiable_type' => User::class, 'notifiable_id' => $owner->id,
            'data' => json_encode([
                'related_model_type' => Proposal::class, 'related_model_id' => $proposal->id,
                'data' => ['client_name' => $holder->name, 'client_email' => $holder->email],
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Nova conversa']);
        $tools = app(MidaToolRegistry::class);
        $proxy = \Mockery::mock($tools)->makePartial();
        $capturedVersion = null;
        $proxy->shouldReceive('executeForChat')->once()->with($tool, \Mockery::any(), \Mockery::on(fn ($actor) => $actor instanceof User && $actor->is($owner)))
            ->andReturnUsing(function ($name, $args, $actor) use ($tools, $proposal, $holder, $tool, &$capturedVersion): array {
                $result = $tools->executeForChat($name, $args, $actor);
                $this->assertTrue($result['ok']);
                $this->assertArrayHasKey($proposal->id, $result['process_versions']);
                $capturedVersion = $result['process_versions'][$proposal->id];
                $this->assertGreaterThan(0, $capturedVersion);
                $this->assertStringNotContainsString('process_versions', $result['content']);
                if (! in_array($tool, ['get_process', 'list_processes'], true)) {
                    $this->assertStringContainsString('Synthetic Second', $result['content']);
                }
                SecondHolderService::remove($proposal, $holder, $actor);

                return $result;
            });
        $this->app->instance(MidaToolRegistry::class, $proxy);
        $args = match ($tool) {
            'get_process' => ['id' => $proposal->id],
            'get_fine_summary' => ['process_id' => $proposal->id],
            default => ['limit' => 10],
        };
        $provider = (new MidaFakeProvider)->willCallTool($tool, $args)->willAnswer('STALE_TOOL_ANSWER');
        $this->app->instance(MidaProvider::class, $provider);
        $rejected = false;
        $deltas = [];
        $answer = null;
        try {
            $service = app(MidaChatService::class);
            if ($stream) {
                $answer = $service->stream($chat, $owner, 'Consulta a informação atual.', function ($event, $data) use (&$deltas): void {
                    if ($event === 'delta') {
                        $deltas[] = $data['text'];
                    }
                });
            } else {
                $answer = $service->send($chat, $owner, 'Consulta a informação atual.');
            }
        } catch (\RuntimeException $exception) {
            $rejected = true;
            $this->assertStringNotContainsString('Synthetic Second', $exception->getMessage());
        }

        if ($tool === 'list_processes') {
            // Deterministic lists need no second provider call. Their independent
            // count can survive, but none of the revoked process rows can.
            $this->assertStringNotContainsString('LF-TOOL-FENCE', (string) $answer?->content);
            $this->assertFalse(DB::table('mida_message_fragments')->where('content', 'like', '%LF-TOOL-FENCE%')->exists());
            $this->assertStringNotContainsString('LF-TOOL-FENCE', json_encode($deltas, JSON_THROW_ON_ERROR));
        } else {
            $this->assertTrue($rejected, 'Reject stale private bytes before another provider call.');
            $this->assertSame([], $deltas);
        }
        $this->assertSame(1, $provider->turns());
        $this->assertDatabaseMissing('mida_messages', ['content' => 'STALE_TOOL_ANSWER']);
        $this->assertDatabaseMissing('notifications', ['id' => $notificationId]);
        $versions = app(MidaFragmentStore::class)->snapshot([$proposal->id], $owner);
        $this->assertGreaterThan($capturedVersion, $versions[$proposal->id]);
        $fresh = $tools->execute('get_process', ['id' => $proposal->id], $owner);
        $this->assertTrue($fresh['ok']);
        $this->assertSame($versions[$proposal->id], $fresh['process_versions'][$proposal->id]);
    }
}
