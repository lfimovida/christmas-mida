<?php

namespace App\Http\Controllers;

use App\Models\ClientContactConsent;
use App\Models\LeadDeletion;
use App\Models\Policyholder;
use App\Services\TeamWhatsApp\TeamWhatsApp;
use App\Support\PhoneNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * LF-1773 — /publico/contacto/{token}: the insurance client confirms or
 * changes whether we may contact them by email and by WhatsApp.
 *
 * The page starts from the answer in force (what the consultant declared, or
 * the client's last choice). Every confirmation is a new history row with the
 * IP and the exact questions shown; the same link can be used again.
 */
class ContactPreferencesController extends Controller
{
    public function show(string $token): Response
    {
        $holder = $this->find($token);
        $current = ClientContactConsent::currentFor($holder);
        $insuranceName = $holder->insuranceProposal?->insuranceType?->name;

        return Inertia::render('Public/ContactPreferences', [
            'token' => $token,
            'firstName' => $this->firstName($holder),
            'insuranceName' => $insuranceName,
            // Masked: the page is reached by link alone, so a forwarded or
            // leaked link must not reveal the full address and number.
            'email' => LeadDeletion::maskEmail($holder->email),
            'phone' => $this->maskedPhone($holder->phone_number),
            'questions' => ClientContactConsent::CLIENT_QUESTIONS,
            'answers' => $current,
            // Who gave the answers shown: the client's own earlier choice reads
            // differently from what the consultant or the team recorded.
            'answeredByClient' => ClientContactConsent::latestRowsFor($holder)[ClientContactConsent::CHANNEL_EMAIL]?->source === ClientContactConsent::SOURCE_CLIENT_PAGE,
            // Set right after a confirmation, so the page shows the done state.
            'savedAt' => session('contact_preferences_saved_at'),
        ]);
    }

    public function update(Request $request, string $token): RedirectResponse
    {
        $holder = $this->find($token);

        $validated = $request->validate([
            'email' => ['required', 'boolean'],
            'whatsapp' => ['required', 'boolean'],
        ], [
            'email.required' => 'Responde às duas perguntas para confirmar.',
            'whatsapp.required' => 'Responde às duas perguntas para confirmar.',
        ]);

        ClientContactConsent::record(
            $holder,
            [
                ClientContactConsent::CHANNEL_EMAIL => (bool) $validated['email'],
                ClientContactConsent::CHANNEL_WHATSAPP => (bool) $validated['whatsapp'],
            ],
            ClientContactConsent::SOURCE_CLIENT_PAGE,
            ClientContactConsent::CLIENT_QUESTIONS,
            null,
            $request->ip(),
            $request->userAgent(),
        );

        return redirect()
            ->route('public.contact-preferences.show', ['token' => $token])
            ->with('contact_preferences_saved_at', now()->timezone('Europe/Lisbon')->format('d/m/Y H:i'));
    }

    private function find(string $token): Policyholder
    {
        abort_unless(strlen($token) === 64, 404);

        return Policyholder::where('contact_preferences_token', $token)
            ->with('insuranceProposal.insuranceType')
            ->firstOrFail();
    }

    private function maskedPhone(?string $phone): ?string
    {
        if (trim((string) $phone) === '') {
            return null;
        }

        return TeamWhatsApp::masked(PhoneNumber::toE164($phone) ?? $phone);
    }

    private function firstName(Policyholder $holder): ?string
    {
        // A company holder is greeted by its name, not by a «first name».
        if ($holder->entity_type === 'company') {
            return trim((string) $holder->name) ?: null;
        }

        $first = strtok(trim((string) $holder->name), ' ');

        return $first !== false && $first !== '' ? $first : null;
    }
}
