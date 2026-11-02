<?php

namespace Tests\Feature;

use App\Support\MailCircuitBreaker;
use App\Support\MailGuardStore;
use App\Support\MailLoginGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * LF-100521 (review round 3, NEW-1) — docker/entrypoint.sh runs `php artisan
 * cache:clear` at every container start. The guard's counts, its credential
 * versions and the mail breaker live in a store and tables of their own
 * (MailGuardStore), on the real database here, so a restart between refusals
 * does not reset them: a redeploy during a mail incident cannot reach the 5
 * refusals of the ban.
 */
class MailGuardStoreTest extends TestCase
{
    use \Tests\Concerns\PinsStrictMailLoginLimits;
    use RefreshDatabase;

    private const HOST = 'mail.example.invalid';

    protected function setUp(): void
    {
        parent::setUp();
        // As in production: the default cache and the guard's store as config/cache.php
        // defines them (tests/TestCase.php swaps the guard's store for an array one).
        $stores = (require base_path('config/cache.php'))['stores'];
        config([
            'cache.default' => 'database',
            'cache.stores.database' => $stores['database'],
            'cache.stores.mail_guard' => $stores['mail_guard'],
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => self::HOST,
            'mail.mailers.smtp.username' => 'noreply@example.invalid',
        ]);
        app('cache')->forgetDriver(['database', 'mail_guard']);
        // The store commits on its own connection, outside RefreshDatabase's transaction.
        self::clearGuardTables();
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 1) {
            DB::rollBack();
        }
        self::clearGuardTables();
        DB::purge('probe_other');
        parent::tearDown();
    }

    private static function guardDb(): \Illuminate\Database\Connection
    {
        MailGuardStore::cache(); // defines the store's connection

        return DB::connection(config('cache.stores.mail_guard.connection'));
    }

    private static function clearGuardTables(): void
    {
        self::guardDb()->table('mail_guard_state')->delete();
        self::guardDb()->table('mail_guard_locks')->delete();
    }

    /** Another process (an Apache worker) on a connection of its own, that waits for a row lock 2 s at most. */
    private static function otherProcess(): \Illuminate\Database\Connection
    {
        config(['database.connections.probe_other' => config('database.connections.' . config('database.default'))]);
        $other = DB::connection('probe_other');
        $other->statement('SET SESSION innodb_lock_wait_timeout = 2');

        return $other;
    }

    /**
     * Validation of #616: a mail login inside a request's open transaction
     * (a notification sent inside DB::beginTransaction) held the guard's rows
     * until that commit: every other process's mail login waited on InnoDB.
     */
    public function test_a_login_inside_an_app_transaction_never_holds_the_guard_for_other_processes(): void
    {
        DB::beginTransaction();
        $slot = MailLoginGuard::reserve(self::HOST, 'smtp:default', 'noreply@example.invalid');
        $this->assertNotNull($slot);
        MailLoginGuard::released(self::HOST, $slot, 'smtp:default', 'noreply@example.invalid');

        // While the request's transaction is still open, another process takes the guard's lock.
        $other = self::otherProcess();
        $lock = config('cache.prefix') . MailLoginGuard::KEY_PREFIX . self::HOST . ':lock';
        $other->table('mail_guard_locks')->insert(['key' => $lock, 'owner' => 'other', 'expiration' => time() + 60]);
        $other->table('mail_guard_locks')->where('owner', 'other')->delete();
        DB::rollBack();

        $this->assertSame(0, self::guardDb()->table('mail_guard_locks')->count());
    }

    /** Validation of #616: the rollback of the request's transaction took a counted refusal with it. */
    public function test_a_refusal_survives_the_rollback_of_the_app_transaction(): void
    {
        DB::beginTransaction();
        $slot = MailLoginGuard::reserve(self::HOST, 'smtp:default', 'noreply@example.invalid');
        $this->assertNotNull($slot);
        MailLoginGuard::refused(self::HOST, $slot, 'smtp:default', username: 'noreply@example.invalid');
        DB::rollBack(); // e.g. PolicyController: a later exception rolls the request back

        $this->assertCount(1, MailLoginGuard::failuresWithin(self::HOST, null, MailLoginGuard::POOL_PLATFORM));
        $this->assertNull(MailLoginGuard::reserve(self::HOST, 'smtp:default', 'noreply@example.invalid'), 'the platform stays capped for the hour');
    }

    public function test_cache_clear_between_refusals_does_not_reset_the_counts(): void
    {
        // The platform: refused once, then the container restarts.
        $slot = MailLoginGuard::reserve(self::HOST, 'smtp:default', 'noreply@example.invalid');
        $this->assertNotNull($slot);
        MailLoginGuard::refused(self::HOST, $slot, 'smtp:default', username: 'noreply@example.invalid');
        MailCircuitBreaker::tripAuth(new TransportException('535 5.7.8 Authentication failed', 535));
        $this->artisan('cache:clear')->assertSuccessful();

        $this->assertNull(MailLoginGuard::reserve(self::HOST, 'smtp:default', 'noreply@example.invalid'), 'the platform\'s refusal survives the restart');
        $this->assertTrue(MailCircuitBreaker::shouldPostpone());
        $this->assertSame(MailCircuitBreaker::CAUSE_AUTH, MailCircuitBreaker::cause(), 'the breaker survives it too');

        // The managers: a refusal, a restart, a refusal, a restart: the pool (2) is full.
        foreach (['a@example.invalid', 'b@example.invalid'] as $address) {
            $slot = MailLoginGuard::reserve(self::HOST, 'imap', $address);
            $this->assertNotNull($slot);
            MailLoginGuard::refused(self::HOST, $slot, 'imap', username: $address);
            $this->artisan('cache:clear')->assertSuccessful();
        }
        $this->assertNull(MailLoginGuard::reserve(self::HOST, 'imap', 'c@example.invalid'), '3 refusals in the hour, restarts or not');
        $this->assertCount(3, MailLoginGuard::failuresWithin(self::HOST));
        $this->assertSame(0, DB::table('cache')->count(), 'cache:clear did run on the default store');
        $this->assertGreaterThan(0, self::guardDb()->table('mail_guard_state')->count());
        $this->assertSame('mail_guard_state', config('cache.stores.mail_guard.table'), 'the real config, not a copy');
    }

    public function test_a_credential_version_survives_cache_clear_and_old_rows_are_pruned(): void
    {
        MailLoginGuard::credentialsChanged('gestora@example.invalid');
        MailLoginGuard::recordFailure(self::HOST, 'imap', [], 'gestora@example.invalid');
        $this->artisan('cache:clear')->assertSuccessful();
        $this->assertFalse(MailLoginGuard::allows(self::HOST, 'gestora@example.invalid', 'mailboxes'), 'same version, still capped');

        // No addresses in the table: hashes only.
        foreach (self::guardDb()->table('mail_guard_state')->get() as $row) {
            $this->assertStringNotContainsString('gestora', $row->key . $row->value);
        }

        $this->travel(2)->hours();
        $this->artisan('mail-guard:prune')->assertSuccessful();
        $this->assertSame(1, self::guardDb()->table('mail_guard_state')->count(), 'only the credential version (400 days) is left');
        $this->travel(401)->days();
        $this->artisan('mail-guard:prune')->assertSuccessful();
        $this->assertSame(0, self::guardDb()->table('mail_guard_state')->count());
    }

    /** Review round 6: a store that cannot be read stops the logins (fail closed). */
    public function test_an_unreadable_store_counts_as_full(): void
    {
        $this->assertTrue(MailLoginGuard::allows(self::HOST, 'a@example.invalid', MailLoginGuard::POOL_MAILBOXES), 'anchor: a working store allows');

        config(['cache.stores.mail_guard.table' => 'mail_guard_state_missing']);
        app('cache')->forgetDriver(['mail_guard']);

        $this->assertFalse(MailLoginGuard::allows(self::HOST, 'a@example.invalid', MailLoginGuard::POOL_MAILBOXES));
        $this->assertFalse(MailLoginGuard::allows(self::HOST, 'noreply@example.invalid', MailLoginGuard::POOL_PLATFORM));
        $this->assertNull(MailLoginGuard::reserve(self::HOST, 'imap', 'a@example.invalid'));
    }
}
