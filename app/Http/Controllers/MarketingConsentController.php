<?php

namespace App\Http\Controllers;

use App\Models\MarketingConsent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Public, token-based endpoints that let a person act on the marketing consent
 * that was recorded for their address:
 *   - confirm the double opt-in (turns a pending consent into an active one)
 *   - unsubscribe (withdraws it, and every other consent for the same address)
 *
 * These are the two halves the #195 review found missing.
 *
 * Both actions are split GET (a landing page, no side effect) + POST (the side
 * effect, behind the page's CSRF-protected button). The GET is deliberately
 * inert: email link scanners (Defender Safe Links, Proofpoint, desktop AV) fetch
 * every href, and a side-effecting GET would let a scanner spend a one-time
 * confirm token or fire an unsubscribe before the human ever reads the mail.
 * Confirm and unsubscribe use SEPARATE tokens, so following one link can never
 * act on the other.
 */
class MarketingConsentController extends Controller
{
    // -- Double opt-in confirmation --------------------------------------

    /** Landing page. No side effect — just shows the confirm button. */
    public function showConfirm(string $token)
    {
        $consent = MarketingConsent::where('token', $token)->first();

        if (!$consent) {
            return response()->view('marketing.consent-invalid', [], 404);
        }

        if ($consent->withdrawn_at !== null) {
            return response()->view('marketing.consent-invalid', ['reason' => 'withdrawn'], 410);
        }

        // Already confirmed is answered BEFORE expiry. confirmTokenExpired()
        // anchors on the opt-in date, not on whether it was ever confirmed, so
        // an active subscriber returning to the link in their old email a month
        // later would otherwise be told the link expired and that they should
        // subscribe again — telling a live subscriber they are not subscribed.
        if ($consent->confirmed_at !== null) {
            return response()->view('marketing.consent-confirmed', [
                'email' => $consent->email,
                'unsubscribe_url' => $consent->unsubscribeUrl(),
            ]);
        }

        if ($consent->confirmTokenExpired()) {
            return response()->view('marketing.consent-invalid', ['reason' => 'expired'], 410);
        }

        return response()->view('marketing.consent-confirm', [
            'email' => $consent->email,
            'token' => $consent->token,
        ]);
    }

    /** The actual confirmation, from the page's POST button. */
    public function confirm(Request $request, string $token)
    {
        $consent = MarketingConsent::where('token', $token)->first();

        if (!$consent) {
            return response()->view('marketing.consent-invalid', [], 404);
        }

        if ($consent->withdrawn_at !== null) {
            return response()->view('marketing.consent-invalid', ['reason' => 'withdrawn'], 410);
        }

        // Same order as showConfirm(): an already-confirmed link clicked again
        // is a confirmed consent, never an expired one.
        if ($consent->confirmed_at === null && $consent->confirmTokenExpired()) {
            return response()->view('marketing.consent-invalid', ['reason' => 'expired'], 410);
        }

        $consent->confirm($request);

        return response()->view('marketing.consent-confirmed', [
            'email' => $consent->email,
            'unsubscribe_url' => $consent->unsubscribeUrl(),
        ]);
    }

    // -- Unsubscribe / withdrawal ----------------------------------------

    /** Landing page. No side effect — just shows the unsubscribe button. */
    public function showUnsubscribe(string $token)
    {
        $consent = MarketingConsent::where('unsubscribe_token', $token)->first();

        if (!$consent) {
            return response()->view('marketing.consent-invalid', [], 404);
        }

        // Already withdrawn: tell them it's done rather than showing a button
        // that would no-op.
        if (!MarketingConsent::hasActiveConsent($consent->email) && $consent->withdrawn_at !== null) {
            return response()->view('marketing.consent-unsubscribed', ['email' => $consent->email]);
        }

        return response()->view('marketing.consent-unsubscribe', [
            'email' => $consent->email,
            'token' => $consent->unsubscribe_token,
        ]);
    }

    /**
     * Perform the withdrawal, from the page's POST button. Fails CLOSED: only
     * shows the "done" page when the address genuinely has no active consent
     * afterwards. A person told their GDPR withdrawal succeeded when the write
     * failed is worse than an honest error with a way to reach a human.
     */
    public function unsubscribe(Request $request, string $token)
    {
        $consent = MarketingConsent::where('unsubscribe_token', $token)->first();

        if (!$consent) {
            return response()->view('marketing.consent-invalid', [], 404);
        }

        try {
            MarketingConsent::withdrawAll($consent->email);
        } catch (\Throwable $e) {
            // Never log the raw token.
            Log::error('Failed to withdraw marketing consent: ' . $e->getMessage(), [
                'consent_id' => $consent->id,
            ]);
        }

        if (MarketingConsent::hasActiveConsent($consent->email)) {
            // The withdrawal did not take. Do not claim success.
            return response()->view('marketing.consent-error', [], 500);
        }

        return response()->view('marketing.consent-unsubscribed', ['email' => $consent->email]);
    }
}
