<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\User;
use App\Services\EmailNotificationService;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * LF-100169 — `User::role()` atira RoleDoesNotExist se um nome não existir.
 * Um papel inexistente contribui com ninguém (e deixa um warning), sem
 * derrubar os papéis que existem.
 */
class EmailNotificationMissingRoleTest extends TestCase
{
    use RefreshDatabase;

    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(EmailNotificationTypesSeeder::class);

        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logged[] = [$e->level, $e->message];
        });
    }

    private function setting(string $type, array $roles): EmailNotificationSetting
    {
        $setting = EmailNotificationSetting::firstOrCreate(
            ['email_notification_type_id' => EmailNotificationType::firstOrFail()->id]
        );
        $setting->forceFill([
            'recipient_type'     => $type,
            'recipient_roles'    => $roles,
            'recipient_emails'   => $type === 'mixed' ? ['extra@lf.pt'] : [],
            'user_related_field' => null,
        ])->save();

        return $setting->fresh();
    }

    private function ids(array $recipients): array
    {
        return collect($recipients)->filter(fn ($r) => $r instanceof User)->pluck('id')->sort()->values()->all();
    }

    private function warnings(): array
    {
        return array_values(array_filter($this->logged, fn ($l) => $l[0] === 'warning' && str_contains($l[1], 'RoleQueNaoExiste')));
    }

    public function test_roles_type_with_only_a_missing_role_yields_nobody_without_throwing(): void
    {
        $r = EmailNotificationService::getRecipients($this->setting('roles', ['RoleQueNaoExiste']));

        $this->assertSame([], $r);
        $this->assertCount(1, $this->warnings());
    }

    public function test_roles_type_keeps_the_real_role_when_another_name_is_bogus(): void
    {
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $r = EmailNotificationService::getRecipients($this->setting('roles', ['CEO', 'RoleQueNaoExiste']));

        $this->assertSame([$ceo->id], $this->ids($r));
        $this->assertCount(1, $this->warnings());
    }

    public function test_mixed_type_keeps_real_role_and_emails_when_a_name_is_bogus(): void
    {
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $r = EmailNotificationService::getRecipients($this->setting('mixed', ['RoleQueNaoExiste', 'CEO']));

        $this->assertSame([$ceo->id], $this->ids($r));
        $this->assertContains('extra@lf.pt', $r);
    }

    public function test_existing_roles_resolve_unchanged_and_without_warning(): void
    {
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $cm = User::factory()->create();
        $cm->assignRole('CreditManager');

        $r = EmailNotificationService::getRecipients($this->setting('roles', ['CEO', 'CreditManager']));

        $this->assertSame(collect([$ceo->id, $cm->id])->sort()->values()->all(), $this->ids($r));
        $this->assertSame([], $this->warnings());
    }

    public function test_users_with_other_roles_are_excluded(): void
    {
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $other = User::factory()->create();
        $other->assignRole('Consultant');

        $r = EmailNotificationService::getRecipients($this->setting('roles', ['CEO']));

        $this->assertSame([$ceo->id], $this->ids($r));
        $this->assertNotContains($other->id, $this->ids($r));
    }
}
