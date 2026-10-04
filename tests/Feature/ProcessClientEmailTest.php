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

    private function replyToken(): string
    {
        return ProcessClientEmail::query()->latest('id')->value('reply_token');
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
        $this->assertSame(64, strlen($email->reply_token));
        $this->assertSame(2, $email->attachments()->count());

        // O ficheiro carregado ficou no disco privado, cifrado, na pasta do processo.
        $upload = $email->attachments()->where('source', ProcessClientEmailAttachment::SOURCE_UPLOAD)->first();
        $this->assertStringStartsWith("proposals/{$p->id}/client-emails/", $upload->path);
        Storage::disk('private')->assertExists($upload->path);
        $this->assertStringNotContainsString('%PDF', Storage::disk('private')->get($upload->path));

        // «Emails enviados»: uma linha com o Message-ID.
        $log = ProposalEmailLog::where('proposal_id', $p->id)->where('email_type_key', 'process_client_email')->sole();
        $this->assertSame($h1->email, $log->recipient_email);
        $this->assertSame($email->message_id, $log->message_id);

        // «Email do processo»: o envio aparece no separador do cliente.
        $thread = $this->actingAs($this->gc)->getJson(route('process.email.thread', ['id' => $p->id]))->assertOk()->json();
        $item = collect($thread['items'])->firstWhere('client_email', true);
        $this->assertNotNull($item);
        $this->assertSame('client', $item['party']);
        $this->assertSame(2, $item['attachments_count']);

        // E o compositor lista-o, com o link à espera de resposta.
        $state = $this->actingAs($this->gc)->getJson(route('process.client-email.state', ['id' => $p->id]))->assertOk()->json();
        $this->assertSame('open', $state['emails'][0]['reply']['state']);
        $this->assertSame(2, $state['emails'][0]['attachments_count']);
    }

    public function test_optional_second_holder_and_consultant_copy(): void
    {
        [$p, $h1, $h2] = $this->process();

        $this->send($this->gc, $p, ['to' => ['holder1', 'holder2'], 'cc_consultant' => true])->assertOk();

        Mail::assertSent(ProcessClientEmailMail::class, fn ($m) => $m->hasTo($h1->email) && $m->hasTo($h2->email) && $m->hasCc($this->consultant->email));
        $this->assertSame(3, ProposalEmailLog::where('email_type_key', 'process_client_email')->count());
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

        $this->assertNotNull(ProcessClientEmail::first()->replied_at);
        // A etapa não muda.
        $this->assertSame('Banco Selecionado', $p->fresh()->stage);

        Notification::assertSentTo($this->gc, FundingDocumentsSubmittedNotification::class, function ($n) {
            $mail = $n->toMail($this->gc);

            return str_contains($mail->subject, 'documento assinado');
        });

        // A gestora vê-o pendente no compositor e valida-o pelo caminho que já existe.
        $state = $this->actingAs($this->gc)->getJson(route('process.client-email.state', ['id' => $p->id]))->json();
        $this->assertSame('received', $state['emails'][0]['reply']['state']);
        $this->assertSame('pending', $state['emails'][0]['reply']['documents'][0]['review_status']);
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

        // Sem documentos do processo, o consultor do processo escreve ao cliente
        // (já o fazia pelas notas), com um ficheiro carregado na hora.
        $this->send($this->consultant, $p, ['files' => [$this->upload()]])->assertOk();
        Mail::assertSent(ProcessClientEmailMail::class, 1);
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
        // de um cliente de crédito é-lhe recusado — a regra única do LF-100415.
        $director = $this->staff('TeamDirector', 'diretor@lfimovida.pt');
        $director->forceFill(['is_interno' => true])->save();
        $this->consultant->forceFill(['supervisor_id' => $director->id])->save();
        $docIds = array_column(
            $this->actingAs($director)->getJson(route('process.client-email.state', ['id' => $p->id]))->assertOk()->json('documents'),
            'id'
        );
        $this->assertContains($plain->id, $docIds);
        $this->assertNotContains($cc->id, $docIds);
        $this->send($director, $p, ['document_ids' => [$cc->id]])->assertForbidden();
        $this->send($director, $p, ['document_ids' => [$plain->id]])->assertOk();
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

    public function test_the_reply_link_serves_one_reply_only(): void
    {
        [$p] = $this->process();
        $this->send($this->gc, $p)->assertOk();
        $token = $this->replyToken();

        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => [$this->upload('um.pdf')]])->assertRedirect();
        $this->post(route('public.client-email-reply.upload', ['token' => $token]), ['files' => [$this->upload('dois.pdf')]])
            ->assertSessionHasErrors('files');

        $this->assertSame(1, Document::where('document_type', 'client_signed_reply')->count());
        $this->get(route('public.client-email-reply.show', ['token' => $token]))
            ->assertInertia(fn ($page) => $page->where('state', 'received')->where('received', ['um.pdf']));
    }

    public function test_an_expired_link_accepts_nothing(): void
    {
        [$p] = $this->process();
        $this->send($this->gc, $p)->assertOk();
        $token = $this->replyToken();

        $this->travel(ProcessClientEmail::REPLY_DAYS + 1)->days();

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

        $this->travel(ProcessClientEmail::REPLY_DAYS - 1)->days();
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
        $this->assertNull(ProcessClientEmail::first()->replied_at);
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
        $token = ProcessClientEmail::where('proposal_id', $p->id)->value('reply_token');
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
        $this->assertNull($email->reply_token);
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

    public function test_a_failed_send_leaves_no_files_and_a_red_line(): void
    {
        [$p, $h1] = $this->process();
        Mail::shouldReceive('send')->andThrow(new \RuntimeException('Connection refused'));

        $res = $this->send($this->gc, $p, ['files' => [$this->upload()]])->assertStatus(422);
        $this->assertStringContainsString('NÃO foi enviado', $res->json('errors.send.0'));

        $email = ProcessClientEmail::sole();
        $this->assertSame(ProcessClientEmail::STATUS_FAILED, $email->status);
        $this->assertNull($email->reply_token);
        $this->assertSame([], Storage::disk('private')->allFiles("proposals/{$p->id}/client-emails"));
        $this->assertSame(1, ProposalEmailLog::where('proposal_id', $p->id)->where('email_type_key', ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE)->count());
    }
}
