<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaToolRegistry;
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

    public function test_all_chat_mutation_tools_are_blocked_until_confirmation_is_enforced(): void
    {
        $this->setUpProcessEmail();
        $user = $this->staff('CEO', 'blocked-writes@synthetic.test');
        $registry = app(MidaToolRegistry::class);
        foreach ([
            'add_process_note', 'update_process_priority', 'update_process_stage', 'assign_process',
            'cancel_policy', 'reactivate_policy', 'add_lead_note', 'mark_notification_read',
            'create_credit_process', 'update_process_funding_details', 'update_process_pending_side',
            'add_process_account_holder', 'update_process_credit_manager', 'create_lead',
            'update_lead_status', 'record_lead_contact_attempt', 'claim_lead', 'convert_lead',
            'start_insurance_proposal', 'remember', 'forget',
        ] as $name) {
            $result = $registry->executeForChat($name, ['dry_run' => false], $user);
            $this->assertFalse($result['ok'], $name);
            $this->assertStringContainsString('temporariamente indisponível', $result['content'], $name);
        }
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
