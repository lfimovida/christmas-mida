<?php

namespace Tests\Feature;

use App\Models\UserMailbox;
use App\Notifications\MailboxConnectionFailedNotification;
use App\Services\ProcessEmail\MailboxPoller;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-100372 — a rotação da APP_KEY (#306) e as palavras-passe das caixas:
 * o comando que as volta a cifrar, e o que a gestora vê quando uma não se
 * deixa ler (nunca uma falha silenciosa).
 */
class ProcessEmailCredentialRotationTest extends TestCase
{
    use MakesProcessEmailFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
    }

    private function keyFor(Encrypter $e): string
    {
        return 'base64:' . base64_encode($e->getKey());
    }

    private function mailboxWithRaw($user, string $raw, array $extra = []): UserMailbox
    {
        $id = DB::table('user_mailboxes')->insertGetId(array_merge([
            'user_id' => $user->id, 'email' => $user->email, 'password' => $raw,
            'status' => 'active', 'consecutive_failures' => 0, 'connected_at' => now(), 'next_poll_at' => now()->subMinute(),
            'created_at' => now(), 'updated_at' => now(),
        ], $extra));

        return UserMailbox::find($id);
    }

    public function test_the_command_reencrypts_old_passwords_is_idempotent_and_dry_run_writes_nothing(): void
    {
        $old = new Encrypter(Encrypter::generateKey('AES-256-CBC'), 'AES-256-CBC');
        $a = $this->staff('CreditTeamManager', 'gc.a@lfimovida.pt');
        $b = $this->staff('CreditTeamManager', 'gc.b@lfimovida.pt');
        // A da gestora A foi cifrada com a chave ANTIGA, e a leitura já a parou.
        $stale = $this->mailboxWithRaw($a, $old->encryptString('SenhaAntiga1'), ['status' => 'auth_failed', 'last_error_code' => 'credential', 'next_poll_at' => null, 'alerted_at' => now()]);
        // A da B já está com a chave atual (âncora do idempotente).
        $fresh = UserMailbox::create(['user_id' => $b->id, 'email' => $b->email, 'password' => 'SenhaAtual2', 'status' => 'active']);
        $freshRaw = DB::table('user_mailboxes')->where('id', $fresh->id)->value('password');
        $staleRaw = DB::table('user_mailboxes')->where('id', $stale->id)->value('password');

        $this->artisan('email:reencrypt-credentials', ['--old-key' => [$this->keyFor($old)], '--dry-run' => true])
            ->expectsOutputToContain('[simulação] Já com a chave atual: 1; reencriptadas: 1; ilegíveis: 0.')
            ->assertExitCode(0);
        $this->assertSame($staleRaw, DB::table('user_mailboxes')->where('id', $stale->id)->value('password'));

        $this->artisan('email:reencrypt-credentials', ['--old-key' => [$this->keyFor($old)]])
            ->expectsOutputToContain('Já com a chave atual: 1; reencriptadas: 1; ilegíveis: 0.')
            ->doesntExpectOutputToContain('SenhaAntiga1')
            ->assertExitCode(0);

        $stale->refresh();
        $this->assertSame('SenhaAntiga1', $stale->password);
        // Parada por não se ler a palavra-passe: volta a ler.
        $this->assertSame(UserMailbox::STATUS_ACTIVE, $stale->status);
        $this->assertNull($stale->last_error_code);
        $this->assertNull($stale->alerted_at);
        $this->assertNotNull($stale->next_poll_at);
        $this->assertSame($freshRaw, DB::table('user_mailboxes')->where('id', $fresh->id)->value('password'));

        // Segunda passagem: nada a fazer.
        $after = DB::table('user_mailboxes')->where('id', $stale->id)->value('password');
        $this->artisan('email:reencrypt-credentials', ['--old-key' => [$this->keyFor($old)]])
            ->expectsOutputToContain('Já com a chave atual: 2; reencriptadas: 0; ilegíveis: 0.')
            ->assertExitCode(0);
        $this->assertSame($after, DB::table('user_mailboxes')->where('id', $stale->id)->value('password'));
    }

    public function test_the_previous_keys_config_is_the_default_and_an_unreadable_password_fails_the_command(): void
    {
        $old = new Encrypter(Encrypter::generateKey('AES-256-CBC'), 'AES-256-CBC');
        $other = new Encrypter(Encrypter::generateKey('AES-256-CBC'), 'AES-256-CBC');
        config(['app.previous_keys' => [$this->keyFor($old)]]);
        $a = $this->staff('CreditTeamManager', 'gc.a@lfimovida.pt');
        $b = $this->staff('CreditTeamManager', 'gc.b@lfimovida.pt');
        $readable = $this->mailboxWithRaw($a, $old->encryptString('Senha1'));
        $lost = $this->mailboxWithRaw($b, $other->encryptString('Senha2'));

        $this->artisan('email:reencrypt-credentials')
            ->expectsOutputToContain('reencriptadas: 1; ilegíveis: 1.')
            ->expectsOutputToContain('ids ' . $lost->id)
            ->assertExitCode(1);

        $this->assertSame('Senha1', $readable->fresh()->password);
    }

    public function test_a_row_stopped_by_credential_but_readable_now_is_reactivated(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.a@lfimovida.pt');
        // A chave voltou atrás: a palavra-passe lê-se com a atual, mas a leitura tinha parado.
        $mailbox = UserMailbox::create(['user_id' => $gc->id, 'email' => $gc->email, 'password' => 'Senha', 'status' => 'auth_failed', 'last_error_code' => 'credential']);

        $this->artisan('email:reencrypt-credentials', ['--old-key' => []])->assertExitCode(0);

        $this->assertSame(UserMailbox::STATUS_ACTIVE, $mailbox->fresh()->status);
        $this->assertSame('Senha', $mailbox->fresh()->password);
    }

    public function test_an_unreadable_password_stops_reading_and_is_obvious_to_her_even_with_the_email_switched_off(): void
    {
        Notification::fake();
        DB::table('email_notification_settings')
            ->where('email_notification_type_id', DB::table('email_notification_types')->where('key', 'mailbox_connection_failed')->value('id'))
            ->update(['is_enabled' => false]);
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $other = new Encrypter(Encrypter::generateKey('AES-256-CBC'), 'AES-256-CBC');
        $mailbox = $this->mailboxWithRaw($gc, $other->encryptString('Senha'));

        // Âncora: antes, a caixa inteligente não pede nada.
        $this->actingAs($gc)->get(route('process-email.inbox'))
            ->assertInertia(fn (Assert $page) => $page->where('mailbox.needs_reconnect', false));

        $this->app->make(MailboxPoller::class)->pollMailbox($mailbox->id);

        $this->assertSame(UserMailbox::STATUS_AUTH_FAILED, $mailbox->fresh()->status);
        $this->assertSame(0, $this->imap->opens);
        // O sininho sai sempre; o email obedece a Definições de Email (desligado aqui).
        Notification::assertSentTo($gc, MailboxConnectionFailedNotification::class, function ($n) use ($gc) {
            return $n->via($gc) === ['database'];
        });

        $this->actingAs($gc)->get(route('process-email.inbox'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('mailbox.needs_reconnect', true)
                ->where('mailbox.reconnect_reason', 'A palavra-passe guardada deixou de poder ser lida pela plataforma (mudança de chave de cifra).'));
    }

    public function test_with_the_email_switch_on_she_gets_the_email_and_the_bell(): void
    {
        Notification::fake();
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->mailboxWithRaw($gc, 'isto-nao-e-um-payload');

        $this->app->make(MailboxPoller::class)->pollMailbox($mailbox->id);

        // O sininho primeiro: um email que falhe não o impede (fila sync).
        Notification::assertSentTo($gc, MailboxConnectionFailedNotification::class, fn ($n) => $n->via($gc) === ['database', 'mail']);
    }

    public function test_the_bell_survives_a_broken_smtp(): void
    {
        config([
            'queue.default'            => 'sync',
            'mail.default'             => 'smtp',
            'mail.mailers.smtp.host'   => '127.0.0.1',
            'mail.mailers.smtp.port'   => 1,
            'mail.mailers.smtp.timeout' => 2,
        ]);
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->mailboxWithRaw($gc, 'isto-nao-e-um-payload');

        $this->app->make(MailboxPoller::class)->pollMailbox($mailbox->id);

        $this->assertSame(UserMailbox::STATUS_AUTH_FAILED, $mailbox->fresh()->status);
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $gc->id)->count());
    }
}
