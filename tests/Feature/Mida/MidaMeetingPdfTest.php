<?php

namespace Tests\Feature\Mida;

use App\Models\MidaMeeting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MidaMeetingPdfTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Role::findOrCreate('CEO', 'web');
        Role::findOrCreate('SuperAdmin', 'web');
        config(['database.default' => 'mysql']);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function meeting(User $owner, array $extra = []): MidaMeeting
    {
        return MidaMeeting::create(array_merge([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'title' => 'Reunião São João',
            'platform' => 'meet',
            'status' => 'ended',
            'variant' => 'web_4_core',
            'requested_by' => $owner->id,
            'callback_token_hash' => hash('sha256', 'pdf-test'),
            'ended_at' => now(),
            'minutes' => "# Ata\n\nDecisão: ação válida\n\n![local](file:///etc/passwd)",
        ], $extra));
    }

    public function test_minutes_pdf_is_a_download_and_preserves_unicode_without_writing_an_artifact(): void
    {
        Storage::fake('local');
        $ceo = $this->user('CEO');
        $meeting = $this->meeting($ceo);
        $response = $this->actingAs($ceo)->get(route('mida-meetings.artifact', [$meeting->uuid, 'minutes', 'pdf' => 1]));

        $response->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'attachment; filename="reuniao-sao-joao-ata.pdf"');
        self::assertStringStartsWith('%PDF-', $response->getContent());
        self::assertStringNotContainsString('passwd', $response->getContent());
        self::assertCount(0, Storage::disk('local')->allFiles());
    }

    public function test_transcript_pdf_reads_json_and_raw_route_stays_original(): void
    {
        Storage::fake('local');
        $ceo = $this->user('CEO');
        $path = 'mida-meetings/'.$this->meeting($ceo)->uuid.'/transcript.json';
        $meeting = MidaMeeting::latest('id')->firstOrFail();
        Storage::disk('local')->put($path, json_encode([
            ['participant' => ['name' => 'Ana'], 'words' => [['text' => 'mais tarde', 'start_timestamp' => ['relative' => 20]]]],
            ['participant' => [], 'words' => [['text' => 'Olá', 'start_timestamp' => ['relative' => 2]]]],
        ], JSON_UNESCAPED_UNICODE));
        $meeting->forceFill(['transcript_path' => $path])->save();

        $this->actingAs($ceo)->get(route('mida-meetings.artifact', [$meeting->uuid, 'transcript']))->assertOk()->assertHeader('Content-Type', 'application/json');
        $pdf = $this->actingAs($ceo)->get(route('mida-meetings.artifact', [$meeting->uuid, 'transcript', 'pdf' => 1]));
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
        self::assertStringStartsWith('%PDF-', $pdf->getContent());
    }

    public function test_private_meeting_and_expired_transcript_remain_forbidden_or_not_found(): void
    {
        $owner = $this->user('CEO');
        $meeting = $this->meeting($owner, ['transcript_path' => 'missing.txt']);
        $super = $this->user('SuperAdmin');
        $this->actingAs($super)->get(route('mida-meetings.artifact', [$meeting->uuid, 'minutes', 'pdf' => 1]))->assertForbidden();
        $meeting->forceFill(['ended_at' => now()->subDays(91), 'transcript_path' => 'old.txt'])->save();
        $this->actingAs($owner)->get(route('mida-meetings.artifact', [$meeting->uuid, 'transcript', 'pdf' => 1]))->assertNotFound();
    }

    public function test_transcript_normalization_preserves_unicode_orders_timestamps_and_keeps_unknown_lines(): void
    {
        $method = new \ReflectionMethod(\App\Services\MidaMeet\MeetingPdf::class, 'transcript');
        $method->setAccessible(true);
        $rows = $method->invoke(new \App\Services\MidaMeet\MeetingPdf, "[00:20] Ana: ação\nlinha sem formato\n[00:02] João: olá");

        self::assertSame('João', $rows[0]['speaker']);
        self::assertSame('Ana', $rows[1]['speaker']);
        self::assertSame('linha sem formato', $rows[2]['text']);
        self::assertSame('Participante não associado', $rows[2]['speaker']);
        self::assertSame('ação', $rows[1]['text']);
    }

    /** Recall's final transcript is provider data: an untrustworthy time reads as unknown, never absurd or a plausible 00:00. */
    private function finalTranscriptTimes(array $segments, ?float $maxSeconds = null): array
    {
        $method = new \ReflectionMethod(\App\Services\MidaMeet\MeetingPdf::class, 'transcript');
        // Raw JSON text on purpose: 1e400 must reach json_decode as written (it decodes to INF).
        $source = '['.implode(',', array_map(fn ($s) => '{"participant":{"name":"Ana"},"words":[{"text":"'.$s[1].'","start_timestamp":{"relative":'.$s[0].'}}]}', $segments)).']';
        $times = [];
        $args = $maxSeconds === null ? [$source] : [$source, $maxSeconds];
        foreach ($method->invoke(new \App\Services\MidaMeet\MeetingPdf, ...$args) as $row) {
            $times[$row['text']] = $row['time'];
        }

        return $times;
    }

    public function test_final_transcript_negative_infinite_and_unrepresentable_times_read_as_unknown(): void
    {
        $times = $this->finalTranscriptTimes([['5', 'valido'], ['-5', 'negativo'], ['1e400', 'infinito'], ['1e300', 'enorme']]);

        self::assertSame('00:05', $times['valido']);
        foreach (['negativo', 'infinito', 'enorme'] as $word) {
            self::assertSame('--:--', $times[$word], $word);
        }
    }

    public function test_final_transcript_keeps_real_times_after_24_hours(): void
    {
        $owner = $this->user('CEO');
        $long = $this->meeting($owner, ['started_at' => now()->subHours(26), 'ended_at' => now()]);
        $max = \App\Services\MidaMeet\MeetingPdf::maxSeconds($long);

        self::assertSame('1500:00', $this->finalTranscriptTimes([['90000', 'depois-de-25h']], $max)['depois-de-25h']);
    }

    /** LF-100703 — the observed duration (+5 min) bounds a provider time; no dates = one day. */
    public function test_final_transcript_time_beyond_the_observed_meeting_duration_reads_as_unknown(): void
    {
        $owner = $this->user('CEO');
        $hour = $this->meeting($owner, ['started_at' => now()->setTime(8, 0), 'ended_at' => now()->setTime(9, 0)]);
        $max = \App\Services\MidaMeet\MeetingPdf::maxSeconds($hour);
        self::assertSame(3900.0, $max);

        $times = $this->finalTranscriptTimes([['5', 'inicio'], ['3700', 'fecho'], ['72000', 'impossivel-20h'], ['1e12', 'impossivel-1e12']], $max);
        self::assertSame(['inicio' => '00:05', 'fecho' => '61:40', 'impossivel-20h' => '--:--', 'impossivel-1e12' => '--:--'], $times);

        $noDates = $this->meeting($owner, ['started_at' => null, 'ended_at' => null]);
        self::assertSame(86400.0, \App\Services\MidaMeet\MeetingPdf::maxSeconds($noDates));
        self::assertSame(['um-dia' => '1440:00', 'depois' => '--:--'], $this->finalTranscriptTimes([['86400', 'um-dia'], ['86401', 'depois']]));
    }

    /** LF-100703 (t44 P1) — the PDF path applies the meeting's own bound, not the one-day default. */
    public function test_the_transcript_pdf_rows_use_this_meetings_duration(): void
    {
        $meeting = $this->meeting($this->user('CEO'), ['started_at' => now()->setTime(8, 0), 'ended_at' => now()->setTime(9, 0)]);
        $source = '[{"participant":{"name":"Ana"},"words":[{"text":"dentro","start_timestamp":{"relative":60}}]},'
            .'{"participant":{"name":"Ana"},"words":[{"text":"duas-horas","start_timestamp":{"relative":7200}}]}]';

        $rows = (new \App\Services\MidaMeet\MeetingPdf)->transcriptRows($meeting, $source);

        // 7200 s is under one day but over this 1-hour meeting (+5 min): unknown, last.
        self::assertSame([['01:00', 'dentro'], ['--:--', 'duas-horas']], array_map(fn ($r) => [$r['time'], $r['text']], $rows));
    }

    /** LF-100703 — same rule as the worker: a JSON string "5" is anomalous, not 00:05; and it sorts last. */
    public function test_final_transcript_numeric_string_time_reads_as_unknown(): void
    {
        $rows = (new \ReflectionMethod(\App\Services\MidaMeet\MeetingPdf::class, 'transcript'))->invoke(new \App\Services\MidaMeet\MeetingPdf,
            '[{"participant":{"name":"Ana"},"words":[{"text":"texto","start_timestamp":{"relative":"5"}}]},{"participant":{"name":"Rui"},"words":[{"text":"depois","start_timestamp":{"relative":9}}]}]');

        self::assertSame([['00:09', 'depois'], ['--:--', 'texto']], array_map(fn ($r) => [$r['time'], $r['text']], $rows));
    }

    public function test_final_transcript_times_between_2_pow_53_and_2_pow_63_read_as_unknown(): void
    {
        self::assertSame(['a' => '--:--', 'b' => '--:--', 'c' => '--:--'],
            $this->finalTranscriptTimes([['9007199254740993', 'a'], ['9.0e15', 'b'], ['9.2e18', 'c']]));
    }

    public function test_pdf_reports_content_quality_without_changing_the_received_minutes(): void
    {
        $method = new \ReflectionMethod(\App\Services\MidaMeet\MeetingPdf::class, 'warnings');
        $source = "## Participantes\n- (nenhuma)\n\n## Resumo\n[00:00] Ana: ação. [00:01] Mida: resposta.\n\n## Decisões\n- [00:01] Mida: resposta.";
        $warnings = $method->invoke(new \App\Services\MidaMeet\MeetingPdf, $source, ['Ana']);
        self::assertCount(3, $warnings);
        self::assertStringContainsString('cita falas da transcrição em vez de as resumir', $warnings[0]);
        self::assertSame([], $method->invoke(new \App\Services\MidaMeet\MeetingPdf, "## Resumo\nTemas organizados.", []));
    }
}
