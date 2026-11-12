<?php

namespace App\Services\Accounting;

use App\Models\AccountingDocument;
use App\Services\ProcessEmail\AttachmentStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * LF-1656 — ler um documento: bytes → texto (AccountingTextReader) → IA
 * (AccountingDocumentReader) → campos.
 *
 * Regras:
 *  - um campo que ela corrigiu (reviewed_fields) nunca é escrito por uma
 *    leitura, nem pela primeira nem por uma repetição;
 *  - uma falha deixa o documento «por ler» (failed + código), com o botão
 *    «Ler outra vez» no ecrã; o log leva só o id e o código;
 *  - um documento cujo mês segue a data (period_follows_date) muda para o mês
 *    da data lida;
 *  - disjuntor: quando o serviço de IA falha (indisponível, quota), a leitura
 *    pára PAUSE_SECONDS para todos os documentos, em vez de cada um gastar
 *    mais um pedido e mais uma espera. O documento apanhado volta «à fila»
 *    com read_not_before = fim da pausa e o accounting:dispatch-reads lê-o
 *    outra vez sozinho, até accounting.max_attempts tentativas — depois fica
 *    «por ler» com o botão. Sem IA configurada fica «na fila» com o motivo e
 *    o dispatch-reads não o despacha (nada de ciclo apertado).
 */
class AccountingExtraction
{
    public const PAUSE_KEY = 'accounting:ai-paused-until';

    public const PAUSE_SECONDS = 300;

    public function __construct(
        private readonly AccountingDocumentStore $store,
        private readonly AccountingTextReader $textReader,
        private readonly AccountingDocumentReader $reader,
    ) {}

    public static function paused(): bool
    {
        return (int) Cache::get(self::PAUSE_KEY, 0) > now()->getTimestamp();
    }

    public static function pausedUntil(): \Illuminate\Support\Carbon
    {
        return now()->setTimestamp(max(now()->getTimestamp(), (int) Cache::get(self::PAUSE_KEY, 0)));
    }

    /** @return string o read_status final */
    public function run(AccountingDocument $doc): string
    {
        $doc->update(['read_status' => AccountingDocument::READ_PROCESSING, 'read_error' => null]);

        try {
            $bytes = $this->store->contents($doc);
            if ($bytes === null) {
                return $this->fail($doc, 'missing_file');
            }

            $facts = ['size' => strlen($bytes), 'sha256' => $bytes === '' ? null : hash('sha256', $bytes)];
            if ($bytes !== '') {
                // O tipo pelos bytes (num recibo de agente veio da extensão).
                [$mime] = AttachmentStore::inspect($bytes, null);
                if ($mime !== null) {
                    $facts['mime'] = $mime;
                }
            }
            $doc->update($facts);
            if ($bytes === '') {
                return $this->fail($doc, 'empty');
            }

            // Antes do OCR: sem IA não vale a pena gastar CPU a ler o texto.
            if (! AccountingDocumentReader::configured()) {
                return $this->defer($doc, 'ai_not_configured', null, false);
            }
            if (self::paused()) {
                return $this->defer($doc, 'ai_waiting', self::pausedUntil(), false);
            }

            $read = $this->textReader->read($bytes, (string) $doc->mime);
            $doc->update(['pages' => $read['pages'], 'text_source' => $read['source']]);
            if ($read['pages'] === 0) {
                return $this->fail($doc, 'no_pages');
            }
            if ($read['source'] === null || trim($read['text']) === '') {
                return $this->fail($doc, 'no_text');
            }

            try {
                $fields = $this->reader->read($read['text']);
                // LF-1657: um anexo do email sem tipo reconhecido volta à fila
                // (ai_invalid → settle), a não ser que a IA o tenha marcado como
                // «possível fatura» (vai «por confirmar» com o tipo em branco).
                // Se a leitura tem campos de fatura (total, NIF ou número), eles
                // ficam guardados na linha escondida: quando as tentativas
                // acabam — seja qual for a última falha (IA em baixo,
                // interrompida, sem tipo) — o settle manda-o «por confirmar» em
                // vez de o apagar (revisão do #951).
                if ($doc->email_status === AccountingDocument::EMAIL_CLASSIFYING && ($fields['doc_type'] ?? null) === null
                    && ! ($fields['possible_invoice'] ?? false)) {
                    if (AccountingEmailCapture::looksLikeInvoice($fields)) {
                        $this->rememberInvoiceEvidence($doc, $fields);
                    }

                    return $this->fail($doc, 'ai_invalid');
                }
            } catch (RuntimeException $e) {
                $code = array_key_exists($e->getMessage(), AccountingDocument::READ_ERRORS) ? $e->getMessage() : 'failed';
                if ($code === 'ai_unavailable') {
                    Cache::put(self::PAUSE_KEY, now()->getTimestamp() + self::PAUSE_SECONDS, self::PAUSE_SECONDS);

                    return $this->defer($doc, 'ai_waiting', self::pausedUntil(), true);
                }

                return $this->fail($doc, $code);
            }

            $this->apply($doc, $fields);

            return AccountingDocument::READ_DONE;
        } catch (Throwable $e) {
            Log::warning('Contabilidade: leitura falhou', ['accounting_document_id' => $doc->id, 'error' => $e::class]);

            return $this->fail($doc, 'failed');
        }
    }

    /**
     * Escreve os campos lidos, menos os que ela corrigiu. A linha é relida
     * com bloqueio: entre carregar o documento e a resposta da IA passam até
     * ~280 s (OCR + modelo) e ela pode ter corrigido um campo nesse tempo —
     * a cópia de antes não o sabe.
     */
    public function apply(AccountingDocument $doc, array $fields): void
    {
        DB::transaction(function () use ($doc, $fields) {
            $fresh = AccountingDocument::whereKey($doc->id)->lockForUpdate()->first();
            // LF-1657: apagado, ou um anexo do email rejeitado/descartado
            // enquanto a IA lia — o resultado deita-se fora.
            if ($fresh === null || in_array($fresh->email_status, [AccountingDocument::EMAIL_REJECTED, AccountingDocument::EMAIL_DISCARDED], true)) {
                return;
            }
            $update = [
                'read_status' => AccountingDocument::READ_DONE,
                'read_error' => null,
                'read_at' => now(),
                'confidence' => $fields['confidence'] ?? null,
            ];
            foreach (AccountingDocument::EXTRACTED_FIELDS as $field) {
                if ($fresh->isReviewed($field)) {
                    continue;
                }
                // O sentido de um recibo de agente já vem como despesa: a IA só o
                // muda se o leu de facto.
                if ($field === 'direction' && ($fields[$field] ?? null) === null && $fresh->direction !== null) {
                    continue;
                }
                $update[$field] = $fields[$field] ?? null;
            }
            $fresh->update($update);
            self::followDate($fresh);
            $doc->setRawAttributes($fresh->getAttributes(), true);
        });
    }

    /** O mês de um documento que segue a data passa a ser o da data. */
    public static function followDate(AccountingDocument $doc): void
    {
        if (! $doc->period_follows_date || $doc->doc_date === null) {
            return;
        }
        $date = CarbonImmutable::parse($doc->doc_date);
        if ($doc->period_year !== $date->year || $doc->period_month !== $date->month) {
            $doc->update(['period_year' => $date->year, 'period_month' => $date->month]);
        }
    }

    /**
     * De volta «à fila», para o dispatch-reads o ler outra vez depois de
     * $notBefore. $counts = gastou uma tentativa automática (o pedido falhou);
     * esgotadas, fica «por ler» com o botão.
     */
    private function defer(AccountingDocument $doc, string $code, ?\DateTimeInterface $notBefore, bool $counts): string
    {
        $attempts = (int) $doc->read_attempts + ($counts ? 1 : 0);
        if ($attempts >= (int) config('accounting.max_attempts', 4)) {
            $doc->update(['read_attempts' => $attempts]);

            return $this->fail($doc, 'ai_unavailable');
        }
        $doc->update([
            'read_status' => AccountingDocument::READ_PENDING,
            'read_error' => $code,
            'queued_at' => null,
            'read_not_before' => $notBefore,
            'read_attempts' => $attempts,
        ]);
        Log::info('Contabilidade: documento de volta à fila', ['accounting_document_id' => $doc->id, 'code' => $code, 'attempts' => $attempts]);

        return AccountingDocument::READ_PENDING;
    }

    /**
     * Guarda, num anexo ainda escondido, os campos de uma leitura sem tipo que
     * parece fatura. Por query com a condição no próprio UPDATE: numa marca
     * (rejeitado/descartado entretanto) não escreve nada.
     */
    private function rememberInvoiceEvidence(AccountingDocument $doc, array $fields): void
    {
        $values = array_intersect_key($fields, array_flip(AccountingDocument::EXTRACTED_FIELDS));
        AccountingDocument::whereKey($doc->id)->where('email_status', AccountingDocument::EMAIL_CLASSIFYING)
            ->update($values + ['confidence' => $fields['confidence'] ?? null, 'updated_at' => now()]);
    }

    private function fail(AccountingDocument $doc, string $code): string
    {
        $doc->update(['read_status' => AccountingDocument::READ_FAILED, 'read_error' => $code]);
        Log::info('Contabilidade: documento por ler', ['accounting_document_id' => $doc->id, 'code' => $code]);

        return AccountingDocument::READ_FAILED;
    }
}
