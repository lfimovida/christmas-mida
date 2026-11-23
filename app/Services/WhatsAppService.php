<?php

namespace App\Services;

use App\Models\EmailNotificationType;
use App\Models\GeneralSetting;
use App\Models\Proposal;
use App\Models\WhatsAppMessage;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * WhatsApp outbound transactional channel — Meta Cloud API (LF-152 Phase 1).
 *
 * INERT by default. A message is only ever sent when ALL of these hold:
 *   1. the channel is switched on (admin toggle on /admin/definicoes-email)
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
    /**
     * The on/off switch on /admin/definicoes-email (GeneralSetting
     * `whatsapp_enabled`).
     *
     * OFF when the row is missing, and off in a fresh environment. An
     * environment without Meta credentials cannot send anything anyway, so a
     * switch reading "ligado" there was describing a channel that does not
     * work — and the page said so next to eight selectors that also said
     * "Email + WhatsApp". The switch now means what it says: turning it on is
     * the single deliberate act that opens the channel, and it routes every
     * capable notification type through it (EmailSettingsController).
     */
    public static function enabled(): bool
    {
        return (bool) GeneralSetting::getValue('whatsapp_enabled', false);
    }

    /**
     * What goes in the "{{2}}" slot of the five templates that read
     * "o seu processo de {{2}}".
     *
     * The financing type alone does not identify a process. A client back for a
     * second credit of the same type receives two identical messages and cannot
     * tell them apart — and neither can the gestor reading his reply, because a
     * phone number is not a process identifier either. The process number does
     * identify it, and it is the reference the app already shows everywhere
     * else ("N° GC 5064").
     *
     * The approved template text is untouched: Meta approves the mould, the
     * contents of a variable are ours. That is what makes this shippable
     * without a new review, and without the channel going quiet while one runs.
     *
     * Falls back to the bare type when a process has no number yet, rather than
     * writing an empty parenthesis — firstEmptyParam would refuse the send
     * outright, and a client would lose a message over a cosmetic detail.
     */
    public static function processLabel(string $financingLabel, ?Proposal $proposal): string
    {
        $number = $proposal?->number;

        return $number ? "{$financingLabel} (N° GC {$number})" : $financingLabel;
    }

    /**
     * LF-1773 — the Phone Number ID insurance messages leave from: the
     * insurance sender when configured (WHATSAPP_INSURANCE_PHONE_NUMBER_ID,
     * per environment), else the default number.
     */
    public static function insuranceSenderId(): ?string
    {
        $id = trim((string) config('services.whatsapp.insurance_phone_number_id'));

        return $id !== '' ? $id : config('services.whatsapp.phone_number_id');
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

    /** Ledger status of a message the test-environment guard kept from leaving (LF-1473). */
    public const STATUS_NOT_SENT_TEST = 'not_sent_test';

    /** Text shown on the ledger row / log for a message the guard dropped. */
    public const NOT_SENT_TEST_NOTE = 'não enviado (ambiente de testes)';

    /**
     * LF-1473 — is this process allowed to message real clients at all?
     *
     * Only a production APP_ENV served from lfimovida.pt is. Everything else
     * (DEV, the per-PR stagings — which can be APP_ENV=production on another
     * host) runs against a prod dump full of real numbers, so it must never
     * reach one. Read through config(), never env() (config:cache).
     */
    public static function isRealClientEnvironment(): bool
    {
        if (! app()->environment('production')) {
            return false;
        }

        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        return $host === 'lfimovida.pt' || str_ends_with($host, '.lfimovida.pt');
    }

    /** Last 3 digits only: enough for the team to recognise a number, not to harvest it. */
    public static function maskPhone(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        return '***' . substr($digits, -3);
    }

    /** @return list<string> E.164 numbers; entries that do not normalise are dropped. */
    protected static function e164List(mixed $raw): array
    {
        $items = is_array($raw) ? $raw : explode(',', (string) $raw);

        return array_values(array_filter(array_map(
            fn ($n) => PhoneNumber::toE164(trim((string) $n)),
            $items
        )));
    }

    /**
     * LF-1473 — the single decision every outbound WhatsApp (template, free
     * text, media) goes through, mirroring MAIL_OVERRIDE_RECIPIENT for email.
     *
     * - real-client environment: untouched, sent to $phone.
     * - otherwise, $phone in WHATSAPP_DEV_ALLOWED_RECIPIENTS: sent to $phone.
     * - otherwise, WHATSAPP_DEV_OVERRIDE_RECIPIENT set: sent to that number.
     * - otherwise: NOT sent.
     *
     * @return array{send: bool, to: string|null, redirected: bool}
     */
    public static function resolveRecipient(string $phone): array
    {
        // `dev_guard` is not env-backed: only the test suite's TestCase switches
        // it off (the suite runs as APP_ENV=testing and fakes Meta everywhere).
        if (self::isRealClientEnvironment() || config('services.whatsapp.dev_guard') === false) {
            return ['send' => true, 'to' => $phone, 'redirected' => false];
        }

        if (in_array($phone, self::e164List(config('services.whatsapp.dev_allowed_recipients')), true)) {
            return ['send' => true, 'to' => $phone, 'redirected' => false];
        }

        $override = self::e164List([config('services.whatsapp.dev_override_recipient')])[0] ?? null;
        if ($override !== null) {
            Log::info('WhatsApp (ambiente de testes) redirecionado para o número de teste', [
                'original' => self::maskPhone($phone),
            ]);

            return ['send' => true, 'to' => $override, 'redirected' => true];
        }

        return ['send' => false, 'to' => null, 'redirected' => false];
    }

    /**
     * Record what the guard kept from leaving, so the team sees it in the
     * conversation. The number is stored masked: this row is never sent to.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected static function recordNotSentInTestEnvironment(string $phone, string $what, array $attributes): WhatsAppMessage
    {
        Log::info("WhatsApp {$what} " . self::NOT_SENT_TEST_NOTE, ['to' => self::maskPhone($phone)]);

        return WhatsAppMessage::create($attributes + [
            'direction' => 'outbound',
            'phone'     => self::maskPhone($phone),
            'status'    => self::STATUS_NOT_SENT_TEST,
            'error'     => self::NOT_SENT_TEST_NOTE,
        ]);
    }

    /** Meta-approved template name mapped to a notification type key. */
    public static function templateName(string $typeKey): ?string
    {
        return config("services.whatsapp.templates.{$typeKey}");
    }

    /**
     * Would a notification of this type actually reach this holder on WhatsApp?
     *
     * The "Reenviar" buttons fire email AND WhatsApp, but whether the WhatsApp
     * half goes out depends on all five gates below — so the SAME button does
     * different things on different processes, and staff had no way to tell
     * which. This is what lets the page say so before the click.
     *
     * It exists so the prediction is computed HERE, from the very gates the send
     * itself uses, and never re-derived in the frontend: a second copy of this
     * logic diverges the first time one of the gates moves, and a label that
     * lies about what was sent to a client is worse than no label at all.
     *
     * The reason is only ever set for the two causes a gestor can act on. A
     * disabled channel, missing Meta credentials or an unmapped template are
     * real reasons for the answer to be "email only", but they are configuration
     * and not this person's business — naming them in the UI would be noise on
     * every single process.
     *
     * @return array{whatsapp: bool, reason: string|null}
     */
    public static function deliveryPreviewFor(string $typeKey, ?\App\Models\AccountHolder $holder, ?Proposal $proposal = null): array
    {
        if (! $holder
            || ! self::enabled()
            || ! self::channelAllows($typeKey)
            || ! self::configured()
            || ! self::templateName($typeKey)
        ) {
            return ['whatsapp' => false, 'reason' => null];
        }

        // LF-1164 — a GC escolheu «Email» para as notificações automáticas
        // deste processo: é uma causa que ela pode mudar, por isso tem nome.
        $proposal ??= \App\Support\ProcessNotificationChannels::proposalOf($holder);
        if (! \App\Support\ProcessNotificationChannels::allowsWhatsApp($proposal)) {
            return ['whatsapp' => false, 'reason' => 'process_email_only'];
        }

        if (! $holder->whatsapp_opt_in) {
            return ['whatsapp' => false, 'reason' => 'no_opt_in'];
        }

        // Authorised, but the channel could not write to the number. Kept apart
        // from no_opt_in because the fix is a different one: correct the
        // contact, not ask the client for permission he has already given.
        if (PhoneNumber::toE164($holder->phone_number) === null) {
            return ['whatsapp' => false, 'reason' => 'no_usable_phone'];
        }

        return ['whatsapp' => true, 'reason' => null];
    }

    /**
     * Send a Meta-approved template message for a notification type to a client.
     * Applies all four gates above and logs a WhatsAppMessage row. Returns the
     * row on an attempt (sent/failed), or null when a gate stopped the send.
     *
     * @param  array<int|string, mixed>  $templateParams  Positional body variables ({{1}}, {{2}}…).
     * @param  string|null  $phoneNumberId  LF-1773: the sender (Phone Number ID) when it is not the
     *              default one, e.g. insuranceSenderId(). Null = WHATSAPP_PHONE_NUMBER_ID.
     * @param  string|null  $buttonUrlSuffix  LF-1773: the dynamic part of the template's URL button
     *              (button 0), for templates whose link is a button rather than a body variable.
     */
    public static function sendTemplateForType(
        string $typeKey,
        ?bool $optIn,
        ?string $rawPhone,
        array $templateParams = [],
        ?string $bodySnapshot = null,
        ?Proposal $proposal = null,
        ?int $accountHolderId = null,
        ?int $userId = null,
        ?string $phoneNumberId = null,
        ?string $buttonUrlSuffix = null,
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

            $route = self::resolveRecipient($phone);
            if (! $route['send']) {
                return self::recordNotSentInTestEnvironment($phone, "'{$typeKey}'", [
                    'type_key'          => $typeKey,
                    'template_name'     => $templateName,
                    'body'              => $bodySnapshot,
                    'proposal_id'       => $proposal?->id,
                    'account_holder_id' => $accountHolderId,
                    'user_id'           => $userId,
                ]);
            }
            $phone = $route['to'];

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
            $phoneNumberId = $phoneNumberId ?: config('services.whatsapp.phone_number_id');

            $response = Http::withToken(config('services.whatsapp.token'))
                ->timeout(15)
                ->post(
                    "https://graph.facebook.com/{$version}/{$phoneNumberId}/messages",
                    self::buildTemplatePayload($phone, $templateName, $templateParams, $buttonUrlSuffix)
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

    // ------------------------------------------------------------------
    /**
     * Send a template to one account holder of a process — the shape EVERY
     * client-facing notification in the credit flow has.
     *
     * sendTemplateForType() is the transport and stays deliberately dumb about
     * where its arguments come from. This is the layer above it, and it exists
     * because the two original call sites were ~24 lines each of which ~18 were
     * identical: read the holder's opt-in and phone, pass the holder and the
     * consultant ids through, and wrap the whole thing in a try/catch so a
     * WhatsApp problem can never take down the email or the stage transition it
     * sits next to. Only the ordered parameters and the body snapshot genuinely
     * differ per notification type, and those stay at the call site, next to the
     * business code that computes them.
     *
     * The try/catch is the part that matters most. It is not defensive padding:
     * every one of these sends happens beside an email dispatch or a stage
     * change that MUST complete. Leaving it to be remembered at each new call
     * site is how one of them eventually ships without it.
     *
     * A null holder is a no-op, not an error — a process can legitimately be
     * missing the titular this message would go to, and that is the email
     * flow's problem to report, not this one's.
     *
     * @param  array<int, mixed>  $templateParams  Positional body variables ({{1}}, {{2}}…).
     */
    public static function sendToHolder(
        ?\App\Models\AccountHolder $holder,
        ?Proposal $proposal,
        string $typeKey,
        array $templateParams,
        string $bodySnapshot
    ): ?WhatsAppMessage {
        if (! $holder) {
            return null;
        }

        // LF-1164 — «canais do processo»: com «Email» escolhido para este
        // processo nenhuma notificação automática sai por WhatsApp, haja ou não
        // consentimento. Antes de tudo o resto, para nem sequer deixar rasto de
        // tentativa. Só pode tirar o WhatsApp: as guardas de sempre seguem abaixo.
        if (! \App\Support\ProcessNotificationChannels::allowsWhatsApp($proposal)) {
            Log::debug("WhatsApp '{$typeKey}' not sent — the process chose email only", [
                'proposal_id' => $proposal?->id,
            ]);

            return null;
        }

        try {
            return self::sendTemplateForType(
                $typeKey,
                (bool) $holder->whatsapp_opt_in,
                $holder->phone_number,
                $templateParams,
                $bodySnapshot,
                $proposal,
                $holder->id,
                $proposal?->creator_id,
            );
        } catch (\Throwable $e) {
            Log::warning("Failed to send '{$typeKey}' WhatsApp to holder", [
                'proposal_id' => $proposal?->id,
                'holder_id'   => $holder->id,
                'error'       => $e->getMessage(),
            ]);

            return null;
        }
    }

    // ------------------------------------------------------------------
    // Phase 2 (LF-152) — two-way conversation
    // ------------------------------------------------------------------

    /**
     * Type key recorded on manual free-text replies sent from the process
     * detail (as opposed to the template sends mapped to notification types).
     */
    public const MANUAL_REPLY_TYPE = 'manual_reply';

    /**
     * Meta's 24h customer-service-window rule: free-text messages may only be
     * sent within 24 hours of the client's LAST inbound message; outside that
     * window only pre-approved templates are accepted. Pure and unit-testable.
     */
    public static function windowOpen(?\DateTimeInterface $lastInboundAt): bool
    {
        return $lastInboundAt !== null
            && \Illuminate\Support\Carbon::parse($lastInboundAt)->gt(now()->subHours(24));
    }

    /** Latest inbound message of a process — the anchor of the 24h window. */
    public static function lastInboundFor(Proposal $proposal): ?WhatsAppMessage
    {
        return WhatsAppMessage::credit()->where('proposal_id', $proposal->id)
            ->where('direction', 'inbound')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The last inbound message from the titular the channel actually talks to.
     *
     * Meta's 24h window belongs to a CONVERSATION, and ours is with the 1st
     * titular: he is the only holder who can hold a WhatsApp consent, and every
     * template except the RGPD request is addressed to him. A 2nd titular can
     * still write in — he may have the number from anywhere — and his message
     * is kept and shown, identified as his. What it must NOT do is stand in
     * front of the window the 1st titular opened: reading only the newest
     * inbound row meant one message from the 2nd titular closed the reply box
     * on a conversation that was still open, for up to 24 hours.
     */
    public static function lastReplyableInboundFor(Proposal $proposal): ?WhatsAppMessage
    {
        $firstHolderIds = \App\Models\AccountHolder::query()
            ->whereIn('funding_proposal_id', \App\Models\FundingProposal::where('proposal_id', $proposal->id)->pluck('id'))
            ->where('first_holder', true)
            ->pluck('id');

        if ($firstHolderIds->isEmpty()) {
            return null;
        }

        return WhatsAppMessage::credit()->where('proposal_id', $proposal->id)
            ->where('direction', 'inbound')
            ->whereIn('account_holder_id', $firstHolderIds)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * LF-100467: the holders of a process, 1st titular first.
     *
     * @return \Illuminate\Support\Collection<int, \App\Models\AccountHolder>
     */
    public static function holdersOf(Proposal $proposal): \Illuminate\Support\Collection
    {
        return \App\Models\AccountHolder::query()
            ->whereIn('funding_proposal_id', \App\Models\FundingProposal::where('proposal_id', $proposal->id)->pluck('id'))
            ->orderByDesc('first_holder')
            ->orderBy('id')
            ->get();
    }

    /** The explicit default of a note to the client: the 1st titular, never «who wrote last». */
    public static function defaultRecipientFor(Proposal $proposal): ?\App\Models\AccountHolder
    {
        $holders = self::holdersOf($proposal);

        return $holders->firstWhere('first_holder', true) ?? $holders->first();
    }

    /**
     * Does this holder share his handset with another holder of the process?
     * Then an inbound message from that number cannot be told apart by phone.
     */
    public static function sharesPhoneWithAnotherHolder(\Illuminate\Support\Collection $holders, \App\Models\AccountHolder $holder): bool
    {
        $phone = PhoneNumber::toE164($holder->phone_number);

        return $phone !== null && $holders->contains(
            fn ($o) => (int) $o->id !== (int) $holder->id && PhoneNumber::toE164($o->phone_number) === $phone
        );
    }

    /**
     * Latest inbound message the given titular can be answered on: written by
     * him, or from HIS number (a couple sharing a handset: the webhook can only
     * attach the message to one of them, the window belongs to the number).
     */
    public static function lastInboundForHolder(Proposal $proposal, \App\Models\AccountHolder $holder): ?WhatsAppMessage
    {
        $phone = PhoneNumber::toE164($holder->phone_number);

        return WhatsAppMessage::credit()->where('proposal_id', $proposal->id)
            ->where('direction', 'inbound')
            ->where(function ($q) use ($holder, $phone) {
                $q->where('account_holder_id', $holder->id);
                if ($phone !== null) {
                    $q->orWhere('phone', $phone);
                }
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The WhatsApp consent that covers this titular. Only the 1st titular can
     * hold one (AccountHolder::recordWhatsAppOptIn); the 2nd is covered when he
     * is reached on the very number the 1st consented on (a couple sharing a
     * handset) — a different number has no consent and stays refused.
     */
    public static function optInFor(Proposal $proposal, \App\Models\AccountHolder $holder): bool
    {
        if ($holder->whatsapp_opt_in) {
            return true;
        }
        if ($holder->first_holder) {
            return false;
        }
        $first = self::defaultRecipientFor($proposal);

        return $first !== null
            && (bool) $first->whatsapp_opt_in
            && PhoneNumber::toE164($holder->phone_number) !== null
            && PhoneNumber::toE164($holder->phone_number) === PhoneNumber::toE164($first->phone_number);
    }

    /**
     * The number a reply on this process must be delivered to: the titular's
     * CURRENT phone on file, normalised.
     *
     * Never the inbound message's own sender number. The two are normally the
     * same, and when they are not, the difference is the whole problem: the
     * inbound number is whatever a stranger typed us from, or a number the
     * client has since had corrected on the process by the credit team. Sending
     * the reply back down the inbound number means a staff answer about a real
     * credit process — amounts, documents, names — is delivered to whoever
     * holds that handset today. The process record is the authority.
     */
    public static function replyPhoneFor(?\App\Models\AccountHolder $holder): ?string
    {
        return PhoneNumber::toE164($holder?->phone_number);
    }

    /**
     * Can the staff reply with free text right now, and if not, why not?
     * Returns ['state' => ..., 'window_expires_at' => ?Carbon]. States:
     *   ok | disabled | not_configured | no_conversation | window_closed
     *   | no_opt_in | phone_mismatch
     */
    public static function replyStateFor(Proposal $proposal, ?\App\Models\AccountHolder $recipient = null): array
    {
        if (! self::enabled()) {
            return ['state' => 'disabled', 'window_expires_at' => null];
        }
        if (! self::configured()) {
            return ['state' => 'not_configured', 'window_expires_at' => null];
        }

        // LF-100467: with an explicit recipient the window and the consent are
        // asked about HIM; without one, as before, about the 1st titular.
        $lastInbound = $recipient
            ? self::lastInboundForHolder($proposal, $recipient)
            : self::lastReplyableInboundFor($proposal);
        if (! $lastInbound) {
            // Somebody wrote, just not the titular we can answer. Saying "o
            // cliente ainda não escreveu" in front of a thread that visibly
            // contains a client message reads as a broken screen.
            if (! $recipient && self::lastInboundFor($proposal)) {
                return ['state' => 'second_holder_only', 'window_expires_at' => null];
            }

            return ['state' => 'no_conversation', 'window_expires_at' => null];
        }

        $expiresAt = $lastInbound->created_at?->copy()->addHours(24);
        if (! self::windowOpen($lastInbound->created_at)) {
            return ['state' => 'window_closed', 'window_expires_at' => $expiresAt];
        }

        // The RGPD opt-in gate applies to replies exactly as to template sends,
        // and it is asked about the holder's OWN phone — the number we would
        // actually write to — not about whatever number wrote in.
        $holder = $recipient ?? ($lastInbound->account_holder_id
            ? \App\Models\AccountHolder::find($lastInbound->account_holder_id)
            : null);
        if (! $holder || ! self::optInSatisfied(self::optInFor($proposal, $holder), $holder->phone_number)) {
            return ['state' => 'no_opt_in', 'window_expires_at' => $expiresAt];
        }

        // The conversation was opened from a number that is no longer (or was
        // never) the titular's. Replying is refused outright rather than
        // quietly redirected: either the phone-matching attached a stranger to
        // this process, or the team corrected the contact after the client
        // wrote in — and in the second case Meta's 24h window belongs to the
        // OLD number, so there is no lawful free-text channel to the new one
        // either. A template send is the way back in.
        if (self::replyPhoneFor($holder) !== PhoneNumber::toE164($lastInbound->phone)) {
            return ['state' => 'phone_mismatch', 'window_expires_at' => $expiresAt];
        }

        return ['state' => 'ok', 'window_expires_at' => $expiresAt];
    }

    /**
     * Send a free-text message (staff reply inside the 24h window). Same gates
     * as the template path — feature flag, RGPD opt-in, credentials — except
     * the admin channel toggle (a manual reply is not a notification type) and
     * the template mapping (free text needs none). The 24h-window rule is the
     * CALLER's gate (replyStateFor) because only the caller knows the process
     * context; this method stays a dumb, fully-gated transport.
     *
     * Returns the ledger row (sent/failed) or null when a gate refused.
     */
    public static function sendText(
        ?bool $optIn,
        ?string $rawPhone,
        string $body,
        ?Proposal $proposal = null,
        ?int $accountHolderId = null,
        ?int $userId = null
    ): ?WhatsAppMessage {
        try {
            if (! self::enabled()) {
                return null;
            }

            if (! self::optInSatisfied($optIn, $rawPhone)) {
                Log::debug('WhatsApp free-text not sent — opt-in/phone gate not satisfied');

                return null;
            }

            if (! self::configured()) {
                Log::warning('WhatsApp enabled but credentials missing — free-text not sent');

                return null;
            }

            $phone = PhoneNumber::toE164($rawPhone);

            $route = self::resolveRecipient($phone);
            if (! $route['send']) {
                return self::recordNotSentInTestEnvironment($phone, 'free-text', [
                    'type_key'          => self::MANUAL_REPLY_TYPE,
                    'template_name'     => null,
                    'body'              => $body,
                    'proposal_id'       => $proposal?->id,
                    'account_holder_id' => $accountHolderId,
                    'user_id'           => $userId,
                ]);
            }
            $phone = $route['to'];

            $message = WhatsAppMessage::create([
                'direction'         => 'outbound',
                'phone'             => $phone,
                'type_key'          => self::MANUAL_REPLY_TYPE,
                'template_name'     => null,
                'body'              => $body,
                'status'            => 'queued',
                'proposal_id'       => $proposal?->id,
                'account_holder_id' => $accountHolderId,
                'user_id'           => $userId,
            ]);

            $version = config('services.whatsapp.api_version', 'v21.0');
            $phoneNumberId = config('services.whatsapp.phone_number_id');

            $response = Http::withToken(config('services.whatsapp.token'))
                ->timeout(15)
                ->post("https://graph.facebook.com/{$version}/{$phoneNumberId}/messages", [
                    'messaging_product' => 'whatsapp',
                    // Stated rather than left to Meta's default, exactly as on
                    // the template path (see buildTemplatePayload).
                    'recipient_type'    => 'individual',
                    'to'                => $phone,
                    'type'              => 'text',
                    // preview_url stays false on purpose: a staff reply about a
                    // credit process must not make Meta fetch and render a
                    // preview card of whatever URL happens to be in the text.
                    'text'              => ['preview_url' => false, 'body' => $body],
                ]);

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
                Log::warning('WhatsApp free-text send failed', [
                    'status' => $response->status(),
                    'body'   => $response->body(),
                ]);
            }

            return $message;
        } catch (\Throwable $e) {
            Log::warning('Error sending WhatsApp free-text: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Send one PDF or image to the client (staff reply inside the 24h window,
     * LF-100371). Same gates as sendText — feature flag, RGPD opt-in,
     * credentials — and the same contract: the caller has already checked the
     * 24h window (replyStateFor), this is the transport, and it never throws.
     *
     * The file is kept on the private disk under the process
     * (whatsapp/{proposal_id}/, the same folder the client's files use, and the
     * one the RGPD withdrawal deletes) so the conversation shows what was sent.
     * Stored inside the same lock-and-reread of the stage as every other write
     * of client data: a process whose consent was withdrawn gets no new file.
     *
     * Meta takes the file in two steps: upload to /{phone-number-id}/media,
     * which returns a media id, then a `document` or `image` message pointing
     * at that id. Either step failing leaves the ledger row `failed` with the
     * reason, exactly like a free-text reply.
     *
     * $file must already have passed the caller's validation (type, size,
     * signature — WhatsAppMediaService::SEND_MIMES / inspectFile).
     */
    public static function sendMedia(
        ?bool $optIn,
        ?string $rawPhone,
        \Illuminate\Http\UploadedFile $file,
        string $mime,
        Proposal $proposal,
        ?int $accountHolderId = null,
        ?int $userId = null
    ): ?WhatsAppMessage {
        $storedPath = null;
        $message = null;
        try {
            if (! self::enabled()) {
                return null;
            }

            if (! self::optInSatisfied($optIn, $rawPhone)) {
                Log::debug('WhatsApp media not sent — opt-in/phone gate not satisfied');

                return null;
            }

            if (! self::configured()) {
                Log::warning('WhatsApp enabled but credentials missing — media not sent');

                return null;
            }

            $spec = WhatsAppMediaService::SEND_MIMES[$mime] ?? null;
            if ($spec === null) {
                return null;
            }

            $phone = PhoneNumber::toE164($rawPhone);

            // LF-1473: before the file is stored or uploaded anywhere.
            $route = self::resolveRecipient($phone);
            if (! $route['send']) {
                return self::recordNotSentInTestEnvironment($phone, 'media', [
                    'type_key'          => self::MANUAL_REPLY_TYPE,
                    'template_name'     => null,
                    'body'              => null,
                    'proposal_id'       => $proposal->id,
                    'account_holder_id' => $accountHolderId,
                    'user_id'           => $userId,
                ]);
            }
            $phone = $route['to'];

            $displayName = WhatsAppMediaService::safeDisplayName($file->getClientOriginalName())
                ?? ('documento.' . WhatsAppMediaService::extensionFor($mime));
            $path = WhatsAppMediaService::DIRECTORY . '/' . (int) $proposal->id . '/'
                . \Illuminate\Support\Str::uuid() . '.' . WhatsAppMediaService::extensionFor($mime);
            $size = (int) $file->getSize();
            $sha = hash_file('sha256', $file->getRealPath());

            $message = \Illuminate\Support\Facades\DB::transaction(function () use ($proposal, $file, $path, $phone, $mime, $size, $sha, $displayName, $spec, $accountHolderId, $userId, &$storedPath) {
                if (Proposal::whereKey($proposal->id)->lockForUpdate()->value('stage') === 'Recusado RGPD') {
                    return null;
                }

                $disk = \Illuminate\Support\Facades\Storage::disk(DocumentStorageService::DISK);
                $in = fopen($file->getRealPath(), 'rb');
                try {
                    if (! $disk->writeStream($path, $in)) {
                        throw new \RuntimeException('writeStream falhou');
                    }
                } finally {
                    if (is_resource($in)) {
                        fclose($in);
                    }
                }
                $storedPath = $path;
                @chmod($disk->path($path), 0600);
                WhatsAppMediaService::giveToDiskOwner($path);

                return WhatsAppMessage::create([
                    'direction'           => 'outbound',
                    'phone'               => $phone,
                    'type_key'            => self::MANUAL_REPLY_TYPE,
                    'template_name'       => null,
                    'body'                => null,
                    'status'              => 'queued',
                    'proposal_id'         => $proposal->id,
                    'account_holder_id'   => $accountHolderId,
                    'user_id'             => $userId,
                    'media_type'          => $spec['type'],
                    'media_status'        => WhatsAppMediaService::STATUS_STORED,
                    'media_path'          => $path,
                    'media_mime'          => $mime,
                    'media_size'          => $size,
                    'media_original_name' => $displayName,
                    'media_sha256'        => $sha,
                ]);
            });

            if (! $message) {
                return null;
            }

            // Relida antes de o ficheiro sair: uma retirada de consentimento
            // que tenha acabado entre a gravação e aqui já expurgou a linha e a
            // pasta, e o ficheiro não segue para o cliente.
            if (Proposal::whereKey($proposal->id)->value('stage') === 'Recusado RGPD') {
                return null;
            }

            $version = config('services.whatsapp.api_version', 'v21.0');
            $phoneNumberId = config('services.whatsapp.phone_number_id');
            $token = config('services.whatsapp.token');

            // As escritas daqui para a frente só tocam numa linha que continua
            // a ter o ficheiro: uma linha expurgada entretanto não recebe de
            // volta o id da Meta nem o estado.
            $stillStored = fn () => WhatsAppMessage::whereKey($message->id)
                ->where('media_status', WhatsAppMediaService::STATUS_STORED);

            $handle = fopen($file->getRealPath(), 'rb');
            try {
                $upload = Http::withToken($token)
                    ->timeout(120)
                    ->attach('file', $handle, $displayName, ['Content-Type' => $mime])
                    ->post("https://graph.facebook.com/{$version}/{$phoneNumberId}/media", [
                        'messaging_product' => 'whatsapp',
                        'type'              => $mime,
                    ]);
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }

            $mediaId = data_get($upload->json(), 'id');
            if (! $upload->successful() || ! WhatsAppMediaService::validMediaId(is_scalar($mediaId) ? (string) $mediaId : null)) {
                $stillStored()->update([
                    'status' => 'failed',
                    'error'  => substr($upload->body(), 0, 2000),
                ]);
                Log::warning('WhatsApp media upload failed', ['status' => $upload->status()]);

                return $message->fresh();
            }
            $mediaId = (string) $mediaId;
            $stillStored()->update(['media_id' => $mediaId]);

            $object = $spec['type'] === 'document'
                ? ['id' => $mediaId, 'filename' => $displayName]
                : ['id' => $mediaId];

            $response = Http::withToken($token)
                ->timeout(15)
                ->post("https://graph.facebook.com/{$version}/{$phoneNumberId}/messages", [
                    'messaging_product' => 'whatsapp',
                    'recipient_type'    => 'individual',
                    'to'                => $phone,
                    'type'              => $spec['type'],
                    $spec['type']       => $object,
                ]);

            if ($response->successful()) {
                $stillStored()->update([
                    'wa_message_id' => data_get($response->json(), 'messages.0.id'),
                    'status'        => 'sent',
                ]);
            } else {
                $stillStored()->update([
                    'status' => 'failed',
                    'error'  => substr($response->body(), 0, 2000),
                ]);
                Log::warning('WhatsApp media send failed', ['status' => $response->status()]);
            }

            return $message->fresh();
        } catch (\Throwable $e) {
            Log::warning('Error sending WhatsApp media: ' . $e->getMessage());

            // The row, once written, keeps its file (it is what the thread
            // shows) and must not sit on "Em fila" forever: a timeout talking to
            // Meta is a failed send, and the gestor has to see it as one.
            if ($message instanceof WhatsAppMessage) {
                WhatsAppMessage::whereKey($message->id)
                    ->where('media_status', WhatsAppMediaService::STATUS_STORED)
                    ->update(['status' => 'failed', 'error' => substr($e->getMessage(), 0, 2000)]);

                return $message->fresh();
            }

            // A file with no row behind it is removed here, since nothing points to it.
            if ($storedPath !== null && ! WhatsAppMessage::where('media_path', $storedPath)->exists()) {
                \Illuminate\Support\Facades\Storage::disk(DocumentStorageService::DISK)->delete($storedPath);
            }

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
    protected static function buildTemplatePayload(string $phone, string $templateName, array $params, ?string $buttonUrlSuffix = null): array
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

        // LF-1773: a template whose link is a URL button with a dynamic
        // suffix (the approved mould holds the fixed start of the URL).
        if ($buttonUrlSuffix !== null && $buttonUrlSuffix !== '') {
            $payload['template']['components'][] = [
                'type'       => 'button',
                'sub_type'   => 'url',
                'index'      => '0',
                'parameters' => [['type' => 'text', 'text' => $buttonUrlSuffix]],
            ];
        }

        return $payload;
    }
}
