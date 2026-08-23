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
use Illuminate\Support\Str;
use Exception;

class DocumentStorageService
{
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

        // Store encrypted file
        Storage::disk('private')->put($path, $encryptedContents);

        // Set proper permissions (600 = read/write for owner only)
        $fullPath = Storage::disk('private')->path($path);
        chmod($fullPath, 0600);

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
        if (!Storage::disk('private')->exists($document->path)) {
            throw new Exception("File not found: {$document->path}");
        }

        $encryptedContents = Storage::disk('private')->get($document->path);

        if ($document->encrypted) {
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
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        $mimeTypes = [
            'pdf' => 'application/pdf',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            // Candidate uploads accept gif (uploadDocument mimes rule); without
            // this it served as octet-stream and never previewed.
            'gif' => 'image/gif',
        ];

        return $mimeTypes[$extension] ?? 'application/octet-stream';
    }

    /**
     * Delete a document and its file
     *
     * @param Document $document
     * @return bool
     */
    public static function deleteDocument(Document $document): bool
    {
        // Delete file if it exists
        if (Storage::disk('private')->exists($document->path)) {
            Storage::disk('private')->delete($document->path);
        }

        // Delete document record
        return $document->delete();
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
        // Delete old file
        if (Storage::disk('private')->exists($existingDocument->path)) {
            Storage::disk('private')->delete($existingDocument->path);
        }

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

        // Store new encrypted file
        Storage::disk('private')->put($newPath, $encryptedContents);
        chmod(Storage::disk('private')->path($newPath), 0600);

        // Update document record
        $existingDocument->update([
            'name' => $newFile->getClientOriginalName(),
            'path' => $newPath,
            'size' => $compressedSize ?? $newFile->getSize(),
        ]);

        return $existingDocument->fresh();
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

        // Store encrypted file
        Storage::disk('private')->put($path, $encryptedContents);

        // Set proper permissions (600 = read/write for owner only)
        $fullPath = Storage::disk('private')->path($path);
        chmod($fullPath, 0600);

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
                    $q->where('identity_document_type', $documentType);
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
        // Delete old file
        if (Storage::disk('private')->exists($existingDocument->path)) {
            Storage::disk('private')->delete($existingDocument->path);
        }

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

        // Store new encrypted file
        Storage::disk('private')->put($newPath, $encryptedContents);
        chmod(Storage::disk('private')->path($newPath), 0600);

        // Update document record
        $existingDocument->update([
            'name' => $newFile->getClientOriginalName(),
            'path' => $newPath,
            'size' => $compressedSize ?? $newFile->getSize(),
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

        // Store encrypted file
        Storage::disk('private')->put($path, $encryptedContents);

        // Set proper permissions (600 = read/write for owner only)
        $fullPath = Storage::disk('private')->path($path);
        chmod($fullPath, 0600);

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

        // Store encrypted file
        Storage::disk('private')->put($path, $encryptedContents);

        // Set proper permissions (600 = read/write for owner only)
        $fullPath = Storage::disk('private')->path($path);
        chmod($fullPath, 0600);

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

