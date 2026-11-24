<?php

namespace App\Http\Controllers;

use App\Models\ClientContactConsent;
use App\Models\InsuranceRgpdConsent;
use App\Models\InsuredPerson;
use App\Models\Policyholder;
use App\Models\Proposal;
use App\Services\EmailNotificationService;
use App\Services\Insurance\ContactPreferences;
use App\Services\Insurance\InsuranceRgpdErasure;
use App\Support\HolderIdentity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Página pública do consentimento RGPD de uma pessoa numa proposta de SEGURO
 * (LF-1113 fase 1b) — /publico/rgpd-seguro/{token}. Mostrar, aceitar, recusar
 * e retirar depois de aceitar.
 *
 * A recusa e a retirada bloqueiam a leitura automática do CC e avisam o
 * criador e o responsável (P3). LF-1773 (19/11): sem apólice, cancelam também
 * a proposta e apagam os seus dados (InsuranceRgpdErasure); com apólice, só o
 * P3. Com INSURANCE_RGPD_CONSENT_ENABLED desligado a página não existe (404).
 */
class InsuranceRgpdConsentController extends Controller
{
    /**
     * Um token que não existe, um pedido substituído sem decisão e o interruptor
     * desligado respondem todos o mesmo: 404 público, sem dados.
     */
    private function consentForToken(string $token): InsuranceRgpdConsent
    {
        abort_unless(InsuranceRgpdConsent::enabled(), 404);
        $consent = InsuranceRgpdConsent::where('token', $token)->firstOrFail();
        abort_if($consent->superseded_at !== null && $consent->signed_at === null, 404);

        return $consent;
    }

    public function show(string $token): Response
    {
        $consent = $this->consentForToken($token);

        $state = match (true) {
            $consent->isWithdrawn() => 'withdrawn',
            $consent->isRejected(), $consent->superseded_at !== null => 'rejected',
            $consent->isSigned() => 'accepted',
            default => 'pending',
        };

        $proposal = Proposal::find($consent->proposal_id);
        $person = $this->person($consent);
        // LF-1773 — this proposal's data was erased after a refusal or withdrawal, or is about to be.
        $erased = InsuranceRgpdErasure::erasedConsent($consent);
        $erasurePending = $proposal !== null && ! $erased && InsuranceRgpdErasure::pending($proposal);

        // Os dados só viajam quando a página os mostra (pendente e recibo).
        $hidden = $state === 'rejected' || $erased || InsuranceRgpdErasure::anonymisedConsent($consent);
        $data = $hidden ? null : [
            'name' => $consent->client_name ?? $person?->name,
            // dd/mm/aaaa, as the rest of the platform shows a date to a person.
            'birth_date' => self::displayDate($person?->getRawOriginal('birth_date')),
            'email' => $consent->client_email,
            // LF-1925: the person's own identity document, as the wizard recorded it
            // (HolderIdentity, the credit page's rule: nothing recorded = CC).
            'documents' => HolderIdentity::label($person?->identity_document_type),
        ];
        $ccRead = $this->ccReadFor($consent, $state);

        $proposal?->loadProposalDetails();

        return Inertia::render('Public/InsuranceRgpdConsent', [
            'state' => $state,
            'token' => $consent->token,
            'clientName' => $hidden ? null : $consent->client_name,
            'data' => $data,
            'insuranceType' => $state === 'rejected' ? null : $proposal?->proposalDetails?->insuranceType?->name,
            // Who processes the data on an insurance proposal: the insurance
            // agent (ASF), not the credit intermediary (BdP) — single source in
            // config/credit_intermediary.php.
            'entity' => config('credit_intermediary.insurance_agent_entity'),
            // LF-1773 — the emission wizard already read this person's CC (date
            // and the consultant who declared the authorisation), or null.
            'ccRead' => $ccRead,
            // LF-1925: the automatic reading only reads a CC — the notice is for a CC
            // person only; a wizard reading means the document was a CC.
            'ccReadable' => ! $hidden && ($ccRead !== null || HolderIdentity::isCc($person?->identity_document_type)),
            'signedAt' => $consent->signed_at?->toIso8601String(),
            'rejectedAt' => $consent->rejected_at?->toIso8601String(),
            // LF-1773 — «Como prefere ser contactado?», on the holder's page
            // only and in every state, independent of the RGPD answer.
            'contact' => $this->contactSection($consent),
            // LF-1773 — a cancelled proposal: nothing to answer (any person of it).
            // Who refused or withdrew reads the erasure in their own answer instead.
            'proposalCancelled' => $this->proposalCancelled($consent) && ! (($erased || $erasurePending) && in_array($state, ['rejected', 'withdrawn'], true)),
            'erasurePending' => $erasurePending,
            // LF-1773 — refusing or withdrawing cancels the proposal and erases its data (no policy).
            'refusalErases' => $proposal !== null && ! $erased && ! $erasurePending && InsuranceRgpdErasure::applies($proposal),
            'erased' => $erased,
            // LF-1773 (B): every product's wizard asks each insured person for
            // weight, height and health questions (PersonRequest), never the
            // holder who is not insured.
            'healthData' => $consent->insured_person_id !== null || $this->holderIsInsured($consent, $proposal),
            // LF-1773 (D): deleted | pending | none — what happened to the CC copy.
            'ccReadContested' => $consent->emission_cc_read_contested_at !== null ? $consent->contestCopyState() : null,
            // U6: with a policy a refusal keeps it in force.
            'hasPolicy' => $proposal !== null && \App\Models\Policy::where('proposal_id', $proposal->id)->exists(),
            // LF-101106 — only a policy in force is «mantém-se em vigor»; an annulled one (cancel_date
            // set, the contact page's `policy_active` rule) changes the wording, never what is erased.
            'policyActive' => $proposal !== null && \App\Models\Policy::where('proposal_id', $proposal->id)->whereNull('cancel_date')->exists(),
        ]);
    }

    private function holderIsInsured(InsuranceRgpdConsent $consent, ?Proposal $proposal): bool
    {
        if (! $consent->policyholder_id || ! $proposal) {
            return false;
        }

        return (bool) (InsuranceRgpdConsent::peopleFor($proposal)
            ->first(fn (array $p) => $p['type'] === InsuranceRgpdConsent::PERSON_POLICYHOLDER && $p['id'] === (int) $consent->policyholder_id)['covers_insured_id'] ?? false);
    }

    /** @return array{date: string, consultant: ?string}|null */
    private function ccReadFor(InsuranceRgpdConsent $consent, string $state): ?array
    {
        $read = $consent->emissionCcRead();
        if ($read === null) {
            return null;
        }
        // A refused page shows no data: the date only.
        if ($state === 'rejected') {
            $read['consultant'] = null;
        }
        // The CC copy uploaded in the wizard's CC step stays with the proposal (C, 19/11).
        $read['copyKept'] = $consent->ccDocuments()->exists();

        return $read;
    }

    /** @return array<string, mixed>|null */
    private function contactSection(InsuranceRgpdConsent $consent): ?array
    {
        $holder = $this->contactHolder($consent);
        if ($holder === null) {
            return null;
        }

        return [
            ...ContactPreferences::maskedContact($holder),
            'questions' => ClientContactConsent::CLIENT_QUESTIONS_FORMAL,
            // The answer in force; email counts as «Sim» until the client answers.
            'answers' => ClientContactConsent::startingAnswersFor($holder),
            'savedAt' => session('insurance_rgpd_contact_saved_at'),
            'proposalCancelled' => (bool) session('insurance_rgpd_contact_cancelled', false),
            // Whether both «Não» would cancel the proposal, and whether it already is cancelled.
            'proposalState' => ContactPreferences::proposalState($holder),
            // The client's last own answer, for the lasting summary («Preferências registadas em …»).
            'clientAnsweredAt' => ClientContactConsent::latestClientAnswer($holder)?->created_at?->timezone('Europe/Lisbon')->format('d/m/Y H:i'),
        ];
    }

    /** The policyholder of this consent, when the contact section applies (flag on, holder's token). */
    private function contactHolder(InsuranceRgpdConsent $consent): ?Policyholder
    {
        // An erased (or about to be erased) proposal has no contact answers to show or record.
        if (! ClientContactConsent::insuranceEnabled() || ! $consent->policyholder_id || InsuranceRgpdErasure::erasedConsent($consent)
            || (($p = Proposal::find($consent->proposal_id)) && InsuranceRgpdErasure::pending($p))
            // U8: a cancelled proposal has no contact preferences to set — except
            // right after the answer that cancelled it, so its confirmation shows.
            || ($p && ContactPreferences::isCancelled($p) && ! session()->has('insurance_rgpd_contact_saved_at'))) {
            return null;
        }

        return Policyholder::find($consent->policyholder_id);
    }

    /** LF-1773 — the holder saves how they prefer to be contacted (own button, any RGPD state). */
    public function updateContact(Request $request, string $token)
    {
        $consent = $this->consentForToken($token);
        $holder = $this->contactHolder($consent);
        abort_if($holder === null, 404);

        $result = ContactPreferences::saveByClient($holder, $request->all(), $request, ClientContactConsent::CLIENT_QUESTIONS_FORMAL, 'formal');

        return redirect()
            ->route('public.insurance-rgpd.show', ['token' => $consent->token])
            ->with('insurance_rgpd_contact_saved_at', now()->timezone('Europe/Lisbon')->format('d/m/Y H:i'))
            ->with('insurance_rgpd_contact_cancelled', $result['cancelled']);
    }

    /**
     * LF-1773 — «Aceito» / «Não aceito» also carry the contact section's
     * answers when the holder changed them (`contact`), saved through the same
     * rules as «Guardar preferências», before the RGPD answer.
     */
    private function saveContactAlongside(Request $request, InsuranceRgpdConsent $consent): void
    {
        $holder = $this->contactHolder($consent);
        if ($holder === null || ! is_array($request->input('contact'))) {
            return;
        }
        // LF-1923: answers the holder left untouched may come from a stale page (another tab, the back button).
        if ($request->boolean('contact.unchanged') && ! $this->unchangedContactStillApplies($consent, $holder, $request->input('contact'))) {
            return;
        }

        $result = ContactPreferences::saveByClient($holder, $request->input('contact'), $request, ClientContactConsent::CLIENT_QUESTIONS_FORMAL, 'formal');
        session()->flash('insurance_rgpd_contact_saved_at', now()->timezone('Europe/Lisbon')->format('d/m/Y H:i'));
        session()->flash('insurance_rgpd_contact_cancelled', $result['cancelled']);
    }

    /**
     * LF-1923 — «Aceito» with the section untouched sends the answers the page
     * started from. They count as the holder's own only while the consent is
     * still pending, they are still the answers in force, and the latest answer
     * is not already the holder's (ClientContactConsent::latestClientAnswer, as `clientAnsweredAt`).
     *
     * @param  array<string, mixed>  $contact
     */
    private function unchangedContactStillApplies(InsuranceRgpdConsent $consent, Policyholder $holder, array $contact): bool
    {
        $fresh = InsuranceRgpdConsent::find($consent->id);
        if (! $fresh || ! $fresh->isPending() || $fresh->superseded_at !== null) {
            return false;
        }
        $sent = [
            ClientContactConsent::CHANNEL_EMAIL => filter_var($contact['email'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
            ClientContactConsent::CHANNEL_WHATSAPP => filter_var($contact['whatsapp'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
        ];
        // Both «Não» never travel untouched: that state already came from the holder.
        if (in_array(null, $sent, true) || ! in_array(true, $sent, true)) {
            return false;
        }
        return ClientContactConsent::startingAnswersFor($holder) === $sent
            && ClientContactConsent::latestClientAnswer($holder) === null;
    }

    /**
     * LF-1773 — the proposal of this request is cancelled: the person no
     * longer needs to answer (withdrawing a signed consent stays possible).
     * Behind INSURANCE_CONTACT_CONSENT_ENABLED, like the rest of LF-1773.
     */
    private function proposalCancelled(InsuranceRgpdConsent $consent): bool
    {
        // Cancelled after an RGPD refusal, erased or about to be (RGPD flag alone).
        if (InsuranceRgpdErasure::erasedConsent($consent)) {
            return true;
        }
        if (($p = Proposal::find($consent->proposal_id)) && InsuranceRgpdErasure::pending($p)) {
            return true;
        }
        if (! ClientContactConsent::insuranceEnabled()) {
            return false;
        }
        $proposal = Proposal::find($consent->proposal_id);

        return $proposal !== null && ContactPreferences::isCancelled($proposal);
    }

    public function accept(Request $request, string $token)
    {
        $consent = $this->consentForToken($token);
        if ($this->proposalCancelled($consent)) {
            return redirect()->route('public.insurance-rgpd.show', ['token' => $consent->token]);
        }

        // LF-1773 (D): after a wizard reading, the person confirms or contests it (required).
        $hadRead = $consent->emission_cc_read_at !== null;
        $request->validate([
            'terms_accepted' => ['accepted'],
            'cc_read_answer' => $hadRead ? ['required', 'in:confirm,contest'] : ['prohibited'],
        ], [
            'terms_accepted.accepted' => 'Tem de aceitar o tratamento dos seus dados para avançar.',
            'cc_read_answer.required' => 'Indique se autorizou a leitura do seu Cartão de Cidadão.',
            'cc_read_answer.in' => 'Indique se autorizou a leitura do seu Cartão de Cidadão.',
        ]);
        $contest = $hadRead && $request->input('cc_read_answer') === 'contest';
        $this->saveContactAlongside($request, $consent);
        if ($this->proposalCancelled($consent)) {
            return redirect()->route('public.insurance-rgpd.show', ['token' => $consent->token]);
        }

        $accepted = DB::transaction(function () use ($consent, $request, $hadRead, $contest) {
            // Leitura corrente com lock: uma recusa que entrou entretanto não é pisada.
            $fresh = InsuranceRgpdConsent::whereKey($consent->id)->lockForUpdate()->first();
            if (! $fresh || ! $fresh->isPending() || $fresh->superseded_at !== null) {
                return false;
            }
            $fresh->update([
                'signed_at' => now(),
                // LF-1925: «Aceito» covers the automatic CC reading; contesting the wizard reading blocks it.
                'emission_cc_read_contested_at' => $contest ? now() : null,
                'signed_ip' => $request->ip(),
                'signed_user_agent' => substr((string) $request->userAgent(), 0, 255),
            ]);

            return true;
        });

        if ($accepted) {
            $consent->refresh();
            if ($proposal = Proposal::find($consent->proposal_id)) {
                InsuranceRgpdConsent::logHistory($proposal, null, InsuranceRgpdConsent::roleOf($proposal, $consent).' assinou o consentimento RGPD');
                if ($contest) {
                    $this->contestEmissionRead($proposal, $consent);
                }
            }
        }

        return redirect()->route('public.insurance-rgpd.show', ['token' => $consent->token]);
    }

    /**
     * LF-1773 (D) — the person says they did not authorise the emission
     * wizard's CC reading: their CC copies are purged as in the RGPD erasure
     * (file deleted with the return value checked, row kept blanked; a refused
     * delete leaves the row unpurged and logged), a history line by role, and
     * the declaring consultant and the assigned user are told. The proposal
     * goes on. Runs once: accept() records only a pending consent.
     */
    private function contestEmissionRead(Proposal $proposal, InsuranceRgpdConsent $consent): void
    {
        $role = InsuranceRgpdConsent::roleOf($proposal, $consent);
        InsuranceRgpdConsent::logHistory($proposal, null, $role.' diz que não autorizou a leitura do CC feita na emissão');

        // U1: record exactly what goes (ids and paths, no personal data), then remove it.
        $copies = $consent->ccDocuments()->whereNotNull('path')->get(['id', 'path'])
            ->map(fn ($doc) => ['id' => (int) $doc->id, 'path' => (string) $doc->path])->values()->all();
        $consent->forceFill(['contested_cc_copies' => ['had' => $copies !== [], 'pending' => $copies]])->save();
        $consent->purgeContestedCopies();

        $read = $consent->emissionCcRead();
        try {
            $sent = EmailNotificationService::send('insurance_cc_read_contested', [
                'person' => $consent->client_name,
                'alert' => InsuranceRgpdConsent::contestAlert((string) ($consent->client_name ?: $role), $read['consultant'] ?? null, $read['date'] ?? null, $consent->contestCopyState()),
                'proposal_number' => $proposal->number ?: 'Nº '.$proposal->id,
                'at_formatted' => $consent->emission_cc_read_contested_at?->timezone('Europe/Lisbon')->format('d-m-Y H:i'),
                'detail_url' => route('proposal.review-insurance-specific', ['id' => $proposal->id, 'tab' => 'pessoas']),
            ], $proposal);
            $this->reportUnsentNotice('insurance_cc_read_contested', $sent, $consent);
        } catch (\Throwable $e) {
            Log::warning('insurance_cc_read_contested não enviado', ['consent_id' => $consent->id, 'error' => $e->getMessage()]);
            report($e);
        }
    }

    public function reject(Request $request, string $token)
    {
        $consent = $this->consentForToken($token);
        if ($this->repeatedAnswer($consent)) {
            return redirect()->route('public.insurance-rgpd.show', ['token' => $consent->token]);
        }
        // W5 (19/11): a cancelled proposal still takes a refusal — it requests
        // the erasure (no policy) without cancelling again. Only an erased one
        // (or one whose rows the erasure already anonymised) has nothing left.
        if (InsuranceRgpdErasure::erasedConsent($consent) || InsuranceRgpdErasure::anonymisedConsent($consent)) {
            return redirect()->route('public.insurance-rgpd.show', ['token' => $consent->token]);
        }
        // MED-1 (20/11): the refusal cancels the proposal and requests the
        // erasure, so the link alone is not enough — the person's NIF, as in
        // the withdrawal. A missing or wrong NIF records nothing (no contact
        // answers either).
        if ($mismatch = $this->nifMismatch($request, $consent, 'Indique o seu NIF para confirmar que não aceita.')) {
            return $mismatch;
        }
        // Both «Não» in the contact answers may cancel the proposal right here:
        // the refusal is still recorded (and the erasure requested) below.
        $this->saveContactAlongside($request, $consent);

        $this->answer($consent, $request, withdrawal: false);

        return redirect()->route('public.insurance-rgpd.show', ['token' => $consent->token]);
    }

    /** Depois de assinar: o mesmo registo (rejected_at por cima de signed_at), idempotente. */
    public function withdraw(Request $request, string $token)
    {
        $consent = $this->consentForToken($token);
        abort_unless($consent->isSigned() || $consent->isWithdrawn(), 404);
        // Before the NIF: an erased proposal no longer has it (as credit's ALREADY_WITHDRAWN).
        if ($this->repeatedAnswer($consent) || InsuranceRgpdErasure::anonymisedConsent($consent)) {
            return redirect()->route('public.insurance-rgpd.show', ['token' => $consent->token]);
        }

        // Como no crédito e no imobiliário (LF-252): só o token não chega para
        // retirar; pede-se o NIF da pessoa deste consentimento.
        if ($mismatch = $this->nifMismatch($request, $consent, 'Indique o seu NIF para confirmar a retirada.')) {
            return $mismatch;
        }

        $this->answer($consent, $request, withdrawal: true);

        return redirect()->route('public.insurance-rgpd.show', ['token' => $consent->token]);
    }

    /**
     * The NIF of this consent's person, required before a refusal or a
     * withdrawal (digits only, compared in constant time). Null when it
     * matches; otherwise the redirect back with the error on `nif`. A person
     * without a NIF on file never matches. A missing NIF throws the usual
     * validation redirect with $missingMessage.
     */
    private function nifMismatch(Request $request, InsuranceRgpdConsent $consent, string $missingMessage): ?RedirectResponse
    {
        $validated = $request->validate(
            ['nif' => ['required', 'string', 'max:20']],
            ['nif.required' => $missingMessage]
        );
        $expected = preg_replace('/\D/', '', (string) $this->person($consent)?->taxpayer_number);
        $supplied = preg_replace('/\D/', '', (string) $validated['nif']);
        if ($expected === '' || ! hash_equals($expected, $supplied)) {
            return back()->withErrors(['nif' => 'O NIF não confere com o da pessoa deste consentimento.']);
        }

        return null;
    }

    /**
     * LF-1773 — the same refusal or withdrawal again (a second click, a
     * replay): nothing new is recorded or sent.
     */
    private function repeatedAnswer(InsuranceRgpdConsent $consent): bool
    {
        if (! $consent->isRejected()) {
            return false;
        }
        return true;
    }

    /** Records the refusal or withdrawal (the erasure waits for the team's confirmation on the card), then tells the team. */
    private function answer(InsuranceRgpdConsent $consent, Request $request, bool $withdrawal): void
    {
        $result = $this->recordRejection($consent, $request, $withdrawal);
        if ($result === null) {
            return;
        }
        $this->notifyInternally($consent->fresh(), $withdrawal, $result['role'], $result['erase'], $result['cancelled']);
    }

    /**
     * One transaction under the proposal row lock (taken before any read, as
     * the other writers of the proposal): the answer on the consent and, when
     * the erasure applies (no policy), the automatic cancellation through the
     * one path that cancels an insurance proposal from a public page.
     *
     * @return array{role: string, erase: bool, cancelled: bool}|null null when nothing was recorded
     */
    private function recordRejection(InsuranceRgpdConsent $consent, Request $request, bool $withdrawal): ?array
    {
        return DB::transaction(function () use ($consent, $request, $withdrawal) {
            $proposal = Proposal::whereKey($consent->proposal_id)->lockForUpdate()->first();
            $fresh = InsuranceRgpdConsent::whereKey($consent->id)->lockForUpdate()->first();
            if (! $fresh || $fresh->rejected_at !== null || $fresh->superseded_at !== null) {
                return null;
            }
            // Recusar é antes de assinar; retirar é depois.
            if ($withdrawal !== ($fresh->signed_at !== null)) {
                return null;
            }
            $fresh->update([
                'rejected_at' => now(),
                'rejected_ip' => $request->ip(),
                'rejected_user_agent' => substr((string) $request->userAgent(), 0, 255),
            ]);
            if (! $proposal) {
                return ['role' => 'Uma pessoa', 'erase' => false, 'cancelled' => false];
            }

            $role = InsuranceRgpdConsent::roleOf($proposal, $fresh);
            $erase = InsuranceRgpdErasure::applies($proposal);
            $cancelled = $erase && ContactPreferences::cancelLocked($proposal, InsuranceRgpdErasure::cancelNote($role, $withdrawal));
            if ($erase) {
                // The team confirms on the card whether it was with Real Vida, then erases (A, 19/11).
                InsuranceRgpdErasure::request($proposal);
            }
            // The cancellation line already says who refused; otherwise today's line.
            if (! $cancelled) {
                InsuranceRgpdConsent::logHistory($proposal, null, $role.($withdrawal ? ' retirou o consentimento RGPD' : ' recusou o consentimento RGPD'));
            }

            return ['role' => $role, 'erase' => $erase, 'cancelled' => $cancelled];
        });
    }

    /** Email interno ao criador e ao responsável, pelas Definições de Email. */
    private function notifyInternally(InsuranceRgpdConsent $consent, bool $withdrawn, string $role, bool $erased, bool $cancelled): void
    {
        $proposal = Proposal::find($consent->proposal_id);
        if (! $proposal) {
            return;
        }

        try {
            $sent = EmailNotificationService::send('insurance_rgpd_consent_rejected', [
                // After the erasure the notice names the person by role only, as
                // credit's (LF-100375): the email log and the bell outlive it.
                'client_name' => $erased ? $role : $consent->client_name,
                'erased' => $erased,
                'cancelled' => $cancelled,
                // New insurance proposals have no `number`: the id, as the detail page shows it.
                'proposal_number' => $proposal->number ?: 'Nº '.$proposal->id,
                'withdrawn' => $withdrawn,
                'at_formatted' => $consent->rejected_at?->format('d-m-Y H:i'),
                // LF-1773: this person's CC was read in the emission wizard.
                'emission_cc_read' => $consent->emissionCcRead(),
                'detail_url' => route('proposal.review-insurance-specific', ['id' => $proposal->id, 'tab' => 'pessoas']),
            ], $proposal);
            $this->reportUnsentNotice('insurance_rgpd_consent_rejected', $sent, $consent);
        } catch (\Throwable $e) {
            Log::warning('insurance_rgpd_consent_rejected não enviado', ['consent_id' => $consent->id, 'error' => $e->getMessage()]);
            report($e);
        }
    }

    /**
     * LF-101093 — an internal notice whose email did not go out (the bell is
     * written before the email, BaseNotification::via, so it stays) reaches
     * the error tracker. A type switched off in Admin → Definições de Email is
     * a choice, not a failure. No personal data in the message.
     */
    private function reportUnsentNotice(string $typeKey, bool $sent, InsuranceRgpdConsent $consent): void
    {
        if (! $sent && EmailNotificationService::isEnabled($typeKey)) {
            report(new \RuntimeException("Insurance RGPD internal notice {$typeKey} did not go out (consent {$consent->id}, proposal {$consent->proposal_id})"));
        }
    }

    private static function displayDate(?string $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        try {
            return \Carbon\Carbon::parse($raw)->format('d/m/Y');
        } catch (\Throwable) {
            return $raw;
        }
    }

    /** A pessoa do consentimento (a do tomador também cobre a 1.ª pessoa segura). */
    private function person(InsuranceRgpdConsent $consent): Policyholder|InsuredPerson|null
    {
        return $consent->policyholder_id
            ? Policyholder::find($consent->policyholder_id)
            : ($consent->insured_person_id ? InsuredPerson::find($consent->insured_person_id) : null);
    }
}
