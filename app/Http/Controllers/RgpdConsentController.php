<?php

namespace App\Http\Controllers;

use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Services\EmailNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

class RgpdConsentController extends Controller
{
    public function show(string $token): Response
    {
        $consent = ProposalRgpdConsent::where('token', $token)->firstOrFail();

        $state = match (true) {
            $consent->isSigned() => 'accepted',
            $consent->isRejected() => 'expired',
            default => 'pending',
        };

        return Inertia::render('Public/RgpdConsent', [
            'state' => $state,
            'token' => $consent->token,
            'clientName' => $consent->client_name,
            'signedAt' => $consent->signed_at?->toIso8601String(),
            'rejectedAt' => $consent->rejected_at?->toIso8601String(),
            // True when the client actively pressed "Recusar" (ip captured).
            // False when the cron timeout set rejected_at automatically.
            'rejectedExplicit' => $consent->rejected_ip !== null,
        ]);
    }

    public function accept(Request $request, string $token)
    {
        $consent = ProposalRgpdConsent::where('token', $token)->firstOrFail();

        if ($consent->isPending()) {
            $consent->update([
                'signed_at'         => now(),
                'signed_ip'         => $request->ip(),
                'signed_user_agent' => substr((string) $request->userAgent(), 0, 255),
            ]);

            // Promote the funnel stage so the consultant/gestora see the consent
            // status reflected. Only promote from pre-consent stages — never
            // downgrade if the process is already further along (e.g. a legacy
            // proposal whose consent was added later).
            $proposal = $consent->proposal;
            if ($proposal && in_array($proposal->stage, ['Novo', 'RGPD enviado'], true)) {
                $oldStage = $proposal->stage;
                $proposal->stage = 'RGPD Submetido';
                $proposal->save();

                // Notify creator + CreditManager that the client just signed.
                // Reuses the existing funding_stage_changed pipeline (same as
                // when the gestora moves stages manually) so the recipients
                // and admin toggles stay in one place. Best-effort — must
                // never block the public consent page.
                try {
                    EmailNotificationService::send('funding_stage_changed', [
                        'old_stage'       => $oldStage,
                        'new_stage'       => 'RGPD Submetido',
                        'proposal_id'     => $proposal->id,
                        'proposal_number' => $proposal->number,
                        'client_name'     => $consent->client_name,
                    ], $proposal);
                } catch (\Throwable $e) {
                    Log::warning('Failed to dispatch funding_stage_changed on RGPD sign', [
                        'proposal_id' => $proposal->id,
                        'error'       => $e->getMessage(),
                    ]);
                }
            }
        }

        return redirect()->route('public.rgpd.show', ['token' => $consent->token]);
    }

    public function reject(Request $request, string $token)
    {
        $consent = ProposalRgpdConsent::where('token', $token)->firstOrFail();

        if ($consent->isPending()) {
            $rejectedStatusId = ProposalStatus::where('slug', 'funding-rgpd-rejected')->value('id');

            DB::transaction(function () use ($consent, $request, $rejectedStatusId) {
                $consent->update([
                    'rejected_at'         => now(),
                    'rejected_ip'         => $request->ip(),
                    'rejected_user_agent' => substr((string) $request->userAgent(), 0, 255),
                ]);

                $proposal = $consent->proposal;
                if ($proposal && $rejectedStatusId) {
                    $proposal->proposal_status_id = $rejectedStatusId;
                    $proposal->stage = 'Recusado RGPD';
                    $proposal->save();

                    ProposalStatusHistory::create([
                        'proposal_id'        => $proposal->id,
                        'proposal_status_id' => $rejectedStatusId,
                        'user_id'            => $consent->consultant_id,
                        'description'        => 'Cliente recusou explicitamente o RGPD na página pública',
                    ]);
                }
            });

            // Notify client (confirmation of rejection)
            try {
                EmailNotificationService::send(
                    'rgpd_consent_rejected',
                    [
                        'client_name' => $consent->client_name,
                        'proposal_id' => $consent->proposal_id,
                        'reason'      => 'client_explicit',
                    ],
                    $consent->proposal,
                    $consent->client_email
                );
            } catch (\Throwable $e) {
                Log::warning('Failed to send rgpd_consent_rejected after client reject', [
                    'consent_id' => $consent->id,
                    'error'      => $e->getMessage(),
                ]);
            }

            // Notify staff (creator + CreditManager) — same channel as the
            // cron-driven expiry, but tagged with reason='client_explicit'
            // so future templates/UIs can distinguish.
            try {
                EmailNotificationService::send(
                    'rgpd_consent_expired',
                    [
                        'client_name'  => $consent->client_name,
                        'client_email' => $consent->client_email,
                        'proposal_id'  => $consent->proposal_id,
                        'sent_at'      => optional($consent->sent_at)->format('Y-m-d H:i'),
                        'rejected_at'  => optional($consent->fresh()->rejected_at)->format('Y-m-d H:i'),
                        'reason'       => 'client_explicit',
                    ],
                    $consent->proposal
                );
            } catch (\Throwable $e) {
                Log::warning('Failed to send rgpd_consent_expired after client reject', [
                    'consent_id' => $consent->id,
                    'error'      => $e->getMessage(),
                ]);
            }
        }

        return redirect()->route('public.rgpd.show', ['token' => $consent->token]);
    }
}
