<?php

namespace Tests\Feature\Mida;

use App\Models\Lead;
use App\Models\MidaConversation;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaProvenance;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

class MidaUntrackedToolsTest extends TestCase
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

    public static function untrackedTools(): array
    {
        $cases = [];
        foreach (['get_policy', 'get_commission_summary', 'list_team_members', 'search_user_manual', 'create_lead'] as $tool) {
            $cases[] = [$tool, false];
            $cases[] = [$tool, true];
        }

        return $cases;
    }

    #[DataProvider('untrackedTools')]
    public function test_chat_offers_each_authorized_tool_without_a_blanket_privacy_block(string $tool, bool $stream): void
    {
        $owner = $this->staff('CEO', 'untracked-tools@synthetic.test');
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Nova conversa']);
        $this->assertTrue(MidaToolRegistry::isKnownTool($tool));
        $this->assertTrue(MidaProvenance::supportsTool($tool));
        $provider = (new MidaFakeProvider)->willCallTool($tool, [])->willAnswer('Consulte a plataforma autorizada.');
        $this->app->instance(MidaProvider::class, $provider);
        $service = app(MidaChatService::class);

        if ($stream) {
            $service->stream($chat, $owner, 'Consulta a informação.', static fn ($event, $data) => null);
        } else {
            $service->send($chat, $owner, 'Consulta a informação.');
        }

        $this->assertSame(2, $provider->turns());
        foreach ($provider->requests as $request) {
            $offered = array_column(array_column($request['tools'], 'function'), 'name');
            $this->assertContains($tool, $offered);
            $this->assertContains('get_process', $offered);
        }
        $results = array_values(array_filter($provider->request(1)['messages'], fn ($message) => $message['role'] === 'tool'));
        $this->assertCount(1, $results);
        $this->assertStringNotContainsString('temporariamente indisponível', $results[0]['content']);
        $this->assertSame(0, Lead::count());
    }

    public function test_direct_registry_read_calls_keep_their_existing_behavior(): void
    {
        $owner = $this->staff('CEO', 'direct-untracked-tools@synthetic.test');
        $registry = app(MidaToolRegistry::class);

        $team = $registry->execute('list_team_members', [], $owner);
        $missingPolicy = $registry->execute('get_policy', ['id' => 987654321], $owner);

        $this->assertTrue($team['ok']);
        $this->assertArrayHasKey('members', json_decode($team['content'], true));
        $this->assertFalse($missingPolicy['ok']);
        $this->assertStringContainsString('Apólice', json_decode($missingPolicy['content'], true)['error']);
        $this->assertArrayNotHasKey('privacy_notice', $team);
        $this->assertArrayNotHasKey('privacy_notice', $missingPolicy);
    }
}
