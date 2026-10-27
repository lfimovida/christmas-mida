<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

/**
 * Benchmark 27/10 (lf-staging-mida): a pré-visualização de uma escrita num
 * processo (nota, etapa, prioridade) gravava a resposta como «Removido». A
 * validação do recibo voltava a correr a pré-visualização com o lock do
 * utilizador já tomado, e o snapshot do processo pedia o lock do processo fora
 * da ordem documentada (processos antes de utilizadores). O «sim, confirma»
 * seguinte chegava sem contexto e a nota nunca era gravada.
 */
class MidaProcessWritePreviewConfirmTest extends TestCase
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

    public function test_a_process_note_preview_survives_and_the_confirmation_writes_the_note(): void
    {
        $user = $this->staff('CEO', 'preview-confirm@synthetic.test');
        [$proposal] = $this->creditProcess($user, 'LF-PREVIEW-CONFIRM', 'Synthetic Confirm Holder');
        $note = 'SYNTHETIC_CONFIRMED_NOTE';
        $provider = (new MidaFakeProvider)
            ->willCallTool('add_process_note', ['process_id' => $proposal->id, 'note' => $note, 'dry_run' => true])
            ->willAnswer('PREVIEW_ASKS_CONFIRMATION')
            ->willCallTool('add_process_note', ['process_id' => $proposal->id, 'note' => $note, 'dry_run' => false], 'call_2')
            ->willAnswer('NOTE_WRITTEN');
        $this->app->instance(MidaProvider::class, $provider);
        // The write runs the platform controller as the signed-in user.
        $this->actingAs($user);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $service = app(MidaChatService::class);

        $preview = $service->send($chat, $user, 'Adiciona uma nota interna ao processo.');

        $this->assertSame('PREVIEW_ASKS_CONFIRMATION', $preview->content);
        $this->assertSame('PREVIEW_ASKS_CONFIRMATION', $preview->fresh()->content);
        $this->assertNotSame('Removido', $chat->fresh()->title);
        $this->assertSame(0, DB::table('process_notes')->where('proposal_id', $proposal->id)->where('note', $note)->count());

        $confirmed = $service->send($chat->fresh(), $user, 'sim, confirma');

        // The confirmation turn must carry the preview as history.
        $history = json_encode($provider->requests[2]['messages'] ?? [], JSON_UNESCAPED_UNICODE);
        $this->assertTrue(str_contains($history, 'PREVIEW_ASKS_CONFIRMATION'), 'The confirmation reached the model without the preview.');
        $this->assertSame('NOTE_WRITTEN', $confirmed->content);
        $this->assertSame(1, DB::table('process_notes')->where('proposal_id', $proposal->id)->where('note', $note)->count());
        $this->assertSame('PREVIEW_ASKS_CONFIRMATION', $preview->fresh()->content);
        $this->assertNotSame('Removido', $chat->fresh()->title);
    }
}
