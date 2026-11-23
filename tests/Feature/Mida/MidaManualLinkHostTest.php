<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

/**
 * LF-100940 — DEV round 8 (16/11, conv 1001 and 6 more): the model cited the
 * manual as «https://lfseguros.pt/manual/processos-de-credito». That host is
 * not the platform and the chat opens it in a new tab. The saved answer links
 * to the platform's own article; official sources keep their URLs.
 */
class MidaManualLinkHostTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['process_email.enabled' => false, 'services.mida.enabled' => true, 'app.url' => 'https://lf.outsmartis.dev']);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
    }

    public function test_a_manual_link_on_an_invented_host_is_saved_as_the_platform_link(): void
    {
        $user = $this->staff('CEO', 'links@synthetic.test');
        $this->actingAs($user);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $provider = new MidaFakeProvider;
        $this->app->instance(MidaProvider::class, $provider);
        $provider->willAnswer('Use «Outros Documentos». Fonte: [Processos de Crédito](https://lfseguros.pt/manual/processos-de-credito). '
            .'Lei: [Aviso 1/2022](https://files.diariodarepublica.pt/2s/2022/06/109000000/0009100152.pdf)');

        $answer = app(MidaChatService::class)->send($chat, $user, 'O cliente enviou o recibo de vencimento. Onde o ponho?');

        $content = (string) $answer->fresh()->content;
        $this->assertStringNotContainsString('lfseguros.pt', $content);
        $this->assertStringContainsString('[Processos de Crédito](/manual/processos-de-credito)', $content);
        $this->assertStringContainsString('https://files.diariodarepublica.pt/2s/2022/06/109000000/0009100152.pdf', $content);
    }
}
