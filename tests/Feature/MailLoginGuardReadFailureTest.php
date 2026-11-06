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

    /** Fails the n-th read of a mailboxes-pool key (0 = never). */
    public static int $failPoolRead = 0;

    public static int $poolReads = 0;

    public function get($key)
    {
        if (self::$failPoolRead > 0 && str_ends_with($key, ':' . MailLoginGuard::POOL_MAILBOXES) && ++self::$poolReads === self::$failPoolRead) {
            self::$failPoolRead = 0;
            throw new \RuntimeException('transient read error');
        }
        if (self::$failNext > 0) {
            self::$failNext--;
            throw new \RuntimeException('transient read error');
        }

        return parent::get($key);
    }

    /** Fails the next write of a per-account key (written after the pool key). */
    public static bool $failAccountWrite = false;

    public function put($key, $value, $seconds)
    {
        if (self::$failAccountWrite && ! str_ends_with($key, ':' . MailLoginGuard::POOL_MAILBOXES)) {
            self::$failAccountWrite = false;
            throw new \RuntimeException('transient write error');
        }

        return parent::put($key, $value, $seconds);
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
    use \Tests\Concerns\PinsStrictMailLoginLimits;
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
        $this->travel(MailLoginGuard::windowSeconds() - 5 + 1)->seconds();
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

    /**
     * Review round 8 (MED): a read that failed inside reserve(), after both
     * checks read fine, dropped the slot while reserve() still handed out an
     * id; the refusal that followed was never counted (4 in the server's hour).
     * Every read position is tried: a login that goes ahead is always counted.
     */
    public function test_a_read_error_inside_reserve_never_lets_an_uncounted_login_through(): void
    {
        Cache::extend('mail-guard-flaky', fn ($app) => Cache::repository(new FlakyMailGuardStore(false)));
        config(['cache.stores.mail_guard' => ['driver' => 'mail-guard-flaky']]);

        $refusedB = 0;
        for ($n = 1; $n <= 12; $n++) {
            app('cache')->forgetDriver(['mail_guard']);
            $this->travel(2)->hours();
            FlakyMailGuardStore::$poolReads = 0;
            FlakyMailGuardStore::$failPoolRead = $n;

            $server = [];
            Sleep::fake();
            $b = MailLoginGuard::reserve(self::HOST, 'imap', 'b@example.invalid');
            FlakyMailGuardStore::$failPoolRead = 0;
            if ($b !== null) {
                MailLoginGuard::refused(self::HOST, $b, 'imap', username: 'b@example.invalid');
                $server[] = now()->getTimestamp();
                $refusedB++;
            }

            $this->travel(10)->seconds();
            foreach ([['imap', 'c@example.invalid'], ['imap', 'd@example.invalid'], ['smtp:default', 'noreply@example.invalid']] as [$path, $user]) {
                Sleep::fake();
                $id = MailLoginGuard::reserve(self::HOST, $path, $user);
                if ($id !== null) {
                    MailLoginGuard::refused(self::HOST, $id, $path, username: $user);
                    $server[] = now()->getTimestamp();
                }
            }
            $this->assertLessThanOrEqual(3, count($server), "read #{$n} of the mailboxes key failing: refusals the server saw in the hour");
        }
        $this->assertGreaterThan(0, $refusedB, 'anchor: with the error past reserve(), B does log in');
    }

    /** Review round 8: a write that fails refuses the login and takes back the keys already written. */
    public function test_a_write_error_inside_reserve_refuses_and_leaves_no_half_slot(): void
    {
        Cache::extend('mail-guard-flaky', fn ($app) => Cache::repository(new FlakyMailGuardStore(false)));
        config(['cache.stores.mail_guard' => ['driver' => 'mail-guard-flaky']]);
        app('cache')->forgetDriver(['mail_guard']);

        FlakyMailGuardStore::$failAccountWrite = true;
        Sleep::fake();
        $this->assertNull(MailLoginGuard::reserve(self::HOST, 'imap', 'b@example.invalid'), 'no slot stored, no login');
        $this->assertFalse(FlakyMailGuardStore::$failAccountWrite, 'anchor: the write did fail');
        $this->assertSame([], MailLoginGuard::failuresWithin(self::HOST, null, MailLoginGuard::POOL_MAILBOXES), 'the pool key was taken back');

        Sleep::fake();
        $this->assertNotNull(MailLoginGuard::reserve(self::HOST, 'imap', 'b@example.invalid'), 'the next try goes ahead');
    }
}
