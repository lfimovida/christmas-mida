<?php

namespace App\Http\Controllers;

use App\Models\TeamRecordingConsent;
use App\Support\Features;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * LF-1772 (fatia 2) — /publico/gravacao/{token}: o cliente autoriza que a Mida
 * grave as reuniões do seu registo e faça a ata, ou recusa / retira essa
 * autorização (RGPD art. 7.º, 3: retirar tão fácil como dar).
 *
 * Mostra só o necessário: nem o nome, nem o registo, nem as reuniões — quem
 * tem o token só decide sobre a gravação. Flag desligada = 404.
 */
class TeamRecordingConsentController extends Controller
{
    public function show(string $token): Response
    {
        $consent = $this->find($token);

        return Inertia::render('Public/TeamRecordingConsent', [
            'token' => $consent->token,
            'state' => match (true) {
                // Said no without ever saying yes: a refusal, not a withdrawal (#1247 validation).
                $consent->withdrawn_at !== null && $consent->accepted_at === null => 'refused',
                $consent->withdrawn_at !== null => 'withdrawn',
                $consent->accepted_at !== null => 'given',
                default => 'pending',
            },
            // Only the kind of record, so the text says what the consent covers
            // (one record, not every meeting) without naming the record.
            'subjectLabel' => match ($consent->subject_type) {
                \App\Services\TeamWhatsApp\TeamWhatsApp::SUBJECT_POLICY => 'esta apólice',
                // LF-100389 phase 2: an insurance proposal (and its policy once issued).
                \App\Services\TeamWhatsApp\TeamWhatsApp::SUBJECT_PROPOSAL => 'este seguro',
                default => 'este processo',
            },
            'acceptedAt' => $consent->accepted_at?->toIso8601String(),
            'withdrawnAt' => $consent->withdrawn_at?->toIso8601String(),
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $request->validate(['confirmed' => 'accepted'], ['confirmed.accepted' => 'Confirme que autoriza a gravação.']);
        $consent = $this->find($token);

        // Dar depois de retirar volta a valer (uma nova decisão do cliente).
        if (! $consent->isGiven()) {
            $consent->forceFill([
                'accepted_at' => now(),
                'accepted_ip' => $request->ip(),
                'accepted_user_agent' => substr((string) $request->userAgent(), 0, 255),
                'accepted_text_version' => TeamRecordingConsent::TEXT_VERSION,
                'withdrawn_at' => null,
            ])->save();
        }

        return redirect()->route('public.team-recording-consent.show', ['token' => $token]);
    }

    /** Recusar (antes de dar) e retirar (depois) são o mesmo gesto. Idempotente. */
    public function withdraw(string $token): RedirectResponse
    {
        $consent = $this->find($token);
        if ($consent->withdrawn_at === null) {
            $consent->forceFill(['withdrawn_at' => now()])->save();
        }

        return redirect()->route('public.team-recording-consent.show', ['token' => $token]);
    }

    private function find(string $token): TeamRecordingConsent
    {
        abort_unless(Features::whatsappTeams() && strlen($token) === 64, 404);

        return TeamRecordingConsent::where('token', $token)->firstOrFail();
    }
}
