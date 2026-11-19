<?php

namespace App\Services\Insurance;

use App\Models\ClientContactConsent;
use App\Models\Document;
use App\Models\InsuranceRgpdConsent;
use App\Models\InsuredPerson;
use App\Models\Policy;
use App\Models\Policyholder;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Services\Mida\MidaFragmentStore;
use App\Services\Mida\MidaPrivateQueries;
use App\Services\Mida\MidaToolEvidence;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * LF-1773 addendum 2 (Ricardo, 19/11/2026) — a person of an insurance proposal
 * refused («Não aceito») or withdrew («Retirar») the insurance RGPD consent
 * while the proposal has no policy: the proposal is cancelled (in the refusal's
 * own transaction, ContactPreferences::cancelLocked) and, once that commits,
 * its personal data is erased here — the insurance mirror of credit's
 * RgpdConsentWithdrawalService, reusing its generic steps.
 *
 * What stays (accountability): the proposal row and its statuses, the system
 * history lines (who refused by role, when, the cancellation), every consent
 * row with its dates, IPs, token and the emission CC-read record, the document
 * rows blanked with `purged_at`, the email/WhatsApp rows without their
 * personal content, and the people rows (anonymised) so the structure holds.
 *
 * Behind INSURANCE_RGPD_CONSENT_ENABLED only; a proposal with a policy is
 * never erased (today's behaviour). Idempotent: every step writes the same
 * placeholders again, so a second click simply runs it again (and retries a
 * file a disk refused to delete). A failure is logged and leaves the proposal
 * cancelled.
 */
final class InsuranceRgpdErasure
{
    public const PLACEHOLDER = RgpdConsentWithdrawalService::PURGED_PLACEHOLDER;

    public const PURGED_EMAIL = 'removido@removido.local';

    /** What replaces a history line the team typed (status notes, corrections with their reason). */
    public const PURGED_HISTORY_NOTE = 'Descrição removida — consentimento RGPD recusado ou retirado.';

    /**
     * History lines written by the platform itself with a user attached (the
     * submission, the RGPD requests sent or resent): fixed text with roles
     * only, so they stay. Lines without a user are system lines and stay too.
     */
    private const SYSTEM_LINES = [
        '/^Submetida para validação$/u',
        '/^Pedidos de consentimento RGPD enviados \(\d+\)$/u',
        '/^Pedido de consentimento RGPD reenviado: (Tomador( e 1\.ª pessoa segura)?|\d+\.ª pessoa segura|uma pessoa)$/u',
    ];

    /** Insurance emails always addressed to the person (their recipient goes whatever the address). */
    private const CLIENT_TYPE_KEYS = ['insurance_rgpd_consent_request', ProposalReceivedMessage::TYPE];

    /** Whether a refusal or withdrawal on this proposal cancels it and erases its data (flag on, no policy). */
    public static function applies(Proposal $proposal): bool
    {
        return InsuranceRgpdConsent::enabled()
            && ! Policy::where('proposal_id', $proposal->id)->exists();
    }

    /** The history line of the automatic cancellation. */
    public static function cancelNote(string $role, bool $withdrawn): string
    {
        return 'Cancelada automaticamente: '.$role.($withdrawn ? ' retirou' : ' recusou').' o consentimento RGPD';
    }

    /** The erasure already ran on this consent's proposal (its consent rows are anonymised, as in credit). */
    public static function erasedConsent(InsuranceRgpdConsent $consent): bool
    {
        return InsuranceRgpdConsent::enabled() && $consent->client_name === self::PLACEHOLDER;
    }

    public static function erased(Proposal $proposal): bool
    {
        return InsuranceRgpdConsent::enabled()
            && InsuranceRgpdConsent::where('proposal_id', $proposal->id)->where('client_name', self::PLACEHOLDER)->exists();
    }

    /**
     * Erases the proposal's personal data. Never throws: a failure is logged
     * (the proposal stays cancelled) and the next click retries.
     */
    public static function erase(Proposal $proposal): void
    {
        if (! self::applies($proposal)) {
            return;
        }

        try {
            [$holders, $insured] = self::people($proposal);
            // Captured BEFORE the anonymisation: the email log, the WhatsApp
            // sweep and the Mida search all need the real values.
            $people = $holders->concat($insured);
            $consentNames = InsuranceRgpdConsent::where('proposal_id', $proposal->id)->pluck('client_name');
            $emails = $people->pluck('email')
                ->merge(InsuranceRgpdConsent::where('proposal_id', $proposal->id)->pluck('client_email'))
                ->map(fn ($e) => mb_strtolower(trim((string) $e)))
                ->filter(fn ($e) => $e !== '' && $e !== mb_strtolower(self::PLACEHOLDER) && $e !== self::PURGED_EMAIL)
                ->unique()->values()->all();
            $phones = $people->pluck('phone_number')->filter(fn ($p) => $p !== self::PLACEHOLDER)->all();
            $midaPlan = self::midaPlan($proposal, $people->pluck('name')->merge($consentNames));

            DB::transaction(function () use ($proposal, $holders, $insured, $emails, $phones) {
                Proposal::whereKey($proposal->id)->lockForUpdate()->first();
                self::anonymiseRecords($proposal, $holders, $insured, $emails, $phones);
            }, 3);

            // Files after the commit: a rolled-back transaction must not leave
            // rows pointing at files that are already gone.
            RgpdConsentWithdrawalService::purgeDocumentRows(Document::ofProcess($proposal));
            if (Document::ofProcess($proposal)->whereNull('purged_at')->whereNotNull('path')->exists()) {
                Log::error('Insurance RGPD erasure: a document file was kept on disk; a later click retries it', ['proposal_id' => $proposal->id]);
            }

            self::applyMidaPlan($midaPlan);
        } catch (Throwable $e) {
            Log::error('Insurance RGPD erasure failed; the proposal stays cancelled', ['proposal_id' => $proposal->id, 'error_class' => $e::class]);
        }
    }

    /** @return array{0: \Illuminate\Support\Collection<int, Policyholder>, 1: \Illuminate\Support\Collection<int, InsuredPerson>} */
    private static function people(Proposal $proposal): array
    {
        $details = DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->pluck('id');

        return [
            Policyholder::whereIn('insurance_proposal_id', $details)->get(),
            InsuredPerson::whereIn('insurance_proposal_id', $details)->get(),
        ];
    }

    private static function anonymiseRecords(Proposal $proposal, $holders, $insured, array $emails, array $phones): void
    {
        $now = now();

        // How they wanted to be contacted: deleted, as credit deletes the marketing opt-ins.
        if ($holders->isNotEmpty()) {
            ClientContactConsent::where('consentable_type', (new Policyholder)->getMorphClass())
                ->whereIn('consentable_id', $holders->pluck('id'))
                ->delete();
            DB::table('insurance_client_email_logs')->whereIn('policyholder_id', $holders->pluck('id'))
                ->update(['recipient_email' => self::PLACEHOLDER, 'reason' => null, 'updated_at' => $now]);
        }

        // Before the people: they are what tells a client row from a staff row.
        RgpdConsentWithdrawalService::purgeEmailLogRows($proposal, $emails, RgpdConsentWithdrawalService::EMAIL_LOG_KEEP_CONTEXT_KEYS, self::CLIENT_TYPE_KEYS);
        RgpdConsentWithdrawalService::anonymiseWhatsAppMessages($proposal, $phones);

        // Rows kept (structure: entity type, relationship, the proposal they
        // belong to); every identifying column blanked. Empty strings where
        // the column is NOT NULL.
        $person = [
            'name' => self::PLACEHOLDER,
            'email' => self::PURGED_EMAIL,
            'phone_number' => self::PLACEHOLDER,
            'taxpayer_number' => '',
            'citizen_card_expiration' => null,
            'place_of_birth' => null,
            'residence_country' => null,
            'address' => '',
            'zip_code' => '',
            'updated_at' => $now,
        ];
        if ($holders->isNotEmpty()) {
            DB::table('policyholders')->whereIn('id', $holders->pluck('id'))->update($person + [
                'citizen_card' => null, 'birth_date' => null, 'citizenship' => null, 'gender_id' => null,
                'marital_status' => null, 'profession' => null, 'weight' => null, 'height' => null,
                'health_issues' => null, 'contact_preferences_token' => null,
            ]);
        }
        if ($insured->isNotEmpty()) {
            // gender_id is NOT NULL here and stays (a lookup id, not an identifier on its own).
            DB::table('insured_people')->whereIn('id', $insured->pluck('id'))->update($person + [
                'citizen_card' => '', 'birth_date' => '', 'citizenship' => '', 'marital_status' => '',
                'profession' => '', 'weight' => '', 'height' => '', 'health_issues' => '',
            ]);
        }

        // The consent rows are the legal proof: dates, IPs, token (the page
        // then shows «cancelada») and the emission CC-read record stay.
        DB::table('insurance_rgpd_consents')->where('proposal_id', $proposal->id)->update([
            'client_name' => self::PLACEHOLDER,
            'client_email' => self::PLACEHOLDER,
            'signed_user_agent' => null,
            'rejected_user_agent' => null,
            'updated_at' => $now,
        ]);

        DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->update(['iban' => '', 'updated_at' => $now]);
        DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->whereNotNull('notes')
            ->update(['notes' => self::PLACEHOLDER]);

        // Corrections: which field, who, when stay; the values and the reason go.
        DB::table('insurance_person_edits')->where('proposal_id', $proposal->id)->update([
            'old_value' => DB::raw('CASE WHEN old_value IS NULL THEN NULL ELSE '.DB::getPdo()->quote(self::PLACEHOLDER).' END'),
            'new_value' => DB::raw('CASE WHEN new_value IS NULL THEN NULL ELSE '.DB::getPdo()->quote(self::PLACEHOLDER).' END'),
            'reason' => self::PLACEHOLDER,
        ]);

        foreach (['process_notes', 'docs_last_rejection_note'] as $column) {
            DB::table('proposals')->where('id', $proposal->id)->whereNotNull($column)->update([$column => self::PLACEHOLDER]);
        }

        self::anonymiseStaffHistoryLines($proposal);
        RgpdConsentWithdrawalService::anonymiseOriginatingLeads($proposal);
        RgpdConsentWithdrawalService::deleteStaffNotifications($proposal);
    }

    /** System lines stay (the refusal, the cancellation, the requests); what the team typed goes. */
    private static function anonymiseStaffHistoryLines(Proposal $proposal): void
    {
        DB::table('proposal_status_histories')
            ->where('proposal_id', $proposal->id)
            ->whereNotNull('user_id')
            ->whereNotNull('description')
            ->where('description', '!=', '')
            ->where('description', '!=', self::PURGED_HISTORY_NOTE)
            ->get(['id', 'description'])
            ->reject(fn ($line) => collect(self::SYSTEM_LINES)->contains(fn ($pattern) => preg_match($pattern, (string) $line->description) === 1))
            ->each(fn ($line) => DB::table('proposal_status_histories')->where('id', $line->id)
                ->update(['description' => self::PURGED_HISTORY_NOTE, 'updated_at' => now()]));
    }

    /**
     * The Mida, as credit's withdrawal: no Mida tool reads or writes an
     * insurance proposal (so no message is linked to one), but the encrypted
     * arguments of a tool call can name these people (start_insurance_proposal
     * takes the name, NIF, email and phone) and the lead this proposal came
     * from can have Mida evidence. Discovered by full name (never a lone first
     * name), before the anonymisation; ids and hashes only, never the text.
     *
     * @return array{argument_message_ids: array<int, int>, argument_receipts: array<int, string>, lead_ids: array<int, int>, lead_message_ids: array<int, int>}
     */
    private static function midaPlan(Proposal $proposal, $names): array
    {
        $names = collect($names)
            ->map(fn ($n) => trim(preg_replace('/\s+/u', ' ', (string) $n)))
            ->filter(fn ($n) => $n !== self::PLACEHOLDER && count(explode(' ', $n)) >= 2)
            ->unique()->values()->all();

        return MidaPrivateQueries::run(function () use ($proposal, $names): array {
            $leadIds = DB::table('leads')->where('proposal_id', $proposal->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $leadMessageIds = $leadIds === [] ? [] : DB::table('mida_messages')->where(function ($query) use ($leadIds) {
                foreach ($leadIds as $leadId) {
                    $query->orWhereJsonContains('tool_calls->tool_lead_ids', $leadId);
                }
            })->pluck('id')->map(fn ($id) => (int) $id)->all();

            return app(MidaToolEvidence::class)->argumentPurgePlan($names)
                + ['lead_ids' => $leadIds, 'lead_message_ids' => $leadMessageIds];
        });
    }

    private static function applyMidaPlan(array $plan): void
    {
        MidaPrivateQueries::run(function () use ($plan): void {
            app(MidaToolEvidence::class)->purgeArguments($plan['argument_message_ids'], $plan['argument_receipts']);
            if ($plan['lead_ids'] !== []) {
                app(MidaFragmentStore::class)->purgeLeadEvidence($plan['lead_message_ids'], $plan['lead_ids']);
            }
        });
    }
}
