<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\RealEstateLead;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Automatic Lead capture from the public entry points (site simulator / funding
 * form / contact form / real-estate interest). Every path is de-duplicated so a
 * returning visitor never spawns a second card — an existing match just gets a
 * fresh timeline note instead. All capture is best-effort: a failure here must
 * never break the public submission it hangs off, so the callers wrap it and
 * swallow exceptions.
 */
class LeadCaptureService
{
    /** LF-100248 — start of the automatic note the public financing form writes on its lead. */
    public const FINANCING_NOTE_PREFIX = 'Pedido de financiamento no site:';

    /**
     * Find-or-create a Lead from a public submission.
     *
     * @param array{
     *   source:string, interest:string, name:?string, email:?string, phone:?string,
     *   notes:?string, owner_id:?int, assigned_consultant_id:?int,
     *   real_estate_lead_id:?int, proposal_id:?int
     * } $data
     */
    public static function capture(array $data): ?Lead
    {
        try {
            // Accept legacy origins too and normalise into the XD taxonomy.
            $source = Lead::normaliseSource($data['source'] ?? null);
            $interest = in_array($data['interest'] ?? null, Lead::INTERESTS, true) ? $data['interest'] : 'seguro';
            $name = trim((string) ($data['name'] ?? '')) ?: Lead::PLACEHOLDER_NAME;
            $email = ! empty($data['email']) ? Str::lower(trim($data['email'])) : null;
            $phone = ! empty($data['phone']) ? trim($data['phone']) : null;

            if (! $email && ! $phone && empty($data['real_estate_lead_id'])) {
                // Nothing to key on — a contactless card is noise. Skip.
                return null;
            }

            // Dedupe é OWNER-SCOPED quando a captura traz dono (microsite /
            // percurso pessoal): só reaproveita uma lead do MESMO dono. Uma lead
            // sem dono, de outro agente ou no centro (pool) NÃO é considerada
            // duplicado — cada agente que trabalha o mesmo contacto tem a sua
            // própria lead. Capturas anónimas (sem owner_id) mantêm o dedupe
            // global de sempre.
            $ownerId = ! empty($data['owner_id']) ? (int) $data['owner_id'] : null;
            // LF-100248 — a capture channel (e.g. the public financing form)
            // only ever reuses an OPEN lead of the same channel: a returning
            // visitor must not land on a consultant's personal lead, nor revive
            // a won/lost one.
            $channel = ! empty($data['capture_channel']) ? (string) $data['capture_channel'] : null;
            $financing = array_filter([
                'requested_capital' => $data['requested_capital'] ?? null,
                'financing_type' => $data['financing_type'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');
            // LF-100637 — contacts not typed by an anonymous visitor: a Meta lead
            // (Meta's signed feed) or a logged-in staff member's own entry.
            $trustedContact = ! empty($data['trusted_contact']) || $channel === Lead::CHANNEL_META_LEAD_ADS;
            $existing = self::findDuplicate($email, $phone, $data['real_estate_lead_id'] ?? null, $ownerId, $channel);

            if ($existing) {
                // LF-100637 — measured before anything below changes the lead. A
                // blank contact is not filled from an unproven match either: the
                // next submission would then "carry both" and pass this check.
                $corroborated = self::corroborates($existing, $email, $phone);
                $mayEnrich = $corroborated
                    || $trustedContact
                    || (! empty($data['real_estate_lead_id']) && (int) $existing->real_estate_lead_id === (int) $data['real_estate_lead_id']);
                // Reconcile: enrich blanks and record the fresh touch, never duplicate.
                $dirty = false;
                if ($mayEnrich && ! $existing->email && $email) { $existing->email = $email; $dirty = true; }
                if ($mayEnrich && ! $existing->phone && $phone) { $existing->phone = $phone; $dirty = true; }
                if (! $existing->real_estate_lead_id && ! empty($data['real_estate_lead_id'])) {
                    $existing->real_estate_lead_id = $data['real_estate_lead_id'];
                    $dirty = true;
                }
                if (! $existing->proposal_id && ! empty($data['proposal_id'])) {
                    $existing->proposal_id = $data['proposal_id'];
                    $dirty = true;
                }
                // Uma captura com dono só chega aqui se a lead já pertencer ao
                // MESMO dono (dedupe owner-scoped em findDuplicate), pelo que
                // preencher owner_id é, na prática, um no-op. Mantemos o guarda
                // de pool como defesa em profundidade: uma lead disponível no
                // centro (pool) NUNCA pode ser reclamada por esta via.
                if (! $existing->owner_id && ! empty($data['owner_id']) && ! $existing->isAvailableInPool()) {
                    $existing->owner_id = $data['owner_id'];
                    $dirty = true;
                }
                // Idem para o consultor atribuído: capturas anónimas (ex.:
                // imobiliário) preenchem o consultor de uma lead órfã, mas nunca
                // "apanham"/reatribuem uma lead que está no centro (pool).
                if (! $existing->assigned_consultant_id && ! empty($data['assigned_consultant_id']) && ! $existing->isAvailableInPool()) {
                    $existing->assigned_consultant_id = $data['assigned_consultant_id'];
                    $dirty = true;
                }
                // A simulator lead has no name; a later entry that asks for one fills it.
                $incomingName = trim((string) ($data['name'] ?? ''));
                if ($mayEnrich && $incomingName !== '' && in_array(trim((string) $existing->name), ['', 'Sem nome'], true)) {
                    $existing->name = $incomingName;
                    $dirty = true;
                }
                // LF-100249 fix — a financing request reusing an existing Lead
                // Centre lead (contact form or an insurance simulator — both
                // interest=seguro, no financing channel) takes over that lead's
                // own identity, not just the financing fields below. Without
                // this it stayed interest=seguro and never triggered the
                // website GC rule nor converted into a credit process. Scoped
                // to the financing channel only: a simulation touching an
                // already-assigned lead of another channel must not relabel it.
                //
                // LF-100637 (audit lead #60) — an email or a phone alone is not
                // proof that the submitter is the lead's person: anyone who knows
                // it could relabel the lead, replace its capital/type and its
                // note. Only a submission that carries BOTH contacts the lead
                // already has may rewrite it; otherwise the request is kept on
                // the timeline note below and the staff alert, and the lead's
                // own fields stay as they are ($corroborated, measured above).
                $switchedToFinancing = false;
                if ($corroborated && $channel === Lead::CHANNEL_SITE_FINANCING && $existing->capture_channel !== $channel) {
                    $existing->capture_channel = $channel;
                    $existing->interest = $interest;
                    $dirty = true;
                    $switchedToFinancing = true;
                }
                // The latest request is what the lead is about now; the previous
                // one stays in the timeline note of that earlier capture.
                if ($corroborated) {
                    $existing->fill($financing);
                }
                // The automatic summary note follows the latest request too, or the
                // process born on conversion would carry the old values next to the
                // new ones. A note someone wrote by hand is left alone.
                if ($corroborated && $financing && ! empty($data['notes'])
                    && ($switchedToFinancing || str_starts_with((string) $existing->notes, self::FINANCING_NOTE_PREFIX))) {
                    $existing->notes = $data['notes'];
                }
                $dirty = $dirty || $existing->isDirty(array_merge(array_keys($financing), ['notes']));
                if ($dirty) {
                    $existing->save();
                }
                // LF-1137 — a pessoa por trás da lead ganha o contacto que
                // ainda não tinha (nunca perde o que já tem).
                if ($mayEnrich && $existing->person) {
                    $existing->person->addContacts($email, $phone, $data['name'] ?? null);
                }
                // Keep the fresh submission's content: the message would be
                // lost otherwise because the card's own notes are not touched
                // (bar the automatic financing summary above).
                $touchNote = 'Novo contacto via ' . self::sourceLabel($source) . '.';
                if (! empty($data['notes'])) {
                    $touchNote .= "\n" . $data['notes'];
                }
                // LF-100637 — what an unproven match left off the lead stays here,
                // marked as such, for staff to judge.
                if (! $mayEnrich) {
                    $touchNote .= "\nContactos indicados (não confirmados): " . implode(' · ', array_filter([
                        trim((string) ($data['name'] ?? '')), $email, $phone,
                    ]));
                }
                $existing->logActivity('note', null, $touchNote, [
                    'source' => $source,
                ]);
                $existing->captureContactsUnconfirmed = ! $mayEnrich;

                return $existing;
            }

            $lead = new Lead([
                'source' => $source,
                'name' => $name,
                'email' => $email,
                'interest' => $interest,
                'status' => 'novo',
                'notes' => $data['notes'] ?? null,
                'owner_id' => $data['owner_id'] ?? null,
                'assigned_consultant_id' => $data['assigned_consultant_id'] ?? null,
                'real_estate_lead_id' => $data['real_estate_lead_id'] ?? null,
                'proposal_id' => $data['proposal_id'] ?? null,
                'capture_channel' => $channel,
            ] + $financing);
            // A captured lead nobody is responsible for goes into the central
            // pool, so every user sees it on the board and any consultant can
            // take it (capped like any other pool lead). Without this it sat at
            // pool_state 'none' with no owner and no assignee — visible only to
            // the company-wide roles, which is nobody who actually works leads.
            // A real-estate capture already carries the property's agent, so it
            // has an owner and stays out of the pool.
            if (! $lead->assigned_consultant_id) {
                $lead->pool_state = 'pool';
            }
            // Set through the mutator so phone/phone_normalized are normalised.
            $lead->phone = $phone;
            // LF-100637 — a new card (the person's lead is closed or someone
            // else's) still links to the person, but an unproven contact adds
            // nothing to her. Lead::creating would enrich her otherwise.
            if (! $trustedContact) {
                $lead->person_id = \App\Models\LeadPerson::resolveFor($email, $phone, $data['name'] ?? null, false)?->id;
            }
            $lead->save();

            $lead->logActivity('created', null, 'Lead captada automaticamente (' . self::sourceLabel($source) . ').', [
                'source' => $source,
            ]);

            return $lead;
        } catch (\Throwable $e) {
            Log::warning('LeadCaptureService::capture failed: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Reconcile a RealEstateLead into the general pipeline. Keyed first on the
     * real_estate_lead_id link (so re-submissions of the same real-estate lead
     * never double-create), then on phone/email.
     */
    public static function captureFromRealEstate(RealEstateLead $rel, ?string $fallbackName = null, bool $trustedContact = false): ?Lead
    {
        return self::capture([
            'source' => 'imobiliario',
            'interest' => 'imobiliario',
            'name' => $rel->name ?: $fallbackName ?: 'Interesse imobiliário',
            'email' => $rel->email,
            'phone' => $rel->phone,
            'assigned_consultant_id' => $rel->agent_id,
            'real_estate_lead_id' => $rel->id,
            'notes' => $rel->notes,
            'trusted_contact' => $trustedContact,
        ]);
    }

    /**
     * An existing Lead matching this real-estate link, email or phone.
     *
     * Quando $ownerId é dado (captura com dono: microsite / pessoal), o dedupe
     * por email/telefone é RESTRINGIDO a leads do MESMO dono — leads sem dono,
     * de outro agente ou no centro (pool) ficam de fora e dão origem a uma lead
     * nova. Sem $ownerId (captura anónima) mantém-se o dedupe global.
     */
    private static function findDuplicate(?string $email, ?string $phone, ?int $realEstateLeadId, ?int $ownerId = null, ?string $channel = null): ?Lead
    {
        if ($realEstateLeadId) {
            // Ligação 1:1 explícita a uma lead imobiliária — match direto,
            // independente do dono, para não duplicar re-submissões.
            $byLink = Lead::where('real_estate_lead_id', $realEstateLeadId)->first();
            if ($byLink) {
                return $byLink;
            }
        }

        $normalized = Lead::normalisePhone($phone);

        return Lead::query()
            ->where(function ($q) use ($email, $normalized) {
                $matched = false;
                if ($email) {
                    $q->orWhere('email', $email);
                    $matched = true;
                }
                if ($normalized) {
                    $q->orWhere('phone_normalized', $normalized);
                    $matched = true;
                }
                if (! $matched) {
                    // Guard against an all-OR-empty clause matching everything.
                    $q->whereRaw('1 = 0');
                }
            })
            // Owner-scoping: só considera duplicado uma lead do mesmo dono.
            ->when($ownerId, fn ($q) => $q->where('owner_id', $ownerId))
            // Channel-scoping (LF-100248): only an open, not yet converted lead
            // — a converted lead belongs to its process, and a new request there
            // would never reach anyone. LF-100249: any public-website lead
            // qualifies (ownerless Lead Centre lead, whatever its channel), so
            // one person keeps one lead across the contact form, the financing
            // form and the simulators; a consultant's own lead is never reused.
            ->when($channel, fn ($q) => $q->where('source', 'centro_lf')
                ->whereNull('owner_id')
                ->whereNotIn('status', ['ganho', 'perdido'])
                ->whereNull('proposal_id'))
            ->latest('id')
            ->first();
    }

    /**
     * LF-100637 — at most one "unconfirmed" alert per lead per hour: knowing a
     * contact must not let anyone flood the team. The timeline keeps every one.
     */
    public static function claimUnconfirmedAlert(Lead $lead): bool
    {
        return \Illuminate\Support\Facades\Cache::add('lead-unconfirmed-alert:' . $lead->id, true, now()->addMinutes(60));
    }

    /**
     * LF-100637 — the submission carries both contacts the lead already has
     * (email, and phone compared normalised). Not proof either, but it is no
     * longer enough to know one of them.
     */
    public static function corroborates(Lead $lead, ?string $email, ?string $phone): bool
    {
        $email = $email !== null ? Str::lower(trim($email)) : null;
        $leadPhone = Lead::normalisePhone($lead->phone);

        return $email !== null
            && $lead->email !== null
            && Str::lower(trim($lead->email)) === $email
            && $leadPhone !== null
            && $leadPhone === Lead::normalisePhone($phone);
    }

    private static function sourceLabel(string $source): string
    {
        return Lead::sourceLabel($source);
    }
}
