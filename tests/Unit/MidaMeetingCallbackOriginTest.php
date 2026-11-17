<?php

namespace Tests\Unit;

use App\Models\MidaMeeting;
use App\Services\MidaMeet\WorkerClient;
use App\Services\MidaMeet\WorkerUnavailable;
use Tests\TestCase;

class MidaMeetingCallbackOriginTest extends TestCase
{
    public function test_dedicated_https_origin_does_not_publish_or_change_private_platform_url(): void
    {
        config(['app.url' => 'http://127.0.0.1:8440', 'services.mida_meet.callback_origin' => 'https://callbacks.example.test/']);
        $meeting = new MidaMeeting(['uuid' => '00000000-0000-4000-8000-000000000001']);
        $this->assertSame('https://callbacks.example.test/api/mida-meet/'.$meeting->uuid, WorkerClient::callbackUrl($meeting));
        $this->assertSame('http://127.0.0.1:8440', config('app.url'));
    }

    public function test_unset_origin_preserves_existing_url_generation(): void
    {
        config(['services.mida_meet.callback_origin' => '']);
        $meeting = new MidaMeeting(['uuid' => '00000000-0000-4000-8000-000000000002']);
        $this->assertSame(rtrim(url('/api/mida-meet/'.$meeting->uuid), '/'), WorkerClient::callbackUrl($meeting));
    }

    public function test_unsafe_origins_fail_closed_without_disclosing_values(): void
    {
        $meeting = new MidaMeeting(['uuid' => '00000000-0000-4000-8000-000000000003']);
        foreach (['http://callbacks.example.test', 'https://secret@callbacks.example.test', 'https://callbacks.example.test/path',
            'https://callbacks.example.test?token=secret', 'https://callbacks.example.test#secret', 'not-a-url'] as $origin) {
            config(['services.mida_meet.callback_origin' => $origin]);
            try {
                WorkerClient::callbackUrl($meeting);
                $this->fail('Unsafe callback origin was accepted');
            } catch (WorkerUnavailable $error) {
                $this->assertSame(423, $error->httpStatus);
                $this->assertSame('Origem pública dos callbacks inválida.', $error->getMessage());
            }
        }
    }
}
