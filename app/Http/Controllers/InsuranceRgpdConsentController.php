<?php

namespace App\Http\Controllers;

use App\Models\ClientContactConsent;
use App\Models\InsuranceRgpdConsent;
use App\Models\InsuredPerson;
use App\Models\Policyholder;
use App\Models\Proposal;
use App\Services\EmailNotificationService;
use App\Services\Insurance\ContactPreferences;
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
 * A recusa e a retirada só bloqueiam a leitura automática do CC e avisam o
 * criador e o responsável (P3): não mudam o estado da proposta nem apagam
 * dados. Com INSURANCE_RGPD_CONSENT_ENABLED desligado a página não existe (404).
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

        // Os dados só viajam quando a página os mostra (pendente e recibo).
        $data = $state === 'rejected' ? null : [
            'name' => $consent->client_name ?? $person?->name,
            // dd/mm/aaaa, as the rest of the platform shows a date to a person.
            'birth_date' => self::displayDate($person?->getRawOriginal('birth_date')),
            'email' => $consent->client_email,
            'documents' => 'Cartão de Cidadão',
        ];

        $proposal?->loadProposalDetails();

        return Inertia::render('Public/InsuranceRgpdConsent', [
            'state' => $state,
            'token' => $consent->token,
            'clientName' => $state === 'rejected' ? null : $consent->client_name,
            'data' => $data,
            'insuranceType' => $state === 'rejected' ? null : $proposal?->proposalDetails?->insuranceType?->name,
            // Who processes the data on an insurance proposal: the insurance
            // agent (ASF), not the credit intermediary (BdP) — single source in
            // config/credit_intermediary.php.
            'entity' => config('credit_intermediary.insurance_agent_entity'),
            // LF-1773 — the emission wizard already read this person's CC (date
            // and the consultant who declared the authorisation), or null.
            'ccRead' => $this->ccReadFor($consent, $state),
            'signedAt' => $consent->signed_at?->toIso8601String(),
            'rejectedAt' => $consent->rejected_at?->toIso8601String(),
            // LF-1773 — «Como prefere ser contactado?», on the holder's page
            // only and in every state, independent of the RGPD answer.
            'contact' => $this->contactSection($consent),
            // LF-1773 — a cancelled proposal: nothing to answer (any person of it).
            'proposalCancelled' => $this->proposalCancelled($consent),
        ]);
    }

    /** @return array{date: string, consultant: ?string}|null */
    private function ccReadFor(InsuranceRgpdConsent $consent, string $state): ?array
    {
        $read = $consent->emissionCcRead();
        // A refused page shows no data: the date only.
        if ($read !== null && $state === 'rejected') {
            $read['consultant'] = null;
        }

        return $read;
    }

    /** @return array<string, mixed>|null */
    private function contactSection(InsuranceRgpdConsent $consent): ?array
    {
        $holder = $this->contactHolder($consent);
        if ($holder === null) {
            return null;
        }
        // Client pages record both channels together: the newest WhatsApp row tells who answered last.
        $latest = ClientContactConsent::latestRowsFor($holder)[ClientContactConsent::CHANNEL_WHATSAPP];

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
            'clientAnsweredAt' => $latest?->source === ClientContactConsent::SOURCE_CLIENT_PAGE
                ? $latest->created_at?->timezone('Europe/Lisbon')->format('d/m/Y H:i')
                : null,
        ];
    }

    /** The policyholder of this consent, when the contact section applies (flag on, holder's token). */
    private function contactHolder(InsuranceRgpdConsent $consent): ?Policyholder
    {
        if (! ClientContactConsent::insuranceEnabled() || ! $consent->policyholder_id) {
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

        $result = ContactPreferences::saveByClient($holder, $request->input('contact'), $request, ClientContactConsent::CLIENT_QUESTIONS_FORMAL, 'formal');
        session()->flash('insurance_rgpd_contact_saved_at', now()->timezone('Europe/Lisbon')->format('d/m/Y H:i'));
        session()->flash('insurance_rgpd_contact_cancelled', $result['cancelled']);
    }

    /**
     * LF-1773 — the proposal of this request is cancelled: the person no
     * longer needs to answer (withdrawing a signed consent stays possible).
     * Behind INSURANCE_CONTACT_CONSENT_ENABLED, like the rest of LF-1773.
     */
    private function proposalCancelled(InsuranceRgpdConsent $consent): bool
    {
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

        $request->validate(['terms_accepted' => ['accepted']], [
            'terms_accepted.accepted' => 'Tem de aceitar o tratamento dos seus dados para avançar.',
        ]);
        $this->saveContactAlongside($request, $consent);
        if ($this->proposalCancelled($consent)) {
            return redirect()->route('public.insurance-rgpd.show', ['token' => $consent->token]);
        }

        $accepted = DB::transaction(function () use ($consent, $request) {
            // Leitura corrente com lock: uma recusa que entrou entretanto não é pisada.
            $fresh = InsuranceRgpdConsent::whereKey($consent->id)->lockForUpdate()->first();
            if (! $fresh || ! $fresh->isPending() || $fresh->superseded_at !== null) {
                return false;
            }
            $fresh->update([
                'signed_at' => now(),
                'signed_ip' => $request->ip(),
                'signed_user_agent' => substr((string) $request->userAgent(), 0, 255),
            ]);

            return true;
        });

        if ($accepted) {
            $consent->refresh();
            if ($proposal = Proposal::find($consent->proposal_id)) {
                InsuranceRgpdConsent::logHistory($proposal, null, InsuranceRgpdConsent::roleOf($proposal, $consent).' assinou o consentimento RGPD');
            }
        }

        return redirect()->route('public.insurance-rgpd.show', ['token' => $consent->token]);
    }

    public function reject(Request $request, string $token)
    {
        $consent = $this->consentForToken($token);
        if ($this->proposalCancelled($consent)) {
            return redirect()->route('public.insurance-rgpd.show', ['token' => $consent->token]);
        }
        $this->saveContactAlongside($request, $consent);
        if ($this->proposalCancelled($consent)) {
            return redirect()->route('public.insurance-rgpd.show', ['token' => $consent->token]);
        }

        $rejected = $this->recordRejection($consent, $request, withdrawal: false);
        if ($rejected) {
            $this->notifyInternally($consent->fresh(), withdrawn: false);
        }

        return redirect()->route('public.insurance-rgpd.show', ['token' => $consent->token]);
    }

    /** Depois de assinar: o mesmo registo (rejected_at por cima de signed_at), idempotente. */
    public function withdraw(Request $request, string $token)
    {
        $consent = $this->consentForToken($token);
        abort_unless($consent->isSigned() || $consent->isWithdrawn(), 404);

        // Como no crédito e no imobiliário (LF-252): só o token não chega para
        // retirar; pede-se o NIF da pessoa deste consentimento.
        $validated = $request->validate(
            ['nif' => ['required', 'string', 'max:20']],
            ['nif.required' => 'Indique o seu NIF para confirmar a retirada.']
        );
        $expected = preg_replace('/\D/', '', (string) $this->person($consent)?->taxpayer_number);
        $supplied = preg_replace('/\D/', '', (string) $validated['nif']);
        if ($expected === '' || ! hash_equals($expected, $supplied)) {
            return back()->withErrors(['nif' => 'O NIF não confere com o da pessoa deste consentimento.']);
        }

        $withdrawn = $this->recordRejection($consent, $request, withdrawal: true);
        if ($withdrawn) {
            $this->notifyInternally($consent->fresh(), withdrawn: true);
        }

        return redirect()->route('public.insurance-rgpd.show', ['token' => $consent->token]);
    }

    private function recordRejection(InsuranceRgpdConsent $consent, Request $request, bool $withdrawal): bool
    {
        return DB::transaction(function () use ($consent, $request, $withdrawal) {
            $fresh = InsuranceRgpdConsent::whereKey($consent->id)->lockForUpdate()->first();
            if (! $fresh || $fresh->rejected_at !== null || $fresh->superseded_at !== null) {
                return false;
            }
            // Recusar é antes de assinar; retirar é depois.
            if ($withdrawal !== ($fresh->signed_at !== null)) {
                return false;
            }
            $fresh->update([
                'rejected_at' => now(),
                'rejected_ip' => $request->ip(),
                'rejected_user_agent' => substr((string) $request->userAgent(), 0, 255),
            ]);
            if ($proposal = Proposal::find($fresh->proposal_id)) {
                InsuranceRgpdConsent::logHistory(
                    $proposal,
                    null,
                    InsuranceRgpdConsent::roleOf($proposal, $fresh).($withdrawal ? ' retirou o consentimento RGPD' : ' recusou o consentimento RGPD')
                );
            }

            return true;
        });
    }

    /** Email interno ao criador e ao responsável, pelas Definições de Email. */
    private function notifyInternally(InsuranceRgpdConsent $consent, bool $withdrawn): void
    {
        $proposal = Proposal::find($consent->proposal_id);
        if (! $proposal) {
            return;
        }

        try {
            EmailNotificationService::send('insurance_rgpd_consent_rejected', [
                'client_name' => $consent->client_name,
                // New insurance proposals have no `number`: the id, as the detail page shows it.
                'proposal_number' => $proposal->number ?: 'Nº '.$proposal->id,
                'withdrawn' => $withdrawn,
                'at_formatted' => $consent->rejected_at?->format('d-m-Y H:i'),
                // LF-1773: this person's CC was read in the emission wizard.
                'emission_cc_read' => $consent->emissionCcRead(),
                'detail_url' => route('proposal.review-insurance-specific', ['id' => $proposal->id]),
            ], $proposal);
        } catch (\Throwable $e) {
            Log::warning('insurance_rgpd_consent_rejected não enviado', ['consent_id' => $consent->id, 'error' => $e->getMessage()]);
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
