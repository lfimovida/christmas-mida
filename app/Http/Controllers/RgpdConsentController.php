<?php

namespace App\Http\Controllers;

use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Services\EmailNotificationService;
use App\Services\FundingDocumentRequestService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

class RgpdConsentController extends Controller
{
    public function show(string $token): Response
    {
        $consent = ProposalRgpdConsent::with('accountHolder')->where('token', $token)->firstOrFail();

        $state = match (true) {
            $consent->isSigned() => 'accepted',
            $consent->isRejected() => 'expired',
            default => 'pending',
        };

        $holder = $consent->accountHolder;

        return Inertia::render('Public/RgpdConsent', [
            'state' => $state,
            'token' => $consent->token,
            'clientName' => $consent->client_name,
            // Editable identity fields the holder confirms before consenting.
            // Pre-filled with the consultant's input (holder record); the
            // consent snapshot wins once the holder has saved corrections.
            'clientData' => [
                'name'  => $consent->client_name ?? $holder?->name ?? '',
                'email' => $consent->client_email ?? $holder?->email ?? '',
                'nif'   => $consent->client_nif ?? $holder?->nif ?? '',
                'phone' => $consent->client_phone ?? $holder?->phone_number ?? '',
            ],
            'signedAt' => $consent->signed_at?->toIso8601String(),
            'rejectedAt' => $consent->rejected_at?->toIso8601String(),
            // True when the client actively pressed "Recusar" (ip captured).
            // False when the cron timeout set rejected_at automatically.
            'rejectedExplicit' => $consent->rejected_ip !== null,
        ]);
    }

    public function accept(Request $request, string $token)
    {
        $consent = ProposalRgpdConsent::with('accountHolder')->where('token', $token)->firstOrFail();

        if ($consent->isPending()) {
            $validated = $request->validate([
                'name'  => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255'],
                'nif'   => ['required', 'digits:9'],
                'phone' => ['required', 'string', 'max:30'],
            ], [
                'name.required'  => 'Indica o teu nome.',
                'email.required' => 'Indica o teu email.',
                'email.email'    => 'Indica um email válido.',
                'nif.required'   => 'Indica o teu NIF.',
                'nif.digits'     => 'O NIF deve ter 9 dígitos.',
                'phone.required' => 'Indica o teu contacto telefónico.',
            ]);

            $consent->update([
                'client_name'       => $validated['name'],
                'client_email'      => $validated['email'],
                'client_nif'        => $validated['nif'],
                'client_phone'      => $validated['phone'],
                'signed_at'         => now(),
                'signed_ip'         => $request->ip(),
                'signed_user_agent' => substr((string) $request->userAgent(), 0, 255),
            ]);

            // Propagate the holder-confirmed data back to the account holder so
            // the rest of the funding process (emails, document requests, staff
            // views) uses the corrected/completed values rather than what the
            // consultant originally typed.
            if ($holder = $consent->accountHolder) {
                $holder->name         = $validated['name'];
                $holder->email        = $validated['email'];
                $holder->phone_number = $validated['phone'];
                $holder->nif          = $validated['nif'];
                $holder->save();
            }

            // Send the individual confirmation email to the holder that just signed,
            // serving both as UX feedback and as RGPD evidence (Art. 7.1).
            try {
                $proposal = $consent->proposal;
                $proposal?->loadProposalDetails();
                $details = $proposal?->proposalDetails;
                $pendingCount = $proposal
                    ? $proposal->proposalRgpdConsents()
                        ->whereNull('signed_at')->whereNull('rejected_at')->whereNull('superseded_at')
                        ->count()
                    : 0;

                EmailNotificationService::send(
                    'rgpd_consent_confirmed',
                    [
                        'client_name'           => $consent->client_name,
                        'client_email'          => $consent->client_email,
                        'client_nif'            => $consent->client_nif,
                        'client_phone'          => $consent->client_phone,
                        'signed_at_formatted'   => optional($consent->fresh()->signed_at)->format('d-m-Y H:i:s'),
                        'proposal_id'           => $consent->proposal_id,
                        'proposal_number'       => $proposal?->number,
                        'financing_type'        => $details?->financing_type,
                        // Lets the template tailor the "next step" copy: if other
                        // holders still need to sign, we say so; if it was the
                        // last signature, we hint the docs request is coming.
                        'remaining_signatures'  => $pendingCount,
                    ],
                    $proposal,
                    $consent->client_email
                );
            } catch (\Throwable $e) {
                Log::warning('Failed to send rgpd_consent_confirmed', [
                    'consent_id' => $consent->id,
                    'error'      => $e->getMessage(),
                ]);
            }

            // Only advance the funnel when EVERY active (non-superseded) consent
            // for the proposal is signed. With multiple holders, the slowest one
            // gates the transition.
            $proposal = $consent->proposal;
            if ($proposal && in_array($proposal->stage, ['Novo', 'RGPD enviado'], true)) {
                $pendingCount = $proposal->proposalRgpdConsents()
                    ->whereNull('signed_at')
                    ->whereNull('rejected_at')
                    ->whereNull('superseded_at')
                    ->count();

                if ($pendingCount === 0) {
                    // All holders signed. We deliberately skip an intermediate
                    // "RGPD Submetido" stage write — it would be overwritten in
                    // the next call. The acceptance milestone is captured by the
                    // signed_at timestamps on the consent rows plus the
                    // ProposalStatusHistory entry added inside dispatch().
                    try {
                        FundingDocumentRequestService::dispatch($proposal);
                    } catch (\Throwable $e) {
                        Log::warning('Failed to dispatch docs request after RGPD complete', [
                            'proposal_id' => $proposal->id,
                            'error'       => $e->getMessage(),
                        ]);
                    }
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
