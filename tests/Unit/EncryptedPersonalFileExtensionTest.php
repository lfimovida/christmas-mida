<?php

namespace Tests\Unit;

use App\Services\DocumentStorageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** LF-100129 — a extensão guardada vem do conteúdo, não do nome do cliente. */
class EncryptedPersonalFileExtensionTest extends TestCase
{
    public function test_extension_follows_the_content_not_the_client_name(): void
    {
        Storage::fake('private');

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        $noExt = DocumentStorageService::storeEncryptedPersonalFile($this->realUpload('foto', $png), 'academy/candidates/1');
        $lying = DocumentStorageService::storeEncryptedPersonalFile($this->realUpload('cc.jpg', "%PDF-1.4\n%%EOF"), 'academy/candidates/1');

        $this->assertMatchesRegularExpression('/\.png$/', $noExt);
        $this->assertStringEndsWith('.pdf', $lying);
    }

    /** A real (non-fake) upload: the content is sniffed from disk, as in production. */
    private function realUpload(string $name, string $bytes): UploadedFile
    {
        $tmp = tempnam(sys_get_temp_dir(), 'lf');
        file_put_contents($tmp, $bytes);

        return new UploadedFile($tmp, $name, null, null, true);
    }
}
