<?php

namespace App\Http\Controllers;

use App\Jobs\ReadAccountingDocument;
use App\Models\AccountingDocument;
use App\Services\Accounting\AccountingDocumentReader;
use App\Services\Accounting\AccountingDocumentStore;
use App\Services\Accounting\AccountingEmailCapture;
use App\Services\Accounting\AccountingExport;
use App\Services\Accounting\AccountingExtraction;
use App\Services\Accounting\AccountingPack;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use App\Support\NoStore;

/**
 * LF-1656 — «Contabilidade»: o pacote mensal que a Direção Financeira envia à
 * contabilidade. Todas as rotas passam por App\Http\Middleware\AccountingAccess
 * (flag + CEO/DF, 404 para os outros).
 *
 * LF-1657: os anexos de faturação captados das caixas de email aparecem «por
 * confirmar»; ela confirma (entram no pacote) ou rejeita (o ficheiro sai do
 * servidor). Os ainda por classificar e os postos de fora nunca aparecem
 * (scopeVisible; as rotas por id dão 404 — AccountingDocument::resolveRouteBinding).
 */
class AccountingController extends Controller
{
    /** Ficheiros por carregamento (ela larga o mês inteiro de uma vez: ~40 em setembro). */
    public const MAX_FILES = 60;

    public function __construct(
        private readonly AccountingPack $pack,
        private readonly AccountingDocumentStore $store,
    ) {}

    public function index()
    {
        $months = AccountingDocument::query()->visible()
            ->select('period_year', 'period_month', DB::raw('COUNT(*) as documents'),
                DB::raw("SUM(CASE WHEN read_status <> 'read' AND excluded_at IS NULL THEN 1 ELSE 0 END) as unread"),
                DB::raw("SUM(CASE WHEN email_status = 'pending' AND excluded_at IS NULL THEN 1 ELSE 0 END) as to_confirm"))
            ->groupBy('period_year', 'period_month')
            ->orderByDesc('period_year')->orderByDesc('period_month')
            ->get()
            ->map(fn ($m) => [
                'year' => (int) $m->period_year,
                'month' => (int) $m->period_month,
                'label' => AccountingExport::MONTHS[(int) $m->period_month].' '.$m->period_year,
                'documents' => (int) $m->documents,
                'unread' => (int) $m->unread,
                'to_confirm' => (int) $m->to_confirm,
            ]);

        // O mês corrente e o anterior aparecem sempre (é lá que entram os recibos).
        // startOfMonth antes de subMonth: a 31/03, now()->subMonth() dava 03/03.
        $now = CarbonImmutable::now()->startOfMonth();
        foreach ([$now, $now->subMonth()] as $date) {
            if (! $months->contains(fn ($m) => $m['year'] === $date->year && $m['month'] === $date->month)) {
                $months->push(['year' => $date->year, 'month' => $date->month,
                    'label' => AccountingExport::MONTHS[$date->month].' '.$date->year, 'documents' => 0, 'unread' => 0, 'to_confirm' => 0]);
            }
        }

        return Inertia::render('Accounting/Index', [
            'months' => $months->sortByDesc(fn ($m) => $m['year'] * 100 + $m['month'])->values(),
            'maxFiles' => self::MAX_FILES,
        ]);
    }

    public function show(int $year, int $month)
    {
        $this->assertPeriod($year, $month);
        $this->pack->syncReceipts($year, $month);

        $docs = AccountingDocument::forPeriod($year, $month)->visible()
            ->with('commissionReceipt.user:id,name', 'document')
            ->orderByRaw('doc_date IS NULL, doc_date')->orderBy('id')
            ->get();

        $date = CarbonImmutable::create($year, $month, 1);
        $aiConfigured = AccountingDocumentReader::configured();

        return Inertia::render('Accounting/Month', [
            'period' => [
                'year' => $year,
                'month' => $month,
                'label' => AccountingExport::MONTHS[$month].' '.$year,
                'previous' => ['year' => $date->subMonth()->year, 'month' => $date->subMonth()->month],
                'next' => ['year' => $date->addMonth()->year, 'month' => $date->addMonth()->month],
            ],
            'documents' => $docs->map(fn ($d) => $this->present($d, $aiConfigured))->values(),
            'checks' => [...$this->pack->checks($year, $month, $docs), ...$this->unreadableEmailCheck($year, $month)],
            'totals' => $this->pack->totals($docs),
            'types' => AccountingDocument::TYPES,
            'directions' => AccountingDocument::DIRECTIONS,
            'maxFiles' => self::MAX_FILES,
            'aiConfigured' => $aiConfigured,
            'aiPaused' => AccountingExtraction::paused(),
        ]);
    }

    /**
     * Carregar documentos. Com ano/mês (na página de um mês): ficam nesse mês,
     * escolhido por ela. Sem (na lista de meses): ficam no mês da data do
     * documento, quando a IA a ler — até lá, no mês corrente.
     */
    public function upload(Request $request)
    {
        $validated = $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:'.self::MAX_FILES],
            'files.*' => ['file', 'max:16384'],
            'year' => ['nullable', 'integer', 'between:2020,2100', 'required_with:month'],
            'month' => ['nullable', 'integer', 'between:1,12', 'required_with:year'],
        ], [
            'files.required' => 'Escolha pelo menos um ficheiro.',
            'files.max' => 'No máximo '.self::MAX_FILES.' ficheiros de cada vez.',
            'files.*.file' => 'Um dos ficheiros não foi carregado corretamente. Tente novamente.',
            'files.*.max' => 'Cada ficheiro pode ter no máximo 16 MB.',
        ]);

        $chosen = isset($validated['year']);
        $year = $chosen ? (int) $validated['year'] : (int) now()->year;
        $month = $chosen ? (int) $validated['month'] : (int) now()->month;

        $stored = 0;
        $refused = [];
        foreach ($request->file('files') as $file) {
            [$doc, $refusal] = $this->store->storeUpload($file, $year, $month, ! $chosen, $request->user()->id);
            if ($doc === null) {
                $refused[] = ($file->getClientOriginalName() ?: 'ficheiro').': '.$refusal;

                continue;
            }
            // Nasce «na fila» (pending): o accounting:dispatch-reads lê-o na sua vez.
            $stored++;
        }

        $back = $chosen ? redirect()->route('accounting.month', [$year, $month]) : redirect()->route('accounting.index');
        $message = $stored === 1 ? '1 documento carregado.' : "{$stored} documentos carregados.";
        if (! $chosen && $stored > 0) {
            $message .= ' Cada um vai para o mês da data do documento, quando a leitura terminar.';
        }

        return $refused === []
            ? $back->with('success', $message)
            : $back->with($stored > 0 ? 'warning' : 'error', ($stored > 0 ? $message.' ' : '').'Não aceites: '.implode('; ', $refused));
    }

    /** Corrigir os campos lidos. Cada campo enviado fica «revisto» e nenhuma releitura o muda. */
    public function update(Request $request, AccountingDocument $document)
    {
        $validated = $request->validate([
            'doc_type' => ['sometimes', 'nullable', Rule::in(array_keys(AccountingDocument::TYPES))],
            'direction' => ['sometimes', 'nullable', Rule::in(array_keys(AccountingDocument::DIRECTIONS))],
            'entity_name' => ['sometimes', 'nullable', 'string', 'max:160'],
            'entity_nif' => ['sometimes', 'nullable', 'string', 'max:16', 'regex:/^[A-Za-z0-9 .\-]+$/'],
            'doc_number' => ['sometimes', 'nullable', 'string', 'max:64'],
            'doc_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            'total' => ['sometimes', 'nullable', 'numeric', 'between:-9999999999.99,9999999999.99'],
            'vat' => ['sometimes', 'nullable', 'numeric', 'between:-9999999999.99,9999999999.99'],
        ], [
            'entity_nif.regex' => 'O NIF só pode ter letras, números, espaços, pontos e hífens.',
            'doc_date.date_format' => 'A data tem de estar no formato AAAA-MM-DD.',
        ]);

        $fields = array_intersect_key($validated, array_flip(AccountingDocument::EXTRACTED_FIELDS));
        if ($fields === []) {
            return back();
        }
        if (array_key_exists('entity_nif', $fields) && $fields['entity_nif'] !== null) {
            $fields['entity_nif'] = AccountingDocumentReader::nif($fields['entity_nif']) ?? trim($fields['entity_nif']);
        }
        foreach (['entity_name', 'doc_number'] as $text) {
            if (array_key_exists($text, $fields)) {
                $fields[$text] = AccountingDocumentReader::text($fields[$text], $text === 'entity_name' ? 160 : 64);
            }
        }

        // Relido com bloqueio: a cópia do route binding pode ser anterior a
        // outra correção gravada entretanto (outro separador, duplo clique), e
        // juntar as marcas «revisto» a essa cópia apagava as dela — uma
        // releitura escrevia depois por cima do campo já corrigido.
        DB::transaction(function () use ($document, $fields) {
            $fresh = AccountingDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();
            $fresh->update($fields + [
                'reviewed_fields' => array_values(array_unique([...($fresh->reviewed_fields ?? []), ...array_keys($fields)])),
            ]);
            AccountingExtraction::followDate($fresh);
        });

        return back()->with('success', 'Documento atualizado.');
    }

    /** Mudar documentos de mês (o «mês» dela não é o civil). */
    public function move(Request $request)
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer'],
            'year' => ['required', 'integer', 'between:2020,2100'],
            'month' => ['required', 'integer', 'between:1,12'],
        ], ['ids.required' => 'Escolha os documentos a mudar de mês.']);

        $moved = AccountingDocument::whereIn('id', $validated['ids'])->visible()->update([
            'period_year' => $validated['year'],
            'period_month' => $validated['month'],
            'period_follows_date' => false,
            'updated_at' => now(),
        ]);
        $label = AccountingExport::MONTHS[(int) $validated['month']].' '.$validated['year'];

        return back()->with('success', ($moved === 1 ? '1 documento passou' : "{$moved} documentos passaram")." para {$label}.");
    }

    /** Excluir do pacote (fica na lista, fora das verificações e da exportação). */
    public function exclude(Request $request, AccountingDocument $document)
    {
        // Por query, no visível: um «Rejeitar» que ganhou a corrida deixa 0
        // linhas e ela vê o erro, não um «excluído» falso (LF-1657).
        $done = AccountingDocument::whereKey($document->id)->visible()
            ->update(['excluded_at' => now(), 'excluded_by' => $request->user()->id, 'updated_at' => now()]);

        return $done === 1 || $this->stillVisible($document)
            ? back()->with('success', 'Documento excluído do pacote.')
            : back()->with('error', 'Este documento já não está no pacote.');
    }

    public function include(AccountingDocument $document)
    {
        abort_if($document->read_error === 'receipt_withdrawn', 422, 'O agente retirou este recibo da plataforma: não há ficheiro para incluir.');
        $done = AccountingDocument::whereKey($document->id)->visible()
            ->update(['excluded_at' => null, 'excluded_by' => null, 'updated_at' => now()]);

        return $done === 1 || $this->stillVisible($document)
            ? back()->with('success', 'Documento incluído no pacote.')
            : back()->with('error', 'Este documento já não está no pacote.');
    }

    /**
     * «Ler outra vez». O que ela corrigiu fica como está. Um recibo de agente
     * não vai à IA: é preenchido outra vez a partir da plataforma.
     */
    public function retry(AccountingDocument $document)
    {
        if ($document->isReceipt()) {
            abort_if($document->read_error === 'receipt_withdrawn', 422, 'O agente retirou este recibo da plataforma.');
            $this->pack->fillReceipt($document);

            return back()->with('success', 'Recibo preenchido outra vez a partir da plataforma.');
        }
        ReadAccountingDocument::enqueue($document);

        return back()->with('success', 'O documento voltou à fila de leitura.');
    }

    /** «Ler outra vez» todos os «por ler» do mês (menos os vazios e sem ficheiro, que não mudam). */
    public function retryFailed(int $year, int $month)
    {
        $this->assertPeriod($year, $month);
        // Os mesmos que a página mostra com o botão: «por ler» que podem mudar, ou parados.
        // LF-1657: visíveis e não excluídos — os da caixa de email por confirmar
        // também (a página conta-os no botão; reler não os volta a classificar).
        $docs = AccountingDocument::forPeriod($year, $month)->visible()->whereNull('excluded_at')
            ->where('read_status', '<>', AccountingDocument::READ_DONE)
            ->get()
            ->filter(fn ($d) => ($d->read_status === AccountingDocument::READ_FAILED && ! $d->isNotRetryable()) || $d->isStale())
            ->values();
        foreach ($docs as $doc) {
            $doc->isReceipt() ? $this->pack->fillReceipt($doc) : ReadAccountingDocument::enqueue($doc);
        }

        return back()->with('success', $docs->count() === 1 ? '1 documento voltou à fila de leitura.' : "{$docs->count()} documentos voltaram à fila de leitura.");
    }

    /**
     * LF-1657 — confirmar um documento captado da caixa de email: passa a
     * contar no pacote (totais, verificações, exportação).
     */
    public function confirm(Request $request, AccountingDocument $document, AccountingEmailCapture $capture)
    {
        abort_unless($document->awaitsConfirmation(), 422, 'Este documento não está por confirmar.');
        $capture->confirm($document, (int) $request->user()->id);

        return back()->with('success', 'Documento confirmado: entra no pacote.');
    }

    /**
     * LF-1657 — rejeitar um documento captado da caixa de email (por confirmar
     * ou já confirmado): o ficheiro sai do servidor e o documento sai do
     * pacote. Fica só uma marca sem dados, para a caixa não o voltar a propor.
     */
    public function reject(Request $request, AccountingDocument $document, AccountingEmailCapture $capture)
    {
        abort_unless($document->isFromEmail(), 422, 'Só os documentos da caixa de email se rejeitam.');
        if (! $capture->reject($document, (int) $request->user()->id)) {
            return back()->with('error', 'Não foi possível rejeitar o documento. Tente novamente.');
        }

        return back()->with('success', 'Documento rejeitado: saiu do pacote e o ficheiro foi apagado.');
    }

    /** Apagar um documento carregado por engano (os recibos dos agentes excluem-se, não se apagam). */
    public function destroy(AccountingDocument $document)
    {
        abort_if($document->isReceipt(), 422, 'Os recibos dos agentes não se apagam daqui: exclua-o do pacote.');
        abort_if($document->isFromEmail(), 422, 'Os documentos da caixa de email rejeitam-se: use «Rejeitar».');

        if (! $this->store->delete($document)) {
            return back()->with('error', 'Não foi possível apagar o documento. Tente novamente.');
        }

        return back()->with('success', 'Documento apagado.');
    }

    /** Ver/descarregar o ficheiro (decifrado). Só tipos que o browser não executa. */
    public function file(Request $request, AccountingDocument $document)
    {
        $bytes = $this->store->contents($document);
        abort_if($bytes === null, 404);
        $mime = in_array($document->mime, ['application/pdf', 'image/jpeg', 'image/png'], true) ? $document->mime : 'application/octet-stream';
        $used = [];
        $name = AccountingExport::fileName($document, $used);
        $disposition = $request->boolean('download') || $mime === 'application/octet-stream' ? 'attachment' : 'inline';

        return response($bytes, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => $disposition.'; filename="'.addcslashes($name, '"\\').'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function exportZip(AccountingExport $export, int $year, int $month)
    {
        $this->assertPeriod($year, $month);
        $this->pack->syncReceipts($year, $month);
        $path = $export->zip($year, $month);

        return NoStore::apply(response()->download($path, AccountingExport::baseName($year, $month).'.zip', ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend(true));
    }

    public function exportSpreadsheet(AccountingExport $export, int $year, int $month)
    {
        $this->assertPeriod($year, $month);
        $this->pack->syncReceipts($year, $month);
        $path = $export->spreadsheet($year, $month);

        return NoStore::apply(response()->download($path, AccountingExport::baseName($year, $month).'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true));
    }

    /**
     * LF-1657 — anexos do email que não puderam ser lidos (falha do serviço em
     * todas as tentativas, ou por classificar tempo demais) e saíram: só a
     * contagem — nunca o nome, o remetente ou o assunto (não se sabe se eram
     * faturas).
     *
     * @return list<array{kind: string, message: string, document_ids: list<int>}>
     */
    private function unreadableEmailCheck(int $year, int $month): array
    {
        $count = AccountingDocument::forPeriod($year, $month)
            ->where('email_status', AccountingDocument::EMAIL_DISCARDED)
            ->where('read_error', AccountingEmailCapture::UNREADABLE)
            ->count();
        if ($count === 0) {
            return [];
        }

        return [[
            'kind' => 'email_unreadable',
            'message' => ($count === 1 ? '1 anexo de email não pôde ser lido' : "{$count} anexos de email não puderam ser lidos")
                .' e não foi guardado. Se esperava uma fatura por email, peça-a outra vez ou carregue-a aqui.',
            'document_ids' => [],
        ]];
    }

    /**
     * 0 linhas não quer dizer «rejeitado»: o MariaDB conta só as linhas que
     * MUDARAM, e um duplo clique em «Excluir» no mesmo segundo não muda nada.
     */
    private function stillVisible(AccountingDocument $document): bool
    {
        return AccountingDocument::whereKey($document->id)->visible()->exists();
    }

    private function assertPeriod(int $year, int $month): void
    {
        abort_unless($year >= 2020 && $year <= 2100 && $month >= 1 && $month <= 12, 404);
    }

    private function present(AccountingDocument $d, bool $aiConfigured = true): array
    {
        return [
            'id' => $d->id,
            'source' => $d->source,
            'agent' => $d->commissionReceipt?->user?->name,
            'original_name' => $d->original_name,
            'mime' => $d->mime,
            'size' => (int) $d->size,
            'pages' => $d->pages,
            'read_status' => $d->read_status,
            'stale' => $d->isStale(),
            'not_retryable' => $d->isNotRetryable(),
            'withdrawn' => $d->read_error === 'receipt_withdrawn',
            // Na fila sem IA configurada: o motivo também na linha, não só no aviso.
            'read_error' => $d->read_error
                ? (AccountingDocument::READ_ERRORS[$d->read_error] ?? null)
                : ($d->read_status === AccountingDocument::READ_PENDING && ! $aiConfigured ? AccountingDocument::READ_ERRORS['ai_not_configured'] : null),
            'text_source' => $d->text_source,
            'doc_type' => $d->doc_type,
            'direction' => $d->direction,
            'entity_name' => $d->entity_name,
            'entity_nif' => $d->entity_nif,
            'doc_number' => $d->doc_number,
            'doc_date' => $d->doc_date?->format('Y-m-d'),
            'total' => $d->total,
            'vat' => $d->vat,
            'confidence' => $d->confidence !== null ? (float) $d->confidence : null,
            'reviewed_fields' => $d->reviewed_fields ?? [],
            'low_confidence' => $d->isLowConfidence(),
            'follows_date' => $d->period_follows_date,
            'excluded' => $d->excluded_at !== null,
            // LF-1657 — de onde veio, quando veio de uma caixa de email.
            'email' => $d->isFromEmail() ? [
                'status' => $d->email_status,
                'from' => $d->email_from,
                'subject' => $d->email_subject,
                'received_at' => $d->email_received_at?->format('Y-m-d H:i'),
            ] : null,
        ];
    }
}
