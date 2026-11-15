<?php

namespace Tests\Feature\Mida;

use App\Models\MidaMeeting;
use App\Models\MidaMeetingEvent;
use App\Models\User;
use App\Services\MidaMeet\MeetingFailure;
use App\Services\MidaMeet\MeetingPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100505 (demo 12/11): o motivo de uma reunião que falhou fica à vista, o
 * separador Transcrição diz que a transcrição foi apagada no fim do prazo, e a
 * ata leva o título da reunião em vez do genérico do worker.
 */
class MidaMeetingDemoFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Role::findOrCreate('CEO', 'web');
        $this->ceo = User::factory()->create(['email_verified_at' => now()]);
        $this->ceo->assignRole('CEO');
    }

    private function meeting(array $extra = []): MidaMeeting
    {
        return MidaMeeting::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'title' => 'Reunião de equipa',
            'platform' => 'zoom',
            'status' => MidaMeeting::STATUS_ENDED,
            'variant' => 'web_4_core',
            'requested_by' => $this->ceo->id,
            'callback_token_hash' => hash('sha256', 'demo-fixes'),
            'ended_at' => now(),
        ], $extra));
    }

    public function test_a_failed_meeting_shows_a_plain_reason_and_the_raw_error_only_in_the_diagnostics(): void
    {
        $raw = 'A Mida não foi enviada: O worker das reuniões recusou o pedido (HTTP 423): Admission not verified.';
        $failed = $this->meeting(['status' => MidaMeeting::STATUS_FAILED]);
        MidaMeetingEvent::create(['meeting_id' => $failed->id, 'at' => now(), 'kind' => 'error', 'text' => 'O worker das reuniões não respondeu.']);
        MidaMeetingEvent::create(['meeting_id' => $failed->id, 'at' => now(), 'kind' => 'error', 'text' => $raw]);
        // Um recibo JSON com kind=error não é o motivo.
        MidaMeetingEvent::create(['meeting_id' => $failed->id, 'at' => now(), 'kind' => 'error', 'text' => '{"type":"minutes_retry","status":"pending"}']);

        $this->actingAs($this->ceo)->get(route('mida-meetings.show', $failed->uuid))
            ->assertInertia(function (Assert $page) use ($raw) {
                $page->where('meeting.failure_reason', MeetingFailure::ADMISSION);
                $props = $page->toArray()['props'];
                self::assertStringNotContainsString('HTTP', json_encode($props['meeting'], JSON_UNESCAPED_UNICODE));
                self::assertContains($raw, array_column($props['events'], 'text'), 'o erro técnico continua no Diagnóstico');
            });
        $this->actingAs($this->ceo)->getJson(route('mida-meetings.state', $failed->uuid))
            ->assertJsonPath('meeting.failure_reason', MeetingFailure::ADMISSION);

        $ended = $this->meeting();
        MidaMeetingEvent::create(['meeting_id' => $ended->id, 'at' => now(), 'kind' => 'error', 'text' => 'erro passageiro']);
        $this->actingAs($this->ceo)->get(route('mida-meetings.show', $ended->uuid))
            ->assertInertia(fn (Assert $page) => $page->where('meeting.failure_reason', null));
    }

    public function test_known_causes_map_to_fixed_sentences_and_anything_else_to_the_generic_one(): void
    {
        $cases = [
            // Textos reais (WorkerClient, CreateMidaMeetingBot, MeetingInformation, worker).
            'A Mida não foi enviada: O worker das reuniões recusou o pedido (HTTP 423): Admission not verified.' => MeetingFailure::ADMISSION,
            'A Mida não foi enviada: O worker das reuniões recusou o pedido (HTTP 423): Captação e processamento bloqueados: autorização e mecanismo pré-captação por aprovar..' => MeetingFailure::ADMISSION,
            'platform authority denied: meeting_not_active' => MeetingFailure::ADMISSION,
            // Configuração/assinatura/comunicação também caem aqui: por isso a frase é neutra.
            'platform authority unavailable: callback origin not allowed' => MeetingFailure::ADMISSION,
            'platform authority unavailable: unsigned HTTP 401' => MeetingFailure::ADMISSION,
            'Recording refused by the host' => MeetingFailure::RECORDING,
            'unexpected_provider_capture' => MeetingFailure::RECORDING,
            'recording_permission_denied' => MeetingFailure::RECORDING,
            'A Mida não foi enviada: O worker das reuniões não respondeu.' => MeetingFailure::UNREACHABLE,
            // Erros de configuração também caem em UNREACHABLE: por isso a frase não promete que passa sozinho.
            'A Mida não foi enviada: Worker não configurado (MIDA_MEET_WORKER_URL).' => MeetingFailure::UNREACHABLE,
            'A Mida não foi enviada: Origem pública dos callbacks inválida.' => MeetingFailure::UNREACHABLE,
            'Creation requires reconciliation' => MeetingFailure::UNREACHABLE,
            'A Mida não foi enviada: a Recall não criou o bot a tempo.' => MeetingFailure::UNREACHABLE,
            'Recall no longer has bot bot-123: marking the meeting failed' => MeetingFailure::UNREACHABLE,
            'A Mida não foi enviada: Informação prévia ou avisos dos convidados não verificados.' => MeetingFailure::COVERAGE,
            'Recall audio websocket disconnected; waiting for provider reconnection' => MeetingFailure::GENERIC,
            'ana.silva@exemplo.pt 912345678 erro desconhecido' => MeetingFailure::GENERIC,
        ];
        foreach ($cases as $text => $expected) {
            self::assertSame($expected, MeetingFailure::classify($text), $text);
        }
        // A frase não atribui a falha à admissão na reunião (pode ser configuração ou comunicação).
        self::assertSame('A Mida não conseguiu confirmar a autorização para entrar na reunião. Confirme que a reunião já começou; se voltar a acontecer, contacte o suporte.', MeetingFailure::ADMISSION);
        // Nem a gravação é atribuída a uma recusa dos participantes, nem a ligação a uma falha só temporária.
        self::assertSame('A Mida não conseguiu confirmar a autorização para gravar a reunião. Verifique as condições da reunião; se o problema continuar, contacte o suporte.', MeetingFailure::RECORDING);
        self::assertSame('A Mida não conseguiu estabelecer ligação ao serviço da reunião. Se o problema persistir, contacte o suporte.', MeetingFailure::UNREACHABLE);

        // Falhou antes do worker (store: avisos por verificar), sem evento de erro.
        $noEvent = $this->meeting(['status' => MidaMeeting::STATUS_FAILED]);
        self::assertSame(MeetingFailure::COVERAGE, MeetingFailure::reason($noEvent));
    }

    public function test_a_purged_meeting_says_when_its_transcript_was_deleted(): void
    {
        config(['services.mida_meet.retention.transcript_days' => 90]);
        $purged = $this->meeting(['data_purged_at' => now()->subDay(), 'ended_at' => now()->subDays(91), 'minutes' => '# Ata']);
        $this->actingAs($this->ceo)->get(route('mida-meetings.show', $purged->uuid))
            ->assertInertia(fn (Assert $page) => $page->where('meeting.transcript_purged_at', $purged->data_purged_at->toIso8601String())
                ->where('meeting.transcript_days', 90));

        $kept = $this->meeting();
        $this->actingAs($this->ceo)->get(route('mida-meetings.show', $kept->uuid))
            ->assertInertia(fn (Assert $page) => $page->where('meeting.transcript_purged_at', null));
    }

    public function test_the_generic_minutes_title_becomes_the_meeting_title(): void
    {
        $generic = "# Ata — Reunião — ata para revisão\n\nReunião: X\n\n## Resumo\nTexto.";
        self::assertSame("# Ata — Reunião de equipa\n\nReunião: X\n\n## Resumo\nTexto.", MeetingPdf::withMeetingTitle($generic, 'Reunião de equipa'));
        self::assertSame($generic, MeetingPdf::withMeetingTitle($generic, '  '));
        self::assertSame("# Ata — Direção\n\nTexto", MeetingPdf::withMeetingTitle("# Ata — Direção\n\nTexto", 'Equipa'));
        self::assertStringStartsWith('# Ata — Linha 1 ## Injetado', MeetingPdf::withMeetingTitle($generic, "Linha 1\n## Injetado"));

        $meeting = $this->meeting(['minutes' => $generic]);
        $this->actingAs($this->ceo)->get(route('mida-meetings.artifact', [$meeting->uuid, 'minutes', 'pdf' => 1]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }
}
