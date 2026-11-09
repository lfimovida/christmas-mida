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

    /** Os pedidos que a IA falsa recebeu. */
    private array $aiRequests = [];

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
        $this->app->instance(AccountingTextReader::class, new class extends AccountingTextReader
        {
            public function __construct() {}

            public function read(string $bytes, string $mime): array
            {
                return ['text' => 'FATURA FT 2026/9 sintética', 'source' => 'text', 'pages' => 1];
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

        return ['content' => json_encode($this->aiAnswer), 'tool_calls' => [], 'finish_reason' => 'stop',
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

    public function test_after_reading_a_service_failure_stays_for_her_but_an_unreadable_file_is_discarded(): void
    {
        $df = $this->financialDirector();
        $this->connectMailbox($df);
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('A'), ['message_id' => 'a@fornecedor.test']));
        $this->imap->deliver($df->email, $this->invoiceEmail(AccountingPackTest::pdf('B'), ['message_id' => 'b@fornecedor.test']));
        $this->poll();
        [$serviceDown, $noText] = AccountingDocument::orderBy('id')->get()->all();

        // Como o accounting:dispatch-reads os deixa: um sem IA depois de todas
        // as tentativas, outro sem texto legível.
        $serviceDown->update(['read_status' => AccountingDocument::READ_FAILED, 'read_error' => 'ai_unavailable']);
        $noText->update(['read_status' => AccountingDocument::READ_FAILED, 'read_error' => 'no_text']);
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();

        $this->assertSame(AccountingDocument::EMAIL_PENDING, $serviceDown->fresh()->email_status);
        $this->assertSame(AccountingDocument::EMAIL_DISCARDED, $noText->fresh()->email_status);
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
}
