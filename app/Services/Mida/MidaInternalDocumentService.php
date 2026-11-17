<?php

namespace App\Services\Mida;

use App\Models\MidaDataSource;
use App\Models\MidaDataSourceAudit;
use App\Models\MidaInternalDocument;
use App\Services\DocumentStorageService;
use App\Services\Mida\External\MidaExternalPdfExtractor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class MidaInternalDocumentService
{
    public function __construct(
        private readonly MidaExternalPdfExtractor $extractor,
        private readonly MidaDocumentChunker $chunker,
        private readonly MidaEmbedder $embedder,
    ) {}

    public function upload(MidaDataSource $source, UploadedFile $file, ?string $title, int $actor): MidaInternalDocument
    {
        $source->refresh();
        if ($source->type !== 'internal_document' || ! $source->enabled || ! config('services.mida.enabled')) {
            throw ValidationException::withMessages(['document' => 'Ative a MIDA e a fonte antes de carregar documentos.']);
        }
        Validator::make(['document' => $file, 'title' => $title], [
            'document' => ['required', 'file', 'max:15360', 'mimes:pdf', 'mimetypes:application/pdf'],
            'title' => ['nullable', 'string', 'max:255'],
        ])->validate();
        $handle = fopen($file->getRealPath(), 'rb');
        $signature = is_resource($handle) ? fread($handle, 5) : false;
        if (is_resource($handle)) {
            fclose($handle);
        }
        if (strtolower($file->getClientOriginalExtension()) !== 'pdf' || $signature !== '%PDF-') {
            throw ValidationException::withMessages(['document' => 'Carregue um PDF válido, com extensão .pdf e texto digital.']);
        }
        $filename = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $filename = preg_replace('/[\x00-\x1f\x7f]/u', '', $filename) ?: 'documento.pdf';
        $filename = mb_substr(pathinfo($filename, PATHINFO_FILENAME), 0, 246).'.pdf';
        $checksum = hash_file('sha256', $file->getRealPath());
        $document = null;
        $summary = MidaSourceState::run($source, function () use ($source, $file, $title, $actor, $filename, $checksum, &$document) {
            $document = $source->documents()->where('checksum', $checksum)->where('status', 'success')->first();
            if ($document !== null) {
                return ['found' => 1, 'ingested' => 0, 'skipped' => 1, 'failed' => 0];
            }
            $path = DocumentStorageService::storePersonalFile($file, 'mida/internal/'.$source->key);
            try {
                $document = MidaInternalDocument::create([
                    'source_id' => $source->id, 'title' => trim($title ?? '') ?: $filename,
                    'filename' => $filename, 'path' => $path, 'checksum' => $checksum,
                    'status' => 'running', 'last_attempt_at' => now(), 'created_by' => $actor,
                ]);
            } catch (Throwable $exception) {
                Storage::disk('private')->delete($path);
                throw $exception;
            }
            $error = 'Não foi possível processar este PDF. Confirme que é válido e tente novamente.';
            try {
                $text = $this->extractor->extract(Storage::disk('private')->path($path));
                $chunks = $this->chunker->chunk($text['text']);
                if ($chunks === []) {
                    $error = 'O PDF não contém texto utilizável. PDFs digitalizados necessitam de OCR e ainda não são suportados.';
                    throw new RuntimeException($error);
                }
                $error = 'Não foi possível gerar a indexação do documento. Tente novamente mais tarde.';
                $vectors = $this->embedder->embed(array_map(
                    fn ($chunk) => trim(($chunk['heading'] ? $chunk['heading']."\n" : '').$chunk['content']), $chunks
                ));
                if (count($vectors) !== count($chunks) || in_array([], $vectors, true)) {
                    throw new RuntimeException($error);
                }
                // Do not publish chunks if a toggle happened during extraction/embedding.
                if (! config('services.mida.enabled') || ! MidaDataSource::isEnabled($source->key)) {
                    $error = 'A fonte foi desativada durante o processamento. Reative-a e volte a carregar o documento.';
                    throw new RuntimeException($error);
                }
                if (! MidaInternalDocument::whereKey($document->id)->where('status', 'running')->exists()) {
                    throw new RuntimeException('O processamento deste documento foi cancelado.');
                }
                foreach ($chunks as $i => $chunk) {
                    $document->chunks()->create([
                        'chunk_index' => $i, 'heading' => $chunk['heading'], 'content' => $chunk['content'],
                        'token_estimate' => $this->chunker->estimateTokens($chunk['content']), 'embedding' => $vectors[$i],
                    ]);
                }
                // Removal marks the row failed before deleting it. Publish only
                // while this execution still owns an existing running document.
                // On MyISAM this compensates explicitly for concurrent removal.
                $published = MidaInternalDocument::whereKey($document->id)->where('status', 'running')
                    ->update(['status' => 'success', 'indexed_at' => now(), 'page_count' => $text['page_count'], 'chunk_count' => count($chunks), 'last_error' => null]);
                if ($published !== 1) {
                    throw new RuntimeException('O processamento deste documento foi cancelado.');
                }
                $document->refresh();
            } catch (Throwable $exception) {
                // Explicit cleanup also works when MIDA tables are MyISAM.
                $document->chunks()->delete();
                $document->update(['status' => 'failed', 'last_error' => $error, 'chunk_count' => 0]);
            }
            MidaDataSourceAudit::create([
                'source_id' => $source->id, 'actor_id' => $actor, 'action' => 'document_uploaded',
                'metadata' => ['document_id' => $document->id, 'status' => $document->status], 'created_at' => now(),
            ]);

            return ['found' => 1, 'ingested' => $document->status === 'success' ? 1 : 0, 'skipped' => 0, 'failed' => $document->status === 'failed' ? 1 : 0];
        });
        if ($document === null) {
            throw ValidationException::withMessages(['document' => ($summary['skipped_reason'] ?? '') === 'already_running'
                ? 'Já existe um processamento em curso nesta fonte. Aguarde e tente novamente.'
                : 'A fonte está desativada.']);
        }

        return $document;
    }

    public function remove(MidaInternalDocument $document, int $actor): void
    {
        // Allow cleanup after the same lease expiry used for source execution.
        // A killed PHP process must not make a document permanently undeletable.
        if ($document->status === 'running' && $document->last_attempt_at?->gt(now()->subMinutes(60))) {
            throw ValidationException::withMessages(['document' => 'Aguarde a conclusão do processamento antes de remover o documento.']);
        }
        // Exclude first: a failed file deletion must never leave searchable chunks.
        $document->update(['status' => 'failed']);
        if (Storage::disk('private')->exists($document->path) && ! Storage::disk('private')->delete($document->path)) {
            throw ValidationException::withMessages(['document' => 'Não foi possível remover o ficheiro. Tente novamente.']);
        }
        $document->chunks()->delete();
        MidaDataSourceAudit::create([
            'source_id' => $document->source_id, 'actor_id' => $actor, 'action' => 'document_removed',
            'metadata' => ['document_id' => $document->id], 'created_at' => now(),
        ]);
        $document->delete();
    }
}
