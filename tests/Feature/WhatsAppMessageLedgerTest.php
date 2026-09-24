<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\WhatsAppService;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The whatsapp_messages ledger (LF-152 Phase 1) — what gets written, and the
 * table it gets written to.
 *
 * The table-name half of this file is a regression pin. Eloquent derives a
 * table name from the class name, and "WhatsAppMessage" derives to
 * `whats_app_messages` (the studly "App" inside the class name becomes its own
 * word) while the migration creates `whatsapp_messages`. That mismatch already
 * happened once on this branch and 500'd the whole process-detail panel, for
 * every process, the moment the panel query ran. The `protected $table` line in
 * the model is the fix, and nothing else in the codebase would notice if
 * somebody deleted it while renaming the model — so it is pinned here, from
 * both ends: the model's table, and a real request that renders the panel.
 */
class WhatsAppMessageLedgerTest extends TestCase
{
    use RefreshDatabase;

    private const TYPE = 'rgpd_consent_request';

    private User $creditManager;

    /**
     * What the Meta fake answers. Reassignable mid-test: Http::fake() appends
     * stubs rather than replacing them, so a second fake() inside a test does
     * not reliably override the one from setUp.
     *
     * @var \Closure(\Illuminate\Http\Client\Request): mixed
     */
    private \Closure $metaResponder;

    protected function setUp(): void
    {
        parent::setUp();

        // The channel ships OFF (2026_09_24_120000): every test that exercises a
        // send has to turn it on, exactly as an admin does.
        \App\Models\GeneralSetting::updateOrCreate(
            ['key' => 'whatsapp_enabled'],
            ['value' => 'true', 'type' => 'boolean']
        );

        $this->metaResponder = fn () => Http::response([
            'messaging_product' => 'whatsapp',
            'contacts'          => [['input' => '+351912345678', 'wa_id' => '351912345678']],
            'messages'          => [['id' => 'wamid.HBgLMzUxOTEyMzQ1Njc4FQIAERgSN0E5']],
        ], 200);

        Http::preventStrayRequests();
        Http::fake([
            'graph.facebook.com/*' => fn ($request) => ($this->metaResponder)($request),
        ]);

        config([
            'services.whatsapp.phone_number_id' => '109876543210987',
            'services.whatsapp.token'           => 'EAAtest-access-token',
            'services.whatsapp.api_version'     => 'v23.0',
            'services.whatsapp.templates'       => [self::TYPE => 'lf_rgpd_consentimento_pt'],
        ]);

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');

        $type = EmailNotificationType::create([
            'key'       => self::TYPE,
            'name'      => 'Pedido de consentimento RGPD',
            'category'  => 'credit',
            'is_active' => true,
        ]);
        EmailNotificationSetting::create([
            'email_notification_type_id' => $type->id,
            'is_enabled'                 => true,
            'channel'                    => 'both',
            'recipient_type'             => 'roles',
        ]);
    }

    private function makeProcess(): Proposal
    {
        // ProposalStatus is not mass-assignable — same forceFill dance the
        // other credit-process feature tests use.
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->creditManager->id,
            'stage'              => 'RGPD enviado',
            'priority'           => 'media',
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Ana Ferreira',
            'email'               => 'ana@teste.pt',
            'phone_number'        => '912345678',
            'whatsapp_opt_in'     => true,
            'first_holder'        => true,
        ])->save();

        return $proposal->fresh();
    }

    // -----------------------------------------------------------------
    // The table name
    // -----------------------------------------------------------------

    public function test_the_model_points_at_the_table_the_migration_created(): void
    {
        $this->assertSame('whatsapp_messages', (new WhatsAppMessage())->getTable());
        $this->assertTrue(Schema::hasTable('whatsapp_messages'));
        $this->assertFalse(Schema::hasTable('whats_app_messages'));
    }

    /**
     * Why the explicit `$table` is not redundant: Eloquent's own convention
     * produces a DIFFERENT name for this class. If this assertion ever starts
     * failing because the two agree, the property became safe to drop — until
     * then, dropping it breaks every query in the process detail.
     */
    public function test_eloquents_conventional_name_for_this_class_is_the_wrong_one(): void
    {
        $conventional = Str::snake(Str::pluralStudly(class_basename(WhatsAppMessage::class)));

        $this->assertSame('whats_app_messages', $conventional);
        $this->assertNotSame($conventional, (new WhatsAppMessage())->getTable());
    }

    /**
     * The end the users felt: the panel query. Without the explicit table this
     * request is a 500 for every credit process, opted-in or not.
     */
    public function test_the_process_detail_renders_the_whatsapp_panel(): void
    {
        $proposal = $this->makeProcess();
        WhatsAppService::sendTemplateForType(
            self::TYPE,
            true,
            '912345678',
            ['Ana Ferreira'],
            'Olá Ana, precisamos do seu consentimento RGPD.',
            $proposal,
            $proposal->proposalDetails?->accountHolders()->first()?->id,
            $this->creditManager->id
        );

        $response = $this->actingAs($this->creditManager)->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();

        // The panel reads the log off the `proposal` prop.
        $logs = $response->viewData('page')['props']['proposal']['whatsappLogs'];

        $this->assertCount(1, $logs);
        $this->assertSame(self::TYPE, $logs[0]['type_key']);
        $this->assertSame('Pedido de consentimento RGPD', $logs[0]['type_name']);
        $this->assertSame('+351912345678', $logs[0]['phone']);
        $this->assertSame('sent', $logs[0]['status']);
    }

    // -----------------------------------------------------------------
    // What a row records
    // -----------------------------------------------------------------

    public function test_a_successful_send_is_recorded_outbound_sent_and_linked(): void
    {
        $proposal = $this->makeProcess();
        $holder = $proposal->proposalDetails->accountHolders()->first();

        $message = WhatsAppService::sendTemplateForType(
            self::TYPE,
            true,
            '00351 912.345-678',
            ['Ana Ferreira'],
            'Olá Ana, precisamos do seu consentimento RGPD.',
            $proposal,
            $holder->id,
            $this->creditManager->id
        );

        $this->assertNotNull($message);
        $message->refresh();

        $this->assertSame('outbound', $message->direction);
        $this->assertSame('sent', $message->status);
        // The Meta message id is what the status webhook keys off later.
        $this->assertSame('wamid.HBgLMzUxOTEyMzQ1Njc4FQIAERgSN0E5', $message->wa_message_id);
        // The phone is stored normalised, not as the client typed it.
        $this->assertSame('+351912345678', $message->phone);
        $this->assertSame(self::TYPE, $message->type_key);
        $this->assertSame('lf_rgpd_consentimento_pt', $message->template_name);
        $this->assertSame('Olá Ana, precisamos do seu consentimento RGPD.', $message->body);
        $this->assertSame($proposal->id, $message->proposal_id);
        $this->assertSame($holder->id, $message->account_holder_id);
        $this->assertSame($this->creditManager->id, $message->user_id);
        $this->assertNull($message->error);
    }

    /**
     * The row is written BEFORE the HTTP call, so a send that dies mid-flight
     * still leaves a trail. Pinning it because the obvious "optimisation" —
     * only record on success — silently loses every failed attempt.
     */
    public function test_the_attempt_is_recorded_even_when_meta_refuses(): void
    {
        $this->metaResponder = fn () => Http::response(['error' => ['message' => 'nope', 'code' => 190]], 401);

        $proposal = $this->makeProcess();
        $message = WhatsAppService::sendTemplateForType(
            self::TYPE,
            true,
            '912345678',
            ['Ana'],
            null,
            $proposal
        );

        $this->assertSame(1, WhatsAppMessage::count());
        $this->assertSame('failed', $message->fresh()->status);
        $this->assertSame($proposal->id, $message->fresh()->proposal_id);
    }

    /** A message with no process attached is legal (proposal_id is nullable). */
    public function test_a_send_without_a_process_still_records(): void
    {
        $message = WhatsAppService::sendTemplateForType(self::TYPE, true, '912345678', ['Ana']);

        $this->assertNotNull($message);
        $this->assertNull($message->proposal_id);
        $this->assertSame('sent', $message->fresh()->status);
    }

    /** The panel only ever shows this process's messages. */
    public function test_the_panel_never_leaks_another_processs_messages(): void
    {
        $mine = $this->makeProcess();
        $other = $this->makeProcess();

        WhatsAppService::sendTemplateForType(self::TYPE, true, '912345678', ['A'], null, $mine);
        WhatsAppService::sendTemplateForType(self::TYPE, true, '912345678', ['B'], null, $other);

        $response = $this->actingAs($this->creditManager)->get("/processos/detalhe/{$mine->id}");
        $response->assertOk();

        $this->assertCount(1, $response->viewData('page')['props']['proposal']['whatsappLogs']);
    }
}
