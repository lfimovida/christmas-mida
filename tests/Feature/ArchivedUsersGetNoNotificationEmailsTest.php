<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\Proposal;
use App\Models\User;
use App\Services\EmailNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100653 — um utilizador arquivado (papel Inactive) deixa de ser
 * destinatário das notificações, qualquer que seja o caminho que o apanha.
 * Emails escritos à mão em recipient_emails ficam como estão.
 */
class ArchivedUsersGetNoNotificationEmailsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['Consultant', 'Inactive'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    private function user(string $role, array $attrs = []): User
    {
        $u = User::factory()->create($attrs);
        $u->assignRole($role);

        return $u;
    }

    private function setting(array $attrs): EmailNotificationSetting
    {
        return (new EmailNotificationSetting())->forceFill($attrs);
    }

    private function related(array $attrs): Proposal
    {
        return (new Proposal())->forceFill($attrs);
    }

    private function ids(array $recipients): array
    {
        return array_map(fn ($r) => $r instanceof User ? $r->id : $r, $recipients);
    }

    public function test_archived_user_matched_by_role_is_dropped_active_one_stays(): void
    {
        $active = $this->user('Consultant');
        $archived = $this->user('Consultant');
        $archived->assignRole('Inactive');

        $out = EmailNotificationService::getRecipients($this->setting([
            'recipient_type' => 'roles', 'recipient_roles' => ['Consultant'],
        ]));

        $this->assertContains($active->id, $this->ids($out));
        $this->assertNotContains($archived->id, $this->ids($out));
    }

    public function test_archived_user_matched_by_related_field_is_dropped(): void
    {
        $archived = $this->user('Inactive');
        $active = $this->user('Consultant');
        $setting = $this->setting(['recipient_type' => 'user_related', 'user_related_field' => 'creator_id']);

        $this->assertSame([], EmailNotificationService::getRecipients($setting, $this->related(['creator_id' => $archived->id])));
        $this->assertSame([$active->id], $this->ids(EmailNotificationService::getRecipients($setting, $this->related(['creator_id' => $active->id]))));
    }

    public function test_archived_supervisor_assigned_and_credit_manager_are_dropped(): void
    {
        $archived = $this->user('Inactive');
        $creator = $this->user('Consultant', ['supervisor_id' => $archived->id]);
        $setting = $this->setting([
            'recipient_type' => 'user_related', 'user_related_field' => 'creator_id',
            'include_supervisor' => true, 'include_assigned' => true, 'include_credit_manager' => true,
        ]);

        $out = EmailNotificationService::getRecipients($setting, $this->related([
            'creator_id' => $creator->id, 'assigned_id' => $archived->id, 'credit_manager_id' => $archived->id,
        ]));

        $this->assertSame([$creator->id], $this->ids($out));
    }

    public function test_typed_emails_stay_and_mail_about_the_archived_person_still_reaches_them(): void
    {
        $archived = $this->user('Inactive');
        $out = EmailNotificationService::getRecipients($this->setting([
            'recipient_type' => 'emails', 'recipient_emails' => ['fixo@invalid.example'],
        ]));
        $this->assertSame(['fixo@invalid.example'], $out);

        $setting = $this->setting(['recipient_type' => 'user_related', 'user_related_field' => 'id']);
        $this->assertSame([$archived->id], $this->ids(EmailNotificationService::getRecipients($setting, $archived)));
    }

    /** Notificações directas (notify) a quem está arquivado: aniversários e atribuição de lead. */
    public function test_direct_notify_skips_archived_user_but_not_active_one(): void
    {
        $archived = $this->user('Inactive');
        $active = $this->user('Consultant');

        $birthday = fn () => new \App\Notifications\ClientBirthdayUpcomingNotification([
            'client_name' => 'Cliente Teste', 'nif' => '000000000', 'birthday' => '2026-11-10',
            'observed_date' => '2026-11-10', 'lead_days' => 3,
        ]);
        $financing = fn () => new \App\Notifications\NewFinancingRequestLeadNotification(['client_name' => 'Cliente Teste']);

        foreach ([$birthday, $financing] as $make) {
            $archived->notify($make());
            $active->notify($make());
        }

        $this->assertSame(0, $archived->notifications()->count());
        $this->assertSame(2, $active->notifications()->count());
    }

    public function test_notification_about_the_archived_person_still_reaches_them(): void
    {
        $archived = $this->user('Inactive');
        $archived->notify(new \App\Notifications\ClientBirthdayUpcomingNotification(['client_name' => 'x'], $archived));

        $this->assertSame(1, $archived->notifications()->count());
    }
}
