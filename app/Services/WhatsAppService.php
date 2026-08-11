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

    /** Does the admin toggle route this notification type through WhatsApp? */
    public static function channelAllows(string $typeKey): bool
    {
        $setting = EmailNotificationType::where('key', $typeKey)->first()?->setting;
        $channel = $setting->channel ?? 'email';

        return in_array($channel, ['whatsapp', 'both'], true);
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
