<?php

namespace App\Services\Accounting;

use App\Models\AccountingDocument;
use App\Services\DocumentStorageService;
use App\Services\ProcessEmail\AttachmentStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * LF-1656 — os ficheiros do pacote mensal para a contabilidade.
 *
 * As regras de tipo são as do upload de documentos e dos anexos de email
 * (AttachmentStore::inspect): PDF, JPEG ou PNG pelos BYTES, extensão a
 * condizer, 16 MB, nada de executáveis/scripts. Uma exceção deliberada: um
 * ficheiro VAZIO entra (sem nada no disco), porque o pacote tem de o apontar —
 * no exemplo de setembro havia um, enviado à contabilidade sem ninguém notar.
 *
 * No disco privado, CIFRADO como os outros documentos (Crypt, APP_KEY), em
 * accounting/{uuid}.{ext}: o nome no disco é sempre nosso e não muda quando o
 * documento muda de mês; o nome original fica só na coluna, para mostrar.
 *
 * Os recibos de comissão dos agentes não são copiados: lê-se o Document deles
 * (DocumentStorageService::getDecryptedContents).
 */
class AccountingDocumentStore
{
    public const DIRECTORY = 'accounting';

    /**
     * Inspeciona e guarda um ficheiro carregado. Devolve a linha criada, ou a
     * mensagem de recusa (pt-PT) quando o ficheiro não é aceite.
     *
     * @return array{0: ?AccountingDocument, 1: ?string}
     */
    public function storeUpload(UploadedFile $file, int $year, int $month, bool $followsDate, ?int $userId): array
    {
        $name = AttachmentStore::safeDisplayName($file->getClientOriginalName()) ?? 'documento';
        $content = (string) @file_get_contents($file->getRealPath());

        $row = [
            'period_year' => $year,
            'period_month' => $month,
            'period_follows_date' => $followsDate,
            'source' => AccountingDocument::SOURCE_UPLOAD,
            'original_name' => $name,
            'size' => strlen($content),
            'uploaded_by' => $userId,
        ];

        if ($content === '') {
            // Vazio: a linha fica para a verificação «ficheiro vazio» apontar.
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $mime = array_key_first(array_filter(AttachmentStore::ALLOWED, fn ($exts) => in_array($ext, $exts, true)));
            if ($mime === null) {
                return [null, AttachmentStore::REFUSAL_REASONS['type_not_allowed']];
            }

            return [AccountingDocument::create($row + [
                'mime' => $mime,
                'read_status' => AccountingDocument::READ_FAILED,
                'read_error' => 'empty',
            ]), null];
        }

        [$mime, $refusal] = AttachmentStore::inspect($content, $name);
        if ($mime === null) {
            return [null, AttachmentStore::REFUSAL_REASONS[$refusal] ?? AttachmentStore::REFUSAL_REASONS['type_not_allowed']];
        }

        $path = self::DIRECTORY.'/'.Str::uuid().'.'.AttachmentStore::ALLOWED[$mime][0];
        $disk = Storage::disk(DocumentStorageService::DISK);
        if ($disk->put($path, Crypt::encrypt($content)) === false) {
            throw new RuntimeException('Não foi possível gravar o documento no disco privado.');
        }
        @chmod($disk->path($path), 0600);

        try {
            return [AccountingDocument::create($row + [
                'path' => $path,
                'mime' => $mime,
                'sha256' => hash('sha256', $content),
                'read_status' => AccountingDocument::READ_PENDING,
            ]), null];
        } catch (\Throwable $e) {
            // Sem linha, o ficheiro não seria alcançado por nenhum ecrã.
            $disk->delete($path);
            throw $e;
        }
    }

    /**
     * LF-1657 — guarda um anexo de email já inspecionado ($mime vem de
     * AttachmentStore::inspect), cifrado como um carregamento. A linha nasce
     * com os campos de $row (origem, mês, estado do email) e «na fila» para a
     * leitura da IA. createOrFirst na chave única do email: a mesma mensagem
     * lida duas vezes ao mesmo tempo dá uma linha só, e o ficheiro a mais sai.
     *
     * @return array{0: AccountingDocument, 1: bool} a linha e se foi criada agora
     */
    public function storeEmailAttachment(string $content, string $mime, array $row): array
    {
        $path = self::DIRECTORY.'/'.Str::uuid().'.'.AttachmentStore::ALLOWED[$mime][0];
        $disk = Storage::disk(DocumentStorageService::DISK);
        if ($disk->put($path, Crypt::encrypt($content)) === false) {
            throw new RuntimeException('Não foi possível gravar o documento no disco privado.');
        }
        @chmod($disk->path($path), 0600);
        AttachmentStore::giveToDiskOwner($path);

        try {
            $doc = AccountingDocument::createOrFirst(['email_capture_key' => $row['email_capture_key']], $row + [
                'source' => AccountingDocument::SOURCE_EMAIL,
                'path' => $path,
                'mime' => $mime,
                'size' => strlen($content),
                'sha256' => hash('sha256', $content),
                'read_status' => AccountingDocument::READ_PENDING,
            ]);
        } catch (\Throwable $e) {
            $disk->delete($path);
            throw $e;
        }
        if (! $doc->wasRecentlyCreated) {
            $disk->delete($path);
        }

        return [$doc, $doc->wasRecentlyCreated];
    }

    /**
     * LF-1657 — tira do disco o ficheiro de um documento do email (rejeitado
     * por ela ou descartado pela IA); a linha fica, sem caminho. false quando o
     * ficheiro não saiu (o disco tem `throw => false`).
     */
    public function discardFile(AccountingDocument $doc): bool
    {
        if (! $doc->isFromEmail()) {
            return false;
        }
        $path = $this->safePath($doc);
        if ($path !== null) {
            $disk = Storage::disk(DocumentStorageService::DISK);
            if ($disk->exists($path) && (! $disk->delete($path) || $disk->exists($path))) {
                Log::error('Contabilidade: o ficheiro de um documento do email não saiu do disco', ['accounting_document_id' => $doc->id]);

                return false;
            }
        }

        return true;
    }

    /** Os bytes originais (decifrados) do documento; null se o ficheiro não existir. */
    public function contents(AccountingDocument $doc): ?string
    {
        if ($doc->isReceipt()) {
            $document = $doc->loadMissing('document')->document;
            if ($document === null) {
                return null;
            }
            try {
                return DocumentStorageService::getDecryptedContents($document);
            } catch (\Throwable) {
                return null;
            }
        }

        if ((int) $doc->size === 0) {
            return '';
        }
        $path = $this->safePath($doc);
        $disk = Storage::disk(DocumentStorageService::DISK);
        if ($path === null || ! $disk->exists($path)) {
            return null;
        }

        return Crypt::decrypt($disk->get($path));
    }

    /** O ficheiro do documento existe no servidor? (sem o decifrar) */
    public function exists(AccountingDocument $doc): bool
    {
        if ($doc->isReceipt()) {
            $document = $doc->loadMissing('document')->document;

            return $document !== null && DocumentStorageService::diskFor($document->path) !== null;
        }
        if ((int) $doc->size === 0) {
            return true;
        }
        $path = $this->safePath($doc);

        return $path !== null && Storage::disk(DocumentStorageService::DISK)->exists($path);
    }

    /**
     * Apaga um documento CARREGADO (o recibo de um agente nunca se apaga daqui:
     * exclui-se). O disco tem `throw => false`: o resultado é verificado e a
     * linha só sai se o ficheiro saiu.
     */
    public function delete(AccountingDocument $doc): bool
    {
        if ($doc->isReceipt()) {
            return false;
        }
        $path = $this->safePath($doc);
        if ($path !== null) {
            $disk = Storage::disk(DocumentStorageService::DISK);
            if ($disk->exists($path) && (! $disk->delete($path) || $disk->exists($path))) {
                Log::error('Contabilidade: o ficheiro de um documento não saiu do disco', ['accounting_document_id' => $doc->id]);

                return false;
            }
        }

        return (bool) $doc->delete();
    }

    /** O caminho do ficheiro, só se estiver dentro de accounting/ e sem subpastas. */
    private function safePath(AccountingDocument $doc): ?string
    {
        $path = (string) $doc->path;
        $prefix = self::DIRECTORY.'/';
        if ($path === '' || ! str_starts_with($path, $prefix) || str_contains($path, '..')
            || str_contains($path, '\\') || str_contains(substr($path, strlen($prefix)), '/')) {
            return null;
        }

        return $path;
    }
}
