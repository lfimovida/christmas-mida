<?php

namespace Tests\Feature;

use App\Models\GeneralSetting;
use App\Models\ProcessEmail;
use App\Models\Proposal;
use App\Models\User;
use App\Models\UserMailbox;
use App\Services\ProcessEmail\MailboxPoller;
use App\Services\ProcessEmail\MailboxRetention;
use App\Support\ProcessEmailAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use App\Services\ProcessEmail\SmtpMailerFactory;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Support\FakeSmtpMailerFactory;
use Tests\TestCase;

/**
 * LF-100539 (André, 20/10) — a caixa de email abre ao CEO e ao SuperAdmin.
 * O SuperAdmin tem a SUA caixa (/email, ligar, ler) mas não entra em
 * /processos: nunca vê o email de um processo nem mete um email num processo.
 */
class ProcessEmailSuperAdminMailboxTest extends TestCase
{
    use MakesProcessEmailFixtures;
    use RefreshDatabase;

    private User $sa;

    private User $ceo;

    private User $gc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Storage::fake('private');
        $this->sa = $this->staff('SuperAdmin', 'admin@lfimovida.pt');
        $this->ceo = $this->staff('CEO', 'ceo@lfimovida.pt');
        $this->gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        // Sem linha gravada: o valor por omissão.
        GeneralSetting::where('key', ProcessEmailAccess::SETTING_KEY)->delete();
    }

    public function test_by_default_the_ceo_and_the_superadmin_see_the_mailbox_and_no_one_else(): void
    {
        $this->assertSame(['CEO', 'SuperAdmin'], ProcessEmailAccess::visibleRoles());

        foreach ([$this->sa, $this->ceo] as $user) {
            $this->actingAs($user)->get(route('process-email.inbox'))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('routeAccess.processEmail', true));
        }
        $this->actingAs($this->gc)->get(route('process-email.inbox'))->assertNotFound();
    }

    public function test_the_superadmin_links_and_reads_his_own_mailbox(): void
    {
        $this->imap->account($this->sa->email, 'Segredo123');
        $smtp = new FakeSmtpMailerFactory();
        $smtp->passwords[$this->sa->email] = 'Segredo123';
        $this->app->instance(SmtpMailerFactory::class, $smtp);

        $this->actingAs($this->sa)
            ->post(route('process-email.connect'), ['email' => $this->sa->email, 'password' => 'Segredo123'])
            ->assertSessionHasNoErrors();
        $mailbox = UserMailbox::where('user_id', $this->sa->id)->sole();
        $this->assertSame(UserMailbox::STATUS_ACTIVE, $mailbox->status);

        $this->imap->deliver($this->sa->email, $this->rawEmail(['to' => $this->sa->email, 'subject' => 'Olá', 'body' => 'texto']));
        $mailbox->forceFill(['next_poll_at' => now()->subMinute()])->save();
        $this->app->make(MailboxPoller::class)->pollMailbox($mailbox->id);

        $this->assertSame('Olá', ProcessEmail::where('user_id', $this->sa->id)->sole()->subject);

        // A limpeza diária não lhe apaga a caixa (eligible).
        MailboxRetention::sweep();
        $this->assertNotNull(UserMailbox::find($mailbox->id));
    }

    public function test_the_superadmin_never_reaches_a_process_email(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '5001');
        $proposal->forceFill(['creator_id' => $this->sa->id, 'assigned_id' => $this->sa->id])->save();

        $this->assertTrue(ProcessEmailAccess::canUseMailbox($this->sa));
        $this->assertFalse(ProcessEmailAccess::allows($this->sa, $proposal), 'nem como criador/atribuído');
        $this->assertSame(0, ProcessEmailAccess::scopeProposals(Proposal::query(), $this->sa)->count());
        // Âncora: o CEO, com a mesma lista, vê o processo.
        $this->assertTrue(ProcessEmailAccess::allows($this->ceo, $proposal));

        $this->actingAs($this->sa)->getJson(route('process.email.thread', ['id' => $proposal->id]))
            ->assertForbidden();

        // Um assunto com o token do processo, na caixa dele, fica só na caixa.
        $mailbox = $this->connectMailbox($this->sa);
        $this->imap->deliver($this->sa->email, $this->rawEmail(['to' => $this->sa->email, 'subject' => '[LF-5001] FINE', 'body' => 'do banco']));
        $this->app->make(MailboxPoller::class)->pollMailbox($mailbox->id);

        $this->assertSame(1, ProcessEmail::where('user_id', $this->sa->id)->count());
        $this->assertSame(0, ProcessEmail::where('proposal_id', $proposal->id)->count());
    }

    public function test_taking_the_superadmin_off_the_list_hides_his_mailbox(): void
    {
        $this->processEmailRoles(['CEO']);

        $this->actingAs($this->sa)->get(route('process-email.inbox'))->assertNotFound();
        $this->actingAs($this->ceo)->get(route('process-email.inbox'))->assertOk();
    }

    public function test_the_migration_adds_the_superadmin_only_to_the_untouched_deploy_11_list(): void
    {
        $migration = require database_path('migrations/2026_10_20_120000_add_superadmin_to_process_email_access_roles.php');

        $this->processEmailRoles(['CEO']);
        $migration->up();
        $this->assertSame(['CEO', 'SuperAdmin'], GeneralSetting::getValue(ProcessEmailAccess::SETTING_KEY));
        $migration->down();
        $this->assertSame(['CEO'], GeneralSetting::getValue(ProcessEmailAccess::SETTING_KEY));

        // Uma lista editada fica como está, e sem linha não cria nenhuma.
        $this->processEmailRoles(['CEO', 'CreditManager']);
        $migration->up();
        $this->assertSame(['CEO', 'CreditManager'], GeneralSetting::getValue(ProcessEmailAccess::SETTING_KEY));
        GeneralSetting::where('key', ProcessEmailAccess::SETTING_KEY)->delete();
        $migration->up();
        $this->assertNull(GeneralSetting::where('key', ProcessEmailAccess::SETTING_KEY)->first());
    }

    private function storedEmail(User $owner, ?Proposal $proposal, string $subject): ProcessEmail
    {
        $messageId = uniqid('s', true) . '@banco.test';

        return ProcessEmail::create([
            'proposal_id' => $proposal?->id, 'user_id' => $owner->id, 'direction' => 'in', 'folder' => 'INBOX',
            'message_id' => $messageId, 'message_id_hash' => ProcessEmail::hashMessageId($messageId),
            'from_email' => 'gestor@bpi.test', 'subject' => $subject, 'body_text' => 'texto', 'matched_by' => $proposal ? 'token' : null,
            'sent_at' => now(),
        ]);
    }

    /** Revisão de #649 (LOW): quem passa de gestor a SuperAdmin deixa de ver os emails já ligados a processos. */
    public function test_a_manager_who_becomes_superadmin_no_longer_sees_his_process_emails(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '5002');
        $this->connectMailbox($this->gc);
        $linked = $this->storedEmail($this->gc, $proposal, '[LF-5002] FINE');
        $own = $this->storedEmail($this->gc, null, 'Pessoal');
        $this->processEmailRoles(['CEO', 'CreditTeamManager', 'SuperAdmin']);
        $this->assertSame(2, ProcessEmailAccess::ownEmails($this->gc)->count(), 'âncora: a gestora vê os dois');

        $this->gc->syncRoles(['SuperAdmin']);
        $this->gc->unsetRelation('roles');

        $this->assertSame([$own->id], ProcessEmailAccess::ownEmails($this->gc)->pluck('id')->all());
        $this->assertSame(1, \App\Http\Controllers\ProcessEmailController::unreadCount($this->gc), 'o número do envelope bate com a lista');
        $this->actingAs($this->gc)->get(route('process-email.inbox', ['email' => $linked->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('selected', null));
    }

    /** Revisão de #649 (LOW): o SuperAdmin na lista não abre os processos a um segundo cargo que lá não está. */
    public function test_a_second_role_outside_the_list_gets_no_process_email(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '5003');
        $this->gc->assignRole('SuperAdmin');
        $this->gc->unsetRelation('roles');

        $this->assertTrue(ProcessEmailAccess::canUseMailbox($this->gc), 'a caixa dele, pelo SuperAdmin');
        $this->assertFalse(ProcessEmailAccess::allows($this->gc, $proposal), 'a Gestora não está na lista por omissão');
        $this->assertSame(0, ProcessEmailAccess::scopeProposals(Proposal::query(), $this->gc)->count());

        $this->processEmailRoles(['CEO', 'CreditTeamManager', 'SuperAdmin']);
        $this->assertTrue(ProcessEmailAccess::allows($this->gc, $proposal), 'âncora: com a Gestora na lista, volta');
    }
}
