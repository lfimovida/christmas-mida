<?php

namespace App\Services\Accounting;

use App\Http\Controllers\CommissionsDashboardController;
use App\Models\AccountingDocument;
use App\Models\CommissionReceipt;
use App\Services\DocumentStorageService;
use App\Services\ProcessEmail\AttachmentStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * LF-1656 — o pacote de um mês: os recibos dos agentes que entram sozinhos, as
 * verificações e os totais (os mesmos do Excel dela: Saídas, Entradas, Lucro).
 */
class AccountingPack
{
    public function __construct(private readonly AccountingDocumentStore $store) {}

    /**
     * Os recibos de comissão carregados neste mês civil (pela data do ficheiro
     * do recibo) que ainda não estão em pacote nenhum entram neste, como
     * referência. Um recibo já referenciado — mesmo excluído ou movido para
     * outro mês — não volta a entrar.
     *
     * Os recibos não vão à IA: os campos vêm da plataforma (fillReceipt). Um
     * recibo que o agente SUBSTITUIU (outro Document) é preenchido outra vez,
     * mantendo o que ela corrigiu; um que o agente RETIROU sai do pacote
     * («recibo retirado»: excluído, fora dos totais e da exportação).
     *
     * Idempotente e seguro com dois pedidos ao mesmo tempo (createOrFirst na
     * chave única commission_receipt_id). Corre ao abrir o mês e antes de exportar.
     *
     * @return int quantos recibos entraram
     */
    public function syncReceipts(int $year, int $month): int
    {
        $start = CarbonImmutable::create($year, $month, 1, 0, 0, 0);
        $end = $start->addMonth();

        $receipts = CommissionReceipt::query()
            ->whereNotNull('document_id')
            ->whereHas('document', fn ($q) => $q->where('created_at', '>=', $start)->where('created_at', '<', $end))
            ->whereNotIn('id', AccountingDocument::query()->whereNotNull('commission_receipt_id')->select('commission_receipt_id'))
            ->with('document')
            ->get();

        $added = 0;
        foreach ($receipts as $receipt) {
            $doc = AccountingDocument::createOrFirst(['commission_receipt_id' => $receipt->id], [
                'period_year' => $year,
                'period_month' => $month,
                'period_follows_date' => false,
                'source' => AccountingDocument::SOURCE_COMMISSION_RECEIPT,
                'document_id' => $receipt->document_id,
                'original_name' => mb_substr((string) ($receipt->file_name ?: $receipt->document?->name ?: 'recibo'), 0, 200),
                'mime' => DocumentStorageService::mimeFor($receipt->document),
                'size' => (int) ($receipt->document?->size ?? 0),
            ]);
            if ($doc->wasRecentlyCreated) {
                $this->fillReceipt($doc);
                $added++;
            }
        }

        $refs = AccountingDocument::forPeriod($year, $month)
            ->where('source', AccountingDocument::SOURCE_COMMISSION_RECEIPT)
            ->with('commissionReceipt.document')
            ->get();
        foreach ($refs as $doc) {
            $receipt = $doc->commissionReceipt;
            if ($receipt === null || $receipt->document_id === null || $receipt->document === null) {
                // Retirado pelo agente: fora do pacote (os totais e o Excel já
                // não o contam; o ZIP não tinha o ficheiro).
                if ($doc->read_error !== 'receipt_withdrawn') {
                    $doc->update(['excluded_at' => $doc->excluded_at ?? now(), 'read_error' => 'receipt_withdrawn']);
                }

                continue;
            }
            if ((int) $receipt->document_id !== (int) $doc->document_id) {
                $doc->update(['document_id' => $receipt->document_id, 'sha256' => null, 'pages' => null]);
                $this->fillReceipt($doc->fresh());
            }
        }

        return $added;
    }

    /**
     * Os campos de um recibo de agente, da plataforma e não da IA: o agente
     * (nome, NIF de contribuinte), o líquido da comissão, a data do ficheiro do
     * recibo. O que ela corrigiu fica. Também o sha256/tamanho/tipo dos bytes,
     * para os duplicados (o mesmo recibo carregado também por ela).
     */
    public function fillReceipt(AccountingDocument $doc): void
    {
        $doc->loadMissing('commissionReceipt.commission.user', 'commissionReceipt.user', 'commissionReceipt.document');
        $receipt = $doc->commissionReceipt;
        $document = $receipt?->document;
        $bytes = null;
        if ($document !== null) {
            try {
                $bytes = DocumentStorageService::getDecryptedContents($document);
            } catch (\Throwable) {
                $bytes = null;
            }
        }
        if ($bytes === null) {
            $doc->update(['read_status' => AccountingDocument::READ_FAILED, 'read_error' => 'missing_file']);

            return;
        }

        $agent = $receipt->commission?->user ?? $receipt->user;
        $fields = [
            'doc_type' => 'fatura-recibo',
            'direction' => 'despesa',
            'entity_name' => AccountingDocumentReader::text($agent?->name, 160),
            'entity_nif' => AccountingDocumentReader::nif((string) ($agent?->taxpayer_number ?? '')),
            'doc_number' => null,
            'doc_date' => $document->created_at?->format('Y-m-d'),
            // O «Total Líquido» do extrato (líquido + acertos), o mesmo do recibo
            // PDF, da página Financeira e da Mida — não só o net_amount guardado.
            'total' => $receipt->commission !== null
                ? number_format(CommissionsDashboardController::statementValue($receipt->commission->loadSum('adjustments', 'amount')), 2, '.', '')
                : null,
            'vat' => null,
        ];
        [$mime] = $bytes === '' ? [null] : AttachmentStore::inspect($bytes, null);

        // Relido com bloqueio, como em AccountingExtraction::apply: uma
        // correção dela feita entretanto nunca é escrita por cima.
        DB::transaction(function () use ($doc, $fields, $bytes, $mime) {
            $fresh = AccountingDocument::whereKey($doc->id)->lockForUpdate()->first();
            if ($fresh === null) {
                return;
            }
            $this->writeReceipt($fresh, $fields, $bytes, $mime);
            $doc->setRawAttributes($fresh->getAttributes(), true);
        });
    }

    private function writeReceipt(AccountingDocument $doc, array $fields, string $bytes, ?string $mime): void
    {
        $update = [];
        foreach ($fields as $field => $value) {
            if (! $doc->isReviewed($field)) {
                $update[$field] = $value;
            }
        }

        $doc->update($update + [
            'size' => strlen($bytes),
            'sha256' => $bytes === '' ? null : hash('sha256', $bytes),
            'mime' => $mime ?? $doc->mime,
            'text_source' => 'platform',
            'confidence' => null,
            'read_status' => $bytes === '' ? AccountingDocument::READ_FAILED : AccountingDocument::READ_DONE,
            'read_error' => $bytes === '' ? 'empty' : null,
            'read_at' => now(),
            'queued_at' => null,
            'read_not_before' => null,
            // Um recibo devolvido pelo agente (retirado e carregado de novo) volta ao pacote.
            ...($doc->read_error === 'receipt_withdrawn' && $doc->excluded_by === null ? ['excluded_at' => null] : []),
        ]);
    }

    /**
     * As verificações do pacote, só sobre os documentos incluídos (LF-1657:
     * mais a lista dos captados do email por confirmar).
     *
     * @param  Collection<int, AccountingDocument>  $docs
     * @return list<array{kind: string, message: string, document_ids: list<int>}>
     */
    public function checks(int $year, int $month, Collection $docs): array
    {
        $included = $docs->filter(fn ($d) => $d->isIncluded())->values();
        $checks = [];

        // 0. LF-1657: captados do email à espera dela (fora dos totais e da
        // exportação até ela os confirmar).
        $toConfirm = $docs->filter(fn ($d) => $d->awaitsConfirmation() && $d->excluded_at === null);
        if ($toConfirm->isNotEmpty()) {
            $checks[] = [
                'kind' => 'to_confirm',
                'message' => ($toConfirm->count() === 1 ? '1 documento da caixa de email por confirmar' : $toConfirm->count().' documentos da caixa de email por confirmar')
                    .' (só entram nos totais e na exportação depois de confirmados): '.$this->names($toConfirm).'.',
                'document_ids' => $toConfirm->pluck('id')->values()->all(),
            ];
        }

        // 1. Duplicados exatos: os mesmos bytes (sha256).
        foreach ($included->filter(fn ($d) => $d->sha256 && $d->size > 0)->groupBy('sha256') as $group) {
            if ($group->count() > 1) {
                $checks[] = [
                    'kind' => 'duplicate',
                    'message' => 'Ficheiros iguais: '.$this->names($group).'.',
                    'document_ids' => $group->pluck('id')->all(),
                ];
            }
        }

        // 2. Duplicados prováveis: mesmo NIF + número + total, ficheiros diferentes.
        $keyed = $included->filter(fn ($d) => $d->entity_nif && $d->doc_number && $d->total !== null)
            ->groupBy(fn ($d) => self::nif($d->entity_nif).'|'.self::number($d->doc_number).'|'.number_format((float) $d->total, 2, '.', ''));
        foreach ($keyed as $group) {
            if ($group->count() > 1 && $group->pluck('sha256')->unique()->count() > 1) {
                $checks[] = [
                    'kind' => 'probable_duplicate',
                    'message' => 'Provável duplicado (mesmo NIF, número e total): '.$this->names($group).'.',
                    'document_ids' => $group->pluck('id')->all(),
                ];
            }
        }

        // 3. Vazios ou sem páginas.
        $empty = $included->filter(fn ($d) => $d->isEmptyOrUnreadable());
        if ($empty->isNotEmpty()) {
            $checks[] = [
                'kind' => 'empty',
                'message' => 'Ficheiros vazios ou sem páginas: '.$this->names($empty).'.',
                'document_ids' => $empty->pluck('id')->values()->all(),
            ];
        }

        // 3b. Ficheiros que já não estão no servidor: o ZIP sai sem eles.
        $missing = $included->filter(fn ($d) => ! $this->store->exists($d));
        if ($missing->isNotEmpty()) {
            $checks[] = [
                'kind' => 'missing_file',
                'message' => 'Ficheiros que já não estão no servidor (o ZIP sai sem eles): '.$this->names($missing).'.',
                'document_ids' => $missing->pluck('id')->values()->all(),
            ];
        }

        // 4. Por ler, ou lidos com confiança baixa e ainda por rever.
        $unread = $included->filter(fn ($d) => $d->isUnread() && ! $d->isEmptyOrUnreadable());
        if ($unread->isNotEmpty()) {
            $checks[] = [
                'kind' => 'unread',
                'message' => $unread->count() === 1 ? '1 documento por ler.' : $unread->count().' documentos por ler.',
                'document_ids' => $unread->pluck('id')->values()->all(),
            ];
        }
        $low = $included->filter(fn ($d) => $d->isLowConfidence());
        if ($low->isNotEmpty()) {
            $checks[] = [
                'kind' => 'low_confidence',
                'message' => 'Leitura com confiança baixa, a rever: '.$this->names($low).'.',
                'document_ids' => $low->pluck('id')->values()->all(),
            ];
        }

        // 5. Recorrentes em falta: entidades do mês anterior que não aparecem neste.
        $previous = CarbonImmutable::create($year, $month, 1)->subMonth();
        $before = AccountingDocument::forPeriod($previous->year, $previous->month)->included()->get();
        $present = $included->map(fn ($d) => self::entityKey($d))->filter()->unique();
        $missing = $before->filter(fn ($d) => ($key = self::entityKey($d)) !== null && ! $present->contains($key))
            ->unique(fn ($d) => self::entityKey($d));
        if ($missing->isNotEmpty()) {
            $checks[] = [
                'kind' => 'missing_recurring',
                'message' => 'No mês anterior havia documentos de entidades que ainda não aparecem neste: '
                    .$missing->map(fn ($d) => $d->entity_name ?: $d->entity_nif)->sort()->implode(', ').'.',
                'document_ids' => [],
            ];
        }

        return $checks;
    }

    /**
     * Saídas (despesas), Entradas (receitas) e Lucro = Entradas − Saídas, como
     * na folha dela. Só documentos incluídos (LF-1657: os do email só depois
     * de confirmados) e com total.
     *
     * @param  Collection<int, AccountingDocument>  $docs
     * @return array{out: float, in: float, profit: float}
     */
    public function totals(Collection $docs): array
    {
        $included = $docs->filter(fn ($d) => $d->isIncluded() && $d->total !== null);
        $out = round((float) $included->where('direction', 'despesa')->sum(fn ($d) => (float) $d->total), 2);
        $in = round((float) $included->where('direction', 'receita')->sum(fn ($d) => (float) $d->total), 2);

        return ['out' => $out, 'in' => $in, 'profit' => round($in - $out, 2)];
    }

    /** A entidade de um documento: o NIF (só dígitos) ou, sem NIF, o nome normalizado. */
    public static function entityKey(AccountingDocument $doc): ?string
    {
        $nif = self::nif((string) $doc->entity_nif);
        if ($nif !== '') {
            return 'nif:'.$nif;
        }
        $name = trim(mb_strtolower(preg_replace('/\s+/u', ' ', (string) $doc->entity_name) ?? ''));

        return $name === '' ? null : 'name:'.$name;
    }

    private static function nif(string $nif): string
    {
        return preg_replace('/\D+/', '', $nif) ?? '';
    }

    private static function number(string $number): string
    {
        return mb_strtolower(preg_replace('/\s+/u', '', $number) ?? '');
    }

    private function names(Collection $docs): string
    {
        return $docs->map(fn ($d) => '«'.($d->original_name ?: 'documento '.$d->id).'»')->implode(', ');
    }
}
