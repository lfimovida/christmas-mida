<?php

namespace App\Services\Accounting;

use App\Models\AccountingDocument;
use App\Services\ProcessEmail\AttachmentStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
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
 *    mais um pedido e mais uma espera — ficam «por ler» e a fila tenta mais tarde.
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
        return (int) Cache::get(self::PAUSE_KEY, 0) > time();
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

            $read = $this->textReader->read($bytes, (string) $doc->mime);
            $doc->update(['pages' => $read['pages'], 'text_source' => $read['source']]);
            if ($read['pages'] === 0) {
                return $this->fail($doc, 'no_pages');
            }
            if ($read['source'] === null || trim($read['text']) === '') {
                return $this->fail($doc, 'no_text');
            }

            if (! AccountingDocumentReader::configured() || self::paused()) {
                return $this->fail($doc, 'ai_unavailable');
            }

            try {
                $fields = $this->reader->read($read['text']);
            } catch (RuntimeException $e) {
                $code = array_key_exists($e->getMessage(), AccountingDocument::READ_ERRORS) ? $e->getMessage() : 'failed';
                if ($code === 'ai_unavailable') {
                    Cache::put(self::PAUSE_KEY, time() + self::PAUSE_SECONDS, self::PAUSE_SECONDS);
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

    /** Escreve os campos lidos, menos os que ela corrigiu. */
    public function apply(AccountingDocument $doc, array $fields): void
    {
        $update = [
            'read_status' => AccountingDocument::READ_DONE,
            'read_error' => null,
            'read_at' => now(),
            'confidence' => $fields['confidence'] ?? null,
        ];
        foreach (AccountingDocument::EXTRACTED_FIELDS as $field) {
            if ($doc->isReviewed($field)) {
                continue;
            }
            // O sentido de um recibo de agente já vem como despesa: a IA só o
            // muda se o leu de facto.
            if ($field === 'direction' && ($fields[$field] ?? null) === null && $doc->direction !== null) {
                continue;
            }
            $update[$field] = $fields[$field] ?? null;
        }
        $doc->update($update);
        self::followDate($doc);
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

    private function fail(AccountingDocument $doc, string $code): string
    {
        $doc->update(['read_status' => AccountingDocument::READ_FAILED, 'read_error' => $code]);
        Log::info('Contabilidade: documento por ler', ['accounting_document_id' => $doc->id, 'code' => $code]);

        return AccountingDocument::READ_FAILED;
    }
}
