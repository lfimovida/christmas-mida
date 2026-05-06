<?php

namespace App\Http\Controllers;

use App\Models\ProposalRgpdConsent;
use Illuminate\Http\Request;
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
        }

        return redirect()->route('public.rgpd.show', ['token' => $consent->token]);
    }
}
