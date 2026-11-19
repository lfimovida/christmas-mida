<?php

namespace App\Services\Insurance;

use App\Models\ClientContactConsent;
use App\Models\LeadDeletion;
use App\Models\Policy;
use App\Models\Policyholder;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use App\Services\EmailNotificationService;
use App\Services\TeamWhatsApp\TeamWhatsApp;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * LF-1773 (19/11) — the one place that saves an insurance client's contact
 * preferences, for the two public pages (the holder's RGPD page and
 * /publico/contacto/{token}) and the team's «Alterar». The rule is the same
 * everywhere: at least one channel. Only the client may give up both, after
 * an explicit confirmation; the proposal is then cancelled automatically
 * (while it has no policy) and its creator and assigned user are told.
 */
final class ContactPreferences
{
    /** The RGPD page (formal register). */
    public const NONE_FORMAL = 'Tem de manter pelo menos uma forma de contacto. Sem email nem WhatsApp, a sua proposta de seguro será cancelada automaticamente.';

    /** The contact page («tu»). */
    public const NONE_INFORMAL = 'Tens de manter pelo menos uma forma de contacto. Sem email nem WhatsApp, a tua proposta de seguro será cancelada automaticamente.';

    /** The team's «Alterar». */
    public const NONE_TEAM = 'Mantém pelo menos uma forma de contacto. Se o cliente não quer nenhuma, cancela a proposta.';

    /** The proposal history line of the automatic cancellation. */
    public const CANCEL_NOTE = 'Cancelada automaticamente: o cliente recusou todas as formas de contacto';

    /**
     * The client's email and phone as the public pages show them: masked, as
     * the pages are reached by link alone and a forwarded or leaked link must
     * not reveal the full address and number.
     *
     * @return array{email: ?string, phone: ?string}
     */
    public static function maskedContact(Policyholder $holder): array
    {
        $phone = trim((string) $holder->phone_number);

        return [
            'email' => LeadDeletion::maskEmail($holder->email),
            'phone' => $phone === '' ? null : TeamWhatsApp::masked(PhoneNumber::toE164($phone) ?? $phone),
        ];
    }

    /**
     * Saves the client's answers from a public page. Both «Não» without
     * `confirm_none` is refused (422) with $noneMessage, before anything is
     * recorded.
     *
     * @param  array<string, string>  $questions  The exact questions the page showed.
     * @return array{cancelled: bool}
     */
    public static function saveByClient(Policyholder $holder, Request $request, array $questions, string $noneMessage, string $missingMessage): array
    {
        $validated = $request->validate([
            'email' => ['required', 'boolean'],
            'whatsapp' => ['required', 'boolean'],
            'confirm_none' => ['nullable', 'boolean'],
        ], [
            'email.required' => $missingMessage,
            'whatsapp.required' => $missingMessage,
        ]);
        $email = (bool) $validated['email'];
        $whatsapp = (bool) $validated['whatsapp'];
        $none = ! $email && ! $whatsapp;

        if ($none && ! filter_var($validated['confirm_none'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw ValidationException::withMessages(['contact' => $noneMessage]);
        }

        $refusedBefore = ClientContactConsent::refusedAll($holder);

        ClientContactConsent::record(
            $holder,
            [ClientContactConsent::CHANNEL_EMAIL => $email, ClientContactConsent::CHANNEL_WHATSAPP => $whatsapp],
            ClientContactConsent::SOURCE_CLIENT_PAGE,
            $questions,
            null,
            $request->ip(),
            $request->userAgent(),
        );

        return ['cancelled' => $none ? self::clientRefusedAll($holder, $refusedBefore) : false];
    }

    /** The team's «Alterar»: at least one channel, always. */
    public static function saveByTeam(Policyholder $holder, Request $request, User $user, bool $email, bool $whatsapp, ?string $note): void
    {
        if (! $email && ! $whatsapp) {
            throw ValidationException::withMessages(['contact' => self::NONE_TEAM]);
        }

        ClientContactConsent::record(
            $holder,
            [ClientContactConsent::CHANNEL_EMAIL => $email, ClientContactConsent::CHANNEL_WHATSAPP => $whatsapp],
            ClientContactConsent::SOURCE_CONSULTANT_CHANGED,
            ClientContactConsent::CONSULTANT_QUESTIONS,
            $user,
            $request->ip(),
            $request->userAgent(),
            $note,
        );
    }

    /**
     * The client confirmed both «Não». Without a policy and not already
     * cancelled, the proposal is cancelled (system actor, history line), with
     * the proposal row locked so two confirmations cancel once. With a
     * policy, nothing is cancelled. The team is told when this changed
     * something: the cancellation, or — with a policy — the answer turning
     * into both «Não».
     *
     * @return bool Whether the proposal was cancelled now.
     */
    private static function clientRefusedAll(Policyholder $holder, bool $refusedBefore): bool
    {
        $proposalId = $holder->insuranceProposal?->proposal_id;
        if (! $proposalId) {
            return false;
        }

        $cancelledStatusId = ProposalStatus::where('slug', 'insurance-cancelled')->value('id');
        $oldStatusName = null;

        // [cancelled now, policy number or null]
        [$cancelled, $policyNumber] = DB::transaction(function () use ($proposalId, $cancelledStatusId, &$oldStatusName) {
            $proposal = Proposal::whereKey($proposalId)->lockForUpdate()->first();
            if (! $proposal) {
                return [false, null];
            }

            $policy = Policy::where('proposal_id', $proposal->id)->orderByDesc('id')->first();
            if ($policy) {
                return [false, (string) $policy->number];
            }

            if (! $cancelledStatusId || (int) $proposal->proposal_status_id === (int) $cancelledStatusId) {
                return [false, null];
            }

            $oldStatusName = $proposal->status?->name;
            $proposal->proposal_status_id = $cancelledStatusId;
            $proposal->save();

            ProposalStatusHistory::create([
                'proposal_id' => $proposal->id,
                'proposal_status_id' => $cancelledStatusId,
                'user_id' => null,
                'description' => self::CANCEL_NOTE,
            ]);

            return [true, null];
        });

        $notify = $cancelled || ($policyNumber !== null && ! $refusedBefore);
        if ($notify && ($proposal = Proposal::find($proposalId))) {
            self::notifyTeam($proposal, $holder, $cancelled, $policyNumber);
        }

        if ($cancelled) {
            Log::info('Insurance proposal cancelled automatically: the client refused every contact channel', ['proposal_id' => $proposalId]);
        }

        return $cancelled;
    }

    private static function notifyTeam(Proposal $proposal, Policyholder $holder, bool $cancelled, ?string $policyNumber): void
    {
        try {
            EmailNotificationService::send('insurance_contact_refused_all', [
                'client_name' => $holder->name,
                // New insurance proposals have no `number`: the id, as the detail page shows it.
                'proposal_number' => 'Nº '.$proposal->id,
                'cancelled' => $cancelled,
                'policy_number' => $policyNumber,
                'at_formatted' => now()->timezone('Europe/Lisbon')->format('d-m-Y H:i'),
                'detail_url' => route('proposal.review-insurance-specific', ['id' => $proposal->id]),
            ], $proposal);
        } catch (\Throwable $e) {
            Log::warning('insurance_contact_refused_all não enviado', ['proposal_id' => $proposal->id, 'error' => $e->getMessage()]);
        }
    }
}
