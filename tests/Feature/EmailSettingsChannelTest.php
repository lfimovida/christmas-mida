<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\User;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The delivery channel of a notification type (LF-152).
 *
 * Only two values are legal: 'email' and 'both'. A WhatsApp-only channel cannot
 * exist while EmailNotificationService ignores this column — the email would go
 * out anyway, so storing 'whatsapp' promises the admin something that does not
 * happen.
 *
 * The admin <select> has offered two options for exactly this reason, but that
 * is a frontend decision. These tests hold the rule on the server, where a
 * seeder, a restored third <option> or a hand-made request cannot walk past it.
 */
class EmailSettingsChannelTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $this->seed(RolesSeeder::class);
        Role::findOrCreate('CEO', 'web');

        return tap(User::factory()->create())->assignRole('CEO');
    }

    private function aType(): EmailNotificationType
    {
        $this->seed(EmailNotificationTypesSeeder::class);

        return EmailNotificationType::where('key', 'rgpd_consent_request')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function payload(string $channel): array
    {
        return [
            'is_enabled'         => true,
            'channel'            => $channel,
            'recipient_type'     => 'user_related',
            'user_related_field' => 'form_email',
        ];
    }

    public function test_a_whatsapp_only_channel_is_refused(): void
    {
        $type = $this->aType();

        $this->actingAs($this->admin())
            ->put(route('admin.email-settings.update', $type->id), $this->payload('whatsapp'))
            ->assertSessionHasErrors('channel');

        $this->assertNotSame('whatsapp', $type->fresh()->setting?->channel);
    }

    public function test_email_and_both_are_accepted(): void
    {
        $type = $this->aType();
        $admin = $this->admin();

        foreach (['email', 'both'] as $channel) {
            $this->actingAs($admin)
                ->put(route('admin.email-settings.update', $type->id), $this->payload($channel))
                ->assertSessionHasNoErrors();

            $this->assertSame($channel, $type->fresh()->setting->channel);
        }
    }

    public function test_the_bulk_route_refuses_it_too(): void
    {
        $type = $this->aType();

        $this->actingAs($this->admin())
            ->post(route('admin.email-settings.bulk-update'), [
                'settings' => [array_merge($this->payload('whatsapp'), ['id' => $type->id])],
            ])
            ->assertSessionHasErrors('settings.0.channel');
    }

    public function test_an_omitted_channel_falls_back_to_email(): void
    {
        $type = $this->aType();

        $payload = $this->payload('email');
        unset($payload['channel']);

        $this->actingAs($this->admin())
            ->put(route('admin.email-settings.update', $type->id), $payload)
            ->assertSessionHasNoErrors();

        $this->assertSame('email', $type->fresh()->setting->channel);
    }

    public function test_no_seeded_type_ships_a_whatsapp_only_channel(): void
    {
        $this->aType();

        $this->assertSame(
            0,
            EmailNotificationSetting::where('channel', 'whatsapp')->count(),
            'A seeded setting still carries the channel the validator now rejects.'
        );
    }
}
