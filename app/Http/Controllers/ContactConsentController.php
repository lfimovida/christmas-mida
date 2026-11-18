<?php

namespace App\Http\Controllers;

use App\Models\ClientContactConsent;
use App\Models\Policy;
use App\Models\Policyholder;
use App\Services\TeamWhatsApp\TeamWhatsApp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * LF-1773 — a team member changes the client's contact authorisation at the
 * client's request («Alterar» on the policy page). Always a new history row in
 * the user's name, never an edit of an old one.
 */
class ContactConsentController extends Controller
{
    public function updateForPolicy(Request $request, int $id): RedirectResponse
    {
        $user = Auth::user();
        $policy = Policy::findOrFail($id);

        // Same doors as writing to the client of this policy: who cannot see
        // the client gets a 404, who sees but may not write a 403.
        if (! TeamWhatsApp::policyVisibleTo($user, $policy)) {
            abort(404);
        }
        if (! TeamWhatsApp::policyWritableBy($user, $policy)) {
            abort(403, 'Sem permissão para alterar a autorização de contacto desta apólice.');
        }

        $holder = Policyholder::forPolicy($policy);
        abort_if($holder === null, 404);

        $validated = $this->validated($request);

        ClientContactConsent::record(
            $holder,
            [
                ClientContactConsent::CHANNEL_EMAIL => (bool) $validated['email'],
                ClientContactConsent::CHANNEL_WHATSAPP => (bool) $validated['whatsapp'],
            ],
            ClientContactConsent::SOURCE_CONSULTANT_CHANGED,
            ClientContactConsent::CONSULTANT_QUESTIONS,
            $user,
            $request->ip(),
            $request->userAgent(),
            $validated['note'] ?? null,
        );

        return back()->with('success', 'Autorização de contacto atualizada.');
    }

    /** @return array{email: bool, whatsapp: bool, note: ?string} */
    private function validated(Request $request): array
    {
        return $request->validate([
            'email' => ['required', 'boolean'],
            'whatsapp' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'email.required' => 'Responde às duas perguntas.',
            'whatsapp.required' => 'Responde às duas perguntas.',
        ], [
            'note' => 'nota',
        ]);
    }
}
