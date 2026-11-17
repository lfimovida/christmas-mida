<?php

namespace Tests\Feature;

use App\Jobs\ReadAccountingDocument;
use App\Models\AccountingDocument;
use App\Models\ProcessEmail;
use App\Models\ProcessEmailAttachment;
use App\Models\User;
use App\Models\UserMailbox;
use App\Services\Accounting\AccountingEmailCapture;
use App\Services\Accounting\AccountingExtraction;
use App\Services\Accounting\AccountingTextReader;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\ProcessEmail\MailboxPoller;
use App\Support\ProcessEmailAccess;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-1657 — faturas a partir das caixas de email que a Diretora Financeira
 * liga. Sem rede: o servidor IMAP é o FakeMailboxConnector, o texto vem de um
 * AccountingTextReader falso e a resposta da IA de um MidaProvider falso. Os
 * anexos são PDFs/PNGs sintéticos.
 */
class AccountingEmailCaptureTest extends TestCase
{
    use MakesProcessEmailFixtures;
    use RefreshDatabase;

    private array $aiAnswer = ['type' => 'fatura', 'direction' => 'despesa', 'entity_name' => 'Fornecedor Sintético',
        'entity_nif' => '500000000', 'document_number' => 'FT 2026/9', 'date' => '2026-09-03', 'total' => 123.45, 'vat' => 23.08, 'confidence' => 0.95];

    /** O que o leitor de texto falso devolve (pages 0 = pdfinfo falhou; source null = OCR falhou). */
    public array $textRead = ['text' => 'FATURA FT 2026/9 sintética', 'source' => 'text', 'pages' => 1];

    /** Resposta crua da IA falsa (não-JSON), em vez do aiAnswer. */
    private ?string $aiRaw = null;

    /** Os pedidos que a IA falsa recebeu. */
    private array $aiRequests = [];

    /** Corre enquanto a IA falsa «pensa» (a corrida rejeitar-durante-a-leitura). */
    private ?\Closure $duringAi = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Role::findOrCreate('FinancialDirector', 'web');
        Role::findOrCreate('SuperAdmin', 'web');
        Storage::fake('private');
        Notification::fake();
        Cache::forget(AccountingExtraction::PAUSE_KEY);
        CarbonImmutable::setTestNow('2026-10-20 10:00:00');
        Carbon::setTestNow('2026-10-20 10:00:00');
        config(['features.accounting' => true,
            'services.mida.azure.endpoint' => 'https://example-openai.azure.test',
            'services.mida.azure.api_key' => 'test-key', 'services.mida.azure.deployment' => 'gpt-test']);

        $test = $this;
        $this->app->instance(MidaProvider::class, new class($test) implements MidaProvider
        {
            public function __construct(private $test) {}

            public function chat(array $messages, array $tools = []): array
            {
                return $this->test->fakeChat($messages);
            }

            public function name(): string
            {
                return 'fake';
            }
        });
        $this->app->instance(AccountingTextReader::class, new class($this) extends AccountingTextReader
        {
            public function __construct(private $test) {}

            public function read(string $bytes, string $mime): array
            {
                return $this->test->textRead;
            }
        });
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function fakeChat(array $messages): array
    {
        $this->aiRequests[] = $messages;
        if ($this->duringAi !== null) {
            ($this->duringAi)();
        }

        return ['content' => $this->aiRaw ?? json_encode($this->aiAnswer), 'tool_calls' => [], 'finish_reason' => 'stop',
            'prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];
    }

    private function poll(): void
    {
        DB::table('user_mailboxes')->update(['next_poll_at' => now()->subMinute()]);
        $this->app->make(MailboxPoller::class)->pollDue();
    }

    /** A leitura da fila do LF-1656, como o worker a corre. */
    private function readQueued(): void
    {
        foreach (AccountingDocument::where('read_status', AccountingDocument::READ_PENDING)->pluck('id') as $id) {
            $this->app->call([new ReadAccountingDocument((int) $id), 'handle']);
        }
    }

    private function financialDirector(): User
    {
        return $this->staff('FinancialDirector', 'df.teste@lfimovida.pt');
    }

    private function invoiceEmail(string $pdf, array $extra = []): string
    {
        return $this->rawEmail($extra + [
            'from' => 'Fornecedor <faturas@fornecedor.test>',
            'to' => 'df.teste@lfimovida.pt',
            'subject' => 'Fatura de setembro',
            'message_id' => 'fatura-setembro@fornecedor.test',
            'attachments' => [
                ['fatura.pdf', 'application/pdf', $pdf],
                // O logótipo da assinatura: imagem pequena, nunca captada.
                ['logo.png', 'image/png', "\x89PNG\r\n\x1A\n".str_repeat("\0", 200)],
            ],
        ]);
    }

    public function test_the_financial_director_gets_the_mailbox_only_when_the_setting_names_her(): void
    {
        $df = $this->financialDirector();

        $this->processEmailRoles(ProcessEmailAccess::DEFAULT_ROLES);
        $this->assertFalse(ProcessEmailAccess::canUseMailbox($df));
        $this->actingAs($df)->get(route('process-email.inbox'))->assertNotFound();

        $this->processEmailRoles(['CEO', 'FinancialDirector']);
        $this->assertContains('FinancialDirector', ProcessEmailAccess::ROLES);
        $this->assertTrue(ProcessEmailAccess::canUseMailbox($df));
        // Só a caixa dela: nunca o lado dos processos.
        $this->assertFalse(ProcessEmailAccess::processVisible($df));
        $this->actingAs($df)->get(route('process-email.inbox'))->assertOk();
    }

    public function test_an_invoice_attachment_is_stored_encrypted_offered_for_confirmation_in_its_month_and_the_email_stays_index_only(): void
    {
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $pdf = AccountingPackTest::pdf('Fatura sintetica FT 2026/9');
        $this->imap->deliver($df->email, $this->invoiceEmail($pdf));

        $this->poll();

        // O email: só a linha de índice, como na main (sem texto, sem anexos de processo).
        $email = ProcessEmail::sole();
        $this->assertNull($email->proposal_id);
        $this->assertNull($email->body_text);
        $this->assertSame(0, ProcessEmailAttachment::count());

        // O anexo PDF guardado cifrado, por classificar (o logótipo não).
        $doc = AccountingDocument::sole();
        $this->assertSame(AccountingDocument::SOURCE_EMAIL, $doc->source);
        $this->assertSame(AccountingDocument::EMAIL_CLASSIFYING, $doc->email_status);
        $this->assertSame('faturas@fornecedor.test', $doc->email_from);
        $this->assertSame('Fatura de setembro', $doc->email_subject);
        $this->assertSame('fatura-setembro@fornecedor.test', $doc->email_message_id);
        $this->assertSame((int) $df->id, (int) $doc->email_owner_id);
        $this->assertSame(hash('sha256', $pdf), $doc->sha256);
        $stored = Storage::disk('private')->get($doc->path);
        $this->assertNotSame($pdf, $stored);
        $this->assertSame($pdf, Crypt::decrypt($stored));

        // Por classificar não aparece em lado nenhum, nem por id.
        $this->actingAs($df)->get(route('accounting.month', [2026, 10]))
            ->assertInertia(fn ($page) => $page->where('documents', []));
        $this->actingAs($df)->get(route('accounting.file', $doc->id))->assertNotFound();

        // A leitura da fila (só texto: o ficheiro nunca vai à IA) diz «fatura».
        $this->readQueued();
        $this->assertCount(1, $this->aiRequests);
        $this->assertStringNotContainsString(base64_encode($pdf), json_encode($this->aiRequests));
        $doc->refresh();
        $this->assertSame(AccountingDocument::EMAIL_PENDING, $doc->email_status);
        $this->assertSame([2026, 9], [$doc->period_year, $doc->period_month]);

        // Por confirmar: na lista, fora dos totais e da exportação.
        $this->actingAs($df)->get(route('accounting.month', [2026, 9]))
            ->assertInertia(fn ($page) => $page
                ->where('documents.0.id', $doc->id)
                ->where('documents.0.email.status', 'pending')
                ->where('documents.0.email.from', 'faturas@fornecedor.test')
                ->where('totals.out', 0)
                ->where('checks.0.kind', 'to_confirm'));
        $this->actingAs($df)->get(route('accounting.index'))
            ->assertInertia(fn ($page) => $page->where('months', fn ($months) => collect($months)->firstWhere('month', 9)['to_confirm'] === 1));

        $this->actingAs($df)->post(route('accounting.confirm', $doc->id))->assertRedirect();
        $this->assertSame(AccountingDocument::EMAIL_CONFIRMED, $doc->fresh()->email_status);
        $this->actingAs($df)->get(route('accounting.month', [2026, 9]))
            ->assertInertia(fn ($page) => $page->where('totals.out', 123.45));
    }

    public function test_an_attachment_the_ai_says_is_not_an_invoice_leaves_the_server_and_only_a_bare_mark_stays(): void
    {
        $this->aiAnswer = ['type' => 'outro', 'direction' => null, 'entity_name' => 'Pessoa Sintética', 'confidence' => 0.9];
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Convite sintetico')));

        $this->poll();
        $doc = AccountingDocument::sole();
        $path = $doc->path;
        $this->readQueued();

        $doc->refresh();
        $this->assertSame(AccountingDocument::EMAIL_DISCARDED, $doc->email_status);
        Storage::disk('private')->assertMissing($path);
        foreach (['path', 'original_name', 'email_from', 'email_subject', 'email_message_id', 'entity_name', 'sha256'] as $field) {
            $this->assertNull($doc->{$field}, $field);
        }
        $this->actingAs($df)->get(route('accounting.month', [2026, 10]))
            ->assertInertia(fn ($page) => $page->where('documents', []));
        $this->actingAs($df)->post(route('accounting.confirm', $doc->id))->assertNotFound();
    }

    public function test_a_service_failure_never_shows_the_attachment_it_is_retried_hidden_then_dropped_with_a_count_only(): void
    {
        config(['accounting.max_attempts' => 2]);
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('A'), ['message_id' => 'a@fornecedor.test']));
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('B'), ['message_id' => 'b@fornecedor.test']));
        $this->poll();
        [$serviceDown, $noText] = AccountingDocument::orderBy('id')->get()->all();
        $path = $serviceDown->path;

        // Como uma leitura os deixa: um com o serviço em baixo (worker morto a
        // meio), outro sem texto legível.
        $serviceDown->update(['read_status' => AccountingDocument::READ_FAILED, 'read_error' => 'interrupted']);
        $noText->update(['read_status' => AccountingDocument::READ_FAILED, 'read_error' => 'missing_file']);
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();

        // O do serviço continua escondido e volta à fila (mais tarde).
        $serviceDown->refresh();
        $this->assertSame(AccountingDocument::EMAIL_CLASSIFYING, $serviceDown->email_status);
        $this->assertSame(AccountingDocument::READ_PENDING, $serviceDown->read_status);
        $this->assertTrue($serviceDown->read_not_before->isFuture());
        Storage::disk('private')->assertExists($path);
        $this->assertSame(AccountingDocument::EMAIL_DISCARDED, $noText->fresh()->email_status);
        $this->actingAs($df)->get(route('accounting.month', [2026, 10]))
            ->assertInertia(fn ($page) => $page->where('documents', []));
        $this->actingAs($df)->get(route('accounting.file', $serviceDown->id))->assertNotFound();

        // Falha outra vez, na última tentativa: sai, e ela vê só a contagem.
        $serviceDown->update(['read_status' => AccountingDocument::READ_FAILED, 'read_error' => 'ai_unavailable']);
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        $serviceDown->refresh();
        $this->assertSame(AccountingDocument::EMAIL_DISCARDED, $serviceDown->email_status);
        Storage::disk('private')->assertMissing($path);
        $this->actingAs($df)->get(route('accounting.month', [2026, 10]))
            ->assertInertia(fn ($page) => $page
                ->where('documents', [])
                ->where('checks', fn ($checks) => collect($checks)->contains(fn ($c) => $c['kind'] === 'email_unreadable'
                    && str_starts_with($c['message'], '1 anexo de email não pôde ser lido')
                    && ! str_contains($c['message'], 'fatura.pdf') && ! str_contains($c['message'], 'fornecedor'))));
    }

    public function test_re_reading_the_mailbox_never_duplicates_and_the_same_file_in_another_email_is_not_captured_again(): void
    {
        $df = $this->financialDirector();
        $mailbox = $this->connectMailbox($df);
        $pdf = AccountingPackTest::pdf('Fatura unica');
        $this->imap->deliver($df->email, $this->invoiceEmail($pdf));
        $this->poll();
        $this->assertSame(1, AccountingDocument::count());

        // A linha de índice já não existe (limpeza da caixa) e os UIDs mudaram:
        // a mensagem é lida outra vez e a chave do email impede o duplicado.
        ProcessEmail::query()->delete();
        $this->imap->resetUidValidity($df->email, 'INBOX', 9999);
        $this->poll();
        $this->assertSame(1, ProcessEmail::count());
        $this->assertSame(1, AccountingDocument::count());

        // O mesmo ficheiro reencaminhado noutro email: já está no pacote.
        $this->imap->deliver($df->email, $this->invoiceEmail($pdf, ['message_id' => 'reencaminhado@fornecedor.test', 'subject' => 'Fwd: Fatura']));
        $this->poll();
        $this->assertSame(2, ProcessEmail::count());
        $this->assertSame(1, AccountingDocument::count());
        $this->assertSame(UserMailbox::STATUS_ACTIVE, $mailbox->fresh()->status);
    }

    public function test_with_the_flag_off_the_mailbox_reads_exactly_as_on_main(): void
    {
        config(['features.accounting' => false]);
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf()));

        $this->poll();

        $this->assertSame(1, ProcessEmail::whereNull('proposal_id')->count());
        $this->assertSame([], $this->imap->rawFetches, 'Sem processo e com a flag desligada, o corpo nunca sai do servidor.');
        $this->assertSame(0, AccountingDocument::count());
    }

    public function test_the_ceo_mailbox_is_never_captured_even_with_accounting_access(): void
    {
        $ceo = $this->staff('CEO', 'ceo.teste@lfimovida.pt');
        $this->assertTrue(\App\Support\AccountingAccess::allows($ceo));
        $this->connectMailbox($ceo);
        $this->imap->deliver($ceo->email, $this->invoiceEmail(AccountingPackTest::pdf('Fatura consulta'), ['to' => $ceo->email]));

        $this->poll();

        $this->assertSame(1, ProcessEmail::where('user_id', $ceo->id)->whereNull('proposal_id')->whereNull('body_text')->count());
        $this->assertSame([], $this->imap->rawFetches, 'Como na main: o corpo de um email sem processo nunca sai do servidor.');
        $this->assertSame(0, AccountingDocument::count());
    }

    public function test_sent_mail_is_never_captured(): void
    {
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Enviada'), ['from' => 'df.teste@lfimovida.pt', 'to' => 'cliente@fornecedor.test']), 'Sent');

        $this->poll();

        $this->assertSame(1, ProcessEmail::where('direction', ProcessEmail::DIRECTION_OUT)->count());
        $this->assertSame([], $this->imap->rawFetches);
        $this->assertSame(0, AccountingDocument::count());
    }

    public function test_the_mailbox_of_someone_without_accounting_access_is_untouched(): void
    {
        $admin = $this->staff('SuperAdmin', 'admin.teste@lfimovida.pt');
        $this->connectMailbox($admin);
        $this->imap->deliver($admin->email, $this->invoiceEmail(AccountingPackTest::pdf(), ['to' => $admin->email]));

        $this->poll();

        $this->assertSame(1, ProcessEmail::where('user_id', $admin->id)->count());
        $this->assertSame([], $this->imap->rawFetches);
        $this->assertSame(0, AccountingDocument::count());
    }

    public function test_one_refused_login_stops_her_mailbox_and_nothing_is_captured(): void
    {
        $df = $this->financialDirector();
        $mailbox = $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf()));
        $this->imap->setPassword($df->email, 'mudou-no-servidor');

        $this->poll();
        $this->poll();

        $this->assertSame(UserMailbox::STATUS_AUTH_FAILED, $mailbox->fresh()->status);
        $this->assertSame(1, $this->imap->opens, 'Uma recusa pára a caixa: nenhum segundo login.');
        $this->assertSame(0, AccountingDocument::count());
    }

    public function test_only_accounting_roles_confirm_or_reject_and_rejecting_removes_the_file(): void
    {
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf()));
        $this->poll();
        $this->readQueued();
        $doc = AccountingDocument::sole();
        $this->assertTrue($doc->awaitsConfirmation());

        foreach (['Consultant', 'CreditManager'] as $role) {
            $other = $this->staff($role, strtolower($role).'@lfimovida.pt');
            $this->actingAs($other)->post(route('accounting.confirm', $doc->id))->assertNotFound();
            $this->actingAs($other)->post(route('accounting.reject', $doc->id))->assertNotFound();
        }
        $this->assertSame(AccountingDocument::EMAIL_PENDING, $doc->fresh()->email_status);

        // Um documento do email não se «apaga»: rejeita-se.
        $this->actingAs($df)->delete(route('accounting.destroy', $doc->id))->assertStatus(422);

        $path = $doc->path;
        $this->actingAs($df)->post(route('accounting.reject', $doc->id))->assertRedirect();
        $doc->refresh();
        $this->assertSame(AccountingDocument::EMAIL_REJECTED, $doc->email_status);
        $this->assertSame((int) $df->id, (int) $doc->email_decided_by);
        $this->assertNull($doc->path);
        Storage::disk('private')->assertMissing($path);
        $this->actingAs($df)->get(route('accounting.file', $doc->id))->assertNotFound();
    }

    public function test_the_cheap_filter_keeps_only_real_pdf_jpeg_png_and_drops_small_images_and_disguised_files(): void
    {
        $candidates = AccountingEmailCapture::candidates([
            ['filename' => 'fatura.pdf', 'mime' => 'application/pdf', 'content' => AccountingPackTest::pdf()],
            ['filename' => 'assinatura.png', 'mime' => 'image/png', 'content' => "\x89PNG\r\n\x1A\n".str_repeat("\0", 100)],
            ['filename' => 'foto-fatura.jpg', 'mime' => 'image/jpeg', 'content' => "\xFF\xD8\xFF".str_repeat('x', AccountingEmailCapture::MIN_IMAGE_BYTES)],
            ['filename' => 'fatura.pdf', 'mime' => 'application/pdf', 'content' => 'MZ executável'],
            ['filename' => 'convite.ics', 'mime' => 'text/calendar', 'content' => 'BEGIN:VCALENDAR'],
            ['filename' => 'vazio.pdf', 'mime' => 'application/pdf', 'content' => ''],
        ]);

        $this->assertSame(['fatura.pdf', 'foto-fatura.jpg'], array_column($candidates, 'name'));
    }

    public function test_unconfirmed_and_hidden_email_documents_never_reach_the_zip_or_the_excel(): void
    {
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Pendente'), ['message_id' => 'p@fornecedor.test']));
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Escondido'), ['message_id' => 'e@fornecedor.test']));
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Confirmado'), ['message_id' => 'c@fornecedor.test']));
        $this->poll();
        [$pending, $hidden, $confirmed] = AccountingDocument::orderBy('id')->get()->all();
        foreach ([$pending, $confirmed] as $doc) {
            $this->app->call([new ReadAccountingDocument((int) $doc->id), 'handle']);
        }
        $hidden->update(['period_year' => 2026, 'period_month' => 9]);
        $this->actingAs($df)->post(route('accounting.confirm', $confirmed->id))->assertRedirect();
        $this->assertSame(AccountingDocument::EMAIL_PENDING, $pending->fresh()->email_status);
        $this->assertSame(AccountingDocument::EMAIL_CLASSIFYING, $hidden->fresh()->email_status);

        $export = $this->app->make(\App\Services\Accounting\AccountingExport::class);
        $this->assertSame([(int) $confirmed->id], $export->documents(2026, 9)->pluck('id')->map(fn ($id) => (int) $id)->all());

        $response = $this->actingAs($df)->get(route('accounting.export.zip', [2026, 9]))->assertOk();
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $documents = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (str_starts_with($zip->getNameIndex($i), 'documentos/')) {
                $documents[] = $zip->getFromIndex($i);
            }
        }
        $zip->close();
        $this->assertSame([AccountingPackTest::pdf('Confirmado')], $documents);

        $xlsx = $this->actingAs($df)->get(route('accounting.export.xlsx', [2026, 9]))->assertOk();
        $rows = \PhpOffice\PhpSpreadsheet\IOFactory::load($xlsx->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray();
        $this->assertSame(1, substr_count(json_encode($rows, JSON_UNESCAPED_UNICODE), 'Fornecedor Sintético'), 'Só o confirmado entra no Excel.');
    }

    public function test_a_rejected_email_is_never_proposed_again_when_the_mailbox_is_re_read(): void
    {
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Rejeitada')));
        $this->poll();
        $this->readQueued();
        $doc = AccountingDocument::sole();
        $this->actingAs($df)->post(route('accounting.reject', $doc->id))->assertRedirect();

        // A linha de índice foi limpa e os UIDs mudaram: a mensagem é relida.
        ProcessEmail::query()->delete();
        $this->imap->resetUidValidity($df->email, 'INBOX', 4242);
        $this->poll();

        $this->assertSame(1, ProcessEmail::count());
        $this->assertSame(1, AccountingDocument::count(), 'A marca do rejeitado guarda a chave do email.');
        $this->assertSame(AccountingDocument::EMAIL_REJECTED, $doc->fresh()->email_status);
    }

    public function test_the_same_email_in_two_of_her_mailboxes_gives_one_document(): void
    {
        $df = $this->financialDirector();
        $df2 = $this->staff('FinancialDirector', 'df.segunda@lfimovida.pt');
        $this->connectMailbox($df);
        $this->connectMailbox($df2);
        $raw = $this->invoiceEmail(AccountingPackTest::pdf('Partilhada'));
        $this->imap->deliver($df->email, $raw);
        $this->imap->deliver($df2->email, $raw);

        $this->poll();

        $this->assertSame(2, ProcessEmail::count());
        $this->assertSame(1, AccountingDocument::count());
    }

    public function test_a_store_failure_writes_no_index_row_and_the_next_poll_captures_it(): void
    {
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Disco cheio')));
        $this->app->instance(AccountingEmailCapture::class, new class($this->app->make(\App\Services\Accounting\AccountingDocumentStore::class)) extends AccountingEmailCapture
        {
            public int $failures = 1;

            public function capture(User $owner, \App\Services\ProcessEmail\ParsedEmail $parsed, string $messageHash): int
            {
                if ($this->failures-- > 0) {
                    throw new \RuntimeException('disco cheio (simulado)');
                }

                return parent::capture($owner, $parsed, $messageHash);
            }
        });

        $this->poll();
        $this->assertSame(0, ProcessEmail::count(), 'Sem linha de índice: a releitura não pode saltar o email.');
        $this->assertSame(0, AccountingDocument::count());

        $this->poll();
        $this->assertSame(1, ProcessEmail::count());
        $this->assertSame(1, AccountingDocument::count());
    }

    public function test_a_message_that_keeps_failing_ends_up_index_only_and_does_not_block_the_mailbox(): void
    {
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Veneno')));
        $this->app->instance(AccountingEmailCapture::class, new class($this->app->make(\App\Services\Accounting\AccountingDocumentStore::class)) extends AccountingEmailCapture
        {
            public function capture(User $owner, \App\Services\ProcessEmail\ParsedEmail $parsed, string $messageHash): int
            {
                throw new \RuntimeException('sempre (simulado)');
            }
        });

        for ($i = 0; $i < MailboxPoller::MAX_BODY_ATTEMPTS + 1; $i++) {
            $this->poll();
        }

        $this->assertSame(1, ProcessEmail::count());
        $this->assertSame(0, AccountingDocument::count());
        $this->assertCount(MailboxPoller::MAX_BODY_ATTEMPTS, $this->imap->rawFetches);
    }

    public function test_rejecting_while_the_ai_reads_drops_the_result_and_never_restores_the_file_hash_or_fields(): void
    {
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Corrida')));
        $this->poll();
        $this->readQueued();
        $doc = AccountingDocument::sole();
        $this->assertTrue($doc->awaitsConfirmation());

        // «Ler outra vez», e ela rejeita entre a leitura do ficheiro e a resposta da IA.
        $this->actingAs($df)->post(route('accounting.retry', $doc->id))->assertRedirect();
        $this->duringAi = function () use ($doc, $df) {
            $this->duringAi = null;
            $this->app->make(AccountingEmailCapture::class)->reject($doc, (int) $df->id);
        };
        $this->readQueued();

        $doc->refresh();
        $this->assertSame(AccountingDocument::EMAIL_REJECTED, $doc->email_status);
        foreach (['sha256', 'path', 'entity_name', 'entity_nif', 'doc_number', 'doc_type', 'total', 'confidence', 'original_name'] as $field) {
            $this->assertNull($doc->{$field}, $field);
        }
        $this->assertSame([], Storage::disk('private')->allFiles('accounting'));
    }

    public function test_a_read_that_loaded_the_row_before_the_reject_writes_nothing_onto_the_mark(): void
    {
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Antes')));
        $this->poll();
        $this->readQueued();
        // A cópia que uma leitura carregou antes de ela rejeitar.
        $stale = AccountingDocument::sole();
        $this->app->make(AccountingEmailCapture::class)->reject($stale, (int) $df->id);

        $this->app->make(AccountingExtraction::class)->run($stale);

        $mark = $stale->fresh();
        $this->assertSame(AccountingDocument::EMAIL_REJECTED, $mark->email_status);
        foreach (['sha256', 'entity_name', 'doc_type', 'total', 'read_error'] as $field) {
            $this->assertNull($mark->{$field}, $field);
        }
        // Nem o «a ler…» nem o «ficheiro em falta» da leitura chegam à marca.
        $this->assertSame(AccountingDocument::READ_DONE, $mark->read_status);
    }

    public function test_hidden_captures_are_purged_after_the_bound_or_at_once_with_the_flag_off_or_without_ai(): void
    {
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Velha'), ['message_id' => 'v@fornecedor.test']));
        $this->poll();
        $old = AccountingDocument::sole();
        $oldPath = $old->path;

        // Dentro do prazo fica (a IA em pausa: nada é despachado).
        Cache::put(AccountingExtraction::PAUSE_KEY, now()->addMonth()->getTimestamp(), 86400 * 40);
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        $this->assertSame(AccountingDocument::EMAIL_CLASSIFYING, $old->fresh()->email_status);

        $this->travel(AccountingEmailCapture::HIDDEN_MAX_DAYS + 1)->days();
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        $this->assertSame(AccountingDocument::EMAIL_DISCARDED, $old->fresh()->email_status);
        Storage::disk('private')->assertMissing($oldPath);

        // Flag desligada: sai já.
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Flag'), ['message_id' => 'f@fornecedor.test', 'date' => now()->format(DATE_RFC2822)]));
        $this->poll();
        $flag = AccountingDocument::where('email_status', AccountingDocument::EMAIL_CLASSIFYING)->sole();
        config(['features.accounting' => false]);
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        $this->assertSame(AccountingDocument::EMAIL_DISCARDED, $flag->fresh()->email_status);

        // IA por configurar: sai já.
        config(['features.accounting' => true]);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Sem IA'), ['message_id' => 's@fornecedor.test', 'date' => now()->format(DATE_RFC2822)]));
        $this->poll();
        $noAi = AccountingDocument::where('email_status', AccountingDocument::EMAIL_CLASSIFYING)->sole();
        config(['services.mida.azure.api_key' => null]);
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        $this->assertSame(AccountingDocument::EMAIL_DISCARDED, $noAi->fresh()->email_status);
        $this->assertSame([], Storage::disk('private')->allFiles('accounting'));
    }

    public function test_an_invalid_ai_answer_never_deletes_a_possible_invoice_silently_it_is_retried_then_counted(): void
    {
        // Vitor 10/11 (#951): «ai_invalid» contava como falha DO FICHEIRO e o
        // anexo saía logo, sem nova tentativa e sem aviso. Uma resposta
        // inválida é uma falha do serviço: volta à fila escondido e, esgotadas
        // as tentativas, sai com a contagem que ela vê no mês.
        config(['accounting.max_attempts' => 2]);
        $this->aiRaw = 'isto não é JSON';
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Fatura talvez')));
        $this->poll();
        $doc = AccountingDocument::sole();
        $path = $doc->path;

        $this->readQueued();
        $doc->refresh();
        $this->assertSame(AccountingDocument::EMAIL_CLASSIFYING, $doc->email_status);
        $this->assertSame(AccountingDocument::READ_PENDING, $doc->read_status);
        $this->assertTrue($doc->read_not_before->isFuture());
        Storage::disk('private')->assertExists($path);

        // Na tentativa seguinte a IA responde bem: fica «por confirmar».
        $this->aiRaw = null;
        $this->travel(AccountingEmailCapture::RETRY_MINUTES + 1)->minutes();
        $this->readQueued();
        $this->assertSame(AccountingDocument::EMAIL_PENDING, $doc->fresh()->email_status);
    }

    public function test_an_invalid_ai_answer_on_every_attempt_ends_in_the_unreadable_count(): void
    {
        config(['accounting.max_attempts' => 2]);
        $this->aiRaw = '{"type":';
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Fatura talvez')));
        $this->poll();
        $doc = AccountingDocument::sole();

        $this->readQueued();
        $this->travel(AccountingEmailCapture::RETRY_MINUTES + 1)->minutes();
        $this->readQueued();

        $doc->refresh();
        $this->assertSame(AccountingDocument::EMAIL_DISCARDED, $doc->email_status);
        $this->assertSame(AccountingEmailCapture::UNREADABLE, $doc->read_error);
        $this->actingAs($df)->get(route('accounting.month', [2026, 10]))
            ->assertInertia(fn ($page) => $page->where('checks', fn ($checks) => collect($checks)->contains(fn ($c) => $c['kind'] === 'email_unreadable')));
    }

    /** @return array<string, array{0: string}> */
    public static function aiAnswersWithoutRecognisedDocumentType(): array
    {
        // Sem campos de fatura (total, NIF, número): com eles, a última
        // tentativa vai «por confirmar» (ver os testes de baixo).
        return [
            'missing document type' => ['{"entity_name": "Pessoa Sintética"}'],
            'unknown document type' => ['{"type": "desconhecido", "entity_name": "Pessoa Sintética"}'],
            'null document type' => ['{"type": null, "entity_name": "Pessoa Sintética"}'],
            'empty document type' => ['{"type": "", "entity_name": "Pessoa Sintética"}'],
            'numeric document type' => ['{"type": 123, "entity_name": "Pessoa Sintética"}'],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function invoiceLikeAnswersWithoutRecognisedDocumentType(): array
    {
        return [
            'total only, type missing' => ['{"total": 125}'],
            'NIF, type null' => ['{"type": null, "entity_nif": "509999990"}'],
            'document number, type ""' => ['{"type": "", "document_number": "FT 2026/77"}'],
            'total, type 123' => ['{"type": 123, "total": "1.234,56"}'],
            'total, unknown type' => ['{"type": "desconhecido", "total": 125}'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invoiceLikeAnswersWithoutRecognisedDocumentType')]
    public function test_an_invoice_like_answer_without_a_type_is_retried_then_offered_for_confirmation_not_deleted(string $answer): void
    {
        // Revisão do #951, ponto 1: esgotadas as tentativas, um anexo sem tipo
        // mas com campos de fatura vai «por confirmar» com o tipo em branco.
        config(['accounting.max_attempts' => 2]);
        $this->aiRaw = $answer;
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Fatura talvez')));
        $this->poll();
        $doc = AccountingDocument::sole();
        $path = $doc->path;

        // 1.ª tentativa: ainda há outra, fica escondido e volta à fila.
        $this->readQueued();
        $doc->refresh();
        $this->assertSame(AccountingDocument::EMAIL_CLASSIFYING, $doc->email_status);
        $this->assertSame(AccountingDocument::READ_PENDING, $doc->read_status);

        // Última tentativa: «por confirmar», ficheiro guardado, tipo em branco.
        $this->travel(AccountingEmailCapture::RETRY_MINUTES + 1)->minutes();
        $this->readQueued();
        $doc->refresh();
        $this->assertSame(AccountingDocument::EMAIL_PENDING, $doc->email_status);
        $this->assertSame(AccountingDocument::READ_DONE, $doc->read_status);
        $this->assertNull($doc->doc_type);
        Storage::disk('private')->assertExists($path);
        $this->assertTrue($doc->total !== null || $doc->entity_nif !== null || $doc->doc_number !== null);

        $this->actingAs($df)->get(route('accounting.month', [2026, 10]))
            ->assertInertia(fn ($page) => $page
                ->where('documents', fn ($docs) => collect($docs)->contains(fn ($d) => $d['id'] === $doc->id && ($d['email']['status'] ?? null) === 'pending'))
                ->where('checks', fn ($checks) => ! collect($checks)->contains(fn ($c) => $c['kind'] === 'email_unreadable')));
    }

    /** @return array<string, array{0: string}> */
    public static function lastAttemptFailures(): array
    {
        return ['AI down on the last attempt' => ['ai_unavailable'], 'read interrupted on the last attempt' => ['interrupted']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lastAttemptFailures')]
    public function test_invoice_fields_from_an_earlier_read_survive_a_different_failure_on_the_last_attempt(string $lastFailure): void
    {
        // Revisão adversarial de aa80db2a3 (MED): a 1.ª leitura sem tipo tinha
        // campos de fatura, mas a última falhou por outra razão (IA em baixo,
        // leitura interrompida). Antes, o anexo saía como «não pôde ser lido».
        config(['accounting.max_attempts' => 2]);
        $this->aiRaw = '{"total": 125, "document_number": "FT 2026/9"}';
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Fatura talvez')));
        $this->poll();
        $doc = AccountingDocument::sole();
        $path = $doc->path;

        $this->readQueued();
        $doc->refresh();
        $this->assertSame(AccountingDocument::EMAIL_CLASSIFYING, $doc->email_status);
        $this->assertSame(AccountingDocument::READ_PENDING, $doc->read_status);
        // Escondido: nada à vista dela ainda.
        $this->actingAs($df)->get(route('accounting.month', [2026, 10]))
            ->assertInertia(fn ($page) => $page->where('documents', []));

        $this->travel(AccountingEmailCapture::RETRY_MINUTES + 1)->minutes();
        if ($lastFailure === 'ai_unavailable') {
            $this->duringAi = fn () => throw new \RuntimeException('serviço em baixo (simulado)');
            $this->readQueued();
            \Illuminate\Support\Facades\Cache::forget(\App\Services\Accounting\AccountingExtraction::PAUSE_KEY);
        } else {
            $doc->update(['read_status' => AccountingDocument::READ_FAILED, 'read_error' => 'interrupted']);
            $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        }

        $doc->refresh();
        $this->assertSame(AccountingDocument::EMAIL_PENDING, $doc->email_status);
        $this->assertSame(AccountingDocument::READ_DONE, $doc->read_status);
        $this->assertNull($doc->doc_type);
        $this->assertSame('125.00', (string) $doc->total);
        $this->assertSame('FT 2026/9', $doc->doc_number);
        Storage::disk('private')->assertExists($path);
        $this->actingAs($df)->get(route('accounting.month', [2026, 10]))
            ->assertInertia(fn ($page) => $page
                ->where('documents', fn ($docs) => collect($docs)->contains(fn ($d) => $d['id'] === $doc->id))
                ->where('checks', fn ($checks) => ! collect($checks)->contains(fn ($c) => $c['kind'] === 'email_unreadable')));
    }

    public function test_a_type_less_read_without_invoice_fields_then_a_last_attempt_failure_is_still_dropped_with_the_count(): void
    {
        config(['accounting.max_attempts' => 2]);
        $this->aiRaw = '{"entity_name": "Pessoa Sintética"}';
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Talvez nada')));
        $this->poll();
        $doc = AccountingDocument::sole();

        $this->readQueued();
        $doc->refresh()->update(['read_status' => AccountingDocument::READ_FAILED, 'read_error' => 'interrupted']);
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();

        $doc->refresh();
        $this->assertSame(AccountingDocument::EMAIL_DISCARDED, $doc->email_status);
        $this->assertSame(AccountingEmailCapture::UNREADABLE, $doc->read_error);
        $this->assertNull($doc->entity_name);
    }

    public function test_a_possible_invoice_flag_goes_straight_to_confirmation_on_the_first_read(): void
    {
        // Revisão do #951, ponto 2: na dúvida a IA diz «possivel-fatura» (não
        // «outro») e o anexo vai logo «por confirmar», sem esperar tentativas.
        config(['accounting.max_attempts' => 4]);
        $this->aiRaw = '{"type": "possivel-fatura", "entity_name": "Fornecedor Sintético", "confidence": 0.4}';
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Talvez fatura')));
        $this->poll();
        $doc = AccountingDocument::sole();

        $this->readQueued();
        $doc->refresh();
        $this->assertSame(AccountingDocument::EMAIL_PENDING, $doc->email_status);
        $this->assertNull($doc->doc_type);
        $this->assertSame('Fornecedor Sintético', $doc->entity_name);
        Storage::disk('private')->assertExists($doc->path);
        // Confirmar sem tipo funciona; ela pode corrigir o tipo depois.
        $this->actingAs($df)->post(route('accounting.confirm', $doc->id))->assertRedirect();
        $this->assertSame(AccountingDocument::EMAIL_CONFIRMED, $doc->fresh()->email_status);
    }

    public function test_the_prompt_asks_for_possible_invoice_instead_of_other_when_in_doubt(): void
    {
        $prompt = app(\App\Services\Accounting\AccountingDocumentReader::class)->systemPrompt();
        $this->assertStringContainsString('"possivel-fatura"', $prompt);
        $this->assertStringContainsString('possivel-fatura', \Illuminate\Support\Str::between($prompt, '"type": um de [', ']'));
        $this->assertStringNotContainsString('Na dúvida, "outro"', $prompt);

        $flag = \App\Services\Accounting\AccountingDocumentReader::normalise(['type' => ' Possivel-Fatura ']);
        $this->assertTrue($flag['possible_invoice']);
        $this->assertNull($flag['doc_type']);
        $this->assertFalse(\App\Services\Accounting\AccountingDocumentReader::normalise(['type' => 'outro'])['possible_invoice']);
        $this->assertArrayNotHasKey('possivel-fatura', AccountingDocument::TYPES);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('aiAnswersWithoutRecognisedDocumentType')]
    public function test_an_ai_answer_without_a_recognised_document_type_keeps_the_attachment_for_the_next_attempt(string $answer): void
    {
        // Sem um tipo reconhecido, a resposta da IA não permite classificar o anexo.
        config(['accounting.max_attempts' => 2]);
        $this->aiRaw = $answer;
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Fatura talvez')));
        $this->poll();
        $doc = AccountingDocument::sole();
        $path = $doc->path;

        $this->readQueued();
        $doc->refresh();
        $this->assertSame(AccountingDocument::EMAIL_CLASSIFYING, $doc->email_status);
        $this->assertSame(AccountingDocument::READ_PENDING, $doc->read_status);
        $this->assertTrue($doc->read_not_before->isFuture());
        Storage::disk('private')->assertExists($path);

        // Na tentativa seguinte a IA responde bem: fica «por confirmar».
        $this->aiRaw = null;
        $this->travel(AccountingEmailCapture::RETRY_MINUTES + 1)->minutes();
        $this->readQueued();
        $this->assertSame(AccountingDocument::EMAIL_PENDING, $doc->fresh()->email_status);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('aiAnswersWithoutRecognisedDocumentType')]
    public function test_ai_answers_without_a_recognised_document_type_end_in_the_unreadable_count(string $answer): void
    {
        config(['accounting.max_attempts' => 2]);
        $this->aiRaw = $answer;
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Fatura talvez')));
        $this->poll();
        $doc = AccountingDocument::sole();
        $path = $doc->path;

        $this->readQueued();
        $this->travel(AccountingEmailCapture::RETRY_MINUTES + 1)->minutes();
        $this->readQueued();

        $doc->refresh();
        $this->assertSame(AccountingDocument::EMAIL_DISCARDED, $doc->email_status);
        $this->assertSame(AccountingEmailCapture::UNREADABLE, $doc->read_error);
        Storage::disk('private')->assertMissing($path);
        $this->actingAs($df)->get(route('accounting.month', [2026, 10]))
            ->assertInertia(fn ($page) => $page->where('checks', fn ($checks) => collect($checks)->contains(fn ($c) => $c['kind'] === 'email_unreadable')));
    }

    /**
     * @return array<string, array{0: array}>
     */
    public static function toolFailures(): array
    {
        return [
            'pdfinfo failed (no_pages)' => [['text' => '', 'source' => null, 'pages' => 0]],
            'OCR failed or timed out (no_text)' => [['text' => '', 'source' => null, 'pages' => 1]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('toolFailures')]
    public function test_a_text_tool_failure_never_deletes_a_possible_invoice_at_once(array $read): void
    {
        // Revisão adversarial 10/11 (o mesmo defeito do ponto 1 do Vitor):
        // «no_pages»/«no_text» também saem de falhas das ferramentas (pdfinfo
        // que falha, tesseract que rebenta ou esgota o tempo, /tmp cheio) e o
        // anexo saía logo, sem nova tentativa nem contagem. Agora volta à fila
        // escondido; se continuar sem texto, sai com a contagem.
        config(['accounting.max_attempts' => 2]);
        $this->textRead = $read;
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Digitalizada')));
        $this->poll();
        $doc = AccountingDocument::sole();
        $path = $doc->path;

        $this->readQueued();
        $doc->refresh();
        $this->assertSame([AccountingDocument::EMAIL_CLASSIFYING, AccountingDocument::READ_PENDING], [$doc->email_status, $doc->read_status]);
        Storage::disk('private')->assertExists($path);
        $this->assertCount(0, $this->aiRequests);

        // Sem texto outra vez: sai, contado.
        $this->travel(AccountingEmailCapture::RETRY_MINUTES + 1)->minutes();
        $this->readQueued();
        $doc->refresh();
        $this->assertSame([AccountingDocument::EMAIL_DISCARDED, AccountingEmailCapture::UNREADABLE], [$doc->email_status, $doc->read_error]);
        Storage::disk('private')->assertMissing($path);
    }

    public function test_after_a_text_tool_failure_the_next_attempt_can_still_offer_the_invoice(): void
    {
        config(['accounting.max_attempts' => 3]);
        $this->textRead = ['text' => '', 'source' => null, 'pages' => 0];
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Digitalizada')));
        $this->poll();
        $this->readQueued();

        $this->textRead = ['text' => 'FATURA FT 2026/9 sintética', 'source' => 'ocr', 'pages' => 1];
        $this->travel(AccountingEmailCapture::RETRY_MINUTES + 1)->minutes();
        $this->readQueued();
        $this->assertSame(AccountingDocument::EMAIL_PENDING, AccountingDocument::sole()->email_status);
    }

    public function test_a_capture_stuck_in_reading_is_purged_when_the_flag_goes_off(): void
    {
        // Vitor 10/11 (#951): o purgeHidden saltava os «a ler»; com a flag
        // desligada nada os tira desse estado (o varrimento dos parados só corre
        // com a flag), por isso o ficheiro ficava guardado para sempre.
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Presa')));
        $this->poll();
        $doc = AccountingDocument::sole();
        $path = $doc->path;
        $doc->update(['read_status' => AccountingDocument::READ_PROCESSING]);
        config(['features.accounting' => false]);

        // A ler há pouco (o job pode estar a acabar): espera.
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        $this->assertSame(AccountingDocument::EMAIL_CLASSIFYING, $doc->fresh()->email_status);

        // Parado: sai.
        $this->travel((int) config('accounting.processing_stale_minutes') + 1)->minutes();
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        $this->assertSame(AccountingDocument::EMAIL_DISCARDED, $doc->fresh()->email_status);
        Storage::disk('private')->assertMissing($path);
    }

    public function test_a_correction_whose_write_lands_after_the_reject_writes_nothing_onto_the_mark(): void
    {
        // Vitor 10/11 (#951): a guarda de booted() lia o estado numa query e a
        // escrita vinha noutra; um «Rejeitar» entre as duas deixava a correção
        // escrever dados na marca. A condição vai agora no próprio UPDATE.
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Corrida')));
        $this->poll();
        $this->readQueued();
        $doc = AccountingDocument::sole();
        $this->assertSame(AccountingDocument::EMAIL_PENDING, $doc->email_status);

        $capture = $this->app->make(AccountingEmailCapture::class);
        $once = false;
        // Depois da guarda (registada antes, em booted) e antes da escrita: ela rejeita.
        AccountingDocument::updating(function (AccountingDocument $d) use (&$once, $capture, $df) {
            if ($once || $d->getOriginal('email_status') !== AccountingDocument::EMAIL_PENDING) {
                return;
            }
            $once = true;
            $capture->reject($d, (int) $df->id);
        });

        $this->actingAs($df)->patch(route('accounting.update', $doc->id), ['entity_name' => 'Corrigido Dela', 'total' => '9.99']);
        $this->assertTrue($once);

        $mark = $doc->fresh();
        $this->assertSame(AccountingDocument::EMAIL_REJECTED, $mark->email_status);
        foreach (['entity_name', 'total', 'reviewed_fields', 'sha256', 'original_name'] as $field) {
            $this->assertNull($mark->{$field}, $field);
        }

        // O mesmo com «Excluir» (sem o bloqueio da correção).
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Corrida 2'), ['message_id' => 'c2@fornecedor.test']));
        $this->poll();
        $this->readQueued();
        $second = AccountingDocument::where('email_status', AccountingDocument::EMAIL_PENDING)->sole();
        // «Excluir» escreve por query: ela rejeita logo depois de o route
        // binding carregar o documento, antes da escrita.
        $bound = false;
        AccountingDocument::retrieved(function (AccountingDocument $d) use (&$bound, $capture, $df, $second) {
            if ($bound || $d->id !== $second->id || $d->email_status !== AccountingDocument::EMAIL_PENDING) {
                return;
            }
            $bound = true;
            $capture->reject($d, (int) $df->id);
        });
        $this->actingAs($df)->post(route('accounting.exclude', $second->id))->assertSessionHas('error');
        $this->assertTrue($bound);
        $this->assertNull($second->fresh()->excluded_at);
        $this->assertSame(AccountingDocument::EMAIL_REJECTED, $second->fresh()->email_status);
    }

    public function test_a_double_click_on_exclude_or_include_is_not_reported_as_an_error(): void
    {
        // Revisão adversarial r2: o MariaDB devolve 0 linhas num UPDATE que não
        // muda nada; o segundo clique no mesmo segundo dizia «já não está no pacote».
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Duplo')));
        $this->poll();
        $this->readQueued();
        $doc = AccountingDocument::sole();

        $this->actingAs($df)->post(route('accounting.exclude', $doc->id))->assertSessionHas('success');
        $this->actingAs($df)->post(route('accounting.exclude', $doc->id))->assertSessionHas('success')->assertSessionMissing('error');
        $this->assertNotNull($doc->fresh()->excluded_at);
        $this->actingAs($df)->post(route('accounting.include', $doc->id))->assertSessionHas('success');
        $this->actingAs($df)->post(route('accounting.include', $doc->id))->assertSessionHas('success')->assertSessionMissing('error');
        $this->assertNull($doc->fresh()->excluded_at);
    }

    public function test_her_uploads_are_read_before_email_captures(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        config(['accounting.reads_per_minute' => 1]);
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('Do email')));
        $this->poll();
        $email = AccountingDocument::sole();
        $upload = AccountingDocument::create(['period_year' => 2026, 'period_month' => 10, 'source' => AccountingDocument::SOURCE_UPLOAD,
            'original_name' => 'carregada.pdf', 'size' => 0, 'read_status' => AccountingDocument::READ_PENDING]);

        $this->artisan('accounting:dispatch-reads')->assertSuccessful();

        $this->assertNotNull($upload->fresh()->queued_at);
        $this->assertNull($email->fresh()->queued_at);
    }
}
