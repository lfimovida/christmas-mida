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
use Illuminate\Support\Facades\Validator;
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
    /**
     * Both «Não» without the confirmation: what the client is told, per
     * register and per outcome (the proposal is cancelled, or the client only
     * stops getting the notices). The pages show the same sentences.
     */
    public const NONE_MESSAGES = [
        'formal' => [
            'cancels' => 'Tem de escolher pelo menos uma forma de contacto. Se não escolher nenhuma, a sua proposta de seguro será cancelada.',
            'keeps' => 'Se não escolher nenhuma, deixa de receber por email e WhatsApp os avisos sobre o seu seguro.',
        ],
        'informal' => [
            'cancels' => 'Tens de escolher pelo menos uma forma de contacto. Se não escolheres nenhuma, a tua proposta de seguro será cancelada.',
            'keeps' => 'Se não escolheres nenhuma, deixas de receber por email e WhatsApp os avisos sobre o teu seguro.',
        ],
    ];

    public const MISSING_MESSAGES = [
        'formal' => 'Responda às duas perguntas para guardar.',
        'informal' => 'Responde às duas perguntas para confirmar.',
    ];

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

    /** LF-101116 — the NIF asked before both «Não» cancels the proposal. */
    public const NIF_MESSAGES = [
        'formal' => [
            'missing' => 'Indique o seu NIF para confirmar que não quer ser contactado(a) e que a proposta é cancelada.',
            'mismatch' => 'O NIF não confere com o do tomador desta proposta.',
            'unknown' => 'Não temos o NIF do tomador nesta proposta, por isso não a podemos cancelar por aqui. Fale com o seu consultor.',
        ],
        'informal' => [
            'missing' => 'Indica o teu NIF para confirmar que não queres ser contactado(a) e que a proposta é cancelada.',
            'mismatch' => 'O NIF não confere com o do tomador desta proposta.',
            'unknown' => 'Não temos o NIF do tomador nesta proposta, por isso não a podemos cancelar por aqui. Fala com o teu consultor.',
        ],
    ];

    /**
     * Saves the client's answers from a public page: `email`, `whatsapp` and
     * `confirm_none` in $input (the request itself, or the `contact` part of
     * the RGPD page's «Aceito» / «Não aceito»). Both «Não» without
     * `confirm_none` is refused (422) before anything is recorded.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $questions  The exact questions the page showed.
     * @param  'formal'|'informal'  $register
     * @return array{cancelled: bool}
     */
    public static function saveByClient(Policyholder $holder, array $input, Request $request, array $questions, string $register): array
    {
        $missing = self::MISSING_MESSAGES[$register];
        $validated = Validator::make($input, [
            'email' => ['required', 'boolean'],
            'whatsapp' => ['required', 'boolean'],
            'confirm_none' => ['nullable', 'boolean'],
        ], [
            'email.required' => $missing,
            'whatsapp.required' => $missing,
        ])->validate();
        $email = (bool) $validated['email'];
        $whatsapp = (bool) $validated['whatsapp'];
        $none = ! $email && ! $whatsapp;

        if ($none && ! filter_var($validated['confirm_none'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $outcome = self::proposalState($holder)['cancellable'] ? 'cancels' : 'keeps';
            throw ValidationException::withMessages(['contact' => self::NONE_MESSAGES[$register][$outcome]]);
        }

        // LF-101116: both «Não» cancels the proposal (no policy), so, as the
        // RGPD refusal, the link alone is not enough: the holder's NIF too.
        // Checked before anything is recorded; a missing or wrong NIF records
        // nothing. Where nothing would be cancelled, no NIF is asked. The error
        // key is `contact_nif`: the RGPD page's own refusal already uses `nif`.
        if ($none && self::proposalState($holder)['cancellable']) {
            $expected = preg_replace('/\D/', '', (string) $holder->taxpayer_number);
            $supplied = preg_replace('/\D/', '', (string) ($input['nif'] ?? ''));
            // No NIF on file: nothing can prove who answers, so no NIF cancels
            // (a2 LOW, t40); the holder is told to talk to the consultant.
            if ($expected === '') {
                throw ValidationException::withMessages(['contact_nif' => self::NIF_MESSAGES[$register]['unknown']]);
            }
            if ($supplied === '') {
                throw ValidationException::withMessages(['contact_nif' => self::NIF_MESSAGES[$register]['missing']]);
            }
            if (! hash_equals($expected, $supplied)) {
                throw ValidationException::withMessages(['contact_nif' => self::NIF_MESSAGES[$register]['mismatch']]);
            }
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

    /**
     * The team's «Alterar»: the team may never SET both «Não». When the
     * client already chose both (policy case), saving them unchanged records
     * the team's note.
     */
    public static function saveByTeam(Policyholder $holder, Request $request, User $user, bool $email, bool $whatsapp, ?string $note): void
    {
        if (! $email && ! $whatsapp && ! ClientContactConsent::refusedAll($holder)) {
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
     * @return array{cancellable: bool, cancelled: bool, policy_active: bool}
     */
    public static function proposalState(Policyholder $holder): array
    {
        $proposal = ($id = $holder->insuranceProposal?->proposal_id) ? Proposal::find($id) : null;
        if ($proposal === null) {
            return ['cancellable' => false, 'cancelled' => false, 'policy_active' => false];
        }

        return [
            'cancellable' => self::cancellable($proposal),
            'cancelled' => self::isCancelled($proposal),
            // The client already has a policy: the pages speak of «o teu seguro», not «a tua proposta».
            'policy_active' => Policy::where('proposal_id', $proposal->id)->whereNull('cancel_date')->exists(),
        ];
    }

    public static function isCancelled(Proposal $proposal): bool
    {
        return ProposalStatus::whereKey($proposal->proposal_status_id)->value('slug') === 'insurance-cancelled';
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

        // [cancelled now, notice data or null]
        [$cancelled, $notice] = DB::transaction(function () use ($holder, $record, $proposalId) {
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

            if (! self::cancelLocked($proposal, self::CANCEL_NOTE)) {
                return [false, null];
            }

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

    /**
     * THE automatic cancellation of an insurance proposal from a public page
     * (LF-1773): the client refused every contact channel, or a person refused
     * or withdrew the RGPD consent. Call it inside a transaction, with
     * $proposal read under `lockForUpdate()` before anything else. System
     * actor, one history line; idempotent — a proposal with a policy or in a
     * final status is left as it is.
     *
     * @return bool Whether the proposal was cancelled now.
     */
    public static function cancelLocked(Proposal $proposal, string $note): bool
    {
        $cancelledStatusId = ProposalStatus::where('slug', 'insurance-cancelled')->value('id');
        if (! $cancelledStatusId || ! self::cancellable($proposal)) {
            return false;
        }

        $proposal->proposal_status_id = $cancelledStatusId;
        $proposal->save();

        ProposalStatusHistory::create([
            'proposal_id' => $proposal->id,
            'proposal_status_id' => $cancelledStatusId,
            'user_id' => null,
            'description' => $note,
        ]);

        return true;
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
                'detail_url' => route('proposal.review-insurance-specific', ['id' => $proposal->id, 'tab' => 'comunicacoes']),
            ], $proposal);
        } catch (\Throwable $e) {
            Log::warning('insurance_contact_refused_all não enviado', ['proposal_id' => $proposal->id, 'error' => $e->getMessage()]);
        }
    }
}
