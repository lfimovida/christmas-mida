<?php

namespace Tests\Feature;

use App\Models\UserMailbox;
use App\Services\ProcessEmail\GuardedMailboxConnector;
use App\Services\ProcessEmail\MailboxConnector;
use App\Services\ProcessEmail\SmtpMailerFactory;
use App\Support\MailLoginGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Support\FakeSmtpMailerFactory;
use Tests\TestCase;

/**
 * 02/11 — MailLoginGuard's caps are config (config/mail_login_guard.php,
 * MAIL_LOGIN_* env through EnvDefault). Defaults 2 per account, 1 platform,
 * 3 mailboxes, a 3600 s window: one typo no longer locks a manager out, one
 * manager's refusals leave the others a slot, and the host total (always the
 * sum of the pools) stays at 4 an hour, below the mail host's ban at the 5th
 * failed login, whitelist or not.
 * Everything here reads the config, never a literal cap; the strict 1/1/2
 * profile is walked through by the older scenario tests
 * (Tests\Concerns\PinsStrictMailLoginLimits).
 */
class MailLoginGuardLimitsTest extends TestCase
{
    use MakesProcessEmailFixtures;
    use RefreshDatabase;

    private const HOST = 'mail.example.invalid';

    private const ENV = [
        'max_failures_per_account' => 'MAIL_LOGIN_MAX_FAILURES_PER_ACCOUNT',
        'max_failures_platform' => 'MAIL_LOGIN_MAX_FAILURES_PLATFORM',
        'max_failures_mailboxes' => 'MAIL_LOGIN_MAX_FAILURES_MAILBOXES',
        'window_seconds' => 'MAIL_LOGIN_WINDOW_SECONDS',
    ];

    /** @var array<string, array{process: string|false, env: ?string, env_set: bool, server: ?string, server_set: bool}> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['process_email.imap.host' => self::HOST, 'process_email.smtp.host' => self::HOST]);
        Cache::flush();
        $this->app->instance(MailboxConnector::class, new GuardedMailboxConnector($this->imap));
        $this->app->instance(SmtpMailerFactory::class, new FakeSmtpMailerFactory());
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $saved) {
            $saved['process'] === false ? putenv($key) : putenv($key . '=' . $saved['process']);
            if ($saved['env_set']) {
                $_ENV[$key] = $saved['env'];
            } else {
                unset($_ENV[$key]);
            }
            if ($saved['server_set']) {
                $_SERVER[$key] = $saved['server'];
            } else {
                unset($_SERVER[$key]);
            }
        }
        $this->savedEnv = [];
        parent::tearDown();
    }

    /** Every reader of the environment (getenv, $_ENV, $_SERVER), restored in tearDown. */
    private function setEnv(string $key, ?string $value): void
    {
        $this->savedEnv[$key] ??= [
            'process' => getenv($key),
            'env' => $_ENV[$key] ?? null,
            'env_set' => array_key_exists($key, $_ENV),
            'server' => $_SERVER[$key] ?? null,
            'server_set' => array_key_exists($key, $_SERVER),
        ];
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        } else {
            putenv($key . '=' . $value);
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
    }

    /** Loads config/mail_login_guard.php from the current environment, as a boot would. */
    private function loadConfig(): array
    {
        $config = require config_path('mail_login_guard.php');
        config(['mail_login_guard' => $config]);

        return $config;
    }

    public function test_the_defaults_stay_below_the_ban_and_the_host_is_the_sum(): void
    {
        foreach (self::ENV as $key) {
            $this->setEnv($key, null);
        }
        $this->assertSame(['max_failures_per_account' => 2, 'max_failures_platform' => 1, 'max_failures_mailboxes' => 3, 'window_seconds' => 3600], $this->loadConfig());

        // Coolify passes an unset variable as "": EnvDefault keeps the default.
        foreach (self::ENV as $key) {
            $this->setEnv($key, '');
        }
        $config = $this->loadConfig();
        $this->assertSame(2, $config['max_failures_per_account']);
        $this->assertSame(3600, $config['window_seconds']);

        $this->assertSame(config('mail_login_guard.max_failures_per_account'), MailLoginGuard::maxPerAccount());
        $this->assertSame(config('mail_login_guard.max_failures_platform'), MailLoginGuard::maxPerPool(MailLoginGuard::POOL_PLATFORM));
        $this->assertSame(config('mail_login_guard.max_failures_mailboxes'), MailLoginGuard::maxPerPool(MailLoginGuard::POOL_MAILBOXES));
        $this->assertSame(config('mail_login_guard.window_seconds'), MailLoginGuard::windowSeconds());
        $this->assertSame(4, MailLoginGuard::maxPerHost());
        // The 08/10 ban came at the 5th failed login in an hour.
        $this->assertLessThan(5, MailLoginGuard::maxPerHost(), 'below the ban even without a whitelist');
        $this->assertGreaterThan(MailLoginGuard::maxPerAccount(), MailLoginGuard::maxPerPool(MailLoginGuard::POOL_MAILBOXES), 'one manager never fills the managers\' pool');
        $this->assertArrayNotHasKey('max_failures_per_host', $config, 'the host total is derived, never configured');
    }

    public static function overrides(): array
    {
        return [
            'per account' => ['max_failures_per_account', '5', 5],
            'platform' => ['max_failures_platform', '3', 3],
            'mailboxes' => ['max_failures_mailboxes', '10', 10],
            'window' => ['window_seconds', '900', 900],
            'a cap of 0 is 1, never "block everything"' => ['max_failures_mailboxes', '0', 1],
            'per account is at most 20' => ['max_failures_per_account', '1000', MailLoginGuard::CEILING_PER_ACCOUNT],
            'the platform pool is at most 50' => ['max_failures_platform', '1000', MailLoginGuard::CEILING_PER_POOL],
            'the mailboxes pool is at most 50' => ['max_failures_mailboxes', '99999', MailLoginGuard::CEILING_PER_POOL],
            'the window is at most a day' => ['window_seconds', '31536000', MailLoginGuard::CEILING_WINDOW_SECONDS],
            'a window below the in-flight time is raised' => ['window_seconds', '30', 300],
        ];
    }

    #[DataProvider('overrides')]
    public function test_an_env_override_changes_that_limit_only(string $entry, string $value, int $expected): void
    {
        foreach (self::ENV as $key) {
            $this->setEnv($key, null);
        }
        $defaults = $this->loadConfig();
        $this->setEnv(self::ENV[$entry], $value);
        $config = $this->loadConfig();

        $this->assertSame($expected, $config[$entry]);
        foreach (array_diff_key($config, [$entry => true]) as $other => $was) {
            $this->assertSame($defaults[$other], $was, $other . ' untouched');
        }
        $read = [
            'max_failures_per_account' => MailLoginGuard::maxPerAccount(),
            'max_failures_platform' => MailLoginGuard::maxPerPool(MailLoginGuard::POOL_PLATFORM),
            'max_failures_mailboxes' => MailLoginGuard::maxPerPool(MailLoginGuard::POOL_MAILBOXES),
            'window_seconds' => MailLoginGuard::windowSeconds(),
        ];
        $this->assertSame($config, $read, 'the guard reads what the env set');
        $this->assertSame($config['max_failures_platform'] + $config['max_failures_mailboxes'], MailLoginGuard::maxPerHost());
    }

    public static function pools(): array
    {
        return [[3, 10], [1, 2], [4, 7]];
    }

    /** The host closes exactly at platform + mailboxes refusals, whatever the two are. */
    #[DataProvider('pools')]
    public function test_the_host_total_is_the_sum_of_the_pools(int $platform, int $mailboxes): void
    {
        config(['mail_login_guard.max_failures_platform' => $platform, 'mail_login_guard.max_failures_mailboxes' => $mailboxes]);
        $this->assertSame($platform + $mailboxes, MailLoginGuard::maxPerHost());

        for ($i = 0; $i < MailLoginGuard::maxPerPool(MailLoginGuard::POOL_PLATFORM); $i++) {
            $this->assertTrue(MailLoginGuard::allows(self::HOST, null, MailLoginGuard::POOL_PLATFORM));
            MailLoginGuard::recordFailure(self::HOST, 'smtp:default');
        }
        $this->assertFalse(MailLoginGuard::allows(self::HOST, null, MailLoginGuard::POOL_PLATFORM), 'the platform pool is full');
        for ($i = 0; $i < MailLoginGuard::maxPerPool(MailLoginGuard::POOL_MAILBOXES) - 1; $i++) {
            MailLoginGuard::recordFailure(self::HOST, 'imap');
        }
        $this->assertTrue(MailLoginGuard::allows(self::HOST), 'one below the sum');
        $this->assertTrue(MailLoginGuard::allows(self::HOST, null, MailLoginGuard::POOL_MAILBOXES));
        $this->assertSame(MailLoginGuard::maxPerHost(), MailLoginGuard::recordFailure(self::HOST, 'imap'));
        $this->assertFalse(MailLoginGuard::allows(self::HOST), 'closed at the sum');
        $this->assertFalse(MailLoginGuard::allows(self::HOST, null, MailLoginGuard::POOL_MAILBOXES));

        $this->travel(MailLoginGuard::windowSeconds() + 1)->seconds();
        $this->assertTrue(MailLoginGuard::allows(self::HOST));
    }

    public function test_an_account_takes_max_per_account_refusals_and_the_window_comes_from_config(): void
    {
        config(['mail_login_guard.window_seconds' => 900]);
        $account = 'gestora@example.invalid';
        for ($i = 1; $i < MailLoginGuard::maxPerAccount(); $i++) {
            MailLoginGuard::recordFailure(self::HOST, 'imap', [], $account);
            $this->assertTrue(MailLoginGuard::allows(self::HOST, $account, MailLoginGuard::POOL_MAILBOXES), "after {$i} refusal(s) she may still try");
        }
        MailLoginGuard::recordFailure(self::HOST, 'imap', [], $account);
        $this->assertFalse(MailLoginGuard::allows(self::HOST, $account, MailLoginGuard::POOL_MAILBOXES));
        $this->assertSame(MailLoginGuard::maxPerAccount(), MailLoginGuard::refusalsWithin(self::HOST, $account));
        $this->assertTrue(MailLoginGuard::allows(self::HOST, 'outra@example.invalid', MailLoginGuard::POOL_MAILBOXES), 'another manager is not hers');

        $this->travel(MailLoginGuard::windowSeconds() - 5)->seconds();
        $this->assertFalse(MailLoginGuard::allows(self::HOST, $account, MailLoginGuard::POOL_MAILBOXES));
        $this->travel(10)->seconds();
        $this->assertTrue(MailLoginGuard::allows(self::HOST, $account, MailLoginGuard::POOL_MAILBOXES), 'the configured 900 s, not an hour');
    }

    /** The bug of 02/11: one typo locked her out for an hour; now her next try reaches the server. */
    public function test_after_one_wrong_password_her_right_password_reaches_the_server(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->imap->account($gc->email, 'certa');
        $this->app->make(SmtpMailerFactory::class)->passwords = [$gc->email => 'certa'];
        $this->assertGreaterThan(1, MailLoginGuard::maxPerAccount(), 'the default is not the strict profile');

        $this->actingAs($gc)->post(route('process-email.connect'), ['password' => 'errada'])
            ->assertSessionHasErrors(['password' => 'O servidor de email recusou a palavra-passe de gc.teste@lfimovida.pt.']);
        $this->actingAs($gc)->post(route('process-email.connect'), ['password' => 'certa'])->assertSessionHasNoErrors();
        $this->assertSame(2, $this->imap->opens);
        $this->assertSame(UserMailbox::STATUS_ACTIVE, UserMailbox::where('user_id', $gc->id)->sole()->status);
    }

    private const REFUSED = 'As últimas tentativas foram recusadas pelo servidor de email. Por segurança, a próxima tentativa só é possível às ';

    /** Her own refusals filled her account's cap: the form says the SERVER refused them first, then when. */
    public function test_when_her_refusals_fill_the_cap_the_form_says_the_server_refused_first(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-02 10:00:00', 'Europe/Lisbon'));
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->imap->account($gc->email, 'certa');

        for ($i = 0; $i < MailLoginGuard::maxPerAccount(); $i++) {
            $this->actingAs($gc)->post(route('process-email.connect'), ['password' => 'errada'])
                ->assertSessionHasErrors(['password' => 'O servidor de email recusou a palavra-passe de gc.teste@lfimovida.pt.']);
        }
        $this->assertSame(MailLoginGuard::maxPerAccount(), $this->imap->opens);

        $until = now()->addSeconds(MailLoginGuard::windowSeconds())->timezone('Europe/Lisbon');
        $this->assertTrue($until->isSameDay(now()->timezone('Europe/Lisbon')), 'fixture: the next attempt is today');
        $this->travel(61)->seconds(); // past the route's own limit (throttle:process-email-connect, 5 a minute)
        $this->actingAs($gc)->post(route('process-email.connect'), ['password' => 'certa'])
            ->assertSessionHasErrors(['password' => self::REFUSED . $until->format('H:i') . '.']);
        $this->assertSame(MailLoginGuard::maxPerAccount(), $this->imap->opens, 'not tried');
    }

    /** Review of #847, LOW-3: a next attempt on another day carries the date. */
    public function test_a_next_attempt_on_another_day_shows_the_date(): void
    {
        config(['mail_login_guard.window_seconds' => MailLoginGuard::CEILING_WINDOW_SECONDS]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-02 22:30:00', 'Europe/Lisbon'));
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->imap->account($gc->email, 'certa');
        for ($i = 0; $i < MailLoginGuard::maxPerAccount(); $i++) {
            $this->actingAs($gc)->post(route('process-email.connect'), ['password' => 'errada']);
        }
        $until = now()->addSeconds(MailLoginGuard::windowSeconds())->timezone('Europe/Lisbon');

        $this->travel(61)->seconds();
        $this->actingAs($gc)->post(route('process-email.connect'), ['password' => 'certa'])
            ->assertSessionHasErrors(['password' => self::REFUSED . $until->format('d/m H:i') . '.']);
        $this->assertSame('03/11 22:30', $until->format('d/m H:i'));
    }

    /** Nothing of hers was refused (the other managers filled the pool): no claim that the server refused HER. */
    public function test_a_pool_filled_by_others_is_not_reported_as_her_refusal(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        for ($i = 0; $i < MailLoginGuard::maxPerPool(MailLoginGuard::POOL_MAILBOXES); $i++) {
            MailLoginGuard::recordFailure(self::HOST, 'imap', [], "outra{$i}@example.invalid");
        }

        $this->actingAs($gc)->post(route('process-email.connect'), ['password' => 'certa'])->assertSessionHasErrors('password');
        $message = (string) session('errors')->first('password');
        $this->assertStringStartsWith('A palavra-passe não foi testada: ' . MailLoginGuard::REASON, $message);
        $this->assertStringNotContainsString('recusad', $message);
        $this->assertSame(0, $this->imap->opens);
    }

    /** Review of #847, MED-1: one typo, then the others fill the pool: her right password was never sent. */
    public function test_one_typo_then_a_pool_filled_by_others_keeps_the_old_text(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->imap->account($gc->email, 'certa');
        $this->actingAs($gc)->post(route('process-email.connect'), ['password' => 'errada'])
            ->assertSessionHasErrors(['password' => 'O servidor de email recusou a palavra-passe de gc.teste@lfimovida.pt.']);
        for ($i = 1; $i < MailLoginGuard::maxPerPool(MailLoginGuard::POOL_MAILBOXES); $i++) {
            MailLoginGuard::recordFailure(self::HOST, 'imap', [], "outra{$i}@example.invalid");
        }
        $this->assertLessThan(MailLoginGuard::maxPerAccount(), 1, 'fixture: one typo does not fill her own cap');

        $this->actingAs($gc)->post(route('process-email.connect'), ['password' => 'certa'])->assertSessionHasErrors('password');
        $message = (string) session('errors')->first('password');
        $this->assertStringStartsWith('A palavra-passe não foi testada: ' . MailLoginGuard::REASON, $message);
        $this->assertStringNotContainsString('recusad', $message);
        $this->assertSame(1, $this->imap->opens, 'the right password was not sent');
    }

    /**
     * Review of #847, MED-1: IMAP accepts the password, the SMTP check is
     * throttled. Even with her account full on the SMTP host (its own host
     * here), the password she just typed was accepted: not the refusal text.
     */
    public function test_imap_accepted_and_smtp_throttled_is_not_the_refusal_text(): void
    {
        $smtpHost = 'smtp.example.invalid';
        config(['process_email.smtp.host' => $smtpHost]);
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->imap->account($gc->email, 'certa');
        MailLoginGuard::withNewCredentials($gc->email, function () use ($smtpHost, $gc): void {
            for ($i = 0; $i < MailLoginGuard::maxPerAccount(); $i++) {
                MailLoginGuard::recordFailure($smtpHost, 'smtp:mailbox', [], $gc->email);
            }
        });
        $this->app->instance(SmtpMailerFactory::class, new class extends FakeSmtpMailerFactory {
            public function verify(string $email, string $password): void
            {
                throw new \App\Services\ProcessEmail\MailboxException(\App\Services\ProcessEmail\MailboxException::THROTTLED, 'SMTP: ' . MailLoginGuard::REASON);
            }
        });

        $this->actingAs($gc)->post(route('process-email.connect'), ['password' => 'certa'])->assertSessionHasErrors('password');
        $message = (string) session('errors')->first('password');
        $this->assertSame(1, $this->imap->opens, 'IMAP accepted it');
        $this->assertSame('A palavra-passe não foi testada: ' . MailLoginGuard::REASON, $message);
    }

    /** Review of #847, LOW-2: the accessors clamp a runtime config too, not only the env. */
    public function test_the_guard_clamps_a_config_above_the_ceilings(): void
    {
        config([
            'mail_login_guard.max_failures_per_account' => 10_000,
            'mail_login_guard.max_failures_platform' => 10_000,
            'mail_login_guard.max_failures_mailboxes' => 10_000,
            'mail_login_guard.window_seconds' => 10_000_000,
        ]);
        $this->assertSame(20, MailLoginGuard::maxPerAccount());
        $this->assertSame(50, MailLoginGuard::maxPerPool(MailLoginGuard::POOL_PLATFORM));
        $this->assertSame(50, MailLoginGuard::maxPerPool(MailLoginGuard::POOL_MAILBOXES));
        $this->assertSame(100, MailLoginGuard::maxPerHost());
        $this->assertSame(86400, MailLoginGuard::windowSeconds());
    }

    /** Review of #847: an unreadable guard store blocks, but is not «the server refused her». */
    public function test_an_unreadable_store_is_not_reported_as_her_refusal(): void
    {
        require_once __DIR__ . '/MailLoginGuardReadFailureTest.php';
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->imap->account($gc->email, 'certa');
        Cache::extend('mail-guard-flaky', fn ($app) => Cache::repository(new FlakyMailGuardStore(false)));
        config(['cache.stores.mail_guard' => ['driver' => 'mail-guard-flaky']]);
        app('cache')->forgetDriver(['mail_guard']);

        FlakyMailGuardStore::$failNext = 1000;
        try {
            $response = $this->actingAs($gc)->post(route('process-email.connect'), ['password' => 'certa']);
        } finally {
            FlakyMailGuardStore::$failNext = 0;
        }

        $response->assertSessionHasErrors('password');
        $message = session('errors')->first('password');
        $this->assertStringStartsWith('A palavra-passe não foi testada', $message);
        $this->assertStringNotContainsString('recusadas pelo servidor', $message);
        $this->assertSame(0, $this->imap->opens, 'nothing reached the server');
    }
}
