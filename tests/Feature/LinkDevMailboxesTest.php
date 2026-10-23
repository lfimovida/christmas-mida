<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-1469 (decisão 8) — process-email:dev-autolink: só em DEV, liga a caixa de
 * testes (MAIL_USERNAME/MAIL_PASSWORD) a todos os CEO, CreditManager e
 * CreditTeamManager, cifrada como no #450, sem repetir, e RECUSA em produção.
 */
class LinkDevMailboxesTest extends TestCase
{
    use MakesProcessEmailFixtures;
    use RefreshDatabase;

    private const ADDRESS = 'testes.site@lfimovida.pt';
    private const PASSWORD = 'Pass-de-teste-1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config([
            'process_email.dev_autolink'   => true,
            'mail.mailers.smtp.username'   => self::ADDRESS,
            'mail.mailers.smtp.password'   => self::PASSWORD,
            'app.url'                      => 'https://lf.outsmartis.dev',
        ]);
        $this->app['env'] = 'local';
    }

    /** @return array<string, User> */
    private function team(): array
    {
        return [
            'ceo'        => $this->staff('CEO', 'ceo@lfimovida.pt'),
            'manager'    => $this->staff('CreditManager', 'cm@lfimovida.pt'),
            'gc'         => $this->staff('CreditTeamManager', 'gc@lfimovida.pt'),
            'consultant' => $this->staff('Consultant', 'consultor@lfimovida.pt'),
        ];
    }

    public function test_links_every_user_who_can_have_a_mailbox_encrypted_at_rest(): void
    {
        $team = $this->team();

        $this->artisan('process-email:dev-autolink')->assertSuccessful();

        $linked = UserMailbox::orderBy('user_id')->pluck('user_id')->all();
        $this->assertSame([$team['ceo']->id, $team['manager']->id, $team['gc']->id], $linked);
        foreach (UserMailbox::all() as $mailbox) {
            $this->assertSame(self::ADDRESS, $mailbox->email);
            $this->assertSame(UserMailbox::STATUS_ACTIVE, $mailbox->status);
            $this->assertSame(self::PASSWORD, $mailbox->password);
            // Cifrada na base de dados, como as ligadas à mão (#450).
            $raw = DB::table('user_mailboxes')->where('id', $mailbox->id)->value('password');
            $this->assertStringNotContainsString(self::PASSWORD, $raw);
            $this->assertSame(self::PASSWORD, Crypt::decryptString($raw));
        }
        $this->assertFalse(UserMailbox::where('user_id', $team['consultant']->id)->exists());
    }

    /**
     * LF-100519 — the server refused this password: the hourly run (and the
     * container start) must not put the rows back to `active` with the counter
     * at zero, nor link the same account to anyone else. A NEW password does.
     */
    public function test_does_not_revive_a_refused_mailbox_with_the_same_password(): void
    {
        $team = $this->team();
        $this->artisan('process-email:dev-autolink')->assertSuccessful();
        UserMailbox::query()->update(['status' => UserMailbox::STATUS_AUTH_FAILED, 'consecutive_failures' => 2, 'last_error_code' => 'auth', 'last_error_at' => now(), 'next_poll_at' => null]);
        // Someone new to the role, without a row yet.
        $newcomer = $this->staff('CreditTeamManager', 'nova@lfimovida.pt');
        $before = DB::table('user_mailboxes')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->artisan('process-email:dev-autolink')
            ->expectsOutputToContain('recusou esta palavra-passe')
            ->assertSuccessful();

        $this->assertSame($before, DB::table('user_mailboxes')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'nothing touched');
        $this->assertFalse(UserMailbox::where('user_id', $newcomer->id)->exists(), 'the same refused account is not linked to anyone else either');

        config(['mail.mailers.smtp.password' => 'Pass-nova-2']);
        $this->artisan('process-email:dev-autolink')->assertSuccessful();

        $this->assertSame(4, UserMailbox::count());
        foreach (UserMailbox::all() as $mailbox) {
            $this->assertSame(UserMailbox::STATUS_ACTIVE, $mailbox->status);
            $this->assertSame('Pass-nova-2', $mailbox->password);
            $this->assertSame(0, $mailbox->consecutive_failures);
        }
        $this->assertTrue(UserMailbox::where('user_id', $newcomer->id)->exists());
    }

    public function test_is_idempotent_and_leaves_someone_elses_mailbox_alone(): void
    {
        $team = $this->team();
        $other = UserMailbox::create(['user_id' => $team['gc']->id, 'email' => 'outra@lfimovida.pt', 'password' => 'x', 'status' => UserMailbox::STATUS_ACTIVE]);

        $this->artisan('process-email:dev-autolink')->expectsOutputToContain('2 ligadas, 0 já estavam, 1 com outra caixa')->assertSuccessful();
        // A palavra-passe cifrada leva um IV aleatório: reescrevê-la muda o texto
        // cifrado, por isso compará-lo prova que a segunda corrida não escreveu.
        $before = DB::table('user_mailboxes')->orderBy('id')->pluck('password', 'id')->all();
        $this->travel(10)->minutes();

        $this->artisan('process-email:dev-autolink')->expectsOutputToContain('0 ligadas, 2 já estavam, 1 com outra caixa')->assertSuccessful();
        $this->assertSame(3, UserMailbox::count());
        $this->assertSame('outra@lfimovida.pt', $other->fresh()->email);
        $this->assertSame($before, DB::table('user_mailboxes')->orderBy('id')->pluck('password', 'id')->all(), 'a segunda corrida não reescreve nada');
    }

    public static function productionServers(): array
    {
        return [
            'APP_ENV=production'          => ['production', 'https://lf.outsmartis.dev'],
            'APP_URL lfimovida.pt'        => ['local', 'https://lfimovida.pt'],
            'APP_URL www.lfimovida.pt'    => ['staging', 'https://www.lfimovida.pt/'],
        ];
    }

    #[DataProvider('productionServers')]
    public function test_refuses_on_production_and_links_nobody(string $env, string $url): void
    {
        $this->team();
        $this->app['env'] = $env;
        config(['app.url' => $url]);

        $this->artisan('process-email:dev-autolink')->expectsOutputToContain('Recusado')->assertFailed();
        $this->assertSame(0, UserMailbox::count());
    }

    public function test_does_nothing_with_the_switch_off(): void
    {
        $this->team();
        config(['process_email.dev_autolink' => false]);

        $this->artisan('process-email:dev-autolink')->assertSuccessful();
        $this->assertSame(0, UserMailbox::count());
    }

    public function test_refuses_without_usable_mail_credentials(): void
    {
        $this->team();
        config(['mail.mailers.smtp.password' => '']);

        $this->artisan('process-email:dev-autolink')->assertFailed();
        $this->assertSame(0, UserMailbox::count());
    }
}
