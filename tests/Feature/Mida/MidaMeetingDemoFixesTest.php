<?php

namespace Tests\Feature\Mida;

use App\Models\MidaMeeting;
use App\Models\MidaMeetingEvent;
use App\Models\User;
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

    public function test_a_failed_meeting_carries_its_latest_error_and_an_ended_one_none(): void
    {
        $failed = $this->meeting(['status' => MidaMeeting::STATUS_FAILED]);
        MidaMeetingEvent::create(['meeting_id' => $failed->id, 'at' => now(), 'kind' => 'error', 'text' => 'Primeiro erro']);
        MidaMeetingEvent::create(['meeting_id' => $failed->id, 'at' => now(), 'kind' => 'error', 'text' => 'A Mida não foi enviada: o worker recusou o pedido.']);
        MidaMeetingEvent::create(['meeting_id' => $failed->id, 'at' => now(), 'kind' => 'transcript', 'text' => 'não é um erro']);

        $this->actingAs($this->ceo)->get(route('mida-meetings.show', $failed->uuid))
            ->assertInertia(fn (Assert $page) => $page->where('meeting.failure_reason', 'A Mida não foi enviada: o worker recusou o pedido.'));
        $this->actingAs($this->ceo)->getJson(route('mida-meetings.state', $failed->uuid))
            ->assertJsonPath('meeting.failure_reason', 'A Mida não foi enviada: o worker recusou o pedido.');

        $ended = $this->meeting();
        MidaMeetingEvent::create(['meeting_id' => $ended->id, 'at' => now(), 'kind' => 'error', 'text' => 'erro passageiro']);
        $this->actingAs($this->ceo)->get(route('mida-meetings.show', $ended->uuid))
            ->assertInertia(fn (Assert $page) => $page->where('meeting.failure_reason', null));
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
