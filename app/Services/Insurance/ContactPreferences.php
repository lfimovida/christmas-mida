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

        $record = fn () => ClientContactConsent::record(
            $holder,
            [ClientContactConsent::CHANNEL_EMAIL => $email, ClientContactConsent::CHANNEL_WHATSAPP => $whatsapp],
            ClientContactConsent::SOURCE_CLIENT_PAGE,
            $questions,
            null,
            $request->ip(),
            $request->userAgent(),
        );

        if (! $none) {
            $record();

            return ['cancelled' => false];
        }

        return ['cancelled' => self::clientRefusedAll($holder, $record)];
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

    /** Final proposal states: a proposal in one of them never changes status here. */
    private const FINAL_STATUSES = ['insurance-cancelled', 'insurance-refused'];

    /**
     * THE rule of whether a confirmed both «Não» cancels this proposal: no
     * policy (a proposal with a policy is never cancelled, active or not)
     * and not in a final status. Used by the cancellation itself and by the
     * public pages, so what the client reads is what will happen.
     */
    private static function cancellable(Proposal $proposal): bool
    {
        if (Policy::where('proposal_id', $proposal->id)->exists()) {
            return false;
        }

        return ! in_array(ProposalStatus::whereKey($proposal->proposal_status_id)->value('slug'), self::FINAL_STATUSES, true);
    }

    /**
     * What the public pages tell the client about their proposal: whether
     * giving up both channels would cancel it, and whether it already is
     * cancelled.
     *
     * @return array{cancellable: bool, cancelled: bool}
     */
    public static function proposalState(Policyholder $holder): array
    {
        $proposal = ($id = $holder->insuranceProposal?->proposal_id) ? Proposal::find($id) : null;
        if ($proposal === null) {
            return ['cancellable' => false, 'cancelled' => false];
        }

        return [
            'cancellable' => self::cancellable($proposal),
            'cancelled' => ProposalStatus::whereKey($proposal->proposal_status_id)->value('slug') === 'insurance-cancelled',
        ];
    }

    /**
     * The client confirmed both «Não». One transaction under the proposal row
     * lock: the answer in force before, the new rows and the cancellation —
     * so two confirmations at once act (and notify) once, and a failed
     * cancellation leaves no «Não» recorded. The notice goes after the commit.
     *
     *  - no policy, not in a final state (cancelled, refused) → cancelled
     *    (system actor, history line) and the team is told;
     *  - a policy → nothing is cancelled; only an ACTIVE policy tells the team
     *    («a apólice mantém-se»), and only when the answer turns into both
     *    «Não» (not on a repeat);
     *  - a final state → nothing changes, nobody is told.
     *
     * @return bool Whether the proposal was cancelled now.
     */
    private static function clientRefusedAll(Policyholder $holder, callable $record): bool
    {
        $proposalId = $holder->insuranceProposal?->proposal_id;
        $cancelledStatusId = ProposalStatus::where('slug', 'insurance-cancelled')->value('id');

        // [cancelled now, notice data or null]
        [$cancelled, $notice] = DB::transaction(function () use ($holder, $record, $proposalId, $cancelledStatusId) {
            // The lock comes before any read (MariaDB snapshot isolation).
            $proposal = $proposalId ? Proposal::whereKey($proposalId)->lockForUpdate()->first() : null;
            $refusedBefore = ClientContactConsent::refusedAll($holder);
            $record();

            if (! $proposal) {
                return [false, null];
            }

            $policies = Policy::where('proposal_id', $proposal->id)->orderByDesc('id')->get();
            if ($policies->isNotEmpty()) {
                $active = $policies->first(fn (Policy $policy) => $policy->isActive());

                return [false, $active && ! $refusedBefore ? ['policy_number' => (string) $active->number] : null];
            }

            if (! $cancelledStatusId || ! self::cancellable($proposal)) {
                return [false, null];
            }

            $proposal->proposal_status_id = $cancelledStatusId;
            $proposal->save();

            ProposalStatusHistory::create([
                'proposal_id' => $proposal->id,
                'proposal_status_id' => $cancelledStatusId,
                'user_id' => null,
                'description' => self::CANCEL_NOTE,
            ]);

            return [true, ['policy_number' => null]];
        });

        if ($notice !== null && ($proposal = Proposal::find($proposalId))) {
            self::notifyTeam($proposal, $holder, $cancelled, $notice['policy_number']);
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
