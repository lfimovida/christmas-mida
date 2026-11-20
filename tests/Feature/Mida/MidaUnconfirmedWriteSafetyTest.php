<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaToolRegistry;
use App\Services\Mida\MidaWriteGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

class MidaUnconfirmedWriteSafetyTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    /**
     * Superseded the provisional barrier (all writes and remember/forget
     * refused) with MidaWriteGate: a write tool runs only by consuming a
     * presented, bound, unexpired preview. Without one, every write is refused.
     * remember/forget are not gated: forget is an erasure path.
     */
    public function test_every_chat_write_tool_without_a_presented_preview_is_refused(): void
    {
        $this->setUpProcessEmail();
        $user = $this->staff('CEO', 'blocked-writes@synthetic.test');
        $registry = app(MidaToolRegistry::class);
        $registry->forConversation(MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa'])->id);
        $registry->forTurn('sim, confirma');
        $tools = [
            'add_process_note', 'update_process_priority', 'update_process_stage', 'assign_process',
            'cancel_policy', 'reactivate_policy', 'add_lead_note', 'mark_notification_read',
            'create_credit_process', 'update_process_funding_details', 'update_process_pending_side',
            'add_process_account_holder', 'update_process_credit_manager', 'create_lead',
            'update_lead_status', 'record_lead_contact_attempt', 'claim_lead', 'convert_lead',
            'start_insurance_proposal', 'decide_real_estate_offer', 'create_real_estate_process', 'request_real_estate_property_documents', 'remind_real_estate_owner', 'update_real_estate_priority', 'update_real_estate_pending_side', 'send_real_estate_offers_to_owner', 'manage_real_estate_offer_link', 'send_real_estate_rgpd', 'add_real_estate_offer', 'create_house', 'add_real_estate_note',
        ];
        $declared = (new \ReflectionClassConstant(MidaToolRegistry::class, 'WRITE_TOOLS'))->getValue();
        sort($declared);
        $listed = $tools;
        sort($listed);
        $this->assertSame($declared, $listed, 'A new write tool must be covered here.');
        foreach ($tools as $name) {
            $result = $registry->executeForChat($name, ['dry_run' => false], $user);
            $this->assertFalse($result['ok'], $name);
            $this->assertSame(MidaWriteGate::NO_PREVIEW, json_decode($result['content'], true)['error'] ?? null, $name);
        }
        $this->assertFalse($registry->isWriteTool('remember'));
        $this->assertFalse($registry->isWriteTool('forget'));
    }

    public function test_model_cannot_write_a_note_without_user_confirmation(): void
    {
        $this->setUpProcessEmail();
        config(['process_email.enabled' => false]);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Storage::fake('private');
        Storage::fake('public');
        $user = $this->staff('CEO', 'unconfirmed-write@synthetic.test');
        [$proposal] = $this->creditProcess($user, 'LF-UNCONFIRMED', 'Synthetic Holder');
        $note = 'SYNTHETIC_UNCONFIRMED_NOTE';
        $provider = (new MidaFakeProvider)->willCallTool('add_process_note', [
            'process_id' => $proposal->id, 'note' => $note, 'dry_run' => false,
        ])->willAnswer('DONE');
        $this->app->instance(MidaProvider::class, $provider);
        $this->actingAs($user);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);

        app(MidaChatService::class)->send($chat, $user, 'Mostra o processo, sem efetuar alterações.');

        $this->assertSame(0, DB::table('process_notes')->where('proposal_id', $proposal->id)->where('note', $note)->count());
    }
}
