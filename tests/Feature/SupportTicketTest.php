<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\Proposal;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\SupportTicketCreatedNotification;
use App\Notifications\SupportTicketSiteAlertNotification;
use App\Notifications\SupportTicketUpdatedNotification;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use ReflectionMethod;
use Tests\TestCase;

/**
 * LF-100391 — a caixa de tickets.
 *
 * A regra de autorização que tudo o resto serve: um utilizador vê e responde
 * aos SEUS tickets; SuperAdmin e CEO veem e gerem todos. Um ticket de outra
 * pessoa responde 404 — nem sequer se confirma que existe.
 */
class SupportTicketTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private User $superAdmin;
    private User $consultant;
    private User $otherConsultant;
    private User $teamDirector;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'SuperAdmin', 'Consultant', 'TeamDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        Role::where('name', 'Consultant')->update(['display_name' => 'Consultor']);

        Notification::fake();
        Storage::fake('private');
        Storage::fake('public');
        config([
            'app.url' => 'https://lf.test',
            'services.projectstasks.tickets_url' => null,
            'services.projectstasks.tickets_secret' => null,
        ]);

        $this->ceo = $this->person('CEO', 'Dona CEO');
        $this->superAdmin = $this->person('SuperAdmin', 'Admin Técnico');
        $this->consultant = $this->person('Consultant', 'Consultor Autor');
        $this->otherConsultant = $this->person('Consultant', 'Consultora Vizinha');
        // O diretor do autor: a estrutura NÃO vê os tickets de quem supervisiona.
        $this->teamDirector = $this->person('TeamDirector', 'Diretor do Autor');
        $this->consultant->forceFill(['supervisor_id' => $this->teamDirector->id])->save();
    }

    private function person(string $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function open(User $author, array $overrides = []): SupportTicket
    {
        $this->actingAs($author)
            ->post(route('tickets.store'), array_merge([
                'category' => 'problema_plataforma',
                'title' => 'O botão Guardar não responde',
                'description' => 'Carrego em Guardar no processo e nada acontece.',
            ], $overrides))
            ->assertSessionHasNoErrors();

        return SupportTicket::where('user_id', $author->id)->latest('id')->firstOrFail();
    }

    // ── abrir ─────────────────────────────────────────────────────────

    public function test_any_user_opens_a_ticket_and_the_managers_see_it_in_the_bell(): void
    {
        $ticket = $this->open($this->consultant, ['page_url' => 'https://lf.test/processos/detalhe/7?x=1']);

        $this->assertSame($this->consultant->id, (int) $ticket->user_id);
        $this->assertSame(SupportTicket::STATUS_OPEN, $ticket->status);
        $this->assertSame('Consultor', $ticket->author_role);
        $this->assertSame('https://lf.test/processos/detalhe/7?x=1', $ticket->page_url);

        foreach ([$this->ceo, $this->superAdmin] as $manager) {
            Notification::assertSentTo($manager, SupportTicketSiteAlertNotification::class,
                fn ($n) => $n->event === SupportTicketSiteAlertNotification::CREATED && $n->ticketId === $ticket->id
                    // A linha do sino fica longe do ticket: nenhum texto do autor.
                    && str_contains(json_encode($n->toArray($manager)), 'TK-' . $ticket->id)
                    && ! str_contains(json_encode($n->toArray($manager), JSON_UNESCAPED_UNICODE), 'Guardar'));
        }
        Notification::assertNotSentTo($this->consultant, SupportTicketSiteAlertNotification::class);
        Notification::assertNotSentTo($this->otherConsultant, SupportTicketSiteAlertNotification::class);
        Notification::assertNotSentTo($this->teamDirector, SupportTicketSiteAlertNotification::class);
    }

    public function test_the_page_url_is_kept_only_when_it_is_a_page_of_this_platform(): void
    {
        $own = $this->open($this->consultant, ['page_url' => 'https://lf.test/tickets']);
        $this->assertSame('https://lf.test/tickets', $own->page_url);

        $foreign = $this->open($this->consultant, ['page_url' => 'https://evil.example/lf.test']);
        $this->assertNull($foreign->page_url);

        $script = $this->open($this->consultant, ['page_url' => 'javascript:alert(1)//lf.test']);
        $this->assertNull($script->page_url);
    }

    public function test_an_invalid_category_is_refused(): void
    {
        $this->actingAs($this->consultant)
            ->post(route('tickets.store'), [
                'category' => 'inventada',
                'title' => 'x',
                'description' => 'y',
            ])
            ->assertSessionHasErrors('category');

        $this->assertSame(0, SupportTicket::count());
    }

    // ── ver ───────────────────────────────────────────────────────────

    public function test_the_author_lists_only_his_own_tickets(): void
    {
        $mine = $this->open($this->consultant);
        $theirs = $this->open($this->otherConsultant, ['title' => 'Ticket da vizinha']);

        $this->actingAs($this->consultant)
            ->get(route('tickets.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Tickets/Index')
                ->has('tickets.data', 1)
                ->where('tickets.data.0.id', $mine->id)
                ->where('canManage', false));

        $this->assertNotSame($mine->id, $theirs->id);
    }

    public function test_a_ticket_opens_for_its_author_and_the_managers_and_is_404_for_anyone_else(): void
    {
        $ticket = $this->open($this->consultant);

        $this->actingAs($this->consultant)->get(route('tickets.show', $ticket->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Tickets/Show')
                ->where('ticket.id', $ticket->id)
                ->where('canManage', false)
                // O contexto recolhido é de quem gere, não do autor.
                ->missing('ticket.page_url')
                ->missing('ticket.author_name'));

        foreach ([$this->ceo, $this->superAdmin] as $manager) {
            $this->actingAs($manager)->get(route('tickets.show', $ticket->id))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('ticket.id', $ticket->id)
                    ->where('ticket.author_name', 'Consultor Autor')
                    ->where('canManage', true));
        }

        foreach ([$this->otherConsultant, $this->teamDirector] as $stranger) {
            $this->actingAs($stranger)->get(route('tickets.show', $ticket->id))->assertNotFound();
        }

        // Um id que não existe responde o mesmo: não se distingue «não é teu» de «não existe».
        $this->actingAs($this->otherConsultant)->get(route('tickets.show', $ticket->id + 999))->assertNotFound();
    }

    public function test_only_the_author_and_the_managers_reply(): void
    {
        $ticket = $this->open($this->consultant);

        $this->actingAs($this->consultant)
            ->post(route('tickets.comment', $ticket->id), ['body' => 'Mais um pormenor.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, $ticket->comments()->count());

        $this->actingAs($this->otherConsultant)
            ->post(route('tickets.comment', $ticket->id), ['body' => 'Não devia conseguir.'])
            ->assertNotFound();
        $this->actingAs($this->teamDirector)
            ->post(route('tickets.comment', $ticket->id), ['body' => 'Nem eu.'])
            ->assertNotFound();

        $this->assertSame(['Mais um pormenor.'], $ticket->comments()->pluck('body')->all());
    }

    public function test_a_manager_reply_reaches_the_author_and_an_author_reply_reaches_the_assignee(): void
    {
        $ticket = $this->open($this->consultant);
        Notification::fake();

        $this->actingAs($this->superAdmin)
            ->post(route('tickets.comment', $ticket->id), ['body' => 'Já vimos, estamos a tratar.'])
            ->assertSessionHasNoErrors();

        Notification::assertSentTo($this->consultant, SupportTicketSiteAlertNotification::class,
            fn ($n) => $n->event === SupportTicketSiteAlertNotification::REPLY && $n->ticketId === $ticket->id);

        $ticket->forceFill(['assigned_to' => $this->superAdmin->id])->save();
        Notification::fake();

        $this->actingAs($this->consultant)
            ->post(route('tickets.comment', $ticket->id), ['body' => 'Obrigado.'])
            ->assertSessionHasNoErrors();

        Notification::assertSentTo($this->superAdmin, SupportTicketSiteAlertNotification::class,
            fn ($n) => $n->event === SupportTicketSiteAlertNotification::REPLY);
        // Atribuído: só a pessoa atribuída, não todos os que gerem.
        Notification::assertNotSentTo($this->ceo, SupportTicketSiteAlertNotification::class);
        Notification::assertNotSentTo($this->consultant, SupportTicketSiteAlertNotification::class);
    }

    public function test_the_author_cannot_reply_to_a_closed_ticket_but_a_manager_can(): void
    {
        $ticket = $this->open($this->consultant);
        $ticket->forceFill(['status' => SupportTicket::STATUS_CLOSED])->save();

        $this->actingAs($this->ceo)
            ->post(route('tickets.comment', $ticket->id), ['body' => 'Fecho com nota.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, $ticket->comments()->count());

        $this->actingAs($this->consultant)
            ->post(route('tickets.comment', $ticket->id), ['body' => 'E agora?'])
            ->assertSessionHasErrors('body');
        $this->assertSame(1, $ticket->comments()->count());
    }

    // ── gerir ─────────────────────────────────────────────────────────

    public function test_only_the_managers_open_the_full_list(): void
    {
        $a = $this->open($this->consultant);
        $b = $this->open($this->otherConsultant);

        foreach ([$this->ceo, $this->superAdmin] as $manager) {
            $this->actingAs($manager)->get(route('admin.tickets.index'))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Admin/Tickets/Index')
                    ->has('tickets.data', 2));
        }

        foreach ([$this->consultant, $this->teamDirector] as $other) {
            $response = $this->actingAs($other)->get(route('admin.tickets.index'));
            $this->assertTrue($response->isRedirect() || $response->status() === 403, "status {$response->status()}");
            $this->assertStringNotContainsString('Admin/Tickets/Index', (string) $response->getContent());
        }

        $this->assertNotSame($a->id, $b->id);
    }

    public function test_the_full_list_filters_by_status_and_search(): void
    {
        $a = $this->open($this->consultant, ['title' => 'Simulador lento']);
        $b = $this->open($this->otherConsultant, ['title' => 'Pedido de acesso']);
        $b->forceFill(['status' => SupportTicket::STATUS_RESOLVED])->save();

        $this->actingAs($this->ceo)->get(route('admin.tickets.index', ['status' => 'por_tratar']))
            ->assertInertia(fn (Assert $page) => $page->has('tickets.data', 1)->where('tickets.data.0.id', $a->id));

        $this->actingAs($this->ceo)->get(route('admin.tickets.index', ['search' => 'TK-' . $b->id]))
            ->assertInertia(fn (Assert $page) => $page->has('tickets.data', 1)->where('tickets.data.0.id', $b->id));
    }

    public function test_a_manager_changes_the_status_and_the_author_is_told(): void
    {
        $ticket = $this->open($this->consultant);
        Notification::fake();

        $this->actingAs($this->ceo)
            ->patch(route('admin.tickets.update', $ticket->id), [
                'status' => SupportTicket::STATUS_IN_REVIEW,
                'assigned_to' => $this->superAdmin->id,
            ])
            ->assertSessionHasNoErrors();

        $ticket->refresh();
        $this->assertSame(SupportTicket::STATUS_IN_REVIEW, $ticket->status);
        $this->assertSame($this->superAdmin->id, (int) $ticket->assigned_to);
        $this->assertSame(
            [[SupportTicket::STATUS_OPEN, SupportTicket::STATUS_IN_REVIEW]],
            $ticket->comments()->get()->map(fn ($c) => [$c->status_from, $c->status_to])->all()
        );
        Notification::assertSentTo($this->consultant, SupportTicketSiteAlertNotification::class,
            fn ($n) => $n->event === SupportTicketSiteAlertNotification::STATUS && $n->statusLabel === 'Em análise');
    }

    public function test_the_author_cannot_change_the_status_of_his_own_ticket(): void
    {
        $ticket = $this->open($this->consultant);

        // Âncora: quem gere consegue (o pedido é válido).
        $this->actingAs($this->superAdmin)
            ->patch(route('admin.tickets.update', $ticket->id), ['status' => SupportTicket::STATUS_IN_REVIEW])
            ->assertSessionHasNoErrors();
        $this->assertSame(SupportTicket::STATUS_IN_REVIEW, $ticket->fresh()->status);

        foreach ([$this->consultant, $this->teamDirector] as $other) {
            $this->actingAs($other)
                ->patch(route('admin.tickets.update', $ticket->id), ['status' => SupportTicket::STATUS_CLOSED]);
            $this->assertSame(SupportTicket::STATUS_IN_REVIEW, $ticket->fresh()->status);
        }
    }

    public function test_a_status_only_change_keeps_the_assignment(): void
    {
        $ticket = $this->open($this->consultant);
        $this->actingAs($this->ceo)
            ->patch(route('admin.tickets.update', $ticket->id), [
                'status' => SupportTicket::STATUS_IN_REVIEW,
                'assigned_to' => $this->superAdmin->id,
            ])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->superAdmin->id, (int) $ticket->fresh()->assigned_to);

        $this->actingAs($this->ceo)
            ->patch(route('admin.tickets.update', $ticket->id), ['status' => SupportTicket::STATUS_RESOLVED])
            ->assertSessionHasNoErrors();

        $this->assertSame(SupportTicket::STATUS_RESOLVED, $ticket->fresh()->status);
        $this->assertSame($this->superAdmin->id, (int) $ticket->fresh()->assigned_to);
    }

    public function test_a_ticket_is_assigned_only_to_someone_who_manages_tickets(): void
    {
        $ticket = $this->open($this->consultant);

        $this->actingAs($this->ceo)
            ->patch(route('admin.tickets.update', $ticket->id), [
                'status' => SupportTicket::STATUS_OPEN,
                'assigned_to' => $this->otherConsultant->id,
            ])
            ->assertSessionHasErrors('assigned_to');

        $this->assertNull($ticket->fresh()->assigned_to);
    }

    // ── anexo ─────────────────────────────────────────────────────────

    public function test_the_attachment_is_private_and_served_only_to_who_sees_the_ticket(): void
    {
        $ticket = $this->open($this->consultant, [
            'attachment' => UploadedFile::fake()->image('ecra.png', 20, 20),
        ]);

        $this->assertNotNull($ticket->attachment_path);
        $this->assertStringStartsWith('support-tickets/' . $ticket->id . '/', $ticket->attachment_path);
        Storage::disk('private')->assertExists($ticket->attachment_path);
        Storage::disk('public')->assertMissing($ticket->attachment_path);

        foreach ([$this->consultant, $this->ceo] as $viewer) {
            $response = $this->actingAs($viewer)->get(route('tickets.attachment', $ticket->id));
            $response->assertOk();
            $this->assertSame('image/png', $response->headers->get('Content-Type'));
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        }

        foreach ([$this->otherConsultant, $this->teamDirector] as $stranger) {
            $this->actingAs($stranger)->get(route('tickets.attachment', $ticket->id))->assertNotFound();
        }
    }

    public function test_an_attachment_that_is_not_a_pdf_or_an_image_is_refused(): void
    {
        $this->actingAs($this->consultant)
            ->post(route('tickets.store'), [
                'category' => 'duvida',
                'title' => 'Com anexo',
                'description' => 'Segue a página.',
                'attachment' => UploadedFile::fake()->createWithContent('pagina.html', '<script>alert(1)</script>'),
            ])
            ->assertSessionHasErrors('attachment');

        $this->assertSame(0, SupportTicket::count());
    }

    // ── processo ──────────────────────────────────────────────────────

    public function test_a_process_number_links_the_process_for_the_managers_only(): void
    {
        $proposal = Proposal::factory()->create(['number' => '5012']);
        $this->assertSame('5012', $proposal->fresh()->number);

        $ticket = $this->open($this->consultant, ['process_reference' => ' 5012 ']);
        $this->assertSame($proposal->id, (int) $ticket->proposal_id);
        $this->assertSame('5012', $ticket->process_reference);

        $this->actingAs($this->ceo)->get(route('tickets.show', $ticket->id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('ticket.process_link.label', 'Processo de crédito 5012')
                ->where('ticket.process_link.url', route('process.detail', ['processId' => $proposal->detailKey()])));

        $this->actingAs($this->consultant)->get(route('tickets.show', $ticket->id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('ticket.process_reference', '5012')
                ->missing('ticket.process_link'));

        $unknown = $this->open($this->consultant, ['process_reference' => '99999']);
        $this->assertNull($unknown->proposal_id);
        $this->assertNull($unknown->real_estate_process_id);
    }

    // ── emails (Definições de Email) ─────────────────────────────────

    public function test_the_emails_are_off_by_default_and_follow_the_email_settings(): void
    {
        $ticket = $this->open($this->consultant);
        Notification::assertNotSentTo($this->ceo, SupportTicketCreatedNotification::class);

        foreach (['support_ticket_created', 'support_ticket_updated'] as $key) {
            $type = EmailNotificationType::where('key', $key)->firstOrFail();
            $this->assertFalse((bool) $type->setting->is_enabled, "{$key} tem de nascer desligado");
            $type->setting->update(['is_enabled' => true]);
        }

        $this->actingAs($this->superAdmin)
            ->patch(route('admin.tickets.update', $ticket->id), ['status' => SupportTicket::STATUS_RESOLVED])
            ->assertSessionHasNoErrors();

        Notification::assertSentTo($this->consultant, SupportTicketUpdatedNotification::class,
            fn ($n, $channels) => $channels === ['mail']
                // Referência e estado, nunca o texto do ticket.
                && $n->logData()['reference'] === 'TK-' . $ticket->id
                && ! str_contains(json_encode($n->logData(), JSON_UNESCAPED_UNICODE), 'Guardar'));

        // Uma resposta com os emails ligados: o autor sabe que há resposta, não o texto.
        $this->actingAs($this->superAdmin)
            ->post(route('tickets.comment', $ticket->id), ['body' => 'RESPOSTA-SECRETA'])
            ->assertSessionHasNoErrors();
        Notification::assertSentTo($this->consultant, SupportTicketUpdatedNotification::class,
            fn ($n) => ($n->logData()['has_reply'] ?? false) === true
                && ! str_contains(json_encode($n->logData(), JSON_UNESCAPED_UNICODE), 'RESPOSTA-SECRETA'));

        $this->open($this->otherConsultant, ['title' => 'TITULO-SECRETO']);
        Notification::assertSentTo($this->ceo, SupportTicketCreatedNotification::class,
            fn ($n, $channels) => $channels === ['mail']
                && str_starts_with($n->logData()['reference'], 'TK-')
                && ! str_contains(json_encode($n->logData(), JSON_UNESCAPED_UNICODE), 'TITULO-SECRETO')
                && ! str_contains(json_encode($n->logData(), JSON_UNESCAPED_UNICODE), 'Consultora Vizinha'));
        Notification::assertNotSentTo($this->otherConsultant, SupportTicketCreatedNotification::class);
    }

    public function test_both_emails_render_on_the_branded_layout_with_the_link(): void
    {
        foreach (['support-ticket-created' => ['reference' => 'TK-9', 'category_label' => 'Dúvida', 'author_role' => 'Consultor'],
                  'support-ticket-updated' => ['reference' => 'TK-9', 'status_label' => 'Resolvido', 'has_reply' => true]] as $view => $data) {
            $html = view('emails.notifications.' . $view, ['data' => $data + ['url' => 'https://lf.test/tickets/9']])->render();
            $this->assertStringContainsString('TK-9', $html);
            $this->assertStringContainsString('href="https://lf.test/tickets/9"', $html);
            $this->assertStringContainsString('#E2A90C', $html);
        }
    }

    // ── ProjectsTasks ─────────────────────────────────────────────────

    private function configureProjectsTasks(): void
    {
        config([
            'services.projectstasks.tickets_url' => 'https://board.test/api/ingest/tickets',
            'services.projectstasks.tickets_secret' => 'segredo-de-teste',
            'services.projectstasks.tickets_project' => 'lf-seguros',
        ]);
    }

    public function test_a_new_ticket_becomes_a_card_without_the_description_or_the_authors_name(): void
    {
        $this->configureProjectsTasks();
        Http::fake(['board.test/*' => Http::response(['ok' => true, 'status' => 'created', 'taskId' => 'LF-1500'], 201)]);

        $ticket = $this->open($this->consultant, ['category' => 'tecnico', 'title' => 'Sem acesso ao email']);

        Http::assertSent(function ($request) use ($ticket) {
            $body = $request->data();

            return $request->url() === 'https://board.test/api/ingest/tickets'
                && $request->hasHeader('Authorization', 'Bearer segredo-de-teste')
                && $body['event'] === 'created'
                && $body['project'] === 'lf-seguros'
                && $body['ticket']['id'] === $ticket->id
                && $body['ticket']['reference'] === 'TK-' . $ticket->id
                // O título do card é a categoria, nunca o texto do autor.
                && $body['ticket']['title'] === 'Acessos e questões técnicas'
                && ! str_contains(json_encode($body, JSON_UNESCAPED_UNICODE), 'Sem acesso ao email')
                && $body['ticket']['technical'] === true
                && $body['ticket']['author_role'] === 'Consultor'
                && $body['ticket']['url'] === route('tickets.show', $ticket->id)
                && ! str_contains(json_encode($body, JSON_UNESCAPED_UNICODE), 'Carrego em Guardar')
                && ! str_contains(json_encode($body, JSON_UNESCAPED_UNICODE), 'Consultor Autor');
        });

        $ticket->refresh();
        $this->assertSame('LF-1500', $ticket->projectstasks_task_id);
        $this->assertSame(SupportTicket::STATUS_OPEN, $ticket->projectstasks_synced_status);
    }

    public function test_a_status_change_is_sent_to_the_board(): void
    {
        $this->configureProjectsTasks();
        Http::fake(['board.test/*' => Http::sequence()
            ->push(['ok' => true, 'status' => 'created', 'taskId' => 'LF-1501'], 201)
            ->push(['ok' => true, 'status' => 'updated', 'taskId' => 'LF-1501'], 200)]);
        $ticket = $this->open($this->consultant);
        $this->assertSame(SupportTicket::STATUS_OPEN, $ticket->fresh()->projectstasks_synced_status);

        $this->actingAs($this->ceo)
            ->patch(route('admin.tickets.update', $ticket->id), ['status' => SupportTicket::STATUS_RESOLVED])
            ->assertSessionHasNoErrors();

        Http::assertSent(fn ($request) => $request->data()['event'] === 'status_changed'
            && $request->data()['ticket']['status'] === SupportTicket::STATUS_RESOLVED);
        $this->assertSame(SupportTicket::STATUS_RESOLVED, $ticket->fresh()->projectstasks_synced_status);
    }

    public function test_nothing_leaves_the_platform_while_the_integration_is_not_configured(): void
    {
        Http::fake();

        $ticket = $this->open($this->consultant);

        Http::assertNothingSent();
        $this->assertNull($ticket->fresh()->projectstasks_task_id);
    }

    public function test_a_board_that_was_down_is_caught_up_by_the_scheduled_command(): void
    {
        $this->configureProjectsTasks();
        // O primeiro envio encontra o quadro em baixo; o do comando, de pé.
        Http::fake(['board.test/*' => Http::sequence()
            ->push(['error' => 'down'], 503)
            ->push(['ok' => true, 'status' => 'created', 'taskId' => 'LF-1502'], 201)]);

        $ticket = $this->open($this->consultant);
        $this->assertNull($ticket->fresh()->projectstasks_task_id);

        $this->artisan('tickets:sync-projectstasks')->assertExitCode(0);

        $this->assertSame('LF-1502', $ticket->fresh()->projectstasks_task_id);
    }

    // ── RGPD ──────────────────────────────────────────────────────────

    public function test_the_consent_withdrawal_step_purges_the_tickets_linked_to_the_process(): void
    {
        $proposal = Proposal::factory()->create(['number' => '5013']);
        $linked = $this->open($this->consultant, [
            'process_reference' => '5013',
            'title' => 'Cliente Maria Silva sem acesso',
            'description' => 'A Maria Silva, NIF 123456789, não consegue assinar.',
            'page_url' => 'https://lf.test/leads?search=Maria+Silva',
            'attachment' => UploadedFile::fake()->create('cc-maria.pdf', 10, 'application/pdf'),
        ]);
        $this->actingAs($this->ceo)->post(route('tickets.comment', $linked->id), ['body' => 'A Maria Silva ligou.']);
        $other = $this->open($this->consultant, ['title' => 'Outro assunto']);
        $path = $linked->attachment_path;
        Storage::disk('private')->assertExists($path);

        (new ReflectionMethod(RgpdConsentWithdrawalService::class, 'anonymiseSupportTickets'))->invoke(null, $proposal);

        $linked->refresh();
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $linked->title);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_DESCRIPTION_NOTE, $linked->description);
        $this->assertNull($linked->page_url);
        $this->assertNull($linked->attachment_path);
        $this->assertNull($linked->attachment_name);
        Storage::disk('private')->assertMissing($path);
        $this->assertSame([RgpdConsentWithdrawalService::PURGED_PLACEHOLDER], $linked->comments()->pluck('body')->all());
        // O facto fica: categoria, estado, processo.
        $this->assertSame('5013', $linked->process_reference);
        $this->assertSame($proposal->id, (int) $linked->proposal_id);

        $this->assertSame('Outro assunto', $other->fresh()->title);
    }
}
