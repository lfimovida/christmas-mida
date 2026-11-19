<?php

namespace App\Http\Controllers;

use App\Models\ClientContactConsent;
use App\Models\Policyholder;
use App\Services\Insurance\ContactPreferences;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * LF-1773 — /publico/contacto/{token}: the insurance client confirms or
 * changes whether we may contact them by email and by WhatsApp.
 *
 * The page starts from the answer in force (what the consultant declared, or
 * the client's last choice; email «Sim» until the client answers). Every
 * confirmation is a new history row with the IP and the exact questions
 * shown; the same link can be used again. Saving goes through
 * ContactPreferences (at least one channel; both «Não» confirmed cancels the
 * proposal while it has no policy).
 */
class ContactPreferencesController extends Controller
{
    public function show(string $token): Response
    {
        $holder = $this->find($token);
        $insuranceName = $holder->insuranceProposal?->insuranceType?->name;

        return Inertia::render('Public/ContactPreferences', [
            'token' => $token,
            'firstName' => $holder->greetingName(),
            'insuranceName' => $insuranceName,
            // Masked: the page is reached by link alone, so a forwarded or
            // leaked link must not reveal the full address and number.
            ...ContactPreferences::maskedContact($holder),
            'questions' => ClientContactConsent::CLIENT_QUESTIONS,
            // The answer in force; email counts as «Sim» until the client answers.
            'answers' => ClientContactConsent::startingAnswersFor($holder),
            // Who gave the answers shown: the client's own earlier choice reads
            // differently from what the consultant or the team recorded.
            'answeredByClient' => ClientContactConsent::latestRowsFor($holder)[ClientContactConsent::CHANNEL_WHATSAPP]?->source === ClientContactConsent::SOURCE_CLIENT_PAGE,
            // Set right after a confirmation, so the page shows the done state.
            'savedAt' => session('contact_preferences_saved_at'),
            // LF-1773 (19/11): the client gave up both channels and the
            // proposal was cancelled now.
            'proposalCancelled' => (bool) session('contact_preferences_cancelled', false),
            // Whether both «Não» would cancel the proposal, and whether it already is cancelled.
            'proposalState' => ContactPreferences::proposalState($holder),
        ]);
    }

    public function update(Request $request, string $token): RedirectResponse
    {
        $holder = $this->find($token);

        $result = ContactPreferences::saveByClient(
            $holder,
            $request,
            ClientContactConsent::CLIENT_QUESTIONS,
            ContactPreferences::NONE_INFORMAL,
            'Responde às duas perguntas para confirmar.',
        );

        return redirect()
            ->route('public.contact-preferences.show', ['token' => $token])
            ->with('contact_preferences_saved_at', now()->timezone('Europe/Lisbon')->format('d/m/Y H:i'))
            ->with('contact_preferences_cancelled', $result['cancelled']);
    }

    private function find(string $token): Policyholder
    {
        // Off with INSURANCE_CONTACT_CONSENT_ENABLED: the page does not exist.
        abort_unless(ClientContactConsent::insuranceEnabled(), 404);
        abort_unless(strlen($token) === 64, 404);

        return Policyholder::where('contact_preferences_token', $token)
            ->with('insuranceProposal.insuranceType')
            ->firstOrFail();
    }
}
