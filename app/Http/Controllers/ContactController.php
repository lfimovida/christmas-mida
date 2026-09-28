<?php

namespace App\Http\Controllers;

use App\Models\MarketingConsent;
use App\Services\EmailNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ContactController extends Controller
{
    public function store(Request $request)
    {
        $request->merge(['email' => $request->email ? Str::lower($request->email) : '']);
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:255',
            'email' => 'required|string|email|max:255',
            'message' => 'required|string|max:5000',
            // Optional by design: marketing consent must never be a condition
            // of using the contact form.
            'marketing_consent' => 'sometimes|boolean',
        ]);

        // Kept out of $validated so it does not leak into the notification
        // template's payload.
        unset($validated['marketing_consent']);
        $marketingConsent = $request->boolean('marketing_consent');

        $contactEmail = config('mail.contact.contact');
        $mailDriver = config('mail.default');

        if (!$contactEmail) {
            return back()->withErrors([
                'email' => 'O email de contacto não está configurado. Por favor, contacte o administrador.'
            ])->withInput();
        }

        // Check if mail is configured to actually send (not just log)
        if ($mailDriver === 'log') {
            Log::warning('Mail driver is set to "log" - emails will not be sent, only logged');
            return back()->withErrors([
                'email' => 'O sistema de email não está configurado. As mensagens estão a ser registadas nos logs mas não estão a ser enviadas. Por favor, configure SMTP no ficheiro .env.'
            ])->withInput();
        }

        try {
            // Use the new notification service
            EmailNotificationService::send('contact_form_submitted', $validated);

            // CRM capture: a website contact is a lead too (de-duped by
            // phone/email). Best-effort — never block the contact form on it.
            \App\Services\LeadCaptureService::capture([
                // LF-100249 — a public-website capture is a Lead Centre lead.
                'source' => 'centro_lf',
                'interest' => 'seguro',
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'],
                'notes' => $validated['message'] ?? null,
            ]);

            // The contact form persists nothing else, so the consent row is the
            // only record that the question was asked and how it was answered.
            MarketingConsent::record(
                MarketingConsent::SOURCE_CONTACT,
                $validated['email'],
                $marketingConsent,
                null,
                $validated['name'],
            );

            return redirect()->route('about')->with('success', 'A sua mensagem foi enviada com sucesso! Entraremos em contacto em breve.');
        } catch (\Exception $e) {
            Log::error('Error sending contact email: ' . $e->getMessage());
            return back()->withErrors([
                'email' => 'Ocorreu um erro ao enviar a mensagem. Por favor, tente novamente mais tarde.'
            ])->withInput();
        }
    }
}

