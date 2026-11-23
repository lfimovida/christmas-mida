<?php

namespace App\Services;

use App\Models\Commission;
use App\Models\Document;
use App\Models\Proposal;
use App\Models\SalaryPayment;
use App\Models\User;
use App\Enums\IdentityDocumentTypeEnum;
use App\Services\PdfCompressionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Exception;

class DocumentStorageService
{
    /** LF-101118 — shown to the person when the old file of a replacement could not be deleted. */
    public const REPLACE_NOT_DELETED_MESSAGE = 'Não foi possível substituir o documento: o ficheiro anterior não pôde ser apagado. Tente novamente; se voltar a acontecer, contacte o suporte.';

    /**
     * The only disk that may hold a client/personal document (LF-100089).
     *
     * `public` is symlinked to public/storage and served by the web server with
     * no authentication at all, so a document there is readable by anyone who
     * knows (or guesses) its URL. Every document read goes through a controller
     * that authorizes first and then streams the bytes from here.
     */
    public const DISK = 'private';

    /**
     * The only content types a document is ever served under. Everything else
     * becomes application/octet-stream, so the browser saves it instead of
     * rendering it on our origin. Keyed by extension on purpose: an encrypted
     * document's bytes on disk are ciphertext and cannot be sniffed anyway.
     */
    private const INLINE_SAFE_TYPES = [
        'pdf'  => 'application/pdf',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
    ];

    /** Whether this document may be rendered inline rather than downloaded. */
    public static function isInlineSafe(?string $path): bool
    {
        return isset(self::INLINE_SAFE_TYPES[strtolower(pathinfo($path ?? '', PATHINFO_EXTENSION))]);
    }

    /**
     * Which disk actually holds this path: the private one for everything
     * stored since LF-100089, the public one for rows whose file has not been
     * relocated yet (`documents:move-to-private`). Null when neither has it.
     *
     * Read paths call this instead of hardcoding a disk so an installation
     * mid-migration keeps serving both.
     */
    public static function diskFor(?string $path): ?string
    {
        if (!$path) {
            return null;
        }

        foreach ([self::DISK, 'public'] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return $disk;
            }
        }

        return null;
    }

    /**
     * Write encrypted bytes to the private disk, or fail loudly.
     *
     * Every caller below used to discard put()'s return. The private disk is
     * configured with 'throw' => false, which makes Laravel swallow
     * UnableToWriteFile / UnableToSetVisibility and hand back a plain false
     * (only directory-creation failures still raise on their own). A discarded
     * false meant the Document row was written for bytes that never landed:
     * the document then existed in every listing, with a name and a size, until
     * somebody actually clicked it.
     *
     * The chmod is part of the same promise. These are sensitive documents and
     * this service says they are stored 0600. That part stops being silent but
     * does not fail the store: once the bytes are down the document is real,
     * and throwing here would delete a file that was written correctly. The
     * 0600 is defence in depth (contents encrypted, disk outside the web root),
     * so it is logged rather than fatal.
     */
    private static function putEncrypted(string $path, string $contents): void
    {
        if (Storage::disk(self::DISK)->put($path, $contents) === false) {
            throw new Exception("Failed to write document to the private disk at {$path}");
        }

        if (!@chmod(Storage::disk(self::DISK)->path($path), 0600)) {
            Log::warning('Stored document but could not restrict its permissions to 0600', ['path' => $path]);
        }
    }

    /**
     * Store an uploaded personal document, unencrypted, on the private disk.
     *
     * The encrypting helpers below are for the documents that carry an explicit
     * `encrypted` flag (identity documents, receipts). This is the plain
     * counterpart for everything that used to call
     * `$file->store($directory, 'public')` — same layout, same returned
     * relative path, just off the web-served root.
     */
    public static function storePersonalFile(UploadedFile $file, string $directory): string
    {
        $path = $file->store($directory, self::DISK);

        if ($path === false) {
            throw new Exception("Failed to store file under {$directory}");
        }

        @chmod(Storage::disk(self::DISK)->path($path), 0600);

        return $path;
    }

    /**
     * Store an uploaded personal file ENCRYPTED on the private disk (LF-100129).
     *
     * Same layout and relative path as storePersonalFile(), but the bytes on
     * disk are Crypt ciphertext. The caller must set `encrypted => true` on the
     * Document row so documents.view / documents.download decrypt it (rows
     * written before this stay clear with `encrypted = false` and keep being
     * served as-is: read-both, no migration needed).
     */
    public static function storeEncryptedPersonalFile(UploadedFile $file, string $directory, ?string $extension = null): string
    {
        // Content-based, like UploadedFile::store()/hashName(): the client name may lack
        // or lie about the extension, and the extension decides how the file is served.
        // A caller that already checked the content against an extension passes it
        // (LF-319: a .docx that libmagic only sees as a zip would be stored as .zip).
        $extension = strtolower($extension ?? ($file->guessExtension() ?: $file->getClientOriginalExtension()));
        $path = trim($directory, '/') . '/' . Str::random(40) . ($extension !== '' ? '.' . $extension : '');

        // Stores 0600 or throws: never a Document row for bytes that never landed.
        self::putEncrypted($path, Crypt::encrypt(file_get_contents($file->getRealPath())));

        return $path;
    }

    /**
     * Compress a PDF file before encryption if applicable.
     *
     * @param UploadedFile $file
     * @return int|null Compressed file size, or null if not a PDF / not compressed
     */
    private static function compressPdfIfApplicable(UploadedFile $file): ?int
    {
        if (strtolower($file->getClientOriginalExtension()) !== 'pdf') {
            return null;
        }

        $pdfService = app(PdfCompressionService::class);
        if (!$pdfService->isAvailable()) {
            return null;
        }

        $result = $pdfService->compress($file->getRealPath());
        return $result['compressed'] ? $result['compressedSize'] : null;
    }
    /**
     * Store a CC document with encryption
     *
     * @param UploadedFile $file The uploaded file
     * @param Proposal $proposal The proposal this document belongs to
     * @param object $titular The titular (AccountHolder, Policyholder, or InsuredPerson)
     * @param string $titularType The type of titular ('account_holder', 'policyholder', 'insured_person')
     * @param string $side The side of the CC ('front' or 'back')
     * @return Document The created document record
     * @throws Exception
     */
    public static function storeCCDocument(
        UploadedFile $file,
        Proposal $proposal,
        object $titular,
        string $titularType,
        string $side
    ): Document {
        // Validate side
        if (!in_array($side, ['front', 'back'])) {
            throw new \InvalidArgumentException('CC side must be "front" or "back"');
        }

        // Generate file path
        $path = self::generateCCDocumentPath($proposal, $titular, $titularType, $side, $file->getClientOriginalExtension());

        // Compress PDF before encryption if applicable
        $compressedSize = self::compressPdfIfApplicable($file);

        // Read file contents (compressed version if applicable)
        $fileContents = file_get_contents($file->getRealPath());

        // Encrypt the file contents
        $encryptedContents = Crypt::encrypt($fileContents);

        // Stores 0600 or throws — never records a document whose bytes are
        // missing or whose permissions could not be locked down.
        self::putEncrypted($path, $encryptedContents);

        // Create document record
        $document = Document::create([
            'name' => $file->getClientOriginalName(),
            'path' => $path,
            'size' => $compressedSize ?? $file->getSize(),
            'url' => null, // Private documents don't have public URLs
            'proposal_id' => $proposal->id,
            'account_holder_id' => $titularType === 'account_holder' ? $titular->id : null,
            'policyholder_id' => $titularType === 'policyholder' ? $titular->id : null,
            'insured_person_id' => $titularType === 'insured_person' ? $titular->id : null,
            'document_type' => 'cc',
            'is_sensitive' => true,
            'encrypted' => true,
            'cc_side' => $side,
            'created_by' => auth()->id(),
        ]);

        return $document;
    }

    /**
     * Generate the file path for a CC document
     *
     * @param Proposal $proposal
     * @param object $titular
     * @param string $titularType
     * @param string $side
     * @param string $extension
     * @return string
     */
    private static function generateCCDocumentPath(
        Proposal $proposal,
        object $titular,
        string $titularType,
        string $side,
        string $extension
    ): string {
        $timestamp = now()->format('YmdHis');
        $filename = "cc_{$side}_{$timestamp}." . strtolower($extension);
        
        return "proposals/{$proposal->id}/titulars/{$titularType}/{$titular->id}/cc/{$filename}";
    }

    /**
     * Get decrypted file contents for a document
     *
     * @param Document $document
     * @return string Decrypted file contents
     * @throws Exception
     */
    public static function getDecryptedContents(Document $document): string
    {
        return self::readContents($document->path, (bool) $document->encrypted);
    }

    /**
     * LF-1792 — the same read (and the same served type) for a file that has
     * no `documents` row: the form a credit manager attaches to an «Outros
     * documentos» request lives on its funding_required_documents row. The
     * caller authorizes first, exactly as for a Document.
     *
     * @return array{contents: string, mime_type: string}
     * @throws Exception
     */
    public static function getFileStreamForPath(string $path, bool $encrypted): array
    {
        return [
            'contents' => self::readContents($path, $encrypted),
            'mime_type' => self::getMimeType($path),
        ];
    }

    private static function readContents(?string $path, bool $encrypted): string
    {
        $disk = self::diskFor($path);
        if (!$disk) {
            throw new Exception("File not found: {$path}");
        }

        $encryptedContents = Storage::disk($disk)->get($path);

        if ($encrypted) {
            try {
                return Crypt::decrypt($encryptedContents);
            } catch (Exception $e) {
                throw new Exception("Failed to decrypt file: " . $e->getMessage());
            }
        }

        return $encryptedContents;
    }

    /**
     * Get file stream for download/viewing
     *
     * @param Document $document
     * @return array ['contents' => string, 'mime_type' => string]
     * @throws Exception
     */
    public static function getFileStream(Document $document): array
    {
        $contents = self::getDecryptedContents($document);
        $mimeType = self::getMimeType($document->path);

        return [
            'contents' => $contents,
            'mime_type' => $mimeType,
        ];
    }

    /**
     * Get MIME type from file path
     *
     * @param string $path
     * @return string
     */
    private static function getMimeType(string $path): string
    {
        return self::INLINE_SAFE_TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))]
            // Anything outside the allow-list is served as an opaque download,
            // never under a type the browser will execute. The document library
            // accepts any extension, so asking the disk to sniff the type would
            // let an uploaded .html or .svg come back as text/html INLINE on our
            // own origin — stored XSS with a valid session behind it. nosniff
            // does not help when the DECLARED type is the executable one.
            ?? 'application/octet-stream';
    }

    /**
     * Delete a stored file from BOTH disks. Deleting only the private one would
     * leave a pre-LF-100089 public copy serving at /storage/... forever.
     *
     * Returns false when a disk refused the delete (disks are configured not
     * to throw, so a failed delete is only a false) — LF-100657: a caller that
     * records the file as gone must check it.
     *
     * $logContext (LF-100803): a caller whose paths may name a person (the
     * recruitment purge) passes the ids to log instead of the path.
     */
    public static function deleteFile(?string $path, ?array $logContext = null): bool
    {
        if (!$path) {
            return true;
        }

        $ok = true;
        foreach ([self::DISK, 'public'] as $disk) {
            if (Storage::disk($disk)->exists($path) && Storage::disk($disk)->delete($path) === false) {
                Log::warning('Could not delete stored file', ['disk' => $disk] + ($logContext ?? ['path' => $path]));
                $ok = false;
            }
        }

        return $ok;
    }

    /**
     * Absolute filesystem path of an unencrypted document, for the callers that
     * serve it with response()->file() (no need to read it into memory). Null
     * when the file is missing — and never used for encrypted documents, whose
     * on-disk bytes are ciphertext.
     */
    public static function absolutePath(Document $document): ?string
    {
        $disk = self::diskFor($document->path);

        return $disk ? Storage::disk($disk)->path($document->path) : null;
    }

    /**
     * MIME type to serve a document with, resolved from whichever disk holds it.
     */
    public static function mimeFor(Document $document): string
    {
        return self::getMimeType($document->path ?? '');
    }

    /**
     * Delete a document and its file
     *
     * LF-100657: when a disk refuses to delete the file (disks return false,
     * they do not throw), the row is KEPT and false is returned. Deleting the
     * row anyway left a file on disk that nothing pointed to any more, out of
     * reach of every later delete or RGPD purge.
     *
     * @param Document $document
     * @return bool
     */
    public static function deleteDocument(Document $document): bool
    {
        // Delete the file from wherever it is — a row predating LF-100089 may
        // still have its only copy on the public disk, and leaving that behind
        // would keep it readable at /storage/... after the record is gone.
        if (! self::deleteFile($document->path)) {
            Log::warning('Document row kept: its file could not be deleted', ['document_id' => $document->id]);

            return false;
        }

        // Delete document record
        return (bool) $document->delete();
    }

    /**
     * LF-100657 — delete every document of a process being deleted, or throw
     * so the caller rolls the whole delete back. The process stays intact and
     * the admin can retry; a retry finds the files already gone as deleted.
     *
     * @param iterable<Document> $documents
     * @throws \App\Exceptions\DocumentFileNotDeletedException
     */
    public static function deleteDocumentsOrFail(iterable $documents): void
    {
        foreach ($documents as $document) {
            if (! self::deleteDocument($document)) {
                throw new \App\Exceptions\DocumentFileNotDeletedException((int) $document->id);
            }
        }
    }

    /**
     * Replace an existing CC document
     *
     * @param Document $existingDocument The document to replace
     * @param UploadedFile $newFile The new file
     * @return Document The updated document record
     * @throws Exception
     */
    public static function replaceCCDocument(Document $existingDocument, UploadedFile $newFile): Document
    {
        // Get proposal and titular from existing document
        $proposal = $existingDocument->proposal;
        $titular = $existingDocument->getTitular();
        $titularType = $existingDocument->getTitularType();

        if (!$proposal || !$titular || !$titularType) {
            throw new Exception('Cannot replace document: missing proposal or titular information');
        }

        // Compress PDF before encryption if applicable
        $compressedSize = self::compressPdfIfApplicable($newFile);

        // Read and encrypt new file contents (compressed version if applicable)
        $fileContents = file_get_contents($newFile->getRealPath());
        $encryptedContents = Crypt::encrypt($fileContents);

        // Use same path or generate new one? Let's generate new one to avoid conflicts
        $newPath = self::generateCCDocumentPath(
            $proposal,
            $titular,
            $titularType,
            $existingDocument->cc_side,
            $newFile->getClientOriginalExtension()
        );

        // Stores 0600 or throws — a failed replacement must not leave the
        // document row pointing at a path that has nothing behind it.
        self::putEncrypted($newPath, $encryptedContents);

        // LF-101118: only now, with the new file stored, the old one goes.
        self::deleteReplacedFileOrFail($existingDocument, $newPath);

        // Update document record. LF-1773: a row an RGPD purge or a contested
        // CC reading left blanked is live again with the new file — a stale
        // purged_at would hide it from every reader while it sits on disk.
        $existingDocument->update([
            'name' => $newFile->getClientOriginalName(),
            'path' => $newPath,
            'size' => $compressedSize ?? $newFile->getSize(),
            'purged_at' => null,
        ]);

        return $existingDocument->fresh();
    }

    /**
     * LF-101118 — the file a replacement leaves behind is deleted, or the
     * replacement does not happen. The old image used to be deleted first and
     * its result ignored: a disk that refused the delete (disks return false,
     * they do not throw) left the old identity document on disk with no row
     * pointing at it, out of reach of every later delete and RGPD purge.
     *
     * Called after the new file is stored. On a refused delete the new file
     * is removed again and the row keeps its old path, so the old image is
     * still the document's file (seen, deleted and purged like any other) and
     * the person can retry. Except a contested CC copy already recorded for
     * the daily retry (InsuranceRgpdConsent::tracksPendingCopy). Same path (two uploads within one second with the
     * same extension): the new bytes overwrote the old ones, nothing to delete.
     *
     * @throws Exception
     */
    private static function deleteReplacedFileOrFail(Document $existingDocument, string $newPath): void
    {
        $oldPath = $existingDocument->path;

        if (! $oldPath || $oldPath === $newPath) {
            return;
        }

        if (self::deleteFile($oldPath, ['document_id' => $existingDocument->id, 'step' => 'replace'])) {
            return;
        }

        // A contested CC copy the disk already refused is recorded for the
        // daily retry, which deletes it by its path after a replacement
        // (U1): not orphaned, so the team's new upload goes ahead.
        if (\App\Models\InsuranceRgpdConsent::tracksPendingCopy($existingDocument, $oldPath)) {
            return;
        }

        if (! self::deleteFile($newPath, ['document_id' => $existingDocument->id, 'step' => 'replace-rollback'])) {
            Log::error('Identity document replacement: new file left on disk after a refused delete', [
                'document_id' => $existingDocument->id,
            ]);
        }

        throw new Exception(self::REPLACE_NOT_DELETED_MESSAGE);
    }

    /**
     * Check if a titular already has a CC document for a given side
     *
     * @param Proposal $proposal
     * @param object $titular
     * @param string $titularType
     * @param string $side
     * @return Document|null
     */
    public static function getExistingCCDocument(
        Proposal $proposal,
        object $titular,
        string $titularType,
        string $side
    ): ?Document {
        $query = Document::where('proposal_id', $proposal->id)
            ->where('document_type', 'cc')
            ->where('cc_side', $side)
            ->where('is_sensitive', true);

        switch ($titularType) {
            case 'account_holder':
                return $query->where('account_holder_id', $titular->id)->first();
            case 'policyholder':
                return $query->where('policyholder_id', $titular->id)->first();
            case 'insured_person':
                return $query->where('insured_person_id', $titular->id)->first();
        }

        return null;
    }

    /**
     * Store an identity document with encryption
     *
     * @param UploadedFile $file The uploaded file
     * @param Proposal $proposal The proposal this document belongs to
     * @param object $titular The titular (AccountHolder, Policyholder, or InsuredPerson)
     * @param string $titularType The type of titular ('account_holder', 'policyholder', 'insured_person')
     * @param string $documentType The type of identity document ('cc', 'passport', 'titulo_residencia', 'other')
     * @param string $side The side of the document ('front', 'back', 'single')
     * @return Document The created document record
     * @throws Exception
     */
    public static function storeIdentityDocument(
        UploadedFile $file,
        Proposal $proposal,
        object $titular,
        string $titularType,
        string $documentType,
        string $side
    ): Document {
        // Validate document type
        if (!in_array($documentType, IdentityDocumentTypeEnum::values())) {
            throw new \InvalidArgumentException('Invalid identity document type');
        }

        // Validate side
        $docTypeEnum = IdentityDocumentTypeEnum::from($documentType);
        $validSides = $docTypeEnum->getValidSides();
        if (!in_array($side, $validSides)) {
            throw new \InvalidArgumentException("Invalid side for document type {$documentType}. Valid sides: " . implode(', ', $validSides));
        }

        // Generate file path
        $path = self::generateIdentityDocumentPath($proposal, $titular, $titularType, $documentType, $side, $file->getClientOriginalExtension());

        // Compress PDF before encryption if applicable
        $compressedSize = self::compressPdfIfApplicable($file);

        // Read file contents (compressed version if applicable)
        $fileContents = file_get_contents($file->getRealPath());

        // Encrypt the file contents
        $encryptedContents = Crypt::encrypt($fileContents);

        // Stores 0600 or throws — never records a document whose bytes are
        // missing or whose permissions could not be locked down.
        self::putEncrypted($path, $encryptedContents);

        // Create document record
        $document = Document::create([
            'name' => $file->getClientOriginalName(),
            'path' => $path,
            'size' => $compressedSize ?? $file->getSize(),
            'url' => null, // Private documents don't have public URLs
            'proposal_id' => $proposal->id,
            'account_holder_id' => $titularType === 'account_holder' ? $titular->id : null,
            'policyholder_id' => $titularType === 'policyholder' ? $titular->id : null,
            'insured_person_id' => $titularType === 'insured_person' ? $titular->id : null,
            'document_type' => 'cc', // Keep for backward compatibility
            'identity_document_type' => $documentType,
            'is_sensitive' => true,
            'encrypted' => true,
            'cc_side' => $side === 'single' ? null : $side, // Keep for backward compatibility
            'document_side' => $side,
            'created_by' => auth()->id(),
        ]);

        // Remember the chosen type on the titular itself. The documents alone are
        // not a reliable home for it: deleting them would lose the choice, and the
        // UI would fall back to Cartão de Cidadão (front/back) for someone who
        // actually carries a passport. It also records that this titular was
        // registered with identification at all.
        if ($titular instanceof \App\Models\AccountHolder
            && $titular->identity_document_type !== $documentType) {
            $titular->identity_document_type = $documentType;
            $titular->save();
        }

        return $document;
    }

    /**
     * Generate the file path for an identity document
     *
     * @param Proposal $proposal
     * @param object $titular
     * @param string $titularType
     * @param string $documentType
     * @param string $side
     * @param string $extension
     * @return string
     */
    private static function generateIdentityDocumentPath(
        Proposal $proposal,
        object $titular,
        string $titularType,
        string $documentType,
        string $side,
        string $extension
    ): string {
        $timestamp = now()->format('YmdHis');
        $docTypeLabel = str_replace('_', '-', $documentType);
        $filename = "{$docTypeLabel}_{$side}_{$timestamp}." . strtolower($extension);
        
        return "proposals/{$proposal->id}/titulars/{$titularType}/{$titular->id}/identity-documents/{$filename}";
    }

    /**
     * Check if a titular already has an identity document for a given type and side
     *
     * @param Proposal $proposal
     * @param object $titular
     * @param string $titularType
     * @param string $documentType
     * @param string $side
     * @return Document|null
     */
    public static function getExistingIdentityDocument(
        Proposal $proposal,
        object $titular,
        string $titularType,
        string $documentType,
        string $side
    ): ?Document {
        $query = Document::where('proposal_id', $proposal->id)
            ->where(function($q) use ($documentType) {
                // Support both old (document_type = 'cc') and new (identity_document_type) formats
                if ($documentType === 'cc') {
                    $q->where(function($subQ) {
                        $subQ->where('document_type', 'cc')
                            ->orWhere('identity_document_type', 'cc');
                    });
                } else {
                    // LF-1104: um passaporte carregado pelo cliente no pedido do CC
                    // não é o documento da criação.
                    $q->where('identity_document_type', $documentType)
                      ->whereNull('funding_required_document_id');
                }
            })
            ->where(function($q) use ($side) {
                // Support both old (cc_side) and new (document_side) formats
                $q->where('document_side', $side)
                  ->orWhere('cc_side', $side);
            })
            ->where('is_sensitive', true);

        switch ($titularType) {
            case 'account_holder':
                return $query->where('account_holder_id', $titular->id)->first();
            case 'policyholder':
                return $query->where('policyholder_id', $titular->id)->first();
            case 'insured_person':
                return $query->where('insured_person_id', $titular->id)->first();
        }

        return null;
    }

    /**
     * Replace an existing identity document
     *
     * @param Document $existingDocument The document to replace
     * @param UploadedFile $newFile The new file
     * @return Document The updated document record
     * @throws Exception
     */
    public static function replaceIdentityDocument(Document $existingDocument, UploadedFile $newFile): Document
    {
        // Get proposal and titular from existing document
        $proposal = $existingDocument->proposal;
        $titular = $existingDocument->getTitular();
        $titularType = $existingDocument->getTitularType();

        if (!$proposal || !$titular || !$titularType) {
            throw new Exception('Cannot replace document: missing proposal or titular information');
        }

        // Get document type and side from existing document
        $documentType = $existingDocument->identity_document_type ?? 'cc';
        $side = $existingDocument->document_side ?? $existingDocument->cc_side ?? 'single';

        // Compress PDF before encryption if applicable
        $compressedSize = self::compressPdfIfApplicable($newFile);

        // Read and encrypt new file contents (compressed version if applicable)
        $fileContents = file_get_contents($newFile->getRealPath());
        $encryptedContents = Crypt::encrypt($fileContents);

        // Generate new path
        $newPath = self::generateIdentityDocumentPath(
            $proposal,
            $titular,
            $titularType,
            $documentType,
            $side,
            $newFile->getClientOriginalExtension()
        );

        // Stores 0600 or throws — a failed replacement must not leave the
        // document row pointing at a path that has nothing behind it.
        self::putEncrypted($newPath, $encryptedContents);

        // LF-101118: only now, with the new file stored, the old one goes.
        self::deleteReplacedFileOrFail($existingDocument, $newPath);

        // Update document record. LF-1773: a row an RGPD purge or a contested
        // CC reading left blanked is live again with the new file — a stale
        // purged_at would hide it from every reader while it sits on disk.
        $existingDocument->update([
            'name' => $newFile->getClientOriginalName(),
            'path' => $newPath,
            'size' => $compressedSize ?? $newFile->getSize(),
            'purged_at' => null,
        ]);

        return $existingDocument->fresh();
    }

    /**
     * Store a commission receipt with encryption
     *
     * @param UploadedFile $file The uploaded file
     * @param Commission $commission The commission this receipt belongs to
     * @return Document The created document record
     * @throws Exception
     */
    public static function storeCommissionReceipt(
        UploadedFile $file,
        Commission $commission
    ): Document {
        // Generate file path
        $path = self::generateCommissionReceiptPath($commission, $file->getClientOriginalExtension());

        // Compress PDF before encryption if applicable
        $compressedSize = self::compressPdfIfApplicable($file);

        // Read file contents (compressed version if applicable)
        $fileContents = file_get_contents($file->getRealPath());

        // Encrypt the file contents
        $encryptedContents = Crypt::encrypt($fileContents);

        // Stores 0600 or throws — never records a document whose bytes are
        // missing or whose permissions could not be locked down.
        self::putEncrypted($path, $encryptedContents);

        // Create document record
        $document = Document::create([
            'name' => $file->getClientOriginalName(),
            'path' => $path,
            'size' => $compressedSize ?? $file->getSize(),
            'url' => null, // Private documents don't have public URLs
            'commission_id' => $commission->id,
            'document_type' => 'commission_receipt',
            'is_sensitive' => true,
            'encrypted' => true,
            'created_by' => auth()->id(),
        ]);

        return $document;
    }

    /**
     * Generate the file path for a commission receipt
     *
     * @param Commission $commission
     * @param string $extension
     * @return string
     */
    private static function generateCommissionReceiptPath(
        Commission $commission,
        string $extension
    ): string {
        $timestamp = now()->format('YmdHis');
        $filename = "receipt_{$timestamp}." . strtolower($extension);
        
        return "commissions/{$commission->id}/receipts/{$filename}";
    }

    /**
     * Store a salary receipt with encryption
     *
     * @param UploadedFile $file The uploaded file
     * @param SalaryPayment $salaryPayment The salary payment this receipt belongs to
     * @return Document The created document record
     * @throws Exception
     */
    public static function storeSalaryReceipt(
        UploadedFile $file,
        SalaryPayment $salaryPayment
    ): Document {
        // Generate file path
        $path = self::generateSalaryReceiptPath($salaryPayment, $file->getClientOriginalExtension());

        // Compress PDF before encryption if applicable
        $compressedSize = self::compressPdfIfApplicable($file);

        // Read file contents (compressed version if applicable)
        $fileContents = file_get_contents($file->getRealPath());

        // Encrypt the file contents
        $encryptedContents = Crypt::encrypt($fileContents);

        // Stores 0600 or throws — never records a document whose bytes are
        // missing or whose permissions could not be locked down.
        self::putEncrypted($path, $encryptedContents);

        // Create document record
        $document = Document::create([
            'name' => $file->getClientOriginalName(),
            'path' => $path,
            'size' => $compressedSize ?? $file->getSize(),
            'url' => null, // Private documents don't have public URLs
            'salary_payment_id' => $salaryPayment->id,
            'document_type' => 'salary_receipt',
            'is_sensitive' => true,
            'encrypted' => true,
            'created_by' => auth()->id(),
        ]);

        return $document;
    }

    /**
     * Generate the file path for a salary receipt
     *
     * @param SalaryPayment $salaryPayment
     * @param string $extension
     * @return string
     */
    private static function generateSalaryReceiptPath(
        SalaryPayment $salaryPayment,
        string $extension
    ): string {
        $timestamp = now()->format('YmdHis');
        $filename = "receipt_{$timestamp}." . strtolower($extension);
        
        return "salaries/{$salaryPayment->user_id}/{$salaryPayment->year}/{$salaryPayment->month}/{$filename}";
    }
}

