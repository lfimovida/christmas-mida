<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Models\MidaDataSource;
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
 * DEV 29/10: in an answer about required documents the user read «no_corpus».
 * The internal search returned that status to the model, which copied it. The
 * tool keeps its codes (the model reasons with them); the user never sees them.
 */
class MidaInternalCodesAnswerTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['process_email.enabled' => false, 'services.mida.enabled' => true]);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
    }

    public function test_a_status_code_the_model_copies_never_reaches_the_user(): void
    {
        $user = $this->staff('CEO', 'codes@synthetic.test');
        $this->actingAs($user);
        MidaDataSource::create(['key' => 'codes', 'name' => 'Regulamentos Internos', 'type' => 'internal_document', 'enabled' => true]);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $provider = new MidaFakeProvider;
        $this->app->instance(MidaProvider::class, $provider);
        $provider->willCallTool('search_internal_docs', ['query' => 'documentos necessários'])
            ->willAnswer('Não encontrei a lista: a fonte interna devolveu no_corpus (status: `no_corpus`).');

        $answer = app(MidaChatService::class)->send($chat, $user, 'Que documentos são precisos?');

        // The premise: the model was given the code.
        $this->assertStringContainsString('no_corpus', json_encode($provider->toolResults(1)));
        $content = (string) $answer->fresh()->content;
        $this->assertStringNotContainsString('no_corpus', $content);
        $this->assertStringContainsString('sem conteúdo indexado', $content);
        $this->assertStringContainsString('nunca os escreva na resposta', $provider->systemPrompt());
    }
}
