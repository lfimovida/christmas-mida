<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\Proposal;
use App\Models\User;
use App\Notifications\WhatsappClientRepliedNotification;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesWhatsAppMediaProcesses;
use Tests\TestCase;

/**
 * LF-1462 — a client's WhatsApp message or file reaches the bell, governed by
 * the single type row in Definições de Email («WhatsApp: mensagem recebida do
 * cliente»): recipients from its configuration, only those who can OPEN the
 * process, never the client's text, grouped when they come in a burst.
 */
class WhatsAppInboundBellTest extends TestCase
{
    use RefreshDatabase;
    use MakesWhatsAppMediaProcesses;

    private const TEXT = 'O meu NIF é 245678913 e o recibo está em anexo';

    private User $gc;
    private User $creator;
    private Proposal $proposal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWhatsAppMedia();
        foreach (['CEO', 'Consultant', 'CreditManager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        // The real defaults an installation has (include_credit_manager on).
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->creator = $this->makeWaUser('Consultant');
        [$this->proposal] = $this->makeWaProcess($this->creator);
        $this->gc = $this->makeWaUser('CreditManager');
        $this->proposal->forceFill(['credit_manager_id' => $this->gc->id])->save();
    }

    private function setting(): EmailNotificationSetting
    {
        return EmailNotificationType::where('key', 'whatsapp_client_replied')->firstOrFail()->setting;
    }

    private function text(string $body = self::TEXT): void
    {
        $this->deliverWa(['id' => 'wamid.T' . uniqid(), 'from' => '351912345678', 'timestamp' => (string) now()->timestamp,
            'type' => 'text', 'text' => ['body' => $body]]);
    }

    private function file(): void
    {
        $this->metaHas('1000000077', self::PDF_BYTES, 'application/pdf');
        $this->deliverWa($this->mediaMessage('wamid.F' . uniqid(), '351912345678', 'document', '1000000077', 'application/pdf', 'Recibo-do-Joao-Silva.pdf', 'segue o recibo'));
    }

    private function bells(User $u)
    {
        return DatabaseNotification::where('notifiable_id', $u->id)
            ->where('type', WhatsappClientRepliedNotification::class)->get();
    }

    public function test_an_inbound_text_rings_the_assigned_credit_manager_and_the_creator(): void
    {
        $this->text();

        $this->assertCount(1, $this->bells($this->gc));
        $this->assertCount(1, $this->bells($this->creator));
        $row = $this->bells($this->gc)->first();
        $this->assertSame('Nova mensagem de WhatsApp — processo nº 9001', $row->data['title']);
        $this->assertSame($this->proposal->id, $row->data['data']['proposal_id']);
        $this->assertSame(Proposal::class, $row->data['related_model_type']);
    }

    public function test_an_inbound_file_rings_the_same_people(): void
    {
        $this->file();

        $this->assertCount(1, $this->bells($this->gc));
        $this->assertCount(1, $this->bells($this->creator));
    }

    public function test_a_role_configured_in_the_settings_is_rung_and_one_who_cannot_open_the_process_is_not(): void
    {
        $ceo = $this->makeWaUser('CEO');
        $stranger = $this->makeWaUser('Consultant'); // neither creator nor assignee: the page 404s for him
        $this->setting()->update(['recipient_type' => 'roles', 'recipient_roles' => ['CEO', 'Consultant']]);

        Notification::fake();
        $this->text();

        $this->assertCount(1, $this->bells($ceo));
        $this->assertCount(1, $this->bells($this->creator));
        $this->assertCount(0, $this->bells($stranger));
        // …and no email with the client's text for him either.
        Notification::assertNotSentTo($stranger, WhatsappClientRepliedNotification::class);
        Notification::assertSentTo($ceo, WhatsappClientRepliedNotification::class);
    }

    public function test_the_credit_manager_flag_governs_the_assigned_credit_manager(): void
    {
        $this->setting()->update(['include_credit_manager' => false]);

        $this->text();

        $this->assertCount(0, $this->bells($this->gc));
        $this->assertCount(1, $this->bells($this->creator));
    }

    public function test_with_the_type_off_there_is_neither_bell_nor_email(): void
    {
        $this->setting()->update(['is_enabled' => false]);

        Notification::fake();
        $this->text();
        $this->file();

        $this->assertSame(0, DatabaseNotification::count());
        Notification::assertNothingSent();
        $this->assertDatabaseHas('whatsapp_messages', ['direction' => 'inbound']);
    }

    public function test_email_goes_out_only_when_the_type_has_mail_on(): void
    {
        Notification::fake();
        $this->text();
        Notification::assertSentTo($this->gc, WhatsappClientRepliedNotification::class);
        Notification::assertSentTo($this->creator, WhatsappClientRepliedNotification::class);

        Notification::fake();
        $this->setting()->update(['mail_enabled' => false]);
        $this->text();

        Notification::assertNothingSent();
        $this->assertSame(2, $this->bells($this->gc)->first()->data['data']['count'], 'the bell stays: it is not an email');
    }

    public function test_the_mail_keeps_its_text_and_the_bell_never_has_it(): void
    {
        Notification::fake();
        $this->file();
        $this->text();

        Notification::assertSentTo($this->gc, WhatsappClientRepliedNotification::class, function ($n) {
            $d = $n->logData();

            return str_contains($d['message'], 'segue o recibo') || str_contains($d['message'], self::TEXT);
        });

        $stored = json_encode($this->bells($this->gc)->map->data->all(), JSON_UNESCAPED_UNICODE);
        foreach (['segue o recibo', '245678913', 'Recibo-do-Joao-Silva', 'Joana', 'Martins', 'recibo'] as $leak) {
            $this->assertStringNotContainsString($leak, $stored);
        }
    }

    public function test_a_burst_is_one_entry_updated_and_a_late_or_read_one_starts_a_new_entry(): void
    {
        $this->text();
        $this->text();
        $this->file();

        $rows = $this->bells($this->gc);
        $this->assertCount(1, $rows);
        $this->assertSame(3, $rows->first()->data['data']['count']);

        // Outside the window: a new entry.
        $this->travel(6)->minutes();
        $this->text();
        $this->assertCount(2, $this->bells($this->gc));

        // Read: the next message is a new unread entry, not a silent update of a read one.
        $this->bells($this->gc)->each->markAsRead();
        $this->text();
        $this->assertCount(3, $this->bells($this->gc));

        // The creator never read his: same rule, independently (the read one of the GC did not touch his).
        $this->assertCount(2, $this->bells($this->creator));
    }

    public function test_the_burst_window_slides_from_the_last_message(): void
    {
        $this->text();
        $this->travel(4)->minutes();
        $this->text();
        $this->travel(4)->minutes();
        $this->text();

        $this->assertCount(1, $this->bells($this->gc));
        $this->assertSame(3, $this->bells($this->gc)->first()->data['data']['count']);
    }

    public function test_a_withdrawn_process_sends_no_client_text_only_the_rgpd_warning(): void
    {
        // LF-100656: a mensagem não fica no processo e a gestora é avisada no
        // sino, sem o texto; nenhum email (o deste tipo leva o texto).
        $this->proposal->forceFill(['stage' => 'Recusado RGPD'])->save();

        Notification::fake();
        $this->text();

        $this->assertCount(1, $this->bells($this->gc));
        $this->assertSame('whatsapp_rgpd_refused_inbound', $this->bells($this->gc)->first()->data['type']);
        $this->assertStringNotContainsString('245678913', json_encode($this->bells($this->gc)->first()->data));
        $this->assertCount(0, $this->bells($this->creator));
        Notification::assertNothingSent();
    }

    public function test_specific_emails_follow_the_access_rule_and_an_address_without_a_user_gets_nothing(): void
    {
        $stranger = $this->makeWaUser('Consultant'); // cannot open this process
        $ceo = $this->makeWaUser('CEO');
        $this->setting()->update([
            'recipient_type' => 'emails',
            'recipient_emails' => [$stranger->email, $ceo->email, 'externo@exemplo.pt'],
        ]);

        Notification::fake();
        $this->text();

        Notification::assertNotSentTo($stranger, WhatsappClientRepliedNotification::class);
        Notification::assertSentTo($ceo, WhatsappClientRepliedNotification::class);
        Notification::assertCount(3); // CEO + credit manager + creator; nothing to the address without a user
        $this->assertCount(0, $this->bells($stranger));
        $this->assertCount(1, $this->bells($ceo));
    }

    public function test_the_migration_scrubs_the_client_text_from_old_bell_rows(): void
    {
        $row = DatabaseNotification::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'type' => WhatsappClientRepliedNotification::class,
            'notifiable_type' => User::class,
            'notifiable_id' => $this->gc->id,
            'data' => ['type' => 'whatsapp_client_replied', 'data' => [
                'proposal_id' => $this->proposal->id, 'client_name' => 'Joana Martins', 'message' => 'o meu NIF', 'reply_until' => '01-01-2027 10:00',
            ]],
        ]);

        (require base_path('database/migrations/2026_10_04_110000_scrub_client_text_from_old_whatsapp_bell_rows.php'))->up();

        $data = $row->fresh()->data['data'];
        $this->assertArrayNotHasKey('message', $data);
        $this->assertArrayNotHasKey('client_name', $data);
        $this->assertSame($this->proposal->id, $data['proposal_id']);
    }

    public function test_the_admin_screen_saves_the_mail_switch(): void
    {
        $this->seed(\Database\Seeders\RolesSeeder::class);
        $admin = $this->makeWaUser('CEO');
        $type = EmailNotificationType::where('key', 'whatsapp_client_replied')->firstOrFail();
        $payload = ['is_enabled' => true, 'recipient_type' => 'roles', 'recipient_roles' => ['CEO'], 'include_credit_manager' => true];

        $this->actingAs($admin)
            ->put(route('admin.email-settings.update', $type->id), $payload + ['mail_enabled' => false])
            ->assertSessionHasNoErrors();
        $this->assertFalse($type->fresh()->setting->mail_enabled);

        $this->actingAs($admin)
            ->put(route('admin.email-settings.update', $type->id), $payload)
            ->assertSessionHasNoErrors();
        $this->assertTrue($type->fresh()->setting->mail_enabled, 'absent means on');
    }
}
