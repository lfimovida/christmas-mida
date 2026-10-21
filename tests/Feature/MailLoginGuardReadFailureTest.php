<?php

namespace Tests\Feature;

use App\Support\MailLoginGuard;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class FlakyMailGuardStore extends ArrayStore
{
    public static int $failNext = 0;

    public function get($key)
    {
        if (self::$failNext > 0) {
            self::$failNext--;
            throw new \RuntimeException('transient read error');
        }

        return parent::get($key);
    }
}

/**
 * LF-100521 review round 7 (MED): a read that fails counts as full for the
 * decision, but is never written back. Writing the fakes back erased the real
 * logins in flight (a refusal 5 s later went uncounted) and blocked the
 * platform for an hour after one transient error.
 */
class MailLoginGuardReadFailureTest extends TestCase
{
    private const HOST = 'mail.example.invalid';

    public function test_a_transient_read_error_never_loses_a_refusal_nor_blocks_the_hour(): void
    {
        Cache::extend('mail-guard-flaky', fn ($app) => Cache::repository(new FlakyMailGuardStore(false)));
        config(['cache.stores.mail_guard' => ['driver' => 'mail-guard-flaky']]);
        app('cache')->forgetDriver(['mail_guard']);

        $server = [];
        Sleep::fake();
        $a = MailLoginGuard::reserve(self::HOST, 'imap', 'a@example.invalid');
        Sleep::fake();
        $b = MailLoginGuard::reserve(self::HOST, 'imap', 'b@example.invalid');
        $this->assertNotNull($a);
        $this->assertNotNull($b);

        // A logs in fine; the first read inside released() fails once.
        FlakyMailGuardStore::$failNext = 1;
        MailLoginGuard::released(self::HOST, $a, 'imap', 'a@example.invalid');
        $this->assertTrue(MailLoginGuard::allows(self::HOST, 'noreply@example.invalid', MailLoginGuard::POOL_PLATFORM), 'one read error does not block the platform for the hour');

        $this->travel(5)->seconds();
        MailLoginGuard::refused(self::HOST, $b, 'imap', username: 'b@example.invalid');
        $server[] = now()->getTimestamp();

        // The fakes expire one hour after the release; B's refusal is 5 s younger.
        $this->travel(MailLoginGuard::WINDOW_SECONDS - 5 + 1)->seconds();
        foreach ([['imap', 'c@example.invalid'], ['imap', 'd@example.invalid'], ['smtp:default', 'noreply@example.invalid']] as [$path, $user]) {
            Sleep::fake();
            $id = MailLoginGuard::reserve(self::HOST, $path, $user);
            if ($id !== null) {
                MailLoginGuard::refused(self::HOST, $id, $path, username: $user);
                $server[] = now()->getTimestamp();
            }
        }
        $now = now()->getTimestamp();
        $in = count(array_filter($server, fn ($t) => $t > $now - 3600));
        $this->assertLessThanOrEqual(3, $in, "refusals inside the server's last hour");
    }
}
