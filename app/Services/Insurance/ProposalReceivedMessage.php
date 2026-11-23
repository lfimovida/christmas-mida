<?php

namespace App\Services\Insurance;

use App\Models\ClientContactConsent;
use App\Models\InsuranceProposal;
use App\Models\Policy;
use App\Models\Policyholder;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\WhatsAppMessage;
use App\Services\EmailNotificationService;
use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * LF-1773 (19/11) — the ONE message the insurance policyholder gets when the
 * proposal is submitted: «A tua proposta de seguro foi recebida — falta um
 * passo», by email (Admin → Definições de Email) and, with WhatsApp «Sim»,
 * by the Meta template of the same type key.
 *
 * Two variants, one link each:
 *  - with the holder's RGPD request (singular holder, RGPD flag on): the link
 *    is the holder's /publico/rgpd-seguro/{token}, which also carries the
 *    contact preferences. InsuranceRgpdConsent::dispatchForPerson sends it in
 *    place of the plain RGPD request, so «Reenviar pedido» resends it too;
 *  - without it (company holder, or the RGPD flag off): the link is the
 *    contact page /publico/contacto/{token}, sent on submit by
 *    InsuranceProposalEmissionController.
 *
 * LF-101106 — once the proposal has a policy (annulled included, as on the
 * RGPD page), the resend sends the policy variant instead: its own type key
 * (POLICY_TYPE: Email Settings row, notification and WhatsApp template), the
 * same link.
 *
 * Not in InsuranceClientEmailGate::CLIENT_TYPES: it is the request itself,
 * so it reaches the client whatever the contact answer.
 */
final class ProposalReceivedMessage
{
    public const TYPE = 'insurance_proposal_received_client';

    /** LF-101106 — the policy variant («A tua apólice de seguro — falta um passo»). */
    public const POLICY_TYPE = 'insurance_policy_issued_client';

    /** The contact-page variant: email (failure logged on the proposal) + WhatsApp. */
    public static function sendContactOnly(Proposal $proposal, Policyholder $holder): bool
    {
        $url = route('public.contact-preferences.show', ['token' => $holder->contactPreferencesToken()]);
        $email = trim((string) $holder->email);

        $sent = false;
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $before = self::failureMark($proposal, $email);
            $sent = self::sendEmail($proposal, $holder, $url, false, $email);
            // A relay failure is already on the proposal (EmailNotificationService
            // records it with the relay's message): only a send that recorded
            // nothing (type off, no recipient) gets this reason.
            if (! $sent && self::failureMark($proposal, $email) === $before) {
                ProposalEmailLog::recordClientFailure($proposal, self::TYPE, $email, $holder->name, self::TYPE_OFF_REASON);
            }
        } else {
            ProposalEmailLog::recordClientFailure($proposal, self::TYPE, $email, $holder->name, ProposalEmailLog::invalidAddressReason($email));
        }

        self::sendWhatsApp($proposal, $holder, $url);

        return $sent;
    }

    /** The pending failure row of this type for this address, as «id:attempts» (null = none). */
    private static function failureMark(Proposal $proposal, string $email): ?string
    {
        $row = ProposalEmailLog::pendingFor($proposal)->first(
            fn (ProposalEmailLog $r) => ($r->context['attempted_type_key'] ?? null) === self::TYPE
                && mb_strtolower((string) $r->recipient_email) === mb_strtolower($email)
        );

        return $row ? $row->id . ':' . ($row->context['attempts'] ?? 1) : null;
    }

    public const TYPE_OFF_REASON = 'O email «proposta recebida» não saiu: o tipo de email está desligado ou sem destinatário nas Configurações de Email.';

    public const POLICY_TYPE_OFF_REASON = 'O email «apólice emitida» não saiu: o tipo de email está desligado ou sem destinatário nas Configurações de Email.';

    /**
     * LF-101106 — the policy behind the variant: only the RGPD variant (the one
     * «Reenviar pedido» sends) has one; the contact-page variant goes on submit.
     */
    private static function policy(Proposal $proposal, bool $withRgpd): ?Policy
    {
        return $withRgpd ? Policy::where('proposal_id', $proposal->id)->orderByDesc('id')->first() : null;
    }

    /** The type key this send uses: the policy variant once the proposal has a policy. */
    public static function typeFor(Proposal $proposal, bool $withRgpd): string
    {
        return self::policy($proposal, $withRgpd) ? self::POLICY_TYPE : self::TYPE;
    }

    /** What a send of this type that did not go out (type off, no recipient) records. */
    public static function offReason(string $type): string
    {
        return $type === self::POLICY_TYPE ? self::POLICY_TYPE_OFF_REASON : self::TYPE_OFF_REASON;
    }

    /**
     * The email alone. $email is the address to use (the RGPD row keeps the
     * one it was tried with); $withRgpd picks the combined wording.
     */
    public static function sendEmail(Proposal $proposal, Policyholder $holder, string $url, bool $withRgpd, string $email): bool
    {
        try {
            $data = self::data($proposal, $holder, $url, $withRgpd);

            return $data['policy_issued']
                ? EmailNotificationService::send('insurance_policy_issued_client', $data, $proposal, $email)
                : EmailNotificationService::send(
                    'insurance_proposal_received_client',
                    $data,
                    $proposal,
                    $email
                );
        } catch (\Throwable $e) {
            Log::warning('Seguro: o email «proposta recebida» falhou', ['proposal_id' => $proposal->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * The WhatsApp half, through the same transport and gates as credit
     * (global switch, the type's channel, Meta credentials, the template map
     * and WhatsAppService::resolveRecipient in test environments). Opt-in =
     * the WhatsApp answer in force (the consultant's, until the client
     * answers). Leaves from the insurance sender. Never throws.
     */
    public static function sendWhatsApp(Proposal $proposal, Policyholder $holder, string $url, bool $withRgpd = false): ?WhatsAppMessage
    {
        try {
            // LF-101106 — with a policy, its own template (own type, channel and map entry).
            $policy = self::policy($proposal, $withRgpd);
            $params = $policy ? self::policyWhatsAppParams($proposal, $holder, $policy) : self::whatsAppParams($proposal, $holder);

            return WhatsAppService::sendTemplateForType(
                $policy ? self::POLICY_TYPE : self::TYPE,
                ClientContactConsent::currentFor($holder)[ClientContactConsent::CHANNEL_WHATSAPP],
                $holder->phone_number,
                $params,
                $policy ? self::policyWhatsAppBody($params) : self::whatsAppBody($params),
                $proposal,
                null,
                Auth::id(),
                phoneNumberId: WhatsAppService::insuranceSenderId(),
                buttonUrlSuffix: self::buttonSuffix($url),
            );
        } catch (\Throwable $e) {
            Log::warning('Seguro: o WhatsApp «proposta recebida» falhou', ['proposal_id' => $proposal->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * The approved template's button holds the fixed start of the URL
     * («…/publico/»); the message carries the rest: «rgpd-seguro/<token>» or
     * «contacto/<token>».
     */
    public static function buttonSuffix(string $url): string
    {
        return Str::after((string) parse_url($url, PHP_URL_PATH), '/publico/');
    }

    /** {{1}} first name, {{2}} product, {{3}} «Nº id», {{4}} consultant. */
    public static function whatsAppParams(Proposal $proposal, Policyholder $holder): array
    {
        return [
            (string) $holder->greetingName(),
            (string) self::product($proposal),
            'Nº ' . $proposal->id,
            (string) self::consultantName($proposal),
        ];
    }

    /** The template text as L&F submits it to Meta, filled in (the ledger keeps what was sent). */
    public static function whatsAppBody(array $params): string
    {
        [$name, $product, $number, $consultant] = array_pad(array_values($params), 4, '');

        return "Olá {$name}, a tua proposta de {$product} ({$number}) foi submetida pelo teu consultor {$consultant}. "
            . 'Para avançar, confirma os teus dados e diz-nos como preferes ser contactado.';
    }

    /** LF-101106 — the policy template: {{1}} first name, {{2}} product, {{3}} «Nº <policy number>». */
    public static function policyWhatsAppParams(Proposal $proposal, Policyholder $holder, Policy $policy): array
    {
        return [
            (string) $holder->greetingName(),
            (string) self::product($proposal),
            'Nº ' . $policy->number,
        ];
    }

    /** LF-101106 — the policy template's text as L&F submits it to Meta (the holder email's text), filled in. */
    public static function policyWhatsAppBody(array $params): string
    {
        [$name, $product, $number] = array_pad(array_values($params), 3, '');

        return "Olá {$name}, a tua apólice de {$product} ({$number}) já está emitida. "
            . 'Para a gerirmos junto da seguradora, confirma os teus dados e diz-nos como preferes ser contactado.';
    }

    /** @return array<string, mixed> */
    private static function data(Proposal $proposal, Policyholder $holder, string $url, bool $withRgpd): array
    {
        $policy = self::policy($proposal, $withRgpd);

        return [
            'policy_issued' => $policy !== null,
            'policy_number' => $policy?->number,
            'first_name' => $holder->greetingName(),
            'client_name' => $holder->name,
            'consultant_name' => self::consultantName($proposal),
            'insurance_type' => self::product($proposal),
            'proposal_id' => $proposal->id,
            'proposal_number' => 'Nº ' . $proposal->id,
            'with_rgpd' => $withRgpd,
            // A link that lets the client decide: the client's own copy only.
            'consent_url' => $url,
        ];
    }

    private static function product(Proposal $proposal): ?string
    {
        return InsuranceProposal::where('proposal_id', $proposal->id)->with('insuranceType')->first()?->insuranceType?->name;
    }

    private static function consultantName(Proposal $proposal): ?string
    {
        return $proposal->loadMissing('creator')->creator?->name;
    }
}
