<?php

namespace Tests\Feature;

use App\Mail\ProcessClientEmailMail;
use App\Models\AccountHolder;
use App\Models\Document;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\ProcessClientEmail;
use App\Models\ProcessClientEmailAttachment;
use App\Models\ProcessClientEmailLink;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Notifications\FundingDocumentsSubmittedNotification;
use App\Services\ProcessClientEmailService;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-1459 — «Enviar email ao cliente» a partir do processo, com anexos
 * (carregados na hora e documentos do processo), e a resposta do cliente pelo
 * link «Responder com o documento assinado».
 *
 * Os cinco critérios de aceitação do card, o acesso por cargo (enviar e
 * anexar), os limites, o token (prazo, reutilização, retirada), o expurgo
 * RGPD e o interruptor nas Definições de Email.
 */
class ProcessClientEmailTest extends TestCase
{
    use MakesProcessEmailFixtures;
    use RefreshDatabase;

    private User $gc;
    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpProcessEmail();
        (new \Database\Seeders\EmailNotificationTypesSeeder())->run();
        Storage::fake('private');
        Mail::fake();
        Notification::fake();

        $this->gc = $this->staff('CreditTeamManager', 'gc.ana@lfimovida.pt');
        $this->consultant = $this->staff('Consultant', 'consultor.rui@lfimovida.pt');
        $this->consultant->forceFill(['is_interno' => true])->save();
    }

    /**
     * Processo de crédito com dois titulares e o consentimento de ambos.
     * $consent: signed | pending (2.º por assinar) | withdrawn.
     *
     * @return array{0: Proposal, 1: AccountHolder, 2: AccountHolder, 3: ProposalRgpdConsent}
     */
    private function process(string $stage = 'Banco Selecionado', string $consent = 'signed'): array
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->consultant->id,
            'credit_manager_id'  => $this->gc->id,
            'stage'              => $stage,
            'priority'           => 'media',
            'number'             => (string) random_int(5000, 9999),
        ]);
        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        $holders = [];
        $consents = [];
        foreach ([['Joana Martins', true, '245678913'], ['Pedro Martins', false, '245678921']] as $i => [$name, $first, $nif]) {
            $h = new AccountHolder();
            $h->forceFill([
                'funding_proposal_id' => $details->id,
                'name'                => $name,
                'email'               => strtolower(str_replace(' ', '.', $name)) . '@cliente.test',
                'phone_number'        => '912345678',
                'nif'                 => $nif,
                'first_holder'        => $first,
            ])->save();
            $holders[] = $h;

            $c = new ProposalRgpdConsent();
            $c->forceFill([
                'proposal_id'       => $proposal->id,
                'account_holder_id' => $h->id,
                'client_name'       => $name,
                'client_email'      => $h->email,
                'client_nif'        => $nif,
                'token'             => Str::random(48),
                'sent_at'           => now()->subDays(2),
                'signed_at'         => ($consent === 'pending' && $i === 1) ? null : now()->subDay(),
                'rejected_at'       => ($consent === 'withdrawn' && $i === 1) ? now() : null,
            ])->save();
            $consents[] = $c;
        }

        return [$proposal->fresh(), $holders[0], $holders[1], $consents[0]];
    }

    /** Um documento do processo, cifrado no disco privado. */
    private function processDocument(Proposal $proposal, ?AccountHolder $holder = null, array $extra = []): Document
    {
        $path = 'proposals/' . $proposal->id . '/documents/' . Str::uuid() . '.pdf';
        Storage::disk('private')->put($path, Crypt::encrypt($this->pdfBytes('PROCESSO')));

        return Document::create(array_merge([
            'name'              => 'Declaração IRS.pdf',
            'path'              => $path,
            'size'              => strlen($this->pdfBytes('PROCESSO')),
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder?->id,
            'document_type'     => 'other',
            'is_sensitive'      => true,
            'encrypted'         => true,
            'created_by'        => $this->gc->id,
        ], $extra));
    }

    private function upload(string $name = 'Abertura de conta.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $this->pdfBytes('BANCO'));
    }

    private function send(User $as, Proposal $p, array $over = [])
    {
        return $this->actingAs($as)->postJson(route('process.client-email.send', ['id' => $p->id]), $over + [
            'to'      => ['holder1'],
            'subject' => "Processo nº {$p->number} — Abertura de conta",
            'body'    => 'Segue em anexo o formulário de abertura de conta para assinar.',
        ]);
    }

    /** O token do link do titular (por omissão, o do link mais recente). */
    private function replyToken(?AccountHolder $holder = null): string
    {
        return ProcessClientEmailLink::query()
            ->when($holder, fn ($q) => $q->where('account_holder_id', $holder->id))
            ->latest('id')
            ->value('token');
    }

    // ------------------------------------------------------------------
    // Critério 1 — enviar com 2 anexos (um carregado, um do processo)
    // ------------------------------------------------------------------

    public function test_sends_to_the_first_holder_with_an_uploaded_file_and_a_process_document_and_records_it(): void
    {
        [$p, $h1] = $this->process();
        $doc = $this->processDocument($p, $h1);

        $this->send($this->gc, $p, [
            'files'        => [$this->upload()],
            'document_ids' => [$doc->id],
        ])->assertOk()->assertJson(['success' => true]);

        Mail::assertSent(ProcessClientEmailMail::class, function (ProcessClientEmailMail $m) use ($h1) {
            return $m->hasTo($h1->email)
                && count($m->attachments()) === 2
                && $m->replyUrl !== null
                && $m->hasFrom('gc.ana@lfimovida.pt');
        });
        Mail::assertSent(ProcessClientEmailMail::class, 1);

        $email = ProcessClientEmail::firstOrFail();
        $this->assertSame(ProcessClientEmail::STATUS_SENT, $email->status);
        $link = $email->links()->sole();
        $this->assertSame(64, strlen($link->token));
        $this->assertSame($h1->id, $link->account_holder_id);
        Mail::assertSent(ProcessClientEmailMail::class, fn ($m) => str_ends_with($m->replyUrl, '/resposta/' . $link->token));
        $this->assertSame(2, $email->attachments()->count());

        // O ficheiro carregado ficou no disco privado, cifrado, na pasta do processo.
        $upload = $email->attachments()->where('source', ProcessClientEmailAttachment::SOURCE_UPLOAD)->first();
        $this->assertStringStartsWith("proposals/{$p->id}/client-emails/", $upload->path);
        Storage::disk('private')->assertExists($upload->path);
        $this->assertStringNotContainsString('%PDF', Storage::disk('private')->get($upload->path));

        // «Emails enviados»: uma linha com o Message-ID.
        $log = ProposalEmailLog::where('proposal_id', $p->id)->where('email_type_key', 'process_client_email')->sole();
        $this->assertSame($h1->email, $log->recipient_email);
        $this->assertSame($link->message_id, $log->message_id);
        $this->assertNotNull($log->message_id);

        // «Email do processo»: o envio aparece no separador do cliente.
        $thread = $this->actingAs($this->gc)->getJson(route('process.email.thread', ['id' => $p->id]))->assertOk()->json();
        $item = collect($thread['items'])->firstWhere('client_email', true);
        $this->assertNotNull($item);
        $this->assertSame('client', $item['party']);
        $this->assertSame(2, $item['attachments_count']);

        // E o compositor lista-o, com o link à espera de resposta.
        $state = $this->actingAs($this->gc)->getJson(route('process.client-email.state', ['id' => $p->id]))->assertOk()->json();
        $this->assertSame('open', $state['emails'][0]['links'][0]['state']);
        $this->assertSame(2, $state['emails'][0]['attachments_count']);
    }

    public function test_each_holder_gets_his_own_email_and_link_and_the_consultant_copy_has_none(): void
    {
        [$p, $h1, $h2] = $this->process();

        $this->send($this->gc, $p, ['to' => ['holder1', 'holder2'], 'cc_consultant' => true])->assertOk();

        $t1 = $this->replyToken($h1);
        $t2 = $this->replyToken($h2);
        $this->assertNotSame($t1, $t2);

        Mail::assertSent(ProcessClientEmailMail::class, 3);
        // Cada titular: o seu email, só ele em Para, o SEU link.
        Mail::assertSent(ProcessClientEmailMail::class, fn ($m) => $m->hasTo($h1->email) && ! $m->hasTo($h2->email) && str_ends_with((string) $m->replyUrl, $t1) && $m->copyFor === null);
        Mail::assertSent(ProcessClientEmailMail::class, fn ($m) => $m->hasTo($h2->email) && ! $m->hasTo($h1->email) && str_ends_with((string) $m->replyUrl, $t2));
        // A cópia ao consultor: à parte, sem link nem token.
        Mail::assertSent(ProcessClientEmailMail::class, function ($m) use ($t1, $t2) {
            if (! $m->hasTo($this->consultant->email)) {
                return false;
            }
            $html = $m->render();

            return $m->replyUrl === null && $m->copyFor !== null
                && ! str_contains($html, $t1) && ! str_contains($html, $t2) && ! str_contains($html, '/resposta/');
        });
        Mail::assertNotSent(ProcessClientEmailMail::class, fn ($m) => $m->hasCc($this->consultant->email));

        $this->assertSame(3, ProposalEmailLog::where('email_type_key', 'process_client_email')->count());
        $this->assertSame(3, ProposalEmailLog::where('email_type_key', 'process_client_email')->whereNotNull('message_id')->distinct()->count('message_id'));
    }

    public function test_one_holder_failing_does_not_stop_the_other(): void
    {
        [$p, $h1, $h2] = $this->process();
        Mail::shouldReceive('send')->andReturnUsing(function ($m) use ($h1) {
            if ($m->hasTo($h1->email)) {
                throw new \RuntimeException('550 mailbox unavailable');
            }
        });

        $res = $this->send($this->gc, $p, ['to' => ['holder1', 'holder2']])->assertOk();
        $this->assertStringContainsString('Não saiu para Joana Martins', $res->json('warning'));

        $this->assertNull(ProcessClientEmailLink::where('account_holder_id', $h1->id)->value('token'));
        $this->assertNotNull(ProcessClientEmailLink::where('account_holder_id', $h2->id)->value('token'));
        $this->assertSame(1, ProposalEmailLog::where('email_type_key', ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE)->count());
    }

    public function test_the_subject_is_prefilled_with_the_process_number(): void
    {
        [$p] = $this->process();

        $state = $this->actingAs($this->gc)->getJson(route('process.client-email.state', ['id' => $p->id]))->assertOk()->json();
        $this->assertSame("Processo nº {$p->number} — ", $state['subject_default']);
        $this->assertNull($state['refusal']);
        $this->assertSame('1.º titular', $state['recipients']['holder1']['label']);
    }

    // ------------------------------------------------------------------
    // Critério 2 — o cliente responde pelo link com um PDF
    // ------------------------------------------------------------------

    public function test_client_reply_through_the_link_lands_as_a_pending_document_and_notifies_the_manager(): void
    {
        [$p, $h1] = $this->process();
        $this->send($this->gc, $p)->assertOk();
        $token = $this->replyToken();

        auth()->logout();
        $this->get(route('public.client-email-reply.show', ['token' => $token]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Public/ClientEmailReply')->where('state', 'open'));

        $this->post(route('public.client-email-reply.upload', ['token' => $token]), [
            'files' => [UploadedFile::fake()->createWithContent('formulario-assinado.pdf', $this->pdfBytes('ASSINADO'))],
        ])->assertRedirect(route('public.client-email-reply.show', ['token' => $token]));

        $doc = Document::where('proposal_id', $p->id)->where('document_type', 'client_signed_reply')->sole();
        $this->assertSame('Documento assinado — formulario-assinado.pdf', $doc->name);
        $this->assertSame('pending', $doc->review_status);
        $this->assertNull($doc->created_by);
        $this->assertSame($h1->id, $doc->account_holder_id);
        $this->assertTrue((bool) $doc->encrypted);
        Storage::disk('private')->assertExists($doc->path);

        $this->assertSame(1, ProcessClientEmailLink::first()->files_count);
        // A etapa não muda.
        $this->assertSame('Banco Selecionado', $p->fresh()->stage);

        Notification::assertSentTo($this->gc, FundingDocumentsSubmittedNotification::class, function ($n) {
            $mail = $n->toMail($this->gc);

            return str_contains($mail->subject, 'documento assinado');
        });

        // A gestora vê-o pendente no compositor e valida-o pelo caminho que já existe.
        $state = $this->actingAs($this->gc)->getJson(route('process.client-email.state', ['id' => $p->id]))->json();
        $this->assertSame('open', $state['emails'][0]['links'][0]['state']);
        $this->assertSame(1, $state['emails'][0]['links'][0]['files_count']);
        $this->assertSame('pending', $state['emails'][0]['links'][0]['documents'][0]['review_status']);
        $this->assertTrue($state['can_validate']);
    }

    // ------------------------------------------------------------------
    // Critério 3 — processo fechado ou sem RGPD aceite: recusado, nada enviado
    // ------------------------------------------------------------------

    public static function refusedProcesses(): array
    {
        return [
            'Cancelado'           => ['Cancelado', 'signed', 'O processo está fechado'],
            'Escriturado'         => ['Escriturado', 'signed', 'O processo está fechado'],
            'Descontinuado'       => ['Descontinuado', 'signed', 'O processo está fechado'],
            '2.º titular por assinar' => ['Banco Selecionado', 'pending', 'O consentimento RGPD não está aceite'],
            'RGPD retirado'       => ['Banco Selecionado', 'withdrawn', 'O consentimento RGPD não está aceite'],
        ];
    }

    #[DataProvider('refusedProcesses')]
    public function test_closed_or_unconsented_process_refuses_with_a_clear_message_and_sends_nothing(string $stage, string $consent, string $message): void
    {
        [$p, $h1] = $this->process($stage, $consent);

        $res = $this->send($this->gc, $p, ['files' => [$this->upload()]])->assertStatus(422);
        $this->assertStringContainsString($message, $res->json('errors.send.0'));

        Mail::assertNothingSent();
        $this->assertSame(0, ProcessClientEmail::count());
        $this->assertSame(0, ProposalEmailLog::where('email_type_key', 'process_client_email')->count());
        $this->assertSame([], Storage::disk('private')->allFiles("proposals/{$p->id}/client-emails"));

        $state = $this->actingAs($this->gc)->getJson(route('process.client-email.state', ['id' => $p->id]))->json();
        $this->assertStringContainsString($message, $state['refusal']);
    }

    /**
     * A retirada termina logo a seguir à primeira leitura do controlador: o
     * modelo em memória ainda diz «vivo», a base de dados já diz «Recusado
     * RGPD». A segunda guarda, debaixo do bloqueio, é a que recusa.
     */
    private function withdrawRightAfterTheControllerReads(Proposal $proposal, string $controller): void
    {
        $done = false;
        Proposal::retrieved(function (Proposal $read) use (&$done, $proposal, $controller) {
            if ($done || $read->id !== $proposal->id) {
                return;
            }
            $fromController = collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 80))
                ->contains(fn ($frame) => ($frame['class'] ?? null) === $controller);
            if ($fromController) {
                $done = true;
                \Illuminate\Support\Facades\DB::table('proposals')->where('id', $proposal->id)->update(['stage' => 'Recusado RGPD']);
            }
        });
    }

    public function test_a_withdrawal_landing_mid_send_writes_and_sends_nothing(): void
    {
        [$p] = $this->process();
        $this->withdrawRightAfterTheControllerReads($p, \App\Http\Controllers\ProcessClientEmailController::class);

        $this->send($this->gc, $p, ['files' => [$this->upload()]])->assertStatus(422);

        Mail::assertNothingSent();
        $this->assertSame(0, ProcessClientEmail::count());
        $this->assertSame([], Storage::disk('private')->allFiles("proposals/{$p->id}/client-emails"));
    }

    public function test_a_withdrawal_landing_mid_reply_stores_nothing(): void
    {
        [$p] = $this->process();
        $this->send($this->gc, $p)->assertOk();
        $token = $this->replyToken();

        $this->withdrawRightAfterTheControllerReads($p, \App\Http\Controllers\ProcessClientEmailReplyController::class);
        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => [$this->upload()]])->assertNotFound();

        $this->assertSame(0, Document::where('document_type', 'client_signed_reply')->count());
        $this->assertSame([], Storage::disk('private')->allFiles("proposals/{$p->id}/client-emails"));
    }

    public function test_settings_type_off_refuses_and_sends_nothing(): void
    {
        [$p] = $this->process();
        $type = EmailNotificationType::where('key', ProcessClientEmailService::TYPE_KEY)->firstOrFail();
        EmailNotificationSetting::where('email_notification_type_id', $type->id)->update(['is_enabled' => false]);

        $res = $this->send($this->gc, $p)->assertStatus(422);
        $this->assertStringContainsString('Definições de Email', $res->json('errors.send.0'));
        Mail::assertNothingSent();
        $this->assertSame(0, ProcessClientEmail::count());
    }

    public function test_the_migration_seeds_the_settings_type_switched_on(): void
    {
        $type = EmailNotificationType::where('key', ProcessClientEmailService::TYPE_KEY)->firstOrFail();
        $this->assertSame('Email ao cliente a partir do processo', $type->name);
        $this->assertTrue((bool) $type->setting->is_enabled);
        $this->assertSame([], $type->setting->recipient_roles);
    }

    // ------------------------------------------------------------------
    // Critério 4 + acesso por cargo
    // ------------------------------------------------------------------

    public function test_consultant_creator_can_write_but_cannot_attach_process_documents(): void
    {
        [$p, $h1] = $this->process();
        $doc = $this->processDocument($p, $h1);

        $state = $this->actingAs($this->consultant)->getJson(route('process.client-email.state', ['id' => $p->id]))->assertOk()->json();
        $this->assertFalse($state['can_attach_documents']);
        $this->assertSame([], $state['documents']);

        $this->send($this->consultant, $p, ['document_ids' => [$doc->id], 'files' => [$this->upload()]])->assertForbidden();
        Mail::assertNothingSent();
        $this->assertSame(0, ProcessClientEmail::count());
        $this->assertSame([], Storage::disk('private')->allFiles("proposals/{$p->id}/client-emails"));

        // Um ficheiro carregado na hora também não: ficheiros ao cliente seguem
        // a regra dos documentos, como o anexo de WhatsApp nas notas.
        $this->send($this->consultant, $p, ['files' => [$this->upload()]])->assertForbidden();
        Mail::assertNothingSent();
        $this->assertSame([], Storage::disk('private')->allFiles("proposals/{$p->id}/client-emails"));

        // Só texto: o consultor do processo escreve ao cliente (já o fazia pelas notas).
        $this->send($this->consultant, $p)->assertOk();
        Mail::assertSent(ProcessClientEmailMail::class, fn ($m) => $m->attachments() === []);
    }

    /** Revisão A, ronda 3: a retirada relê-se antes de CADA linha do registo. */
    public function test_a_withdrawal_landing_between_two_log_rows_scrubs_the_second(): void
    {
        [$p, $h1, $h2] = $this->process();
        $done = false;
        ProposalEmailLog::created(function (ProposalEmailLog $log) use (&$done, $p) {
            if (! $done && (int) $log->proposal_id === (int) $p->id) {
                $done = true;
                \Illuminate\Support\Facades\DB::table('proposals')->where('id', $p->id)->update(['stage' => 'Recusado RGPD']);
            }
        });

        $this->send($this->gc, $p, ['to' => ['holder1', 'holder2']])->assertOk();

        $this->assertSame(1, ProposalEmailLog::where('recipient_email', $h1->email)->count());
        $this->assertSame(0, ProposalEmailLog::where('recipient_email', $h2->email)->count());
        $second = ProposalEmailLog::where('proposal_id', $p->id)->orderByDesc('id')->first();
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $second->recipient_email);
        $this->assertNull($second->message_id);
    }

    public function test_an_unsubmitted_client_upload_is_neither_offered_nor_attachable(): void
    {
        [$p, $h1] = $this->process();
        $slot = \App\Models\FundingRequiredDocument::create(['financing_type' => 'Crédito Pessoal', 'title' => 'Recibos de vencimento', 'order' => 1, 'is_required' => true, 'is_per_holder' => true]);
        $staging = $this->processDocument($p, $h1, ['funding_required_document_id' => $slot->id, 'submitted_at' => null, 'created_by' => null]);
        $submitted = $this->processDocument($p, $h1, ['funding_required_document_id' => $slot->id, 'submitted_at' => now(), 'created_by' => null]);

        $ids = array_column($this->actingAs($this->gc)->getJson(route('process.client-email.state', ['id' => $p->id]))->json('documents'), 'id');
        $this->assertContains($submitted->id, $ids);
        $this->assertNotContains($staging->id, $ids);
        $this->send($this->gc, $p, ['document_ids' => [$staging->id]])->assertForbidden();
        Mail::assertNothingSent();
    }

    public function test_a_withdrawal_landing_between_the_commit_and_the_send_leaves_no_personal_data(): void
    {
        [$p, $h1, $h2] = $this->process();
        // A retirada termina enquanto o 1.º email está a sair.
        Mail::shouldReceive('send')->once()->andReturnUsing(function () use ($p) {
            \Illuminate\Support\Facades\DB::table('proposals')->where('id', $p->id)->update(['stage' => 'Recusado RGPD']);
        });

        $res = $this->send($this->gc, $p, ['to' => ['holder1', 'holder2'], 'cc_consultant' => true])->assertOk();
        $this->assertStringContainsString('retirado a meio do envio', $res->json('warning'));

        // O que saiu fica registado com o que o expurgo deixaria: sem
        // assunto, sem endereço, sem texto, sem Message-ID.
        $logs = ProposalEmailLog::where('proposal_id', $p->id)->get();
        $this->assertCount(1, $logs);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $logs[0]->recipient_email);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $logs[0]->subject);
        $this->assertArrayNotHasKey('body_preview', $logs[0]->context ?? []);
        $this->assertNull($logs[0]->message_id);
        foreach ([$h1->email, $h2->email] as $address) {
            $this->assertSame(0, ProposalEmailLog::where('recipient_email', $address)->count());
        }
        // O 2.º titular e a cópia já não saíram; o link dele não abre.
        $this->assertNull(ProcessClientEmailLink::where('account_holder_id', $h2->id)->value('token'));
        $this->assertNull(ProcessClientEmailLink::where('account_holder_id', $h2->id)->value('error'));
    }

    public static function roleMatrix(): array
    {
        // [cargo, relação com o processo, pode escrever, pode anexar documentos]
        return [
            'CEO'                         => ['CEO', 'none', true, true],
            'Super Gestora'               => ['CreditManager', 'none', true, true],
            'Gestora atribuída'           => ['CreditTeamManager', 'assigned', true, true],
            'Outra Gestora'               => ['CreditTeamManager', 'none', false, false],
            'Consultor criador'           => ['Consultant', 'creator', true, false],
            'Outro consultor'             => ['Consultant', 'none', false, false],
        ];
    }

    #[DataProvider('roleMatrix')]
    public function test_access_per_role(string $role, string $relation, bool $canWrite, bool $canAttach): void
    {
        [$p, $h1] = $this->process();
        $doc = $this->processDocument($p, $h1);

        $user = match ($relation) {
            'assigned' => $this->gc,
            'creator'  => $this->consultant,
            default    => tap($this->staff($role, Str::random(8) . '@lfimovida.pt'), fn ($u) => $u->forceFill(['is_interno' => true])->save()),
        };

        $state = $this->actingAs($user)->getJson(route('process.client-email.state', ['id' => $p->id]));
        if (! $canWrite) {
            $state->assertForbidden();
            $this->send($user, $p)->assertForbidden();
            $this->send($user, $p, ['document_ids' => [$doc->id]])->assertForbidden();
            Mail::assertNothingSent();

            return;
        }

        $state->assertOk();
        $this->assertSame($canAttach, $state->json('can_attach_documents'));
        $this->assertSame($canAttach ? [$doc->id] : [], array_column($state->json('documents'), 'id'));

        $withDoc = $this->send($user, $p, ['document_ids' => [$doc->id]]);
        if ($canAttach) {
            $withDoc->assertOk();
            Mail::assertSent(ProcessClientEmailMail::class, fn ($m) => count($m->attachments()) === 1);
        } else {
            $withDoc->assertForbidden();
            Mail::assertNothingSent();
        }
    }

    public function test_a_document_of_another_process_cannot_be_attached(): void
    {
        [$p] = $this->process();
        [$other, $otherHolder] = $this->process();
        $foreign = $this->processDocument($other, $otherHolder);

        $this->send($this->gc, $p, ['document_ids' => [$foreign->id]])->assertForbidden();
        Mail::assertNothingSent();
    }

    public function test_identity_documents_follow_the_identity_rule(): void
    {
        [$p, $h1] = $this->process();
        $cc = $this->processDocument($p, $h1, ['document_type' => 'cc', 'identity_document_type' => 'cc', 'proposal_id' => null, 'name' => 'cc.pdf']);
        $plain = $this->processDocument($p, $h1);

        // A gestora atribuída pode (IdentityDocumentAccess: os processos dela).
        $this->send($this->gc, $p, ['document_ids' => [$cc->id]])->assertOk();

        // Um Diretor de Equipa da estrutura vê o processo e é interno, mas o CC
        // de um cliente de crédito é-lhe recusado — a regra única do LF-100415 —
        // e, desde a LF-100446, os outros documentos também: a caixa não decide.
        $director = $this->staff('TeamDirector', 'diretor@lfimovida.pt');
        $director->forceFill(['is_interno' => true])->save();
        $this->consultant->forceFill(['supervisor_id' => $director->id])->save();
        $docIds = array_column(
            $this->actingAs($director)->getJson(route('process.client-email.state', ['id' => $p->id]))->assertOk()->json('documents'),
            'id'
        );
        $this->assertNotContains($plain->id, $docIds);
        $this->assertNotContains($cc->id, $docIds);
        $this->send($director, $p, ['document_ids' => [$cc->id]])->assertForbidden();
        $this->send($director, $p, ['document_ids' => [$plain->id]])->assertForbidden();
    }

    public function test_consultant_in_copy_blocks_process_documents_he_cannot_see(): void
    {
        [$p, $h1] = $this->process();
        $doc = $this->processDocument($p, $h1);

        $res = $this->send($this->gc, $p, ['document_ids' => [$doc->id], 'cc_consultant' => true])->assertStatus(422);
        $this->assertStringContainsString('consultor não pode ver', $res->json('errors.cc_consultant.0'));
        Mail::assertNothingSent();
    }

    // ------------------------------------------------------------------
    // Limites — 10 MB por ficheiro, 20 MB no total, PDF/JPG/PNG
    // ------------------------------------------------------------------

    public function test_a_file_over_10_mb_is_refused(): void
    {
        [$p] = $this->process();
        $this->send($this->gc, $p, ['files' => [UploadedFile::fake()->create('grande.pdf', 10241, 'application/pdf')]])
            ->assertStatus(422)->assertJsonValidationErrors('files.0');
        Mail::assertNothingSent();
    }

    public function test_a_file_of_exactly_10_mb_goes(): void
    {
        [$p] = $this->process();
        $this->send($this->gc, $p, ['files' => [UploadedFile::fake()->create('limite.pdf', 10240, 'application/pdf')]])->assertOk();
        Mail::assertSent(ProcessClientEmailMail::class, 1);
    }

    public function test_more_than_20_mb_in_total_is_refused(): void
    {
        [$p] = $this->process();
        $files = [
            UploadedFile::fake()->create('a.pdf', 9000, 'application/pdf'),
            UploadedFile::fake()->create('b.pdf', 9000, 'application/pdf'),
            UploadedFile::fake()->create('c.pdf', 3000, 'application/pdf'),
        ];
        $res = $this->send($this->gc, $p, ['files' => $files])->assertStatus(422);
        $this->assertStringContainsString('20 MB', $res->json('errors.files.0'));
        Mail::assertNothingSent();
        $this->assertSame(0, ProcessClientEmail::count());
    }

    public function test_only_pdf_jpg_png_are_accepted(): void
    {
        [$p] = $this->process();
        foreach ([['notas.txt', 'text/plain'], ['macro.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'], ['x.exe', 'application/x-msdownload']] as [$name, $mime]) {
            $this->send($this->gc, $p, ['files' => [UploadedFile::fake()->create($name, 10, $mime)]])
                ->assertStatus(422)->assertJsonValidationErrors('files.0');
        }
        $this->send($this->gc, $p, ['files' => [UploadedFile::fake()->image('foto.jpg'), UploadedFile::fake()->image('scan.png')]])->assertOk();
        Mail::assertSent(ProcessClientEmailMail::class, fn ($m) => count($m->attachments()) === 2);
    }

    public function test_a_holder_without_a_valid_email_is_refused(): void
    {
        [$p, $h1] = $this->process();
        $h1->forceFill(['email' => 'sem email'])->save();

        $res = $this->send($this->gc, $p)->assertStatus(422);
        $this->assertStringContainsString('não tem um email válido', $res->json('errors.to.0'));
        Mail::assertNothingSent();
    }

    // ------------------------------------------------------------------
    // O link de resposta: prazo, uma resposta, retirada, processo fechado
    // ------------------------------------------------------------------

    /**
     * O caso da Liliana: dois titulares, cada um assina a sua página. A
     * resposta da Joana não fecha a porta ao Pedro, e cada documento fica no
     * titular que o enviou.
     */
    public function test_both_holders_reply_through_their_own_links_and_documents_land_on_the_right_holder(): void
    {
        [$p, $h1, $h2] = $this->process();
        $this->send($this->gc, $p, ['to' => ['holder1', 'holder2']])->assertOk();

        $this->post(route('public.client-email-reply.upload', ['token' => $this->replyToken($h1)]), ['files' => [$this->upload('joana.pdf')]])->assertSessionHasNoErrors();
        $this->get(route('public.client-email-reply.show', ['token' => $this->replyToken($h2)]))
            ->assertInertia(fn ($page) => $page->where('state', 'open')->where('received', []));
        $this->post(route('public.client-email-reply.upload', ['token' => $this->replyToken($h2)]), ['files' => [$this->upload('pedro.pdf')]])->assertSessionHasNoErrors();

        $this->assertSame($h1->id, Document::where('name', 'Documento assinado — joana.pdf')->value('account_holder_id'));
        $this->assertSame($h2->id, Document::where('name', 'Documento assinado — pedro.pdf')->value('account_holder_id'));
        Notification::assertSentToTimes($this->gc, FundingDocumentsSubmittedNotification::class, 2);
    }

    /** Revisão A, ronda 3: o 2.º titular removido não deixa um link vivo. */
    public function test_removing_the_second_holder_closes_his_link(): void
    {
        [$p, $h1, $h2] = $this->process();
        $h2->forceFill(['added_at' => now()->subDay()])->save();
        $this->send($this->gc, $p, ['to' => ['holder1', 'holder2']])->assertOk();
        $token = $this->replyToken($h2);
        $other = $this->replyToken($h1);

        \App\Services\SecondHolderService::remove($p->fresh(), $h2->fresh(), $this->gc);

        $link = ProcessClientEmailLink::where('account_holder_id', $h2->id)->sole();
        $this->assertNull($link->token);
        $this->assertNotNull($link->closed_at);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $link->recipient_email);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $link->recipient_name);
        $this->assertSame($h1->email, ProcessClientEmailLink::where('account_holder_id', $h1->id)->value('recipient_email'));
        $this->get(route('public.client-email-reply.show', ['token' => $token]))->assertNotFound();
        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => [$this->upload()]])->assertNotFound();
        $this->assertSame(0, Document::where('document_type', 'client_signed_reply')->count());

        // O link do 1.º titular não é tocado.
        $this->assertSame($other, ProcessClientEmailLink::where('account_holder_id', $h1->id)->value('token'));
        $this->assertNull(ProcessClientEmailLink::where('account_holder_id', $h1->id)->value('closed_at'));
    }

    /**
     * LF-100487 (ronda 2): o 2.º titular removido não fica nos três sítios do
     * email ao cliente que não são o link dele. Fica o registo do envio.
     */
    public function test_removing_the_second_holder_purges_him_from_recipients_log_and_failure_rows(): void
    {
        [$p, $h1, $h2] = $this->process();
        $h2->forceFill(['added_at' => now()->subDay()])->save();
        $this->send($this->gc, $p, ['to' => ['holder1', 'holder2']])->assertOk();
        foreach ([$h1, $h2] as $h) {
            \App\Models\ProposalEmailLog::create([
                'proposal_id' => $p->id, 'email_type_key' => \App\Models\ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE,
                'recipient_email' => $h->email, 'recipient_name' => $h->name, 'subject' => 'x',
                'context' => ['failed' => true, 'attempted_type_key' => 'process_client_email', 'holder_id' => $h->id],
                'sent_at' => now(),
            ]);
        }
        $ph = RgpdConsentWithdrawalService::PURGED_PLACEHOLDER;
        $email = ProcessClientEmail::where('proposal_id', $p->id)->sole();
        $sentAt = $email->sent_at;
        $logCount = \App\Models\ProposalEmailLog::where('proposal_id', $p->id)->count();

        \App\Services\SecondHolderService::remove($p->fresh(), $h2->fresh(), $this->gc);

        // (1) recipients JSON
        $rec = collect($email->fresh()->recipients);
        $r2 = $rec->firstWhere('holder_id', $h2->id);
        $this->assertSame($ph, $r2['email']);
        $this->assertSame($ph, $r2['name']);
        $this->assertSame($h1->email, $rec->firstWhere('holder_id', $h1->id)['email']);
        // (2) «Emails enviados» log rows
        $logs = \App\Models\ProposalEmailLog::where('proposal_id', $p->id)->where('email_type_key', ProcessClientEmailService::TYPE_KEY)->get();
        $this->assertCount(1, $logs->where('recipient_email', $ph));
        $this->assertSame($ph, $logs->where('recipient_email', $ph)->first()->recipient_name);
        $this->assertCount(1, $logs->where('recipient_email', $h1->email));
        // (3) failure rows
        $failed = \App\Models\ProposalEmailLog::where('email_type_key', \App\Models\ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE)->where('proposal_id', $p->id)->get();
        $this->assertCount(1, $failed->where('recipient_email', $ph));
        $this->assertCount(1, $failed->where('recipient_email', $h1->email));
        // the send history stays
        $this->assertSame($logCount, \App\Models\ProposalEmailLog::where('proposal_id', $p->id)->count());
        $this->assertSame(ProcessClientEmail::STATUS_SENT, $email->fresh()->status);
        $this->assertEquals($sentAt, $email->fresh()->sent_at);

        // Both screens render the placeholder without breaking.
        $state = $this->actingAs($this->gc)->getJson(route('process.client-email.state', ['id' => $p->id]))->assertOk()->json();
        $this->assertStringContainsString($ph, json_encode($state));
        $this->actingAs($this->gc)->getJson(route('process.email.thread', ['id' => $p->id]))->assertOk();
    }

    /** E mesmo que o titular desapareça por outro caminho, nada cai no 1.º titular. */
    public function test_a_link_whose_holder_left_the_process_never_falls_back_to_the_first_holder(): void
    {
        [$p, $h1, $h2] = $this->process();
        $this->send($this->gc, $p, ['to' => ['holder2']])->assertOk();
        $token = $this->replyToken($h2);

        \Illuminate\Support\Facades\DB::table('account_holders')->where('id', $h2->id)->delete();

        $this->get(route('public.client-email-reply.show', ['token' => $token]))->assertNotFound();
        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => [$this->upload()]])->assertNotFound();
        $this->assertSame(0, Document::where('account_holder_id', $h1->id)->where('document_type', 'client_signed_reply')->count());
        $this->assertSame(0, Document::where('document_type', 'client_signed_reply')->count());
    }

    public function test_the_same_link_accepts_a_second_reply_and_says_what_it_already_has(): void
    {
        [$p] = $this->process();
        $this->send($this->gc, $p)->assertOk();
        $token = $this->replyToken();

        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => [$this->upload('um.pdf')]])->assertSessionHasNoErrors();
        $this->get(route('public.client-email-reply.show', ['token' => $token]))
            ->assertInertia(fn ($page) => $page->where('state', 'open')->where('received', ['um.pdf']));
        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => [$this->upload('dois.pdf')]])->assertSessionHasNoErrors();

        $this->assertSame(2, Document::where('document_type', 'client_signed_reply')->count());
        $this->assertSame(2, ProcessClientEmailLink::first()->files_count);
        $this->get(route('public.client-email-reply.show', ['token' => $token]))
            ->assertInertia(fn ($page) => $page->where('state', 'open')->where('received', ['um.pdf', 'dois.pdf']));
    }

    public function test_a_reply_takes_at_most_five_files(): void
    {
        [$p] = $this->process();
        $this->send($this->gc, $p)->assertOk();
        $token = $this->replyToken();

        $six = array_map(fn ($i) => $this->upload("p{$i}.pdf"), range(1, 6));
        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => $six])->assertSessionHasErrors('files');
        $this->assertSame(0, Document::where('document_type', 'client_signed_reply')->count());

        $five = array_map(fn ($i) => $this->upload("p{$i}.pdf"), range(1, 5));
        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => $five])->assertSessionHasNoErrors();
        $this->assertSame(5, Document::where('document_type', 'client_signed_reply')->count());
    }

    public function test_a_link_stops_at_its_file_ceiling(): void
    {
        [$p] = $this->process();
        $this->send($this->gc, $p)->assertOk();
        $token = $this->replyToken();
        ProcessClientEmailLink::query()->update(['files_count' => ProcessClientEmailLink::MAX_LINK_FILES - 1]);

        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => [$this->upload('a.pdf'), $this->upload('b.pdf')]])
            ->assertSessionHasErrors('files');
        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => [$this->upload('a.pdf')]])->assertSessionHasNoErrors();
        $this->get(route('public.client-email-reply.show', ['token' => $token]))->assertInertia(fn ($page) => $page->where('state', 'full'));
        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => [$this->upload('c.pdf')]])->assertSessionHasErrors('files');
        $this->assertSame(1, Document::where('document_type', 'client_signed_reply')->count());
    }

    public function test_the_manager_closes_a_link_and_it_accepts_nothing_more(): void
    {
        [$p] = $this->process();
        $this->send($this->gc, $p)->assertOk();
        $token = $this->replyToken();
        $linkId = ProcessClientEmailLink::value('id');

        // O consultor escreve ao cliente mas não fecha links.
        $this->actingAs($this->consultant)->postJson(route('process.client-email.close-link', ['id' => $p->id, 'linkId' => $linkId]))->assertForbidden();
        $this->actingAs($this->gc)->postJson(route('process.client-email.close-link', ['id' => $p->id, 'linkId' => $linkId]))->assertOk();

        auth()->logout();
        $this->get(route('public.client-email-reply.show', ['token' => $token]))->assertInertia(fn ($page) => $page->where('state', 'closed'));
        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => [$this->upload()]])->assertSessionHasErrors('files');
        $this->assertSame(0, Document::where('document_type', 'client_signed_reply')->count());

        // Um link de outro processo não se fecha por este.
        [$other] = $this->process();
        $this->send($this->gc, $other)->assertOk();
        $otherLink = ProcessClientEmailLink::where('proposal_id', $other->id)->value('id');
        $this->actingAs($this->gc)->postJson(route('process.client-email.close-link', ['id' => $p->id, 'linkId' => $otherLink]))->assertNotFound();
    }

    public function test_a_double_click_is_in_progress_and_a_failed_send_releases_the_claim(): void
    {
        [$p] = $this->process();
        $calls = 0;
        // 1.ª tentativa: o servidor recusa. As seguintes saem.
        Mail::shouldReceive('send')->times(2)->andReturnUsing(function () use (&$calls) {
            if (++$calls === 1) {
                throw new \RuntimeException('Connection refused');
            }
        });
        $this->send($this->gc, $p)->assertStatus(422);

        // A reserva foi largada: a nova tentativa sai.
        $this->send($this->gc, $p)->assertOk()->assertJson(['success' => true]);

        // E um segundo pedido igual, logo a seguir, ouve «em curso» — não «enviado» —
        // e não chega ao servidor de email (times(2) acima).
        $res = $this->send($this->gc, $p)->assertStatus(409);
        $this->assertTrue($res->json('in_progress'));
        $this->assertStringContainsString('envio em curso', $res->json('message'));
        $this->assertSame(2, $calls);
    }

    public function test_an_expired_link_accepts_nothing(): void
    {
        [$p] = $this->process();
        $this->send($this->gc, $p)->assertOk();
        $token = $this->replyToken();

        $this->travel(ProcessClientEmailLink::REPLY_DAYS + 1)->days();

        $this->get(route('public.client-email-reply.show', ['token' => $token]))
            ->assertInertia(fn ($page) => $page->where('state', 'expired'));
        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => [$this->upload()]])
            ->assertSessionHasErrors('files');
        $this->assertSame(0, Document::where('document_type', 'client_signed_reply')->count());
    }

    public function test_a_link_still_inside_its_deadline_accepts(): void
    {
        [$p] = $this->process();
        $this->send($this->gc, $p)->assertOk();
        $token = $this->replyToken();

        $this->travel(ProcessClientEmailLink::REPLY_DAYS - 1)->days();
        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => [$this->upload()]])->assertSessionHasNoErrors();
        $this->assertSame(1, Document::where('document_type', 'client_signed_reply')->count());
    }

    public function test_a_closed_process_link_accepts_nothing(): void
    {
        [$p] = $this->process();
        $this->send($this->gc, $p)->assertOk();
        $token = $this->replyToken();
        $p->forceFill(['stage' => 'Cancelado'])->save();

        $this->get(route('public.client-email-reply.show', ['token' => $token]))
            ->assertInertia(fn ($page) => $page->where('state', 'closed'));
        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => [$this->upload()]])
            ->assertSessionHasErrors('files');
        $this->assertSame(0, Document::where('document_type', 'client_signed_reply')->count());
    }

    public function test_unknown_token_is_404_and_reply_files_are_limited(): void
    {
        $this->get(route('public.client-email-reply.show', ['token' => Str::random(64)]))->assertNotFound();

        [$p] = $this->process();
        $this->send($this->gc, $p)->assertOk();
        $token = $this->replyToken();

        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => [UploadedFile::fake()->create('virus.exe', 5, 'application/x-msdownload')]])
            ->assertSessionHasErrors('files.0');
        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => [UploadedFile::fake()->create('grande.pdf', 10241, 'application/pdf')]])
            ->assertSessionHasErrors('files.0');
        $this->assertSame(0, Document::where('document_type', 'client_signed_reply')->count());
        $this->assertSame(0, ProcessClientEmailLink::first()->files_count);
    }

    // ------------------------------------------------------------------
    // Critério 5 — expurgo RGPD dos anexos
    // ------------------------------------------------------------------

    public function test_withdrawal_purges_uploaded_attachments_replies_text_and_kills_the_link(): void
    {
        [$p, $h1, , $consent] = $this->process();
        $kept = $this->process();
        $this->send($this->gc, $p, ['files' => [$this->upload()]])->assertOk();
        $this->send($this->gc, $kept[0], ['files' => [$this->upload()]])->assertOk();
        $token = ProcessClientEmailLink::where('proposal_id', $p->id)->value('token');
        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => [$this->upload('assinado.pdf')]])->assertSessionHasNoErrors();

        $reply = Document::where('proposal_id', $p->id)->where('document_type', 'client_signed_reply')->sole();
        $uploadPath = ProcessClientEmailAttachment::where('proposal_id', $p->id)->where('source', 'upload')->value('path');
        Storage::disk('private')->assertExists([$uploadPath, $reply->path]);

        $result = RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);

        Storage::disk('private')->assertMissing([$uploadPath, $reply->path]);
        $this->assertSame([], Storage::disk('private')->allFiles("proposals/{$p->id}/client-emails"));

        $email = ProcessClientEmail::where('proposal_id', $p->id)->sole();
        $this->assertNotNull($email->purged_at);
        $link = ProcessClientEmailLink::where('proposal_id', $p->id)->sole();
        $this->assertNull($link->token);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $link->recipient_email);
        $this->assertNotNull($link->closed_at);
        $this->assertNull($email->body);
        $this->assertNull($email->recipients);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $email->subject);
        $this->assertSame(0, ProcessClientEmailAttachment::where('proposal_id', $p->id)->whereNotNull('original_name')->count());
        $this->assertNotNull($reply->fresh()->purged_at);

        // O link morre com a retirada.
        $this->get(route('public.client-email-reply.show', ['token' => $token]))->assertNotFound();

        // O outro processo não é tocado.
        $other = ProcessClientEmail::where('proposal_id', $kept[0]->id)->sole();
        $this->assertNull($other->purged_at);
        Storage::disk('private')->assertExists(ProcessClientEmailAttachment::where('proposal_id', $kept[0]->id)->value('path'));
    }

    public function test_withdrawal_purges_the_consultant_cc_copy_row_address_and_name(): void
    {
        [$p, , , $consent] = $this->process();
        $this->send($this->gc, $p, ['to' => ['holder1'], 'cc_consultant' => true])->assertOk();
        $copy = ProposalEmailLog::where('proposal_id', $p->id)->where('recipient_email', $this->consultant->email)->first();
        $this->assertNotNull($copy, 'a cópia ao consultor ficou registada');

        $result = RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);

        $this->assertSame(0, ProposalEmailLog::where('proposal_id', $p->id)->where('recipient_email', $this->consultant->email)->count());
        $copy = $copy->fresh();
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $copy->recipient_email);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $copy->recipient_name);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $copy->subject);
        $this->assertStringNotContainsString($this->consultant->name, json_encode(ProposalEmailLog::where('proposal_id', $p->id)->get()->toArray()));
    }

    public function test_a_withdrawal_mid_send_also_scrubs_the_consultant_cc_row(): void
    {
        [$p] = $this->process();
        \Illuminate\Support\Facades\DB::table('proposals')->where('id', $p->id)->update(['stage' => 'Recusado RGPD']);
        $email = ProcessClientEmail::create(['proposal_id' => $p->id, 'subject' => 'x', 'body' => 'y', 'status' => 'sent']);
        $m = new \ReflectionMethod(\App\Http\Controllers\ProcessClientEmailController::class, 'logSent');
        $m->setAccessible(true);
        $m->invoke(null, $p, $email, ['email' => $this->consultant->email, 'name' => $this->consultant->name, 'cc' => true], 0, null, true);

        $row = ProposalEmailLog::where('proposal_id', $p->id)->sole();
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $row->recipient_email);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $row->recipient_name);
    }

    public function test_a_failed_send_leaves_no_files_and_a_red_line(): void
    {
        [$p, $h1] = $this->process();
        Mail::shouldReceive('send')->andThrow(new \RuntimeException('Connection refused'));

        $res = $this->send($this->gc, $p, ['files' => [$this->upload()]])->assertStatus(422);
        $this->assertStringContainsString('NÃO foi enviado', $res->json('errors.send.0'));

        $email = ProcessClientEmail::sole();
        $this->assertSame(ProcessClientEmail::STATUS_FAILED, $email->status);
        $this->assertNull(ProcessClientEmailLink::where('process_client_email_id', $email->id)->value('token'));
        $this->assertSame([], Storage::disk('private')->allFiles("proposals/{$p->id}/client-emails"));
        $this->assertSame(1, ProposalEmailLog::where('proposal_id', $p->id)->where('email_type_key', ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE)->count());
    }

    // ------------------------------------------------------------------
    // LF-1494 — a company process offers every managing partner
    // ------------------------------------------------------------------

    public function test_a_company_process_offers_and_sends_to_every_managing_partner(): void
    {
        [$p, $h1, $h2] = $this->process();
        FundingProposal::where('proposal_id', $p->id)->update([
            'financing_type' => 'Crédito Empresarial',
            'company_name'   => 'Martins & Filhos, Lda',
        ]);
        $h3 = new AccountHolder();
        $h3->forceFill([
            'funding_proposal_id' => $h1->funding_proposal_id,
            'name'                => 'Rita Martins',
            'email'               => 'rita.martins@cliente.test',
            'phone_number'        => '912345679',
            'first_holder'        => false,
        ])->save();
        (new ProposalRgpdConsent())->forceFill([
            'proposal_id' => $p->id, 'account_holder_id' => $h3->id, 'client_name' => 'Rita Martins',
            'client_email' => $h3->email, 'token' => Str::random(48), 'sent_at' => now()->subDays(2), 'signed_at' => now()->subDay(),
        ])->save();

        $state = $this->actingAs($this->gc)->getJson(route('process.client-email.state', ['id' => $p->id]))->assertOk()->json();
        $this->assertSame('Sócio-gerente 1', $state['recipients']['holder1']['label']);
        $this->assertSame('Sócio-gerente 2', $state['recipients']['holder2']['label']);
        $this->assertSame('Sócio-gerente 3', $state['recipients']['holder3']['label']);
        $this->assertSame($h3->id, $state['recipients']['holder3']['id']);

        $this->send($this->gc, $p, ['to' => ['holder3']])->assertOk();
        Mail::assertSent(ProcessClientEmailMail::class, fn ($m) => $m->hasTo($h3->email));
        Mail::assertNotSent(ProcessClientEmailMail::class, fn ($m) => $m->hasTo($h1->email));
    }

    public function test_a_private_process_still_has_only_two_holder_recipients(): void
    {
        [$p] = $this->process();

        $state = $this->actingAs($this->gc)->getJson(route('process.client-email.state', ['id' => $p->id]))->assertOk()->json();
        $this->assertSame('1.º titular', $state['recipients']['holder1']['label']);
        $this->assertSame('2.º titular', $state['recipients']['holder2']['label']);
        $this->assertArrayNotHasKey('holder3', $state['recipients']);

        $this->send($this->gc, $p, ['to' => ['holder3']])->assertStatus(422)->assertJsonValidationErrors('to');
    }
}
