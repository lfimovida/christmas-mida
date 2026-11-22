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

    /** Corre enquanto o modelo falso «pensa» (uma correção dela a meio da leitura). */
    private ?\Closure $duringAi = null;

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
        if ($this->duringAi !== null) {
            ($this->duringAi)();
        }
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
        if (! array_key_exists('path', $attributes) && ($attributes['source'] ?? AccountingDocument::SOURCE_UPLOAD) === AccountingDocument::SOURCE_UPLOAD) {
            Storage::disk('private')->put('accounting/default.pdf', Crypt::encrypt(self::pdf()));
            $attributes['path'] = 'accounting/default.pdf';
        }

        return AccountingDocument::create($attributes + [
            'period_year' => 2026, 'period_month' => 9, 'source' => AccountingDocument::SOURCE_UPLOAD,
            'original_name' => 'doc.pdf', 'mime' => 'application/pdf', 'size' => 100,
            'read_status' => AccountingDocument::READ_DONE, 'confidence' => 0.95,
        ]);
    }

    /** As props da página do mês (setembro de 2026). */
    private function monthProps(User $user): array
    {
        $props = [];
        $this->actingAs($user)->get(route('accounting.month', [2026, 9]))->assertOk()
            ->assertInertia(function ($page) use (&$props) {
                $props = $page->toArray()['props'];
            });

        return $props;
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

        // Carregar só os põe «na fila»; quem os despacha é o dispatch-reads.
        Queue::assertNothingPushed();
        $this->assertSame(2, AccountingDocument::where('read_status', AccountingDocument::READ_PENDING)->count());
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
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

    private function receipt(string $uploadedAt, string $bytes = 'RECIBO', float $net = 0, ?string $nif = null): CommissionReceipt
    {
        $status = CommissionStatus::firstWhere('slug', 'pending-payment') ?? CommissionStatus::forceCreate(['name' => 'Pendente', 'slug' => 'pending-payment']);
        $agent = User::factory()->create(['name' => 'Agente Sintético']);
        $agent->forceFill(['taxpayer_number' => $nif])->save();
        $commission = Commission::create([
            'year' => 2026, 'month' => 8, 'user_id' => $agent->id, 'commission_status_id' => $status->id,
            'total_api' => 0, 'gross_commission' => 0, 'retention_fund' => 0, 'net_amount' => $net,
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
        // Um recibo não vai à fila da IA: os campos vêm da plataforma.
        Queue::assertNothingPushed();
        $this->assertSame(AccountingDocument::READ_DONE, $ref->read_status);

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

    public function test_a_receipt_is_filled_from_the_platform_without_asking_the_ai(): void
    {
        $df = $this->user('FinancialDirector');
        $receipt = $this->receipt('2026-09-15 10:00:00', self::pdf('Recibo verde sintético'), 1234.5, 'PT 123 456 789');
        // Um acerto da Financeira: o recibo é do «Total Líquido» (líquido + acertos).
        \App\Models\CommissionAdjustment::create(['commission_id' => $receipt->commission_id, 'description' => 'Acerto sintético',
            'amount' => -34.50, 'category' => 'correction', 'created_by' => $df->id]);
        \App\Models\CommissionAdjustment::create(['commission_id' => $receipt->commission_id, 'description' => 'Bónus sintético',
            'amount' => 10.00, 'category' => 'bonus', 'created_by' => $df->id]);

        $this->actingAs($df)->get(route('accounting.month', [2026, 9]))->assertOk();

        $ref = AccountingDocument::firstOrFail();
        $this->assertSame(['fatura-recibo', 'despesa', 'Agente Sintético', '123456789', '2026-09-15', '1210.00', 'platform', AccountingDocument::READ_DONE],
            [$ref->doc_type, $ref->direction, $ref->entity_name, $ref->entity_nif, $ref->doc_date->format('Y-m-d'), $ref->total, $ref->text_source, $ref->read_status]);
        $this->assertSame(hash('sha256', self::pdf('Recibo verde sintético')), $ref->sha256);
        $this->assertSame('application/pdf', $ref->mime);
        $this->assertCount(0, $this->aiRequests);

        // O que ela corrigiu fica quando o recibo é preenchido outra vez.
        $this->actingAs($df)->patch(route('accounting.update', $ref->id), ['total' => '1000.00']);
        $this->actingAs($df)->post(route('accounting.retry', $ref->id))->assertSessionHas('success');
        $this->assertSame('1000.00', $ref->fresh()->total);
        $this->assertSame('Agente Sintético', $ref->fresh()->entity_name);
        $this->assertCount(0, $this->aiRequests);
    }

    public function test_a_receipt_the_agent_withdrew_leaves_the_pack_and_its_totals(): void
    {
        $df = $this->user('FinancialDirector');
        $receipt = $this->receipt('2026-09-15 10:00:00', self::pdf('Recibo'), 300);
        $this->doc(['entity_name' => 'Fornecedor', 'direction' => 'despesa', 'total' => '50.00']);

        $this->assertEquals(['out' => 350, 'in' => 0, 'profit' => -350], $this->monthProps($df)['totals']);
        $ref = AccountingDocument::whereNotNull('commission_receipt_id')->firstOrFail();

        // O agente apaga o recibo.
        $receipt->delete();

        $props = $this->monthProps($df);
        $this->assertEquals(['out' => 50, 'in' => 0, 'profit' => -50], $props['totals']);
        $shown = collect($props['documents'])->firstWhere('id', $ref->id);
        $this->assertTrue($shown['withdrawn']);
        $this->assertTrue($shown['excluded']);
        $this->assertSame('receipt_withdrawn', $ref->fresh()->read_error);
        $this->assertNotNull($ref->fresh()->excluded_at);
        $this->assertCount(1, app(AccountingExport::class)->documents(2026, 9));
        $this->actingAs($df)->post(route('accounting.include', $ref->id))->assertStatus(422);
        $this->assertNotNull($ref->fresh()->excluded_at);
    }

    public function test_a_receipt_the_agent_withdrew_is_listed_in_the_zip_as_missing(): void
    {
        // Vitor 10/11: retirado o recibo, os totais corrigiam-se mas o ZIP não
        // trazia o «FICHEIROS EM FALTA.txt» que a spec pede. O agente retira-o
        // pelo ecrã das comissões (a rota verdadeira, não Tinker).
        $df = $this->user('FinancialDirector');
        $receipt = $this->receipt('2026-09-15 10:00:00', self::pdf('Recibo retirado'), 25);
        $this->doc(['entity_name' => 'Fornecedor', 'doc_date' => '2026-09-01', 'direction' => 'despesa', 'total' => '5.00']);
        $this->assertEquals(['out' => 30, 'in' => 0, 'profit' => -30], $this->monthProps($df)['totals']);

        $agent = User::findOrFail($receipt->user_id);
        $this->actingAs($agent)->deleteJson('/api/commissions/'.$receipt->commission_id.'/receipt')->assertOk();
        $this->assertNull(CommissionReceipt::find($receipt->id));

        $response = $this->actingAs($df)->get(route('accounting.export.zip', [2026, 9]));
        $response->assertOk();
        $zip = new ZipArchive;
        $zip->open($response->baseResponse->getFile()->getPathname());
        $list = $zip->getFromName('FICHEIROS EM FALTA.txt');
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();

        $this->assertNotFalse($list, 'o ZIP tem de trazer a lista');
        $this->assertStringContainsString('retirados da plataforma pelo agente', $list);
        $this->assertStringContainsString('Agente Sintético — 25,00 € — recibo-verde.pdf', $list);
        $this->assertStringNotContainsString('já não está no servidor', $list, 'nenhum ficheiro do pacote falta');
        $this->assertSame(['Despesas Setembro 2026.xlsx', 'documentos/2026-09-01 Fornecedor.pdf', 'FICHEIROS EM FALTA.txt'], $names);
        $this->assertEquals(['out' => 5, 'in' => 0, 'profit' => -5], $this->monthProps($df)['totals']);
    }

    public function test_the_zip_has_no_missing_list_when_nothing_is_missing_or_withdrawn(): void
    {
        $ceo = $this->user('CEO');
        $this->receipt('2026-09-15 10:00:00', self::pdf('Recibo'), 25);
        $this->doc(['entity_name' => 'Fornecedor', 'direction' => 'despesa', 'total' => '5.00']);

        $response = $this->actingAs($ceo)->get(route('accounting.export.zip', [2026, 9]));
        // LF-100891 — an export is never kept by the browser or a proxy (download() marks itself public).
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $sheet = $this->actingAs($ceo)->get(route('accounting.export.xlsx', [2026, 9]));
        $sheet->assertOk();
        $this->assertSame('no-store, private', $sheet->headers->get('Cache-Control'));
        $zip = new ZipArchive;
        $zip->open($response->baseResponse->getFile()->getPathname());
        $this->assertFalse($zip->getFromName('FICHEIROS EM FALTA.txt'));
        $zip->close();
    }

    public function test_the_export_syncs_receipts_first_without_opening_the_month(): void
    {
        $ceo = $this->user('CEO');
        $this->receipt('2026-09-15 10:00:00', self::pdf('Recibo'), 300);

        $response = $this->actingAs($ceo)->get(route('accounting.export.zip', [2026, 9]));
        $response->assertOk();
        $zip = new ZipArchive;
        $zip->open($response->baseResponse->getFile()->getPathname());
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        $this->assertContains('documentos/2026-09-15 Agente Sintetico - fatura-recibo.pdf', $names);
    }

    public function test_the_zip_and_excel_export_an_included_receipt_alongside_uploads_without_lazy_loading(): void
    {
        // Lazy loading só rebenta com mais de um modelo na coleção: dois
        // recibos e um upload, como no mês verdadeiro (validação em Chrome, 500).
        $this->assertTrue(\Illuminate\Database\Eloquent\Model::preventsLazyLoading());
        $ceo = $this->user('CEO');
        $this->receipt('2026-09-15 10:00:00', self::pdf('Recibo um'), 300);
        $this->receipt('2026-09-16 10:00:00', self::pdf('Recibo dois'), 200);
        $this->doc(['entity_name' => 'Fornecedor', 'doc_date' => '2026-09-01', 'doc_type' => 'fatura', 'direction' => 'despesa', 'total' => '5.00']);
        $this->actingAs($ceo)->get(route('accounting.month', [2026, 9]))->assertOk();

        $response = $this->actingAs($ceo)->get(route('accounting.export.zip', [2026, 9]));
        $response->assertOk();
        $zip = new ZipArchive;
        $zip->open($response->baseResponse->getFile()->getPathname());
        $one = $zip->getFromName('documentos/2026-09-15 Agente Sintetico - fatura-recibo.pdf');
        $two = $zip->getFromName('documentos/2026-09-16 Agente Sintetico - fatura-recibo.pdf');
        $missing = $zip->getFromName('FICHEIROS EM FALTA.txt');
        $zip->close();
        $this->assertSame(self::pdf('Recibo um'), $one);
        $this->assertSame(self::pdf('Recibo dois'), $two);
        $this->assertFalse($missing);

        $this->actingAs($ceo)->get(route('accounting.export.xlsx', [2026, 9]))->assertOk();
    }

    public function test_without_ai_configured_each_queued_row_says_why(): void
    {
        config(['services.mida.azure.endpoint' => null, 'services.mida.azure.api_key' => null]);
        $df = $this->user('FinancialDirector');
        $doc = $this->doc(['read_status' => AccountingDocument::READ_PENDING]);

        $shown = collect($this->monthProps($df)['documents'])->firstWhere('id', $doc->id);
        $this->assertSame(AccountingDocument::READ_ERRORS['ai_not_configured'], $shown['read_error']);
    }

    public function test_receipt_sync_is_idempotent_even_when_two_requests_race(): void
    {
        $receipt = $this->receipt('2026-09-15 10:00:00', self::pdf('Recibo'), 300);
        $pack = app(\App\Services\Accounting\AccountingPack::class);

        // Outro pedido inseriu-o entre a nossa leitura e a nossa escrita: o
        // createOrFirst apanha a chave única em vez de rebentar ou duplicar.
        AccountingDocument::create(['commission_receipt_id' => $receipt->id, 'period_year' => 2026, 'period_month' => 9,
            'source' => AccountingDocument::SOURCE_COMMISSION_RECEIPT, 'document_id' => $receipt->document_id, 'original_name' => 'recibo.pdf',
            'read_status' => AccountingDocument::READ_DONE]);
        $doc = AccountingDocument::createOrFirst(['commission_receipt_id' => $receipt->id], ['period_year' => 2026, 'period_month' => 9,
            'source' => AccountingDocument::SOURCE_COMMISSION_RECEIPT, 'original_name' => 'x']);
        $this->assertFalse($doc->wasRecentlyCreated);

        $this->assertSame(0, $pack->syncReceipts(2026, 9));
        $this->assertSame(0, $pack->syncReceipts(2026, 9));
        $this->assertSame(1, AccountingDocument::count());
    }

    public function test_the_zip_lists_files_missing_from_the_server_and_the_month_flags_them(): void
    {
        $ceo = $this->user('CEO');
        $gone = $this->doc(['path' => 'accounting/perdido.pdf', 'original_name' => 'perdido.pdf', 'entity_name' => 'Fornecedor', 'total' => '5.00', 'direction' => 'despesa']);

        $checks = [];
        $this->actingAs($ceo)->get(route('accounting.month', [2026, 9]))
            ->assertInertia(function ($page) use (&$checks) {
                $checks = collect($page->toArray()['props']['checks'])->keyBy('kind')->all();
            });
        $this->assertSame([$gone->id], $checks['missing_file']['document_ids']);

        $response = $this->actingAs($ceo)->get(route('accounting.export.zip', [2026, 9]));
        $zip = new ZipArchive;
        $zip->open($response->baseResponse->getFile()->getPathname());
        $list = $zip->getFromName('FICHEIROS EM FALTA.txt');
        $zip->close();
        $this->assertNotFalse($list);
        $this->assertStringContainsString('perdido.pdf', $list);
    }

    public function test_the_month_list_on_the_31st_shows_the_previous_month_not_the_same_one(): void
    {
        CarbonImmutable::setTestNow('2026-03-31 10:00:00');
        \Illuminate\Support\Carbon::setTestNow('2026-03-31 10:00:00');
        $ceo = $this->user('CEO');

        $this->actingAs($ceo)->get(route('accounting.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('months.0.label', 'Março 2026')->where('months.1.label', 'Fevereiro 2026')->has('months', 2));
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
        $this->assertSame(AccountingDocument::READ_PENDING, $doc->fresh()->read_status);

        $this->aiAnswer = ['type' => 'fatura', 'direction' => 'despesa', 'entity_name' => 'Outra Vez Mal', 'total' => 99, 'confidence' => 0.9];
        (new ReadAccountingDocument($doc->id))->handle(app(AccountingExtraction::class));

        $doc->refresh();
        $this->assertSame('Nome Certo', $doc->entity_name);
        $this->assertSame('12.50', $doc->total);
        $this->assertSame('fatura', $doc->doc_type, 'os campos não revistos seguem a leitura');
    }

    public function test_two_corrections_at_the_same_time_keep_both_reviewed_marks(): void
    {
        // Vitor 10/11 (revisão de código): a correção juntava as marcas «revisto»
        // à cópia do route binding. Outra correção gravada entre essa leitura e
        // a escrita (outro separador, duplo clique) perdia a sua marca, e a
        // releitura seguinte escrevia por cima do campo já corrigido.
        Queue::fake();
        $df = $this->user('FinancialDirector');
        $doc = $this->doc(['path' => 'accounting/r.pdf', 'entity_name' => 'Lido Mal', 'total' => '10.00', 'doc_type' => 'outro']);
        Storage::disk('private')->put('accounting/r.pdf', Crypt::encrypt(self::pdf()));

        // O pedido B («IVA») carrega o documento; logo a seguir o pedido A
        // («Total») grava a sua correção, antes de B escrever.
        $raced = false;
        AccountingDocument::retrieved(function (AccountingDocument $loaded) use (&$raced, $doc) {
            if ($raced || $loaded->id !== $doc->id) {
                return;
            }
            $raced = true;
            \Illuminate\Support\Facades\DB::table('accounting_documents')->where('id', $doc->id)
                ->update(['total' => '12.50', 'reviewed_fields' => json_encode(['total'])]);
        });
        $this->actingAs($df)->patch(route('accounting.update', $doc->id), ['vat' => '2.30'])->assertSessionHas('success');
        $this->assertTrue($raced);

        $doc->refresh();
        $this->assertEqualsCanonicalizing(['total', 'vat'], $doc->reviewed_fields);
        $this->assertSame(['12.50', '2.30'], [$doc->total, $doc->vat]);

        // A releitura não toca em nenhum dos dois.
        $this->actingAs($df)->post(route('accounting.retry', $doc->id))->assertRedirect();
        $this->aiAnswer = ['type' => 'fatura', 'direction' => 'despesa', 'entity_name' => 'IA', 'total' => 99, 'vat' => 9, 'confidence' => 0.9];
        (new ReadAccountingDocument($doc->id))->handle(app(AccountingExtraction::class));
        $doc->refresh();
        $this->assertSame(['12.50', '2.30', 'fatura'], [$doc->total, $doc->vat, $doc->doc_type]);
    }

    public function test_a_correction_made_while_the_ai_is_reading_survives_the_read(): void
    {
        $df = $this->user('FinancialDirector');
        $doc = $this->doc(['read_status' => AccountingDocument::READ_PENDING, 'entity_name' => null, 'confidence' => null]);
        $this->aiAnswer = ['type' => 'fatura', 'direction' => 'despesa', 'entity_name' => 'IA Errada', 'total' => 40, 'confidence' => 0.9];
        // Ela corrige o nome pelo ecrã enquanto o OCR + modelo correm.
        $this->duringAi = function () use ($df, $doc) {
            $this->duringAi = null;
            $this->actingAs($df)->patch(route('accounting.update', $doc->id), ['entity_name' => 'Nome Dela'])->assertSessionHas('success');
        };

        (new ReadAccountingDocument($doc->id))->handle(app(AccountingExtraction::class));

        $doc->refresh();
        $this->assertCount(1, $this->aiRequests);
        $this->assertSame('Nome Dela', $doc->entity_name);
        $this->assertSame(['entity_name'], $doc->reviewed_fields);
        $this->assertSame([AccountingDocument::READ_DONE, '40.00', 'fatura'], [$doc->read_status, $doc->total, $doc->doc_type]);
    }

    public function test_a_model_failure_pauses_the_reading_and_the_document_is_read_again_by_itself_after_the_pause(): void
    {
        Queue::fake();
        $doc = $this->doc(['read_status' => AccountingDocument::READ_PENDING, 'path' => 'accounting/f.pdf']);
        Storage::disk('private')->put('accounting/f.pdf', Crypt::encrypt(self::pdf()));
        $this->aiFails = true;
        \Illuminate\Support\Facades\Log::spy();

        // Falhou: de volta «à fila», à espera do fim da pausa, uma tentativa gasta.
        $this->assertSame(AccountingDocument::READ_PENDING, $this->run_($doc));
        $doc->refresh();
        $this->assertSame(['ai_waiting', 1], [$doc->read_error, $doc->read_attempts]);
        $this->assertSame('2026-10-20 10:05:00', $doc->read_not_before->format('Y-m-d H:i:s'));
        $this->assertTrue(AccountingExtraction::paused());
        $this->assertFalse($doc->isStale(), 'à espera da pausa não é «parado»');

        // Em pausa: o documento seguinte nem chega ao modelo e não gasta tentativa.
        $other = $this->doc(['read_status' => AccountingDocument::READ_PENDING, 'path' => 'accounting/f.pdf']);
        $this->assertSame(AccountingDocument::READ_PENDING, $this->run_($other));
        $this->assertCount(1, $this->aiRequests);
        $this->assertSame(['ai_waiting', 0], [$other->fresh()->read_error, $other->fresh()->read_attempts]);

        // Durante a pausa o dispatch-reads não despacha nada.
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        Queue::assertNothingPushed();
        // Mesmo que a pausa se perca (cache limpa), cada um espera pela sua vez.
        Cache::forget(AccountingExtraction::PAUSE_KEY);
        $this->travelTo('2026-10-20 10:02:00');
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        Queue::assertNothingPushed();

        // Passada a pausa, volta a ser despachado e lido sozinho.
        $this->travelTo('2026-10-20 10:06:00');
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        Queue::assertPushed(ReadAccountingDocument::class, 2);
        $this->assertNotNull($doc->fresh()->queued_at);
        $this->aiFails = false;
        $this->aiAnswer = ['type' => 'fatura', 'direction' => 'despesa', 'total' => 10, 'confidence' => 0.9];
        (new ReadAccountingDocument($doc->id))->handle(app(AccountingExtraction::class));
        $this->assertSame(AccountingDocument::READ_DONE, $doc->fresh()->read_status);

        \Illuminate\Support\Facades\Log::shouldNotHaveReceived('warning', [\Mockery::on(fn ($m) => str_contains((string) $m, 'SYNTHETIC'))]);
    }

    public function test_after_max_attempts_a_document_stays_unread_with_the_button(): void
    {
        config(['accounting.max_attempts' => 3]);
        $doc = $this->doc(['read_status' => AccountingDocument::READ_PENDING, 'path' => 'accounting/f.pdf']);
        Storage::disk('private')->put('accounting/f.pdf', Crypt::encrypt(self::pdf()));
        $this->aiFails = true;

        foreach (['10:00', '10:06', '10:12'] as $i => $at) {
            $this->travelTo("2026-10-20 {$at}:00");
            Cache::forget(AccountingExtraction::PAUSE_KEY);
            $this->run_($doc);
        }
        $doc->refresh();
        $this->assertCount(3, $this->aiRequests);
        $this->assertSame([AccountingDocument::READ_FAILED, 'ai_unavailable', 3], [$doc->read_status, $doc->read_error, $doc->read_attempts]);

        // «Ler outra vez» recomeça as tentativas.
        $df = $this->user('FinancialDirector');
        $this->actingAs($df)->post(route('accounting.retry', $doc->id))->assertRedirect();
        $this->assertSame([AccountingDocument::READ_PENDING, 0, null], [$doc->fresh()->read_status, $doc->fresh()->read_attempts, $doc->fresh()->read_error]);
    }

    public function test_without_ai_configured_documents_wait_in_the_queue_with_the_reason_and_nothing_is_dispatched(): void
    {
        Queue::fake();
        config(['services.mida.azure.endpoint' => null, 'services.mida.azure.api_key' => null]);
        $doc = $this->doc(['read_status' => AccountingDocument::READ_PENDING, 'path' => 'accounting/f.pdf']);
        Storage::disk('private')->put('accounting/f.pdf', Crypt::encrypt(self::pdf()));

        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        Queue::assertNothingPushed();

        // Um job que já estava na fila deixa-o «na fila» com o motivo, sem tentativa gasta.
        $this->assertSame(AccountingDocument::READ_PENDING, $this->run_($doc));
        $this->assertSame(['ai_not_configured', 0], [$doc->fresh()->read_error, $doc->fresh()->read_attempts]);
        $this->assertCount(0, $this->aiRequests);
    }

    public function test_dispatch_is_paced_so_a_big_upload_does_not_hit_the_ai_all_at_once(): void
    {
        Queue::fake();
        config(['accounting.reads_per_minute' => 4]);
        foreach (range(1, 10) as $i) {
            $this->doc(['read_status' => AccountingDocument::READ_PENDING, 'original_name' => "d{$i}.pdf"]);
        }

        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        Queue::assertPushed(ReadAccountingDocument::class, 4);

        // Os 4 ainda em voo: nada mais sai no minuto seguinte.
        $this->travelTo('2026-10-20 10:01:00');
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        Queue::assertPushed(ReadAccountingDocument::class, 4);

        // Dois terminaram: entram dois, por ordem.
        AccountingDocument::whereNotNull('queued_at')->orderBy('id')->limit(2)->get()
            ->each(fn ($d) => $d->update(['read_status' => AccountingDocument::READ_DONE, 'queued_at' => null]));
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        Queue::assertPushed(ReadAccountingDocument::class, 6);
        $this->assertSame(4, AccountingDocument::whereNotNull('queued_at')->count());
    }

    public function test_stuck_documents_are_swept_interrupted_and_lost_jobs_are_requeued_then_given_up(): void
    {
        Queue::fake();
        config(['accounting.max_attempts' => 2]);
        $reading = $this->doc(['read_status' => AccountingDocument::READ_PROCESSING]);
        $lost = $this->doc(['read_status' => AccountingDocument::READ_PENDING, 'queued_at' => now()]);

        // Ainda dentro do prazo: nada muda e o ecrã não os mostra parados.
        $this->travelTo('2026-10-20 10:10:00');
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        $this->assertSame(AccountingDocument::READ_PROCESSING, $reading->fresh()->read_status);
        $this->assertFalse($reading->fresh()->isStale());

        // «A ler» há mais de 15 min: parado no ecrã; o sweep dá-o como interrompido.
        $this->travelTo('2026-10-20 10:16:00');
        $this->assertTrue($reading->fresh()->isStale());
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        $this->assertSame([AccountingDocument::READ_FAILED, 'interrupted'], [$reading->fresh()->read_status, $reading->fresh()->read_error]);

        // Despachado há mais de 30 min sem ser lido: volta à fila (gasta uma tentativa)…
        $this->travelTo('2026-10-20 10:31:00');
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        $lost->refresh();
        $this->assertSame([AccountingDocument::READ_PENDING, 1], [$lost->read_status, $lost->read_attempts]);
        $this->assertNotNull($lost->queued_at, 'despachado outra vez');
        Queue::assertPushed(ReadAccountingDocument::class, 1);

        // … e, perdido outra vez, fica «por ler», interrompido, com o botão.
        $this->travelTo('2026-10-20 11:02:00');
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        $this->assertSame([AccountingDocument::READ_FAILED, 'interrupted', 2], [$lost->fresh()->read_status, $lost->fresh()->read_error, $lost->fresh()->read_attempts]);
    }

    public function test_with_the_flag_off_a_queued_job_leaves_the_document_waiting_and_the_sweep_picks_it_up_later(): void
    {
        Queue::fake();
        $doc = $this->doc(['read_status' => AccountingDocument::READ_PENDING, 'queued_at' => now()]);

        config(['features.accounting' => false]);
        (new ReadAccountingDocument($doc->id))->handle(app(AccountingExtraction::class));
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        $this->assertSame(AccountingDocument::READ_PENDING, $doc->fresh()->read_status);
        $this->assertCount(0, $this->aiRequests);
        Queue::assertNothingPushed();

        config(['features.accounting' => true]);
        $this->travelTo('2026-10-20 10:31:00');
        $this->artisan('accounting:dispatch-reads')->assertSuccessful();
        Queue::assertPushed(ReadAccountingDocument::class, 1);
        $this->assertSame(AccountingDocument::READ_PENDING, $doc->fresh()->read_status);
    }

    public function test_read_again_for_the_month_takes_the_unread_and_the_stuck_but_not_the_hopeless(): void
    {
        $df = $this->user('FinancialDirector');
        $noText = $this->doc(['read_status' => AccountingDocument::READ_FAILED, 'read_error' => 'no_text']);
        $interrupted = $this->doc(['read_status' => AccountingDocument::READ_FAILED, 'read_error' => 'interrupted']);
        $empty = $this->doc(['read_status' => AccountingDocument::READ_FAILED, 'read_error' => 'empty', 'size' => 0]);
        $stuck = $this->doc(['read_status' => AccountingDocument::READ_PROCESSING]);
        $fresh = $this->doc(['read_status' => AccountingDocument::READ_PENDING]);
        $done = $this->doc();
        $otherMonth = $this->doc(['period_month' => 8, 'read_status' => AccountingDocument::READ_FAILED, 'read_error' => 'no_text']);

        // 20 min depois: «a ler» parado (> 15), «na fila» ainda não (< 30).
        $this->travelTo('2026-10-20 10:20:00');
        $docs = collect($this->monthProps($df)['documents'])->keyBy('id');
        $this->assertTrue($docs[$stuck->id]['stale']);
        $this->assertFalse($docs[$fresh->id]['stale']);
        $this->assertTrue($docs[$empty->id]['not_retryable']);

        $this->actingAs($df)->post(route('accounting.retry-failed', [2026, 9]))->assertSessionHas('success', '3 documentos voltaram à fila de leitura.');

        foreach ([$noText, $interrupted, $stuck] as $d) {
            $this->assertSame([AccountingDocument::READ_PENDING, null], [$d->fresh()->read_status, $d->fresh()->read_error]);
        }
        $this->assertSame('empty', $empty->fresh()->read_error);
        $this->assertSame(AccountingDocument::READ_DONE, $done->fresh()->read_status);
        $this->assertSame(AccountingDocument::READ_FAILED, $otherMonth->fresh()->read_status);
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

    public function test_a_plain_pair_of_probable_duplicates_is_flagged(): void
    {
        $ceo = $this->user('CEO');
        $a = $this->doc(['original_name' => 'fatura-email.pdf', 'sha256' => str_repeat('1', 64), 'entity_nif' => '503333333', 'doc_number' => 'FT A/12', 'total' => '75.40']);
        $b = $this->doc(['original_name' => 'fatura-papel.pdf', 'sha256' => str_repeat('2', 64), 'entity_nif' => '503 333 333', 'doc_number' => 'FT A/12', 'total' => '75.4']);
        // Mesma entidade e total, outro número: não é duplicado.
        $this->doc(['original_name' => 'outra.pdf', 'sha256' => str_repeat('3', 64), 'entity_nif' => '503333333', 'doc_number' => 'FT A/13', 'total' => '75.40']);

        $checks = [];
        $this->actingAs($ceo)->get(route('accounting.month', [2026, 9]))
            ->assertInertia(function ($page) use (&$checks) {
                $checks = collect($page->toArray()['props']['checks'])->groupBy('kind')->all();
            });

        $this->assertArrayNotHasKey('duplicate', $checks);
        $this->assertCount(1, $checks['probable_duplicate']);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $checks['probable_duplicate'][0]['document_ids']);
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
