<?php

namespace App\Services;

use App\Models\EmailNotificationType;
use App\Models\Proposal;
use App\Models\WhatsAppMessage;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * WhatsApp outbound transactional channel — Meta Cloud API (LF-152 Phase 1).
 *
 * INERT by default. A message is only ever sent when ALL of these hold:
 *   1. the feature flag is on   (config services.whatsapp.enabled)
 *   2. the admin routed the type through WhatsApp (channel = whatsapp|both)
 *   3. the client has opted in AND has a normalisable phone   (RGPD gate)
 *   4. the Meta credentials are configured
 *
 * Best effort — like EmailNotificationService, it never throws; failures are
 * logged and recorded on the WhatsAppMessage row so a send problem never blocks
 * the main flow (which always has the email channel as the baseline).
 */
class WhatsAppService
{
    /** Feature flag — on only when explicitly enabled for the environment. */
    public static function enabled(): bool
    {
        return (bool) config('services.whatsapp.enabled', false);
    }

    /** Meta credentials present. */
    public static function configured(): bool
    {
        return ! empty(config('services.whatsapp.phone_number_id'))
            && ! empty(config('services.whatsapp.token'));
    }

    /**
     * RGPD opt-in gate — pure and unit-testable. Refuses unless the client has
     * explicitly opted in AND has a phone we can normalise to E.164.
     */
    public static function optInSatisfied(?bool $optIn, ?string $rawPhone): bool
    {
        return $optIn === true && PhoneNumber::toE164($rawPhone) !== null;
    }

    /**
     * Does the admin toggle route this notification type through WhatsApp?
     *
     * Two conditions, not one. `channel` says WHERE the notification goes, but
     * `is_enabled` says WHETHER it goes at all — it is the master switch on
     * /admin/definicoes-email and EmailNotificationService already refuses to
     * send an email for a disabled type. A disabled type whose stored channel
     * is still 'whatsapp'/'both' (reachable: enable → pick a channel → disable,
     * since the channel selector is only rendered while enabled) must not keep
     * messaging clients through the back door.
     */
    public static function channelAllows(string $typeKey): bool
    {
        $setting = EmailNotificationType::where('key', $typeKey)->first()?->setting;

        if (! $setting || ! $setting->is_enabled) {
            return false;
        }

        return in_array($setting->channel ?? 'email', ['whatsapp', 'both'], true);
    }

    /** Meta-approved template name mapped to a notification type key. */
    public static function templateName(string $typeKey): ?string
    {
        return config("services.whatsapp.templates.{$typeKey}");
    }

    /**
     * Send a Meta-approved template message for a notification type to a client.
     * Applies all four gates above and logs a WhatsAppMessage row. Returns the
     * row on an attempt (sent/failed), or null when a gate stopped the send.
     *
     * @param  array<int|string, mixed>  $templateParams  Positional body variables ({{1}}, {{2}}…).
     */
    public static function sendTemplateForType(
        string $typeKey,
        ?bool $optIn,
        ?string $rawPhone,
        array $templateParams = [],
        ?string $bodySnapshot = null,
        ?Proposal $proposal = null,
        ?int $accountHolderId = null,
        ?int $userId = null
    ): ?WhatsAppMessage {
        try {
            if (! self::enabled()) {
                return null;
            }

            if (! self::channelAllows($typeKey)) {
                return null;
            }

            if (! self::optInSatisfied($optIn, $rawPhone)) {
                Log::debug("WhatsApp '{$typeKey}' not sent — opt-in/phone gate not satisfied");

                return null;
            }

            if (! self::configured()) {
                Log::warning("WhatsApp enabled but credentials missing — '{$typeKey}' not sent");

                return null;
            }

            $templateName = self::templateName($typeKey);
            if (! $templateName) {
                Log::warning("No WhatsApp template mapped for type '{$typeKey}'");

                return null;
            }

            // Meta rejects a template whose body parameters are not all filled:
            // an empty string is not "the variable is optional", it is a missing
            // required parameter, and the whole send comes back 400 (132000)
            // with a message that says nothing about WHICH slot was empty. It is
            // reachable in ordinary data — a proposal with no creator_id (there
            // are real ones) sends the consultant name as "" — and the failure
            // then lands on the ledger as an opaque Meta error the gestor cannot
            // act on. Refuse here instead, where we still know what was missing.
            $emptySlot = self::firstEmptyParam($templateParams);
            if ($emptySlot !== null) {
                Log::warning("WhatsApp '{$typeKey}' not sent — template variable {{{$emptySlot}}} is empty", [
                    'proposal_id' => $proposal?->id,
                    'template'    => $templateName,
                ]);

                return null;
            }

            $phone = PhoneNumber::toE164($rawPhone);

            // Record the attempt up-front so a mid-send failure still leaves a trail.
            $message = WhatsAppMessage::create([
                'direction'         => 'outbound',
                'phone'             => $phone,
                'type_key'          => $typeKey,
                'template_name'     => $templateName,
                'body'              => $bodySnapshot,
                'status'            => 'queued',
                'proposal_id'       => $proposal?->id,
                'account_holder_id' => $accountHolderId,
                'user_id'           => $userId,
            ]);

            $version = config('services.whatsapp.api_version', 'v21.0');
            $phoneNumberId = config('services.whatsapp.phone_number_id');

            $response = Http::withToken(config('services.whatsapp.token'))
                ->timeout(15)
                ->post(
                    "https://graph.facebook.com/{$version}/{$phoneNumberId}/messages",
                    self::buildTemplatePayload($phone, $templateName, $templateParams)
                );

            if ($response->successful()) {
                $message->update([
                    'wa_message_id' => data_get($response->json(), 'messages.0.id'),
                    'status'        => 'sent',
                ]);
            } else {
                $message->update([
                    'status' => 'failed',
                    'error'  => substr($response->body(), 0, 2000),
                ]);
                Log::warning("WhatsApp send failed for '{$typeKey}'", [
                    'status' => $response->status(),
                    'body'   => $response->body(),
                ]);
            }

            return $message;
        } catch (\Throwable $e) {
            Log::warning("Error sending WhatsApp '{$typeKey}': " . $e->getMessage());

            return null;
        }
    }

    /**
     * The 1-based position of the first body variable that would reach Meta
     * empty, or null when every slot is filled.
     *
     * Positional, because that is how Meta reads them and how the log line has
     * to name them: the parameters are sent in order and the template refers to
     * them as {{1}}, {{2}}, {{3}}.
     *
     * @param  array<int|string, mixed>  $params
     */
    protected static function firstEmptyParam(array $params): ?int
    {
        foreach (array_values($params) as $i => $value) {
            if (trim((string) $value) === '') {
                return $i + 1;
            }
        }

        return null;
    }

    /**
     * Build the Cloud API template payload. Body variables map positionally from
     * $params into a single body component.
     *
     * @param  array<int|string, mixed>  $params
     * @return array<string, mixed>
     */
    protected static function buildTemplatePayload(string $phone, string $templateName, array $params): array
    {
        $payload = [
            'messaging_product' => 'whatsapp',
            // Documented as a required body parameter by Meta's /messages
            // reference (allowed values: individual | group). It defaults to
            // "individual" when omitted, but we state it rather than rely on a
            // default we cannot see change.
            'recipient_type'    => 'individual',
            // E.164 WITH the leading "+". Meta's phone-number-formats page is
            // explicit that the plus sign is supported and recommended, and
            // that omitting it may make Meta prepend OUR business country code
            // to the recipient — i.e. misdeliver the message.
            'to'                => $phone,
            'type'              => 'template',
            'template'          => [
                'name'     => $templateName,
                'language' => ['code' => config('services.whatsapp.language', 'pt_PT')],
            ],
        ];

        if (! empty($params)) {
            $payload['template']['components'] = [[
                'type'       => 'body',
                'parameters' => array_map(
                    fn ($v) => ['type' => 'text', 'text' => (string) $v],
                    array_values($params)
                ),
            ]];
        }

        return $payload;
    }
}
