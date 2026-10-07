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
use App\Notifications\WhatsappClientRepliedNotification;
use App\Support\ReleaseClientEarly;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100489 — o alerta aos donos do processo (#534) não pode atrasar o 200 à
 * Meta em mod_php: o defer() sozinho não liberta o cliente.
 */
class WhatsAppWebhookReleaseEarlyTest extends TestCase
{
    use RefreshDatabase;

    private const APP_SECRET = 'test-app-secret';

    protected function setUp(): void
    {
        parent::setUp();

        \App\Models\GeneralSetting::updateOrCreate(
            ['key' => 'whatsapp_enabled'],
            ['value' => 'true', 'type' => 'boolean']
        );
        config(['services.whatsapp.app_secret' => self::APP_SECRET]);

        foreach (['Consultant', 'CreditManager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'whatsapp_client_replied'],
            ['name' => 'Cliente respondeu por WhatsApp', 'category' => 'financing', 'is_active' => true]
        );
        EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            ['is_enabled' => true, 'recipient_type' => 'roles', 'recipient_roles' => [], 'include_credit_manager' => true]
        );
    }

    protected function tearDown(): void
    {
        ReleaseClientEarly::$sapi = null;
        ignore_user_abort(false);
        parent::tearDown();
    }

    /** @return array{0: User, 1: User} [credit manager, consultant] */
    private function makeProcess(): array
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug' => 'funding-pending-validation',
                'name' => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $creator = tap(User::factory()->create())->assignRole('Consultant');
        $assignee = tap(User::factory()->create())->assignRole('Consultant');
        $gc = tap(User::factory()->create())->assignRole('CreditManager');

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => $creator->id,
            'stage' => 'Em Análise',
            'priority' => 'media',
        ]);
        $proposal->forceFill([
            'number' => '5099',
            'assigned_id' => $assignee->id,
            'credit_manager_id' => $gc->id,
        ])->save();

        $funding = FundingProposal::create([
            'proposal_id' => $proposal->id,
            'requested_capital' => 150000.00,
            'financing_type' => 'Nova Aquisição',
        ]);

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $funding->id,
            'name' => 'Ana Ferreira',
            'email' => 'ana@teste.pt',
            'phone_number' => '912 345 678',
            'first_holder' => true,
        ])->save();

        return [$gc, $assignee];
    }

    private function postInbound(string $waId)
    {
        $json = json_encode(['object' => 'whatsapp_business_account', 'entry' => [[
            'id' => '123', 'changes' => [[
                'field' => 'messages',
                'value' => ['messaging_product' => 'whatsapp', 'messages' => [[
                    'from' => '351912345678',
                    'id' => $waId,
                    'timestamp' => (string) now()->timestamp,
                    'type' => 'text',
                    'text' => ['body' => 'Bom dia, já enviei tudo?'],
                ]]],
            ]],
        ]]]);

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'HTTP_X-HUB-SIGNATURE-256' => 'sha256=' . hash_hmac('sha256', $json, self::APP_SECRET),
            'CONTENT_TYPE' => 'application/json',
        ], $json);
    }

    public function test_in_mod_php_the_200_to_meta_is_self_delimiting_and_the_alert_still_runs(): void
    {
        Notification::fake();
        [$gc, $consultant] = $this->makeProcess();

        ReleaseClientEarly::$sapi = 'apache2handler';
        ignore_user_abort(false);
        $response = $this->postInbound('wamid.IN-release-1')->assertOk();

        // O handle() já devolve Content-Length + Connection: close à mão
        // (LF-100371) e o mod_deflate da imagem não comprime JSON, por isso a
        // Meta já recebia o 200 em ~7 ms antes deste PR (medido em
        // php:8.2-apache). O que só o ReleaseClientEarly acrescenta, e o único
        // que este teste discrimina, é o ignore_user_abort (o alerta sobrevive
        // ao fecho da ligação pela Meta). As três asserções de cabeçalhos
        // abaixo guardam o LF-100371, não este PR.
        $this->assertTrue((bool) ignore_user_abort(), 'o pedido ficou preparado para o alerta sobreviver ao fecho da ligação');

        $response->assertHeader('Content-Length', (string) strlen((string) $response->getContent()));
        $response->assertHeader('Connection', 'close');
        $this->assertFalse($response->headers->has('Transfer-Encoding'));

        Notification::assertSentTo($gc, WhatsappClientRepliedNotification::class);
        Notification::assertSentTo($consultant, WhatsappClientRepliedNotification::class);
    }

    public function test_a_replayed_message_id_creates_no_second_row_and_no_second_alert(): void
    {
        Notification::fake();
        $this->makeProcess();

        ReleaseClientEarly::$sapi = 'apache2handler';
        $this->postInbound('wamid.IN-replay')->assertOk();
        Notification::assertCount(2);
        $bellsAfterFirst = \Illuminate\Support\Facades\DB::table('notifications')->count();
        $this->assertGreaterThan(0, $bellsAfterFirst, 'o primeiro envio escreve o sino');
        $countInBell = fn () => \Illuminate\Support\Facades\DB::table('notifications')->get()
            ->map(fn ($n) => (int) (json_decode($n->data, true)['data']['count'] ?? 1))->max();
        $this->assertSame(1, $countInBell());

        $this->postInbound('wamid.IN-replay')->assertOk();

        $this->assertSame(1, WhatsAppMessage::where('wa_message_id', 'wamid.IN-replay')->count());
        Notification::assertCount(2);
        // O sino é escrito diretamente na BD (writeBell), fora do Notification::fake.
        // Um 2.º alerta na janela de 5 min não cria linha: o writeBell agrupa e
        // sobe data.count — por isso a prova é o count ficar em 1.
        $this->assertSame($bellsAfterFirst, \Illuminate\Support\Facades\DB::table('notifications')->count(), 'a repetição não escreve um segundo sino');
        $this->assertSame(1, $countInBell(), 'a repetição não agrupa um 2.º alerta no sino');
    }
}
