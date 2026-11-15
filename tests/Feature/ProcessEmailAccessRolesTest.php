<?php

namespace Tests\Feature;

use App\Models\GeneralSetting;
use App\Models\ProcessEmail;
use App\Models\User;
use App\Models\UserMailbox;
use App\Services\ProcessEmail\MailboxPoller;
use App\Services\ProcessEmail\MailboxRetention;
use App\Support\ProcessEmailAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-100454 (deploy 11) — a caixa de email vai para produção ligada, mas só a
 * vê quem está em «Quem vê a caixa de email» (Admin → Definições), por omissão
 * só o CEO. A lista é um E com a regra dos Bancos Mutuantes
 * (ProcessEmailAccess): esconde a página, o menu, os emails na comunicação do
 * processo e o envio pela caixa; nunca abre nada a um cargo fora da regra.
 */
class ProcessEmailAccessRolesTest extends TestCase
{
    use MakesProcessEmailFixtures;
    use RefreshDatabase;

    private User $ceo;

    private User $cm;

    private User $gc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Storage::fake('private');
        $this->ceo = $this->staff('CEO', 'ceo@lfimovida.pt');
        $this->cm = $this->staff('CreditManager', 'super@lfimovida.pt');
        $this->gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        // O que a migração deixa numa instalação nova (deploy 11).
        $this->processEmailRoles(['CEO']);
    }

    private function storeEmail(User $owner, $proposal): ProcessEmail
    {
        $messageId = uniqid('t', true) . '@banco.test';

        return ProcessEmail::create([
            'proposal_id'     => $proposal->id,
            'user_id'         => $owner->id,
            'direction'       => 'in',
            'folder'          => 'INBOX',
            'message_id'      => $messageId,
            'message_id_hash' => ProcessEmail::hashMessageId($messageId),
            'from_email'      => 'gestor@bpi.test',
            'subject'         => '[LF-' . $proposal->number . '] FINE',
            'body_text'       => 'texto do banco',
            'matched_by'      => 'token',
            'sent_at'         => now(),
        ]);
    }

    private function timeline(User $user, $proposal)
    {
        return $this->actingAs($user)->getJson(route('process.timeline', ['processId' => $proposal->id]) . '?' . http_build_query(['sources' => ['email']]));
    }

    private function settingsPayload(array $overrides = []): array
    {
        return array_merge([
            'cc_upload_mandatory' => true,
            'cc_upload_mandatory_funding' => false,
            'life_quote_itp60' => true,
            'life_quote_doencas_graves' => true,
            'life_quote_update_capital' => true,
            'mida_visible_roles' => ['CEO'],
        ], $overrides);
    }

    public function test_the_migration_seeds_ceo_only_and_never_rewrites_an_edited_list(): void
    {
        $migration = require database_path('migrations/2026_10_09_120000_seed_process_email_access_roles_setting.php');

        GeneralSetting::where('key', ProcessEmailAccess::SETTING_KEY)->delete();
        // LF-100539: sem linha, o valor por omissão de hoje (CEO + SuperAdmin);
        // a migração de deploy 11 continua a gravar o que gravava.
        $this->assertSame(['CEO', 'SuperAdmin'], ProcessEmailAccess::visibleRoles(), 'sem linha: o valor por omissão');
        $migration->up();
        $this->assertSame(['CEO'], GeneralSetting::getValue(ProcessEmailAccess::SETTING_KEY));

        $this->processEmailRoles(['CEO', 'CreditManager']);
        $migration->up();
        $this->assertSame(['CEO', 'CreditManager'], GeneralSetting::getValue(ProcessEmailAccess::SETTING_KEY));
    }

    public function test_by_default_a_credit_manager_loses_the_mailbox_everywhere_and_the_ceo_keeps_it(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '5001');
        $this->storeEmail($this->gc, $proposal);

        // Âncora: o CEO vê tudo.
        $this->actingAs($this->ceo)->get(route('process-email.inbox'))->assertOk();
        $this->actingAs($this->ceo)->getJson(route('process.email.thread', ['id' => $proposal->id]))
            ->assertOk()->assertJsonPath('items.0.body', 'texto do banco');
        $this->actingAs($this->ceo)->get(route('process.detail', ['processId' => $proposal->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('permissions.canUseProcessEmail', true)
                ->where('routeAccess.processEmail', true));
        $ceoTl = $this->timeline($this->ceo, $proposal)->assertOk();
        $this->assertNotEmpty($ceoTl->json('items'));
        $this->assertNotNull($ceoTl->json('email'));

        foreach ([$this->cm, $this->gc] as $hidden) {
            $this->actingAs($hidden)->get(route('process-email.inbox'))->assertNotFound();
            $this->actingAs($hidden)->getJson(route('process.email.thread', ['id' => $proposal->id]))->assertNotFound();
            $this->actingAs($hidden)->post(route('process-email.connect'), ['email' => $hidden->email, 'password' => 'x'])->assertNotFound();
            // Menu (routeAccess.processEmail) e o envio pela caixa no «Enviar
            // email» (canUseProcessEmail); o botão «Enviar email» ao cliente
            // (LF-1459, em produção) fica — sai pela plataforma, como antes.
            $this->actingAs($hidden)->get(route('process.detail', ['processId' => $proposal->id]))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('permissions.canUseProcessEmail', false)
                    ->where('permissions.canSendClientEmail', true)
                    ->where('routeAccess.processEmail', false)
                    ->where('processEmailUnread', 0));
            // Separador/entradas de email na comunicação do processo.
            $tl = $this->timeline($hidden, $proposal)->assertOk();
            $this->assertSame([], $tl->json('items'), $hidden->email . ': entradas de email');
            $this->assertNull($tl->json('email'));
            $this->assertNotContains('email', array_column($tl->json('sources'), 'key'));
            $this->assertFalse(ProcessEmailAccess::allows($hidden, $proposal));
        }
    }

    public function test_adding_a_role_in_the_setting_brings_the_previous_behaviour_back(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '5002');
        $this->storeEmail($this->gc, $proposal);

        $this->processEmailRoles(['CEO', 'CreditManager']);

        $this->actingAs($this->cm)->get(route('process-email.inbox'))->assertOk();
        $this->actingAs($this->cm)->getJson(route('process.email.thread', ['id' => $proposal->id]))->assertOk();
        $this->actingAs($this->cm)->get(route('process.detail', ['processId' => $proposal->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('permissions.canUseProcessEmail', true)
                ->where('routeAccess.processEmail', true));
        $this->assertNotEmpty($this->timeline($this->cm, $proposal)->json('items'));
        // A Gestora de Crédito continua fora até ser escolhida.
        $this->actingAs($this->gc)->get(route('process-email.inbox'))->assertNotFound();

        $this->processEmailRoles(['CEO', 'CreditManager', 'CreditTeamManager']);
        $this->actingAs($this->gc)->get(route('process-email.inbox'))->assertOk();
        $this->assertNotEmpty($this->timeline($this->gc, $proposal)->json('items'));
        // E continua a ser só nos processos dela (a regra de cima não muda).
        $other = $this->staff('CreditTeamManager', 'outra@lfimovida.pt');
        $this->actingAs($other)->getJson(route('process.email.thread', ['id' => $proposal->id]))->assertForbidden();
    }

    public function test_the_setting_never_opens_the_mailbox_to_a_role_outside_the_rule(): void
    {
        $consultant = $this->staff('Consultant', 'consultor@lfimovida.pt');
        $ops = $this->staff('OperationsDirector', 'ops@lfimovida.pt');
        $this->processEmailRoles(['CEO', 'Consultant', 'OperationsDirector', 'SuperAdmin', 'Fantasma']);

        // LF-100539: o SuperAdmin passou a ser um cargo admitido (só a caixa).
        $this->assertSame(['CEO', 'SuperAdmin'], ProcessEmailAccess::visibleRoles());
        foreach ([$consultant, $ops] as $refused) {
            $this->actingAs($refused)->get(route('process-email.inbox'))->assertNotFound();
        }
        $this->actingAs($this->ceo)->get(route('process-email.inbox'))->assertOk();

        // Lista vazia = ninguém, nem o CEO.
        $this->processEmailRoles([]);
        $this->actingAs($this->ceo)->get(route('process-email.inbox'))->assertNotFound();
    }

    public function test_the_ceo_edits_the_list_in_general_settings_with_only_known_candidates(): void
    {
        $this->actingAs($this->ceo)->get(route('admin.general-settings.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('processEmailAccess.current', ['CEO'])
                // LF-1657: a Diretora Financeira passou a ser candidata (só a caixa).
                ->where('processEmailAccess.roles', fn ($roles) => collect($roles)->pluck('name')->sort()->values()->all()
                    === ['CEO', 'CreditManager', 'CreditTeamManager', 'FinancialDirector', 'SuperAdmin']));

        $this->actingAs($this->ceo)
            ->put(route('admin.general-settings.update'), $this->settingsPayload([
                'process_email_access_roles' => ['CEO', 'CreditManager', 'Consultant', 'SuperAdmin', 'Fantasma'],
            ]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['CreditManager', 'CEO', 'SuperAdmin'], GeneralSetting::getValue(ProcessEmailAccess::SETTING_KEY));
        $this->actingAs($this->cm)->get(route('process-email.inbox'))->assertOk();

        // Um pedido sem a chave (separador antigo) não mexe na lista.
        $this->actingAs($this->ceo)->put(route('admin.general-settings.update'), $this->settingsPayload())
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['CreditManager', 'CEO', 'SuperAdmin'], GeneralSetting::getValue(ProcessEmailAccess::SETTING_KEY));

        // Desmarcar tudo (o formulário envia JSON: [] chega) = ninguém.
        $this->actingAs($this->ceo)->putJson(route('admin.general-settings.update'), $this->settingsPayload([
            'process_email_access_roles' => [],
        ]))->assertSessionHasNoErrors();
        $this->assertSame([], GeneralSetting::getValue(ProcessEmailAccess::SETTING_KEY));
        $this->actingAs($this->cm)->get(route('process-email.inbox'))->assertNotFound();

        // Quem não é CEO não muda a lista.
        // (a rota redireciona-o antes de chegar ao checkAccess: 302, não 403)
        $refused = $this->actingAs($this->cm)->put(route('admin.general-settings.update'), $this->settingsPayload([
            'process_email_access_roles' => ['CreditManager'],
        ]));
        $this->assertContains($refused->status(), [302, 403]);
        $this->assertSame([], GeneralSetting::getValue(ProcessEmailAccess::SETTING_KEY));
    }

    public function test_hiding_a_role_does_not_delete_its_mailbox_and_the_poller_skips_it(): void
    {
        $this->processEmailRoles(['CEO', 'CreditTeamManager']);
        $mailbox = $this->connectMailbox($this->gc);
        $unlinked = ProcessEmail::create([
            'proposal_id' => null, 'user_id' => $this->gc->id, 'direction' => 'in', 'folder' => 'INBOX',
            'message_id' => 'x1@fora.test', 'message_id_hash' => ProcessEmail::hashMessageId('x1@fora.test'),
            'from_email' => 'amigo@fora.test', 'subject' => 'Pessoal', 'body_text' => null, 'sent_at' => now(),
        ]);

        $this->processEmailRoles(['CEO']);

        MailboxRetention::sweep();
        $this->assertNotNull(UserMailbox::find($mailbox->id), 'esconder não apaga a caixa');
        $this->assertNotNull(ProcessEmail::find($unlinked->id), 'nem o índice');

        DB::table('user_mailboxes')->where('id', $mailbox->id)->update(['next_poll_at' => now()->subMinute()]);
        $this->assertNull($this->app->make(MailboxPoller::class)->pollMailbox($mailbox->id));
        $this->assertNotNull(UserMailbox::find($mailbox->id), 'o poller não a desliga');

        // Âncora: perder o CARGO (não a lista) continua a apagar, como antes.
        $this->gc->syncRoles(['Consultant']);
        MailboxRetention::sweep();
        $this->assertNull(UserMailbox::find($mailbox->id));
    }
}
