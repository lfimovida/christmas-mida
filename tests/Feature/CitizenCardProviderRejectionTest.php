<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class CitizenCardProviderRejectionTest extends CitizenCardOcrTest
{
    public function test_invalid_provider_completion_never_changes_the_holder_or_document(): void
    {
        Http::preventStrayRequests();
        [$proposal, $holder, $document] = (new \ReflectionMethod(CitizenCardOcrTest::class, 'fixture'))->invoke($this);
        $user = (new \ReflectionMethod(CitizenCardOcrTest::class, 'user'))->invoke($this);
        $image = imagecreatetruecolor(2, 2);
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        imagedestroy($image);
        Storage::disk('private')->put($document->path, Crypt::encrypt($bytes));
        $original = $holder->fresh()->getAttributes();
        $sequence = Http::fakeSequence();
        foreach ([null, 'length', 'content_filter'] as $reason) {
            $sequence->push(['choices' => [['finish_reason' => $reason, 'message' => ['content' => json_encode([
                'name' => ['value' => 'SYNTHETIC_PRIVATE_NAME', 'confidence' => 0.95, 'status' => 'readable'],
                'birth_date' => ['value' => '1990-01-02', 'confidence' => 0.95, 'status' => 'readable'],
            ])]]]], 200);
        }
        foreach (range(1, 3) as $_) {
            $response = $this->actingAs($user)->postJson(route('process.cc-ocr.extract', [
                'proposalId' => $proposal->id, 'holderId' => $holder->id, 'documentId' => $document->id,
            ]))->assertStatus(503)->assertJsonMissingPath('suggestions')->assertJsonMissingPath('revision');
            $this->assertStringNotContainsString('SYNTHETIC_PRIVATE_NAME', $response->getContent());
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $this->assertSame($original, $holder->fresh()->getAttributes());
            $this->assertSame($bytes, Crypt::decrypt(Storage::disk('private')->get($document->path)));
        }
        Http::assertSentCount(3);
    }
}
