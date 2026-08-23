<?php

namespace App\Http\Controllers;

use App\Models\MarketingConsent;
use Illuminate\Support\Facades\Log;

/**
 * Public, token-based endpoints that let a person act on the marketing consent
 * that was recorded for their address:
 *   - confirm the double opt-in (turns a pending consent into an active one)
 *   - unsubscribe (withdraws it, and every other consent for the same address)
 *
 * These are the two halves the #195 review found missing: without confirm there
 * is no way to ever activate a consent, and without unsubscribe the checkbox's
 * promise ("pode retirar o consentimento a qualquer momento") is unkept.
 */
class MarketingConsentController extends Controller
{
    /**
     * Double opt-in confirmation. One-click from the email we send.
     */
    public function confirm(string $token)
    {
        $consent = MarketingConsent::where('token', $token)->first();

        if (!$consent) {
            return response()
                ->view('marketing.consent-invalid', [], 404);
        }

        if ($consent->withdrawn_at !== null) {
            // The address unsubscribed before confirming. Do not silently
            // reactivate — tell them, and offer nothing that re-opts-in.
            return response()->view('marketing.consent-invalid', [
                'reason' => 'withdrawn',
            ], 410);
        }

        $consent->confirm();

        return response()->view('marketing.consent-confirmed', [
            'email' => $consent->email,
            'unsubscribe_url' => $consent->unsubscribeUrl(),
        ]);
    }

    /**
     * Unsubscribe / withdraw. The link that rides in every marketing send.
     * One click withdraws every consent for the address, across all sources.
     */
    public function unsubscribe(string $token)
    {
        $consent = MarketingConsent::where('token', $token)->first();

        if (!$consent) {
            return response()
                ->view('marketing.consent-invalid', [], 404);
        }

        try {
            MarketingConsent::withdrawAll($consent->email);
        } catch (\Throwable $e) {
            Log::error('Failed to withdraw marketing consent: ' . $e->getMessage(), [
                'token' => $token,
            ]);
        }

        return response()->view('marketing.consent-unsubscribed', [
            'email' => $consent->email,
        ]);
    }
}
