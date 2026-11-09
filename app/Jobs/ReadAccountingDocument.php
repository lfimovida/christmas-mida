<?php

namespace App\Jobs;

use App\Models\AccountingDocument;
use App\Services\Accounting\AccountingEmailCapture;
use App\Services\Accounting\AccountingExtraction;
use App\Support\Features;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * LF-1656 — a leitura por IA de um documento da contabilidade, fora do pedido
 * web (OCR + modelo podem levar mais de um minuto por documento, e ela carrega
 * dezenas de uma vez).
 *
 * Ninguém despacha isto diretamente: carregar ou «Ler outra vez» só põe o
 * documento «na fila» (enqueue → pending); quem o despacha é o
 * `accounting:dispatch-reads`, a cada minuto e com ritmo (quota do Azure
 * partilhada com a Mida e a FINE). Fila `accounting` (ligação database),
 * drenada pelo scheduler enquanto a flag estiver ligada (routes/console.php).
 *
 * Uma tentativa por job: uma falha fica no documento («por ler», com «Ler
 * outra vez»), não em failed_jobs — que nunca guarda conteúdo do documento.
 * Um job que morra a meio deixa o documento «a ler»; o dispatch-reads dá-o
 * como interrompido ao fim de alguns minutos.
 */
class ReadAccountingDocument implements ShouldQueue
{
    use Queueable;

    public const CONNECTION = 'accounting';

    public int $tries = 1;

    public int $timeout = 280;

    public function __construct(public int $documentId) {}

    /**
     * Põe o documento «na fila»: o dispatch-reads lê-o na sua vez. Um pedido
     * dela («Ler outra vez») recomeça as tentativas automáticas.
     */
    public static function enqueue(AccountingDocument $doc): void
    {
        $doc->update([
            'read_status' => AccountingDocument::READ_PENDING,
            'read_error' => null,
            'queued_at' => null,
            'read_not_before' => null,
            'read_attempts' => 0,
        ]);
    }

    public function handle(AccountingExtraction $extraction, ?AccountingEmailCapture $capture = null): void
    {
        // Flag desligada a meio: o documento fica «na fila» tal como está; o
        // dispatch-reads volta a pô-lo na fila quando a flag voltar.
        if (! Features::accounting()) {
            return;
        }
        $doc = AccountingDocument::find($this->documentId);
        if ($doc === null || $doc->read_status !== AccountingDocument::READ_PENDING) {
            return;
        }

        $extraction->run($doc);
        // LF-1657: um anexo do email só fica se a leitura disser que é fatura/recibo/despesa.
        ($capture ?? app(AccountingEmailCapture::class))->settle($doc);
    }
}
