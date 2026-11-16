<?php

namespace Tests\Feature\Mida;

use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-100985 — DEV round 18: «a mais recente» came back empty for the finance
 * role (the newest notification was on a process it cannot see, and the list
 * was cut to `limit` before that filter), and «de hoje» was answered with
 * notifications from other days.
 */
class MidaNotificationListTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['process_email.enabled' => false]);
    }

    private function notify(User $user, string $title, \DateTimeInterface $at, array $data = []): void
    {
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(), 'type' => 'App\\Notifications\\SyntheticNotification',
            'notifiable_type' => User::class, 'notifiable_id' => $user->id,
            'data' => json_encode(['title' => $title] + $data, JSON_THROW_ON_ERROR),
            'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function list(User $user, array $args): array
    {
        $result = app(MidaToolRegistry::class)->executeForChat('list_notifications', $args, $user);
        $this->assertTrue($result['ok']);

        return json_decode($result['content'], true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_the_latest_visible_notification_is_returned_when_the_newest_is_fenced_out(): void
    {
        $user = $this->staff('CEO', 'lf100985-latest@synthetic.test');
        $this->notify($user, 'VISIVEL_ANTIGA', now()->subDays(3));
        $this->notify($user, 'PROCESSO_QUE_NAO_EXISTE', now()->subHour(), ['proposal_id' => 987654321]);

        $out = $this->list($user, ['limit' => 1]);

        $this->assertSame(1, $out['returned']);
        $this->assertSame('VISIVEL_ANTIGA', $out['notifications'][0]['data']['title']);
        $this->assertStringNotContainsString('PROCESSO_QUE_NAO_EXISTE', json_encode($out));
    }

    public function test_the_limit_still_caps_the_rows_after_the_filter(): void
    {
        $user = $this->staff('CEO', 'lf100985-cap@synthetic.test');
        foreach (range(1, 5) as $i) {
            $this->notify($user, "N$i", now()->subMinutes(10 * $i));
        }

        $out = $this->list($user, ['limit' => 2]);

        $this->assertSame(2, $out['returned']);
        $this->assertSame(['N1', 'N2'], array_map(fn ($n) => $n['data']['title'], $out['notifications']));
        $this->assertSame(5, $out['total']);
    }

    public function test_only_today_keeps_todays_notifications_and_the_result_says_which_day_today_is(): void
    {
        $this->travelTo(now()->setTime(15, 0));
        $user = $this->staff('CEO', 'lf100985-today@synthetic.test');
        $this->notify($user, 'DE_HOJE', now()->subHours(2));
        $this->notify($user, 'DE_ONTEM', now()->subDay());
        $this->notify($user, 'DE_13_11', now()->subDays(3));

        $out = $this->list($user, ['only_today' => true, 'only_unread' => true]);

        $this->assertSame(['DE_HOJE'], array_map(fn ($n) => $n['data']['title'], $out['notifications']));
        $this->assertSame(now()->toDateString(), $out['today']);
        $this->assertSame(1, $out['unread_today']);
        $this->assertSame(3, $out['total_unread']);
        $this->assertSame(3, $this->list($user, [])['returned']);
    }
}
