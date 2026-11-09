<?php

namespace Tests\Feature;

use App\Jobs\ReadAccountingDocument;
use App\Models\AccountingDocument;
use App\Models\Commission;
use App\Models\CommissionReceipt;
use App\Models\CommissionStatus;
use App\Models\Document;
use App\Models\User;
use App\Services\Accounting\AccountingExport;
use App\Services\Accounting\AccountingExtraction;
use App\Services\Accounting\AccountingTextReader;
use App\Services\Mida\Contracts\MidaProvider;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use ZipArchive;

/**
 * LF-1656 — «Contabilidade»: o pacote mensal para a contabilidade.
 *
 * Nada aqui chama um modelo de IA nem o OCR verdadeiro: o texto vem de um
 * AccountingTextReader falso e a resposta de um MidaProvider falso. Todos os
 * documentos são PDFs/PNGs sintéticos gerados no teste.
 */
class AccountingPackTest extends TestCase
{
    use RefreshDatabase;

    /** O que o modelo falso devolve (JSON) e os pedidos que recebeu. */
    private array $aiAnswer = [];

    private array $aiRequests = [];

    private bool $aiFails = false;

    /** O texto que o leitor falso devolve. */
    private array $textRead = ['text' => 'FATURA FT 2026/1 sintética', 'source' => 'ocr', 'pages' => 1];

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.accounting' => true]);
        config(['services.mida.azure.endpoint' => 'https://example-openai.azure.test',
            'services.mida.azure.api_key' => 'test-key', 'services.mida.azure.deployment' => 'gpt-test']);
        Storage::fake('private');
        Cache::forget(AccountingExtraction::PAUSE_KEY);
        CarbonImmutable::setTestNow('2026-10-20 10:00:00');
        \Illuminate\Support\Carbon::setTestNow('2026-10-20 10:00:00');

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
        $this->app->instance(AccountingTextReader::class, new class($test) extends AccountingTextReader
        {
            public function __construct(private $test) {}

            public function read(string $bytes, string $mime): array
            {
                return $this->test->fakeText();
            }
        });
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    public function fakeChat(array $messages): array
    {
        $this->aiRequests[] = $messages;
        if ($this->aiFails) {
            throw new RuntimeException('provider down: SYNTHETIC SECRET TEXT');
        }

        return ['content' => json_encode($this->aiAnswer), 'tool_calls' => [], 'finish_reason' => 'stop',
            'prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];
    }

    public function fakeText(): array
    {
        return $this->textRead;
    }

    private function user(string $role): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    /** Um PDF sintético válido com uma linha de texto. */
    public static function pdf(string $text = 'Fatura sintetica'): string
    {
        $stream = 'BT /F1 12 Tf 72 720 Td ('.addcslashes($text, '()\\').') Tj ET';
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $out = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $body) {
            $offsets[] = strlen($out);
            $out .= ($i + 1)." 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $out .= sprintf("%010d 00000 n \n", $offset);
        }

        return $out.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    private static function png(): string
    {
        $image = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($image);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    private function upload(User $user, array $files, ?int $year = null, ?int $month = null)
    {
        return $this->actingAs($user)->post(route('accounting.upload'), array_filter([
            'files' => $files, 'year' => $year, 'month' => $month,
        ], fn ($v) => $v !== null));
    }

    private function doc(array $attributes = []): AccountingDocument
    {
        return AccountingDocument::create($attributes + [
            'period_year' => 2026, 'period_month' => 9, 'source' => AccountingDocument::SOURCE_UPLOAD,
            'original_name' => 'doc.pdf', 'mime' => 'application/pdf', 'size' => 100,
            'read_status' => AccountingDocument::READ_DONE, 'confidence' => 0.95,
        ]);
    }

    private function run_(AccountingDocument $doc): string
    {
        return app(AccountingExtraction::class)->run($doc->fresh());
    }

    // ---- flag e papéis ----

    public function test_the_flag_is_off_by_default_and_then_every_route_is_404(): void
    {
        config(['features.accounting' => filter_var(\App\Support\EnvDefault::get('ACCOUNTING_PACK_ENABLED', false), FILTER_VALIDATE_BOOLEAN)]);
        $this->assertFalse(\App\Support\Features::accounting());
        $ceo = $this->user('CEO');
        $doc = $this->doc();

        $this->actingAs($ceo)->get(route('accounting.index'))->assertNotFound();
        $this->actingAs($ceo)->get(route('accounting.month', [2026, 9]))->assertNotFound();
        $this->actingAs($ceo)->get(route('accounting.file', $doc->id))->assertNotFound();
        $this->actingAs($ceo)->get(route('accounting.export.zip', [2026, 9]))->assertNotFound();
        $this->upload($ceo, [UploadedFile::fake()->createWithContent('a.pdf', self::pdf())])->assertNotFound();
        $this->assertDatabaseCount('accounting_documents', 1);

        $this->actingAs($ceo)->get(route('homepage'))
            ->assertInertia(fn ($page) => $page->where('routeAccess.accounting', false));
    }

    public function test_ceo_and_financial_director_get_in_and_other_roles_get_404(): void
    {
        foreach (['CEO', 'FinancialDirector'] as $role) {
            $user = $this->user($role);
            $this->actingAs($user)->get(route('accounting.index'))->assertOk()
                ->assertInertia(fn ($page) => $page->component('Accounting/Index'));
            $this->actingAs($user)->get(route('accounting.month', [2026, 9]))->assertOk()
                ->assertInertia(fn ($page) => $page->component('Accounting/Month')->where('period.label', 'Setembro 2026'));
        }

        $doc = $this->doc();
        foreach (['SuperAdmin', 'OperationsDirector', 'AdministrativeCoordinator', 'Consultant', 'CreditManager'] as $role) {
            $user = $this->user($role);
            $this->actingAs($user)->get(route('accounting.index'))->assertNotFound();
            $this->actingAs($user)->get(route('accounting.month', [2026, 9]))->assertNotFound();
            $this->actingAs($user)->get(route('accounting.file', $doc->id))->assertNotFound();
            $this->actingAs($user)->patch(route('accounting.update', $doc->id), ['entity_name' => 'X'])->assertNotFound();
            $this->upload($user, [UploadedFile::fake()->createWithContent('a.pdf', self::pdf())])->assertNotFound();
        }
        $this->assertNull($doc->fresh()->entity_name);
        $this->assertDatabaseCount('accounting_documents', 1);
    }

    // ---- carregar ----

    public function test_upload_accepts_pdf_png_and_an_empty_file_and_refuses_the_rest_by_bytes(): void
    {
        Queue::fake();
        $df = $this->user('FinancialDirector');

        $this->upload($df, [
            UploadedFile::fake()->createWithContent('fatura.pdf', self::pdf()),
            UploadedFile::fake()->createWithContent('talao.png', self::png()),
            UploadedFile::fake()->createWithContent('vazio.pdf', ''),
            UploadedFile::fake()->createWithContent('programa.pdf', "MZ\x90\x00 fake exe"),
            UploadedFile::fake()->createWithContent('pagina.pdf', '<html><script>alert(1)</script></html>'),
            UploadedFile::fake()->createWithContent('disfarcado.jpg', self::pdf()),
            UploadedFile::fake()->createWithContent('folha.xlsx', "PK\x03\x04 fake"),
        ], 2026, 9)->assertRedirect(route('accounting.month', [2026, 9]))->assertSessionHas('warning');

        $this->assertSame(['fatura.pdf', 'talao.png', 'vazio.pdf'],
            AccountingDocument::orderBy('id')->pluck('original_name')->all());
        $empty = AccountingDocument::where('original_name', 'vazio.pdf')->first();
        $this->assertSame(0, $empty->size);
        $this->assertNull($empty->path);
        $this->assertSame('empty', $empty->read_error);
        $this->assertSame('image/png', AccountingDocument::where('original_name', 'talao.png')->value('mime'));

        // Só os dois com bytes vão para a leitura.
        Queue::assertPushed(ReadAccountingDocument::class, 2);
        Queue::assertPushedOn(ReadAccountingDocument::CONNECTION, ReadAccountingDocument::class);
    }

    public function test_an_upload_is_encrypted_at_rest_with_its_hash_and_size(): void
    {
        Queue::fake();
        $df = $this->user('FinancialDirector');
        $bytes = self::pdf('Fatura de teste 123');

        $this->upload($df, [UploadedFile::fake()->createWithContent('fatura.pdf', $bytes)], 2026, 9);

        $doc = AccountingDocument::firstOrFail();
        $this->assertStringStartsWith('accounting/', $doc->path);
        $onDisk = Storage::disk('private')->get($doc->path);
        $this->assertStringNotContainsString('Fatura de teste', $onDisk);
        $this->assertStringNotContainsString('%PDF', $onDisk);
        $this->assertSame($bytes, Crypt::decrypt($onDisk));
        $this->assertSame(hash('sha256', $bytes), $doc->sha256);
        $this->assertSame(strlen($bytes), $doc->size);

        $response = $this->actingAs($df)->get(route('accounting.file', $doc->id));
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame($bytes, $response->getContent());
    }

    public function test_deleting_an_upload_removes_its_file_but_a_receipt_cannot_be_deleted(): void
    {
        Queue::fake();
        $df = $this->user('FinancialDirector');
        $this->upload($df, [UploadedFile::fake()->createWithContent('engano.pdf', self::pdf())], 2026, 9);
        $doc = AccountingDocument::firstOrFail();

        $this->actingAs($df)->delete(route('accounting.destroy', $doc->id))->assertRedirect();
        Storage::disk('private')->assertMissing($doc->path);
        $this->assertDatabaseMissing('accounting_documents', ['id' => $doc->id]);

        $receipt = $this->doc(['source' => AccountingDocument::SOURCE_COMMISSION_RECEIPT]);
        $this->actingAs($df)->delete(route('accounting.destroy', $receipt->id))->assertStatus(422);
        $this->assertDatabaseHas('accounting_documents', ['id' => $receipt->id]);
    }

    // ---- mês ----

    public function test_month_assignment_follows_the_document_date_unless_she_chose_or_moved_it(): void
    {
        Queue::fake();
        $df = $this->user('FinancialDirector');
        $this->aiAnswer = ['type' => 'fatura', 'direction' => 'despesa', 'entity_name' => 'Fornecedor Sintético',
            'entity_nif' => '500000000', 'document_number' => 'FT 1', 'date' => '2026-09-12', 'total' => 12.3, 'vat' => 2.3, 'confidence' => 0.9];

        // Sem mês (na lista): fica no mês corrente até ser lido, depois no da data.
        $this->upload($df, [UploadedFile::fake()->createWithContent('a.pdf', self::pdf('a'))])->assertRedirect(route('accounting.index'));
        $byDate = AccountingDocument::firstOrFail();
        $this->assertSame([2026, 10, true], [$byDate->period_year, $byDate->period_month, $byDate->period_follows_date]);
        $this->run_($byDate);
        $this->assertSame([2026, 9], [$byDate->fresh()->period_year, $byDate->fresh()->period_month]);

        // Na página de outubro: fica em outubro, mesmo com data de setembro.
        $this->upload($df, [UploadedFile::fake()->createWithContent('b.pdf', self::pdf('b'))], 2026, 10);
        $chosen = AccountingDocument::where('original_name', 'b.pdf')->firstOrFail();
        $this->run_($chosen);
        $this->assertSame([2026, 10, false], [$chosen->fresh()->period_year, $chosen->fresh()->period_month, $chosen->fresh()->period_follows_date]);

        // Mudar de mês: passa a ser escolha dela; uma releitura não o tira de lá.
        $this->actingAs($df)->post(route('accounting.move'), ['ids' => [$byDate->id], 'year' => 2026, 'month' => 10])
            ->assertSessionHas('success');
        $this->assertSame([2026, 10, false], [$byDate->fresh()->period_year, $byDate->fresh()->period_month, $byDate->fresh()->period_follows_date]);
        $this->run_($byDate);
        $this->assertSame(10, $byDate->fresh()->period_month);
    }

    // ---- recibos dos agentes ----

    private function receipt(string $uploadedAt, string $bytes = 'RECIBO'): CommissionReceipt
    {
        $status = CommissionStatus::firstWhere('slug', 'pending-payment') ?? CommissionStatus::forceCreate(['name' => 'Pendente', 'slug' => 'pending-payment']);
        $agent = User::factory()->create(['name' => 'Agente Sintético']);
        $commission = Commission::create([
            'year' => 2026, 'month' => 8, 'user_id' => $agent->id, 'commission_status_id' => $status->id,
            'total_api' => 0, 'gross_commission' => 0, 'retention_fund' => 0, 'net_amount' => 0,
            'commission_refund_total' => 0, 'total_charged' => 0, 'cancellation_debt_created' => 0, 'cancellation_debt_deducted' => 0,
        ]);
        $path = "commissions/{$commission->id}/receipts/receipt_x.pdf";
        Storage::disk('private')->put($path, Crypt::encrypt($bytes));
        $document = Document::create(['name' => 'recibo-verde.pdf', 'path' => $path, 'size' => strlen($bytes), 'url' => null,
            'commission_id' => $commission->id, 'document_type' => 'commission_receipt', 'is_sensitive' => true, 'encrypted' => true]);
        $document->forceFill(['created_at' => $uploadedAt])->save();

        return CommissionReceipt::create(['commission_id' => $commission->id, 'user_id' => $agent->id, 'document_id' => $document->id,
            'file_name' => 'recibo-verde.pdf', 'path' => $path, 'bucket' => 'private']);
    }

    public function test_agent_receipts_are_offered_in_the_month_they_were_uploaded_as_references_and_can_be_excluded(): void
    {
        Queue::fake();
        $df = $this->user('FinancialDirector');
        $september = $this->receipt('2026-09-15 10:00:00', self::pdf('Recibo verde sintético'));
        $this->receipt('2026-10-02 10:00:00');
        $filesBefore = count(Storage::disk('private')->allFiles());

        $this->actingAs($df)->get(route('accounting.month', [2026, 9]))->assertOk()
            ->assertInertia(fn ($page) => $page->has('documents', 1)
                ->where('documents.0.source', 'commission_receipt')
                ->where('documents.0.agent', 'Agente Sintético')
                ->where('documents.0.direction', 'despesa'));

        $ref = AccountingDocument::firstOrFail();
        $this->assertSame($september->id, $ref->commission_receipt_id);
        $this->assertSame($september->document_id, $ref->document_id);
        $this->assertNull($ref->path);
        $this->assertCount($filesBefore, Storage::disk('private')->allFiles(), 'o recibo não é copiado');
        Queue::assertPushed(ReadAccountingDocument::class, 1);

        // O ficheiro serve-se a partir do documento do agente.
        $this->assertSame(self::pdf('Recibo verde sintético'), $this->actingAs($df)->get(route('accounting.file', $ref->id))->getContent());

        // Excluído: fica na lista, sai das verificações e da exportação, e não volta a entrar.
        $this->actingAs($df)->post(route('accounting.exclude', $ref->id))->assertRedirect();
        $this->actingAs($df)->get(route('accounting.month', [2026, 9]))
            ->assertInertia(fn ($page) => $page->has('documents', 1)->where('documents.0.excluded', true));
        $this->assertSame(1, AccountingDocument::count());
        $this->assertCount(0, app(AccountingExport::class)->documents(2026, 9));

        $this->actingAs($df)->post(route('accounting.include', $ref->id));
        $this->assertCount(1, app(AccountingExport::class)->documents(2026, 9));

        // Outubro recebe o seu.
        $this->actingAs($df)->get(route('accounting.month', [2026, 10]))->assertInertia(fn ($page) => $page->has('documents', 1));
    }

    // ---- leitura ----

    public function test_the_extraction_reads_ocr_text_with_the_faked_model_and_stores_the_fields(): void
    {
        $doc = $this->doc(['read_status' => AccountingDocument::READ_PENDING, 'confidence' => null]);
        Storage::disk('private')->put('accounting/x.pdf', Crypt::encrypt(self::pdf()));
        $doc->update(['path' => 'accounting/x.pdf']);
        $this->textRead = ['text' => "FATURA FT 2026/77\nFornecedor Sintético Lda NIF PT 500 000 000", 'source' => 'ocr', 'pages' => 1];
        $this->aiAnswer = ['type' => 'fatura-recibo', 'direction' => 'despesa', 'entity_name' => '  Fornecedor  Sintético Lda ',
            'entity_nif' => 'PT 500 000 000', 'document_number' => 'FT 2026/77', 'date' => '2026-09-03',
            'total' => '1.234,56', 'vat' => 230.85, 'confidence' => 0.88];

        $this->assertSame(AccountingDocument::READ_DONE, $this->run_($doc));

        $doc->refresh();
        $this->assertSame(['fatura-recibo', 'despesa', 'Fornecedor Sintético Lda', '500000000', 'FT 2026/77', '2026-09-03', '1234.56', '230.85', '0.88', 'ocr', 1],
            [$doc->doc_type, $doc->direction, $doc->entity_name, $doc->entity_nif, $doc->doc_number, $doc->doc_date->format('Y-m-d'),
                $doc->total, $doc->vat, $doc->confidence, $doc->text_source, $doc->pages]);
        $this->assertCount(1, $this->aiRequests);
        $this->assertStringContainsString('FATURA FT 2026/77', $this->aiRequests[0][1]['content']);
    }

    public function test_invalid_model_values_are_dropped_not_invented(): void
    {
        $doc = $this->doc(['read_status' => AccountingDocument::READ_PENDING, 'path' => 'accounting/y.pdf']);
        Storage::disk('private')->put('accounting/y.pdf', Crypt::encrypt(self::pdf()));
        $this->aiAnswer = ['type' => 'fatura falsa', 'direction' => 'talvez', 'entity_nif' => '12', 'date' => '03/09/2026',
            'total' => 'mil euros', 'confidence' => 7];

        $this->run_($doc);

        $doc->refresh();
        $this->assertSame(AccountingDocument::READ_DONE, $doc->read_status);
        $this->assertNull($doc->doc_type);
        $this->assertNull($doc->entity_nif);
        $this->assertNull($doc->doc_date);
        $this->assertNull($doc->total);
        $this->assertNull($doc->confidence);
    }

    public function test_human_corrections_are_marked_reviewed_and_never_overwritten_by_a_rerun(): void
    {
        Queue::fake();
        $df = $this->user('FinancialDirector');
        $doc = $this->doc(['path' => 'accounting/z.pdf', 'entity_name' => 'Lido Mal', 'total' => '10.00', 'doc_type' => 'outro']);
        Storage::disk('private')->put('accounting/z.pdf', Crypt::encrypt(self::pdf()));

        $this->actingAs($df)->patch(route('accounting.update', $doc->id), ['entity_name' => 'Nome Certo', 'total' => '12.50'])
            ->assertSessionHas('success');
        $doc->refresh();
        $this->assertSame(['entity_name', 'total'], $doc->reviewed_fields);
        $this->assertSame('Nome Certo', $doc->entity_name);

        $this->actingAs($df)->post(route('accounting.retry', $doc->id))->assertRedirect();
        Queue::assertPushed(ReadAccountingDocument::class);
        $this->assertSame(AccountingDocument::READ_PENDING, $doc->fresh()->read_status);

        $this->aiAnswer = ['type' => 'fatura', 'direction' => 'despesa', 'entity_name' => 'Outra Vez Mal', 'total' => 99, 'confidence' => 0.9];
        (new ReadAccountingDocument($doc->id))->handle(app(AccountingExtraction::class));

        $doc->refresh();
        $this->assertSame('Nome Certo', $doc->entity_name);
        $this->assertSame('12.50', $doc->total);
        $this->assertSame('fatura', $doc->doc_type, 'os campos não revistos seguem a leitura');
    }

    public function test_a_model_failure_leaves_the_document_unread_pauses_the_reading_and_logs_no_content(): void
    {
        $doc = $this->doc(['read_status' => AccountingDocument::READ_PENDING, 'path' => 'accounting/f.pdf']);
        Storage::disk('private')->put('accounting/f.pdf', Crypt::encrypt(self::pdf()));
        $this->aiFails = true;
        \Illuminate\Support\Facades\Log::spy();

        $this->assertSame(AccountingDocument::READ_FAILED, $this->run_($doc));
        $this->assertSame('ai_unavailable', $doc->fresh()->read_error);
        $this->assertTrue(AccountingExtraction::paused());

        // Em pausa: o documento seguinte nem chega ao modelo.
        $other = $this->doc(['read_status' => AccountingDocument::READ_PENDING, 'path' => 'accounting/f.pdf']);
        $this->run_($other);
        $this->assertCount(1, $this->aiRequests);
        $this->assertSame('ai_unavailable', $other->fresh()->read_error);

        \Illuminate\Support\Facades\Log::shouldNotHaveReceived('warning', [\Mockery::on(fn ($m) => str_contains((string) $m, 'SYNTHETIC'))]);
    }

    public function test_unreadable_documents_fail_with_their_reason(): void
    {
        Storage::disk('private')->put('accounting/n.pdf', Crypt::encrypt(self::pdf()));
        $noText = $this->doc(['read_status' => AccountingDocument::READ_PENDING, 'path' => 'accounting/n.pdf']);
        $this->textRead = ['text' => '', 'source' => null, 'pages' => 2];
        $this->run_($noText);
        $this->assertSame('no_text', $noText->fresh()->read_error);

        $noPages = $this->doc(['read_status' => AccountingDocument::READ_PENDING, 'path' => 'accounting/n.pdf']);
        $this->textRead = ['text' => '', 'source' => null, 'pages' => 0];
        $this->run_($noPages);
        $this->assertSame('no_pages', $noPages->fresh()->read_error);
        $this->assertTrue($noPages->fresh()->isEmptyOrUnreadable());

        $missing = $this->doc(['read_status' => AccountingDocument::READ_PENDING, 'path' => 'accounting/nao-existe.pdf']);
        $this->run_($missing);
        $this->assertSame('missing_file', $missing->fresh()->read_error);
        $this->assertCount(0, $this->aiRequests);
    }

    public function test_the_real_text_reader_reads_a_synthetic_pdf_without_ocr(): void
    {
        if (! is_executable('/usr/bin/pdftotext') || ! is_executable('/usr/bin/pdfinfo')) {
            $this->markTestSkipped('poppler-utils não instalado');
        }
        $read = (new AccountingTextReader)->read(self::pdf('Fatura FT 2026/5 de um fornecedor para a empresa com o total a pagar'), 'application/pdf');

        $this->assertSame('text', $read['source']);
        $this->assertSame(1, $read['pages']);
        $this->assertStringContainsString('FT 2026/5', $read['text']);
        $this->assertSame(0, (new AccountingTextReader)->read('%PDF-1.4 truncado', 'application/pdf')['pages']);
    }

    // ---- verificações ----

    public function test_the_pack_flags_duplicates_empty_unread_low_confidence_and_missing_recurring(): void
    {
        $ceo = $this->user('CEO');
        // Agosto: Telecom e Seguradora.
        $this->doc(['period_month' => 8, 'entity_nif' => '501111111', 'entity_name' => 'Telecom Sintética']);
        $this->doc(['period_month' => 8, 'entity_nif' => '502222222', 'entity_name' => 'Seguradora Sintética']);
        // Setembro: só a Telecom, com um duplicado exato e um provável.
        $a = $this->doc(['original_name' => 'telecom.pdf', 'sha256' => str_repeat('a', 64), 'entity_nif' => '501111111', 'entity_name' => 'Telecom Sintética', 'doc_number' => 'FT 9', 'total' => '30.00']);
        $b = $this->doc(['original_name' => 'telecom (1).pdf', 'sha256' => str_repeat('a', 64), 'entity_nif' => '501111111', 'doc_number' => 'FT 9', 'total' => '30.00']);
        $c = $this->doc(['original_name' => 'telecom-digitalizada.pdf', 'sha256' => str_repeat('c', 64), 'entity_nif' => 'PT501111111', 'doc_number' => 'ft 9', 'total' => '30']);
        $empty = $this->doc(['original_name' => 'vazio.pdf', 'size' => 0, 'read_status' => AccountingDocument::READ_FAILED, 'read_error' => 'empty']);
        $unread = $this->doc(['original_name' => 'por-ler.pdf', 'read_status' => AccountingDocument::READ_FAILED, 'read_error' => 'no_text']);
        $low = $this->doc(['original_name' => 'duvida.pdf', 'confidence' => 0.4]);
        // Excluído: não conta para nada.
        $this->doc(['original_name' => 'excluido.pdf', 'sha256' => str_repeat('a', 64), 'excluded_at' => now(), 'entity_nif' => '502222222']);

        $checks = [];
        $this->actingAs($ceo)->get(route('accounting.month', [2026, 9]))->assertOk()
            ->assertInertia(function ($page) use (&$checks) {
                $checks = collect($page->toArray()['props']['checks'])->keyBy('kind')->all();
            });

        $this->assertSame(['duplicate', 'probable_duplicate', 'empty', 'unread', 'low_confidence', 'missing_recurring'], array_keys($checks));
        $this->assertSame([$a->id, $b->id], $checks['duplicate']['document_ids']);
        $this->assertEqualsCanonicalizing([$a->id, $b->id, $c->id], $checks['probable_duplicate']['document_ids']);
        $this->assertSame([$empty->id], $checks['empty']['document_ids']);
        $this->assertSame([$unread->id], $checks['unread']['document_ids']);
        $this->assertSame([$low->id], $checks['low_confidence']['document_ids']);
        $this->assertStringContainsString('Seguradora Sintética', $checks['missing_recurring']['message']);
        $this->assertStringNotContainsString('Telecom', $checks['missing_recurring']['message']);

        // Rever o documento de confiança baixa (todos os campos) tira-o da lista.
        $low->update(['reviewed_fields' => \App\Models\AccountingDocument::EXTRACTED_FIELDS]);
        $this->assertFalse($low->fresh()->isLowConfidence());
    }

    // ---- exportação ----

    public function test_the_export_zip_holds_the_decrypted_files_and_the_spreadsheet_in_her_layout(): void
    {
        $ceo = $this->user('CEO');
        Storage::disk('private')->put('accounting/1.pdf', Crypt::encrypt(self::pdf('um')));
        Storage::disk('private')->put('accounting/2.pdf', Crypt::encrypt(self::pdf('dois')));
        Storage::disk('private')->put('accounting/3.pdf', Crypt::encrypt(self::pdf('tres')));
        $this->doc(['path' => 'accounting/1.pdf', 'doc_date' => '2026-09-10', 'entity_name' => 'Fornecedor Ção', 'entity_nif' => '012345678',
            'doc_number' => 'FT 1', 'doc_type' => 'fatura', 'direction' => 'despesa', 'total' => '100.00', 'vat' => '18.70']);
        $this->doc(['path' => 'accounting/2.pdf', 'doc_date' => '2026-09-03', 'entity_name' => 'Cliente Sintético', 'doc_type' => 'fatura',
            'direction' => 'receita', 'total' => '250.50']);
        // Mesmo nome de ficheiro gerado: tem de sair único.
        $this->doc(['path' => 'accounting/3.pdf', 'doc_date' => '2026-09-10', 'entity_name' => 'Fornecedor Ção', 'doc_type' => 'fatura',
            'direction' => 'despesa', 'total' => '20.00']);
        $this->doc(['path' => 'accounting/1.pdf', 'excluded_at' => now(), 'entity_name' => 'Excluído', 'direction' => 'despesa', 'total' => '999']);

        $response = $this->actingAs($ceo)->get(route('accounting.export.zip', [2026, 9]));
        $response->assertOk()->assertDownload('Despesas Setembro 2026.zip');
        $zipPath = $response->baseResponse->getFile()->getPathname();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        sort($names);
        $this->assertSame([
            'Despesas Setembro 2026.xlsx',
            'documentos/2026-09-03 Cliente Sintetico - fatura.pdf',
            'documentos/2026-09-10 Fornecedor Cao - fatura (2).pdf',
            'documentos/2026-09-10 Fornecedor Cao - fatura.pdf',
        ], $names);
        $this->assertSame(self::pdf('um'), $zip->getFromName('documentos/2026-09-10 Fornecedor Cao - fatura.pdf'));

        $xlsx = tempnam(sys_get_temp_dir(), 'acc').'.xlsx';
        file_put_contents($xlsx, $zip->getFromName('Despesas Setembro 2026.xlsx'));
        $zip->close();
        $sheet = IOFactory::load($xlsx)->getActiveSheet();
        @unlink($xlsx);

        $this->assertSame('Setembro', $sheet->getTitle());
        $this->assertSame(AccountingExport::HEADERS, $sheet->rangeToArray('A1:H1')[0]);
        // Pela data: o cliente (3/9) primeiro.
        $this->assertSame('Cliente Sintético', $sheet->getCell('B2')->getValue());
        $this->assertNull($sheet->getCell('C2')->getValue());
        $this->assertEquals(250.5, $sheet->getCell('D2')->getValue());
        $this->assertSame('03/09/2026', $sheet->getCell('A2')->getFormattedValue());
        $this->assertSame('Fornecedor Ção', $sheet->getCell('B3')->getValue());
        $this->assertEquals(100, $sheet->getCell('C3')->getValue());
        $this->assertSame('012345678', $sheet->getCell('F3')->getValue(), 'o NIF mantém o zero à esquerda');
        $this->assertSame('Fatura', $sheet->getCell('E3')->getValue());
        $this->assertEquals(18.7, $sheet->getCell('H3')->getValue());
        $this->assertSame('Total', $sheet->getCell('A5')->getValue());
        $this->assertEquals(120, $sheet->getCell('C5')->getCalculatedValue());
        $this->assertEquals(250.5, $sheet->getCell('D5')->getCalculatedValue());
        $this->assertSame('Lucro', $sheet->getCell('A6')->getValue());
        $this->assertEquals(130.5, $sheet->getCell('D6')->getCalculatedValue());
        $this->assertSame('', (string) $sheet->getCell('B7')->getValue(), 'o excluído não entra');

        $this->actingAs($ceo)->get(route('accounting.export.xlsx', [2026, 9]))->assertOk()->assertDownload('Despesas Setembro 2026.xlsx');
        $this->actingAs($ceo)->get(route('accounting.month', [2026, 9]))
            ->assertInertia(fn ($page) => $this->assertEquals(['out' => 120, 'in' => 250.5, 'profit' => 130.5], $page->toArray()['props']['totals']));
    }
}
