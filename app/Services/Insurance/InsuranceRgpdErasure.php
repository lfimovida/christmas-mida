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
 * while the proposal has no policy: the proposal is cancelled at once (in the
 * refusal's own transaction, ContactPreferences::cancelLocked) and the erasure
 * is requested (`insurance_proposals.rgpd_erasure_requested_at`). The team
 * runs it from the proposal card (confirm()) once it knows whether the
 * proposal was with Real Vida (A, 19/11) — the insurance mirror of credit's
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
 * placeholders again. It is complete only when every step succeeded
 * (`rgpd_erasure_completed_at`); until then the card keeps offering it and a
 * retry works from the plan the first attempt kept (encrypted).
 */
final class InsuranceRgpdErasure
{
    /** The team's two confirmations on the card (A, 19/11). */
    public const CHOICES = [
        'not_sent' => 'Não foi enviada à Real Vida',
        'insurer_withdrew' => 'A Real Vida retirou a proposta',
    ];

    /** Days after the request before the one reminder to the creator and the assigned user. */
    public const REMINDER_DAYS = 7;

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
        '/^Pedido de consentimento RGPD (re)?enviado: (Tomador( e 1\.ª pessoa segura)?|\d+\.ª pessoa segura|uma pessoa)$/u',
        '/^Dados apagados \(RGPD\): /u',
    ];

    /** Insurance emails always addressed to the person (their recipient goes whatever the address). */
    private const CLIENT_TYPE_KEYS = ['insurance_rgpd_consent_request', ProposalReceivedMessage::TYPE, ProposalReceivedMessage::POLICY_TYPE];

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

    /** In the refusal's transaction, under the proposal lock: the erasure waits for the team. */
    public static function request(Proposal $proposal): void
    {
        DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->whereNull('rgpd_erasure_requested_at')
            ->update(['rgpd_erasure_requested_at' => now()]);
    }

    /**
     * The erasure waits for the team or is done: nothing new about the person
     * is written for this proposal (contact authorisation, WhatsApp messages
     * and invites). The one rule, used by ContactConsentController and the
     * team WhatsApp (TeamWhatsApp::erasureBlocksConversation).
     */
    public static function blocksNewData(Proposal $proposal): bool
    {
        return self::pending($proposal) || self::erased($proposal);
    }

    /** Requested and not yet completed (flag on). */
    public static function pending(Proposal $proposal): bool
    {
        return InsuranceRgpdConsent::enabled()
            && DB::table('insurance_proposals')->where('proposal_id', $proposal->id)
                ->whereNotNull('rgpd_erasure_requested_at')->whereNull('rgpd_erasure_completed_at')->exists();
    }

    /**
     * What the card's red block says: who (by role), refused or withdrew, when.
     *
     * @return array{role: string, withdrawn: bool, date: ?string}|null
     */
    public static function pendingSummary(Proposal $proposal): ?array
    {
        if (! self::pending($proposal)) {
            return null;
        }
        $consent = InsuranceRgpdConsent::where('proposal_id', $proposal->id)->whereNotNull('rejected_at')->orderBy('rejected_at')->first();

        return [
            'role' => $consent ? InsuranceRgpdConsent::roleOf($proposal, $consent) : 'Uma pessoa',
            'withdrawn' => (bool) $consent?->isWithdrawn(),
            'date' => $consent?->rejected_at?->timezone('Europe/Lisbon')->format('d/m/Y'),
        ];
    }

    /**
     * The team confirms on the card and the erasure runs. One at a time per
     * proposal (a cache lock: the erasure deletes files and talks to the Mida's
     * own locks, so it is not run inside a row lock); a double click or a
     * second user finds it done. The choice, who and when go in the history
     * after the erasure, which would otherwise blank a line with a user.
     *
     * @return 'erased'|'already'|'busy'|'failed'
     */
    public static function confirm(Proposal $proposal, \App\Models\User $user, string $choice): string
    {
        $lock = \Illuminate\Support\Facades\Cache::lock('insurance-rgpd-erasure:'.$proposal->id, 300);
        if (! $lock->get()) {
            return 'busy';
        }
        try {
            if (! self::pending($proposal)) {
                return 'already';
            }
            DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->update(['rgpd_erasure_confirmed_at' => now()]);
            if (! self::erase($proposal)) {
                return 'failed';
            }
            InsuranceRgpdConsent::logHistory($proposal->fresh(), $user->id, 'Dados apagados (RGPD): '.self::CHOICES[$choice]
                .' — confirmado por '.self::roleLabel($user));

            return 'erased';
        } finally {
            $lock->release();
        }
    }

    /**
     * The confirming user's role in pt-PT (W1): the label the process timeline
     * uses (ProcessManagementController::roleDisplayLabel); for a role it does
     * not name, the role's seeded display_name (RolesSeeder).
     */
    private static function roleLabel(\App\Models\User $user): string
    {
        $label = \App\Http\Controllers\ProcessManagementController::roleDisplayLabel($user);
        $role = $user->roles()->first();
        if ($role !== null && $label === $role->name && $role->display_name) {
            return $role->display_name;
        }

        return $label;
    }

    /** The erasure of this consent's proposal completed. */
    public static function erasedConsent(InsuranceRgpdConsent $consent): bool
    {
        return InsuranceRgpdConsent::enabled()
            && DB::table('insurance_proposals')->where('proposal_id', $consent->proposal_id)->whereNotNull('rgpd_erasure_completed_at')->exists();
    }

    public static function erased(Proposal $proposal): bool
    {
        return InsuranceRgpdConsent::enabled()
            && DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->whereNotNull('rgpd_erasure_completed_at')->exists();
    }

    /** This consent row was already anonymised (a started erasure, complete or not): its data and NIF are gone. */
    public static function anonymisedConsent(InsuranceRgpdConsent $consent): bool
    {
        return InsuranceRgpdConsent::enabled() && $consent->client_name === self::PLACEHOLDER;
    }

    /**
     * Erases the proposal's personal data; true only when every step
     * succeeded, which records `rgpd_erasure_completed_at`. Never throws.
     */
    private static function erase(Proposal $proposal): bool
    {
        if (! self::applies($proposal)) {
            return false;
        }

        try {
            [$holders, $insured] = self::people($proposal);
            $plan = self::plan($proposal, $holders->concat($insured));

            DB::transaction(function () use ($proposal, $holders, $insured, $plan) {
                Proposal::whereKey($proposal->id)->lockForUpdate()->first();
                self::anonymiseRecords($proposal, $holders, $insured, $plan['emails'], $plan['phones']);
            }, 3);

            // Files after the commit: a rolled-back transaction must not leave
            // rows pointing at files that are already gone.
            \App\Services\WhatsAppMediaService::purgeFilesFor((int) $proposal->id);
            $mediaGone = \Illuminate\Support\Facades\Storage::disk(\App\Services\DocumentStorageService::DISK)
                ->directoryMissing(\App\Services\WhatsAppMediaService::DIRECTORY.'/'.$proposal->id);
            RgpdConsentWithdrawalService::purgeDocumentRows(Document::ofProcess($proposal));
            $documentsGone = ! Document::ofProcess($proposal)->whereNull('purged_at')->whereNotNull('path')->exists();

            self::applyMidaPlan($plan);

            if (! $mediaGone || ! $documentsGone) {
                Log::error('Insurance RGPD erasure incomplete: a file was kept on disk; the card offers it again', ['proposal_id' => $proposal->id]);

                return false;
            }
            DB::table('insurance_proposals')->where('proposal_id', $proposal->id)
                ->update(['rgpd_erasure_completed_at' => now(), 'rgpd_erasure_plan' => null]);

            return true;
        } catch (Throwable $e) {
            Log::error('Insurance RGPD erasure failed; the proposal stays cancelled and the erasure pending', ['proposal_id' => $proposal->id, 'error_class' => $e::class]);

            return false;
        }
    }

    /**
     * What the erasure needs from before the anonymisation — the people's
     * emails, phones and full names, and the Mida ids — kept encrypted on the
     * proposal by the first attempt, so a retry after a partial failure (the
     * MyISAM tables of dev/prod do not roll back) still reaches everything.
     *
     * @return array{emails: array<int, string>, phones: array<int, string>, names: array<int, string>, mida: array<string, mixed>}
     */
    private static function plan(Proposal $proposal, $people): array
    {
        $stored = DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->value('rgpd_erasure_plan');
        if ($stored) {
            return json_decode(\Illuminate\Support\Facades\Crypt::decryptString($stored), true, 512, JSON_THROW_ON_ERROR);
        }

        $consents = InsuranceRgpdConsent::where('proposal_id', $proposal->id)->get(['client_name', 'client_email']);
        $emails = $people->pluck('email')->merge($consents->pluck('client_email'))
            ->map(fn ($e) => mb_strtolower(trim((string) $e)))
            ->filter(fn ($e) => $e !== '' && $e !== mb_strtolower(self::PLACEHOLDER) && $e !== self::PURGED_EMAIL)
            ->unique()->values()->all();
        $phones = $people->pluck('phone_number')->map(fn ($p) => (string) $p)->filter(fn ($p) => $p !== '' && $p !== self::PLACEHOLDER)->unique()->values()->all();
        $names = $people->pluck('name')->merge($consents->pluck('client_name'))
            ->map(fn ($n) => trim(preg_replace('/\s+/u', ' ', (string) $n)))
            ->filter(fn ($n) => $n !== self::PLACEHOLDER && count(explode(' ', $n)) >= 2)
            ->unique()->values()->all();
        // LF-101119: what tells these people from a namesake in a Mida tool call.
        $identifiers = array_merge($emails, $phones, $people->pluck('taxpayer_number')->map(fn ($n) => (string) $n)->all());
        // LF-101144: each person's own NIF ([] when none on file: no namesake proof for
        // anyone then). A consent name matching no person here is a person without one.
        $personNifs = $people->map(fn ($person) => array_values(array_filter([(string) $person->taxpayer_number], fn ($n) => trim($n) !== '' && $n !== self::PLACEHOLDER)))->values()->all();
        $personNames = $people->pluck('name')->map(fn ($n) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $n))))->all();
        foreach ($consents as $consent) {
            if (! in_array(mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $consent->client_name))), $personNames, true)) {
                $personNifs[] = [];
            }
        }
        $plan = ['emails' => $emails, 'phones' => $phones, 'names' => $names, 'mida' => self::midaPlan($proposal, $names, $identifiers, $personNifs)];

        DB::table('insurance_proposals')->where('proposal_id', $proposal->id)
            ->update(['rgpd_erasure_plan' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode($plan, JSON_THROW_ON_ERROR))]);

        return $plan;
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
        RgpdConsentWithdrawalService::anonymiseWhatsAppMessages($proposal, $phones, withFiles: false);
        // LF-100389 phase 2: the proposal's Comunicações meetings and recording consent.
        \App\Services\TeamWhatsApp\TeamMeetings::anonymise(\App\Services\TeamWhatsApp\Conversation::SUBJECT_PROPOSAL, (int) $proposal->id, self::PLACEHOLDER);
        self::deleteMarketingConsents($proposal, $emails);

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
        // The person's mortgage contract (Vida Habitação); the bank stays.
        DB::table('home_life_proposals')
            ->whereIn('insurance_proposal_id', DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->pluck('id'))
            ->update(['credits_number' => null, 'policies_number' => null, 'updated_at' => $now]);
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

    /**
     * As credit's deleteMarketingConsents: by the people's emails, and the rows
     * registered against this proposal or the lead it came from. Deleted, not
     * anonymised (nothing references them).
     *
     * @param  array<int, string>  $emails
     */
    private static function deleteMarketingConsents(Proposal $proposal, array $emails): void
    {
        $leadIds = DB::table('leads')->where('proposal_id', $proposal->id)->pluck('id');
        \App\Models\MarketingConsent::query()->where(function ($q) use ($emails, $proposal, $leadIds) {
            if ($emails !== []) {
                $q->whereIn('email', $emails);
            }
            $q->orWhere(fn ($inner) => $inner->where('consentable_type', $proposal->getMorphClass())->where('consentable_id', $proposal->getKey()));
            if ($leadIds->isNotEmpty()) {
                $q->orWhere(fn ($inner) => $inner->where('consentable_type', (new \App\Models\Lead)->getMorphClass())->whereIn('consentable_id', $leadIds->all()));
            }
        })->delete();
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
     * LF-101119: a tool call naming them but carrying only someone else's
     * NIF/email/phone is a namesake's and stays.
     *
     * @return array{argument_message_ids: array<int, int>, argument_receipts: array<int, string>, lead_ids: array<int, int>, lead_message_ids: array<int, int>}
     */
    private static function midaPlan(Proposal $proposal, array $names, array $identifiers = [], array $personNifs = []): array
    {
        return MidaPrivateQueries::run(function () use ($proposal, $names, $identifiers, $personNifs): array {
            $leadIds = DB::table('leads')->where('proposal_id', $proposal->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $leadMessageIds = $leadIds === [] ? [] : DB::table('mida_messages')->where(function ($query) use ($leadIds) {
                foreach ($leadIds as $leadId) {
                    $query->orWhereJsonContains('tool_calls->tool_lead_ids', $leadId);
                }
            })->pluck('id')->map(fn ($id) => (int) $id)->all();

            // LF-1953 (Francisco on #1643): answers that LISTED this proposal
            // (list_insurance_proposals, search_policy_holder) name the client
            // without any argument naming them; their receipts carry the id.
            $listedMessageIds = app(MidaToolEvidence::class)->messageIdsForInsuranceProposal((int) $proposal->id);

            // LF-101119: a namesake's tool call (another client's NIF/email/phone) stays.
            $arguments = app(MidaToolEvidence::class)->argumentPurgePlan($names, $identifiers, [], $personNifs);
            // The conversations proven to be about these people (a tool call
            // named them, or touched their lead): where their names are
            // searched in the text, as credit scopes names to the process's
            // conversations (homonyms elsewhere are someone else's work).
            $scoped = DB::table('mida_messages')->whereIn('id', array_merge($arguments['argument_message_ids'], $leadMessageIds, $listedMessageIds))
                ->distinct()->pluck('conversation_id')->map(fn ($id) => (int) $id)->all();

            return $arguments + ['lead_ids' => $leadIds, 'lead_message_ids' => $leadMessageIds, 'listed_message_ids' => $listedMessageIds, 'conversation_ids' => $scoped];
        });
    }

    private static function applyMidaPlan(array $plan): void
    {
        $mida = $plan['mida'];
        $names = $plan['names'];
        MidaPrivateQueries::run(function () use ($mida, $names): void {
            app(MidaToolEvidence::class)->purgeArguments($mida['argument_message_ids'], $mida['argument_receipts']);
            if ($mida['lead_ids'] !== []) {
                app(MidaFragmentStore::class)->purgeLeadEvidence($mida['lead_message_ids'], $mida['lead_ids']);
            }

            // As credit's purgeMidaContent / deleteMidaMemories, by full name
            // within the scoped conversations: the text, the titles that name
            // them, and the memories of those conversations' owners.
            $scoped = collect($mida['conversation_ids'] ?? []);
            $ids = RgpdConsentWithdrawalService::midaMessagesMatching($names, $scoped);
            if ($ids->isNotEmpty()) {
                DB::table('mida_messages')->whereIn('id', $ids)->where('content', '!=', self::PLACEHOLDER)
                    ->update(['content' => self::PLACEHOLDER, 'tool_calls' => null]);
            }
            DB::table('mida_conversations')->whereIn('id', $scoped)->get(['id', 'title'])
                ->filter(fn ($chat) => RgpdConsentWithdrawalService::mentionsAny((string) $chat->title, $names))
                ->each(fn ($chat) => DB::table('mida_conversations')->where('id', $chat->id)->update(['title' => self::PLACEHOLDER]));
            RgpdConsentWithdrawalService::deleteMidaMemories([], $names, $scoped);
        });
    }
}
