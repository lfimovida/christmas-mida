<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1142 — os dois produtos saíram trocados no #209 (LF-267).
 *
 * O #209 pôs no site «Crédito ao Consumo (Novo Banco)» e deu a esse
 * financing_type um conjunto próprio de 6 documentos. Na reunião de 03/09/2026 o
 * André corrigiu: o produto do Novo Banco é o **Crédito Pessoal**; o **Crédito
 * ao Consumo** é o produto **empresarial**, sem banco exclusivo.
 *
 * Esta migração arruma os DADOS que ficaram gravados com o rótulo trocado:
 *
 *  1. Os processos criados como «Crédito ao Consumo» — só podem ter nascido
 *     depois do #209, porque antes dele esse valor nem passava na validação —
 *     passam a «Crédito Pessoal». São clientes que pediram o produto do Novo
 *     Banco; o que estava errado era o nome no ecrã, não a escolha deles.
 *
 *  2. Os DOCUMENTOS JÁ SUBMETIDOS não são tocados. O único ajuste é o ponteiro
 *     documents.funding_required_document_id, que passa a apontar da linha
 *     «Crédito ao Consumo» para a linha «Crédito Pessoal» com o MESMO título —
 *     os dois conjuntos são a mesma base 6, por isso é um 1:1 exato. Sem este
 *     reapontar, o processo migrado deixaria de reconhecer os ficheiros que o
 *     cliente já carregou e voltaria a pedi-los. Nenhum ficheiro, nenhuma
 *     validação e nenhuma data de submissão mudam.
 *
 *  3. As linhas de funding_required_documents do «Crédito ao Consumo», que já
 *     não têm quem as referencie, são removidas. O produto empresarial fica no
 *     fallback genérico (a lista do Crédito Pessoal, ver DocumentUploadController
 *     e FundingDocumentRequestService) até a L&F definir a sua própria lista —
 *     ver o TODO em FundingRequiredDocumentsSeeder.
 *
 * Idempotente: à segunda passagem não há processos, nem documentos, nem linhas
 * com o tipo antigo, e os três passos são no-ops. Todas as contagens vão para o
 * log.
 */
return new class extends Migration
{
    private const OLD_TYPE = 'Crédito ao Consumo';
    private const NEW_TYPE = 'Crédito Pessoal';

    public function up(): void
    {
        // ---- 2. Reapontar os documentos ANTES de mexer nas linhas ----------
        // Feito primeiro de propósito: enquanto as linhas antigas existem, o
        // mapeamento por título é possível. Depois de as apagar deixaria de ser.
        $remapped = 0;

        if (Schema::hasTable('funding_required_documents') && Schema::hasTable('documents')) {
            $oldRows = DB::table('funding_required_documents')
                ->where('financing_type', self::OLD_TYPE)
                ->get(['id', 'title']);

            foreach ($oldRows as $oldRow) {
                $newId = DB::table('funding_required_documents')
                    ->where('financing_type', self::NEW_TYPE)
                    ->where('title', $oldRow->title)
                    ->value('id');

                if ($newId === null) {
                    // Sem destino equivalente não se reaponta nada — e a linha
                    // antiga fica por apagar no passo 3, para não deixar
                    // documentos submetidos órfãos.
                    Log::warning("LF-1142: sem linha «" . self::NEW_TYPE . "» com o título «{$oldRow->title}»; documentos mantidos como estão.");
                    continue;
                }

                $remapped += DB::table('documents')
                    ->where('funding_required_document_id', $oldRow->id)
                    ->update(['funding_required_document_id' => $newId]);
            }
        }

        // ---- 1. Corrigir o tipo dos processos ------------------------------
        $processes = 0;

        if (Schema::hasTable('funding_proposals')) {
            $processes = DB::table('funding_proposals')
                ->where('financing_type', self::OLD_TYPE)
                ->update(['financing_type' => self::NEW_TYPE]);
        }

        // ---- 3. Limpar as linhas de documentos requeridos do tipo antigo ----
        $removed = 0;

        if (Schema::hasTable('funding_required_documents')) {
            $stillReferenced = Schema::hasTable('documents')
                ? DB::table('documents')->whereNotNull('funding_required_document_id')->pluck('funding_required_document_id')->unique()->all()
                : [];

            $removed = DB::table('funding_required_documents')
                ->where('financing_type', self::OLD_TYPE)
                ->when(!empty($stillReferenced), fn ($q) => $q->whereNotIn('id', $stillReferenced))
                ->delete();
        }

        Log::info("LF-1142: {$processes} processo(s) passaram de «" . self::OLD_TYPE . "» a «" . self::NEW_TYPE . "»; {$remapped} documento(s) submetido(s) reapontado(s) para a linha equivalente; {$removed} linha(s) de documentos requeridos do tipo antigo removida(s).");
    }

    public function down(): void
    {
        // Sem reversão possível, e de propósito. Depois do up() não há como
        // distinguir um processo que nasceu «Crédito Pessoal» — o tipo existe
        // desde sempre e é o mais usado — de um que veio do rótulo trocado.
        // Reverter à cega renomearia processos legítimos. As linhas de
        // documentos requeridos do tipo antigo, se forem precisas outra vez,
        // voltam pelo down() da migração 2026_08_23_100100.
        Log::info('LF-1142: down() é um no-op — a correção de rótulos não é reversível sem perder processos legítimos.');
    }
};
