<?php

namespace App\Models;

use App\Services\EmailNotificationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * LF-1113 fase 1b — consentimento RGPD de UMA pessoa (tomador ou pessoa segura)
 * numa proposta de SEGURO. O mesmo mecanismo do crédito (ProposalRgpdConsent) e
 * do imobiliário (RealEstateRgpdConsent): token de 64 caracteres, página
 * pública, assinatura com IP / user-agent como prova.
 *
 * Tabela irmã, não a do crédito: aquela tem FK para account_holders e tudo o
 * que a lê (expiração, expurgo, lembretes) assume crédito. Aqui a recusa ou a
 * retirada só bloqueia a leitura automática do CC e avisa (P3); não muda o
 * estado da proposta nem apaga dados.
 *
 * Quando o tomador é a 1.ª pessoa segura há UM consentimento, no
 * `policyholder_id`, que cobre as duas linhas (policyholder + insured_people[0]).
 */
class InsuranceRgpdConsent extends Model
{
    protected $guarded = [];

    public const PERSON_POLICYHOLDER = 'policyholder';

    public const PERSON_INSURED = 'insured_person';

    /** Prova de auditoria: fica na base de dados, não sai para o browser (como ProposalRgpdConsent). */
    protected $hidden = [
        'signed_ip',
        'signed_user_agent',
        'rejected_ip',
        'rejected_user_agent',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        // LF-1773: the emission wizard read this person's CC (when; who declared it in emission_cc_read_by).
        'emission_cc_read_at' => 'datetime',
        // LF-1773 (D): the person said they did not authorise that reading.
        'emission_cc_read_contested_at' => 'datetime',
        // U1: {had: bool, pending: [{id, path}]} — the contested copies still to delete.
        'contested_cc_copies' => 'array',
        'signed_at' => 'datetime',
        // LF-1773 (B): the old optional automatic CC reading box. LF-1925: «Aceito»
        // covers the reading; the column is no longer written nor read.
        'cc_reading_accepted' => 'boolean',
        'rejected_at' => 'datetime',
        'superseded_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $consent) {
            if (empty($consent->token)) {
                $consent->token = self::generateUniqueToken();
            }
        });
    }

    public static function generateUniqueToken(): string
    {
        do {
            $token = Str::random(64);
        } while (self::where('token', $token)->exists());

        return $token;
    }

    /** Interruptor INSURANCE_RGPD_CONSENT_ENABLED: desligado = o comportamento de antes. */
    public static function enabled(): bool
    {
        return filter_var(config('services.insurance_rgpd.consent_enabled', false), FILTER_VALIDATE_BOOLEAN);
    }

    /** LF-1773 — the consultant who declared the person authorised the wizard's CC reading. */
    public function emissionCcReader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'emission_cc_read_by');
    }

    /**
     * LF-1773 — the wizard's CC reading of this person, for the page, the card
     * and the refusal email: the date (dd/mm/aaaa) and the consultant, or null.
     *
     * @return array{date: string, consultant: ?string}|null
     */
    public function emissionCcRead(): ?array
    {
        if ($this->emission_cc_read_at === null) {
            return null;
        }

        return [
            'date' => $this->emission_cc_read_at->timezone('Europe/Lisbon')->format('d/m/Y'),
            'consultant' => $this->emissionCcReader?->name,
        ];
    }

    /**
     * The CC copies of this consent's person still held (front/back, not
     * purged); the holder who is the 1st insured also covers that twin row.
     *
     * @return \Illuminate\Database\Eloquent\Builder<Document>
     */
    public function ccDocuments(bool $includePurged = false)
    {
        $twin = null;
        if ($this->policyholder_id && ($proposal = Proposal::find($this->proposal_id))) {
            $twin = self::peopleFor($proposal)->first(fn (array $p) => $p['type'] === self::PERSON_POLICYHOLDER && $p['id'] === (int) $this->policyholder_id)['covers_insured_id'] ?? null;
        }

        return Document::where('proposal_id', $this->proposal_id)
            ->when(! $includePurged, fn ($q) => $q->whereNull('purged_at'))
            ->where(fn ($q) => $q->where('identity_document_type', 'cc')->orWhere(fn ($q2) => $q2->where('document_type', 'cc')->whereNull('identity_document_type')))
            ->where(function ($q) use ($twin) {
                if ($this->policyholder_id) {
                    $q->where('policyholder_id', $this->policyholder_id);
                    if ($twin) {
                        $q->orWhere('insured_person_id', $twin);
                    }
                } else {
                    $q->where('insured_person_id', $this->insured_person_id ?? 0);
                }
            });
    }

    public function proposal(): BelongsTo
    {
        return $this->belongsTo(Proposal::class);
    }

    public function publicUrl(): string
    {
        return route('public.insurance-rgpd.show', ['token' => $this->token]);
    }

    public function isSigned(): bool
    {
        return $this->signed_at !== null && $this->rejected_at === null;
    }

    /**
     * The reason this person's own answer blocks the automatic CC reading, or null.
     * LF-1925: signing covers the reading; only contesting the wizard reading blocks it.
     */
    public function ownCcReadingRefusal(): ?string
    {
        return $this->isSigned() && $this->emission_cc_read_contested_at !== null ? self::CC_READ_CONTESTED : null;
    }

    public const CC_READ_CONTESTED = 'Esta pessoa contestou a leitura do CC feita na emissão.';

    /**
     * LF-1773 (D) — the red alert of the card and the internal email: the
     * person (the role for who sees no names), the declaring consultant and
     * the date of the reading.
     */
    public static function contestAlert(string $person, ?string $consultant, ?string $date, string $copy): string
    {
        return $person.' diz que não autorizou a leitura do Cartão de Cidadão declarada '.($consultant !== null ? 'por '.$consultant : 'pelo consultor')
            .($date ? ' a '.$date : '').'. '.match ($copy) {
                'deleted' => 'A cópia do CC foi apagada — peçam de novo o documento de identificação.',
                'pending' => 'A cópia do CC vai ser apagada — peçam de novo o documento de identificação.',
                default => 'Peçam de novo o documento de identificação.',
            };
    }

    /**
     * LF-1773 (D, review F3) — what happened to this person's CC copy after the
     * contest, so no text claims more than is true: deleted, still to delete
     * (a disk refused; the daily command retries), or there was none.
     *
     * @return 'deleted'|'pending'|'none'
     */
    public function contestCopyState(): string
    {
        // U1: from the record made at the contest, never from the live rows —
        // a copy the team uploads afterwards is not the contested one.
        $record = $this->contested_cc_copies ?? [];
        if (! ($record['had'] ?? false)) {
            return 'none';
        }

        return ($record['pending'] ?? []) !== [] ? 'pending' : 'deleted';
    }

    /**
     * U1: removes exactly the recorded contested copies — the row when it still
     * holds that same file (blanked with purged_at, as the erasure), else the
     * file by its path (a replacement took the row) — and keeps in the record
     * only the paths a disk refused. Idempotent.
     */
    public function purgeContestedCopies(): void
    {
        $record = $this->contested_cc_copies ?? [];
        $left = [];
        foreach ($record['pending'] ?? [] as $copy) {
            $row = Document::whereKey($copy['id'])->where('path', $copy['path'])->whereNull('purged_at')->first();
            if ($row !== null) {
                \App\Services\RgpdConsentWithdrawalService::purgeDocumentRows(Document::whereKey($row->id));
                $gone = Document::whereKey($row->id)->whereNotNull('purged_at')->exists();
            } else {
                $gone = \App\Services\DocumentStorageService::deleteFile($copy['path']);
            }
            if (! $gone) {
                $left[] = $copy;
            }
        }
        $this->forceFill(['contested_cc_copies' => ['had' => (bool) ($record['had'] ?? false), 'pending' => $left]])->save();
        if ($left !== []) {
            Log::error('Insurance CC read contested: a CC copy was kept on disk; the daily command retries it', ['consent_id' => $this->id]);
        }
    }

    /**
     * LF-101118: this document's old file is a contested copy whose delete a
     * disk refused, recorded for the daily retry (purgeContestedCopies deletes
     * it by its path once a replacement took the row). A replacement over it
     * may go ahead: the file is not left untracked.
     */
    public static function tracksPendingCopy(Document $document, string $path): bool
    {
        if (! $document->proposal_id) {
            return false;
        }

        return self::where('proposal_id', $document->proposal_id)->whereNotNull('contested_cc_copies')->get(['id', 'contested_cc_copies'])
            ->contains(fn (self $consent) => collect($consent->contested_cc_copies['pending'] ?? [])
                ->contains(fn ($copy) => (int) ($copy['id'] ?? 0) === (int) $document->id && ($copy['path'] ?? null) === $path));
    }

    public function isRejected(): bool
    {
        return $this->rejected_at !== null;
    }

    /** Assinou e depois retirou. */
    public function isWithdrawn(): bool
    {
        return $this->signed_at !== null && $this->rejected_at !== null;
    }

    public function isPending(): bool
    {
        return $this->signed_at === null && $this->rejected_at === null;
    }

    /**
     * Estado para o detalhe: pending | sent | signed | rejected | withdrawn |
     * email_invalid | send_failed | type_off.
     */
    public function state(): string
    {
        return match (true) {
            $this->isWithdrawn() => 'withdrawn',
            $this->isRejected() => 'rejected',
            $this->isSigned() => 'signed',
            $this->sent_at !== null => 'sent',
            // Never sent because the address it was tried with is not an email
            // (dispatchForPerson keeps sent_at null and the address it tried).
            ! $this->hasValidEmail() => 'email_invalid',
            // LF-101093: tried and did not go out — the type is switched off on
            // purpose, or the send failed (relay, template). Never «Por enviar».
            $this->sendFailureRow() !== null => ($this->sendFailureRow()->context['reason'] ?? null) === ProposalEmailLog::REASON_TYPE_OFF ? 'type_off' : 'send_failed',
            default => 'pending',
        };
    }

    /**
     * LF-101093 — the proposal_email_logs row of this request's last send that
     * did not go out (reason, attempts, the «type switched off» mark live
     * there), or null.
     */
    public function sendFailure(): BelongsTo
    {
        return $this->belongsTo(ProposalEmailLog::class, 'send_failure_log_id');
    }

    public function sendFailureRow(): ?ProposalEmailLog
    {
        return $this->send_failure_log_id === null ? null : $this->loadMissing('sendFailure')->sendFailure;
    }

    /**
     * LF-101093 — why the last send failed, in the pt-PT sentence staff read
     * (card, resend answer, bell), or null when it did not fail. The raw
     * message stays on the log row; our own «sem destinatário» sentence is
     * already written for staff.
     */
    public function sendFailureReason(): ?string
    {
        if ($this->state() !== 'send_failed') {
            return null;
        }
        $row = $this->sendFailureRow();
        $raw = (string) ($row->context['error'] ?? '');

        return $raw === self::noRecipientReason((string) ($row->context['attempted_type_key'] ?? ''))
            ? $raw
            : \App\Support\MailFailureReason::forStaff($raw);
    }

    /** LF-101093 — what a switched-off type records (and the resend answers), naming the type. */
    public static function typeOffReason(string $typeKey): string
    {
        return 'O tipo de email «'.ProposalEmailLog::attemptedTypeName($typeKey).'» está desligado em Admin → Definições de Email.';
    }

    /** LF-101093 — a type switched on that reached nobody (no recipient configured): a failure. */
    public static function noRecipientReason(string $typeKey): string
    {
        return 'O tipo de email «'.ProposalEmailLog::attemptedTypeName($typeKey).'» não chegou a nenhum destinatário: confirme os destinatários em Admin → Definições de Email.';
    }

    public function hasValidEmail(): bool
    {
        return filter_var(trim((string) $this->client_email), FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Uma linha no histórico da proposta, sem mudar o estado dela (o estado
     * fica o que é; o histórico só guarda o acontecimento). Nunca com dados
     * pessoais além do nome de quem agiu: valores antigos/novos ficam nas
     * tabelas de auditoria, não aqui.
     */
    /**
     * Revisão #1451 (t40 a2): o papel da pessoa desta linha de consentimento
     * («Tomador», «2.ª pessoa segura»), para o histórico da proposta. O
     * histórico chega a todas as funções que abrem a proposta (o Coordenador
     * incluído, a quem os nomes das pessoas estão escondidos): nunca leva o nome.
     */
    public static function roleOf(Proposal $proposal, self $consent): string
    {
        $type = $consent->insured_person_id ? self::PERSON_INSURED : self::PERSON_POLICYHOLDER;
        $id = (int) ($consent->insured_person_id ?: $consent->policyholder_id);
        $person = self::peopleFor($proposal)->first(fn (array $p) => $p['type'] === $type && $p['id'] === $id);

        return $person['role'] ?? 'Uma pessoa';
    }

    public static function logHistory(Proposal $proposal, ?int $userId, string $description): void
    {
        ProposalStatusHistory::create([
            'proposal_id' => $proposal->id,
            'proposal_status_id' => $proposal->proposal_status_id,
            'user_id' => $userId,
            'description' => $description,
        ]);
    }

    /** Os detalhes de seguro da proposta (carrega-os uma vez). */
    private static function details(Proposal $proposal): ?InsuranceProposal
    {
        if (! $proposal->relationLoaded('proposalDetails')) {
            $proposal->loadProposalDetails();
        }

        return $proposal->relationLoaded('proposalDetails') ? $proposal->getRelation('proposalDetails') : null;
    }

    /**
     * As pessoas DISTINTAS da proposta que consentem, uma linha por pessoa: o
     * tomador que é a 1.ª pessoa segura aparece uma vez (e cobre as duas
     * linhas); um tomador empresa não tem CC nem consentimento pessoal.
     *
     * @return Collection<int, array{key: string, type: string, id: int, name: ?string, email: ?string, role: string, covers_insured_id: ?int}>
     */
    public static function peopleFor(Proposal $proposal): Collection
    {
        $details = self::details($proposal);
        if (! $details instanceof InsuranceProposal) {
            return collect();
        }

        $holder = $details->policyHolder;
        $insured = $details->insuredPeople()->orderBy('id')->get();
        $holderIsFirstInsured = (bool) ($details->policyholder_first_insured ?? false) && $holder !== null;
        $people = collect();

        if ($holder && $holder->entity_type !== 'company') {
            $people->push([
                'key' => self::PERSON_POLICYHOLDER.':'.$holder->id,
                'type' => self::PERSON_POLICYHOLDER,
                'id' => (int) $holder->id,
                'name' => $holder->name,
                'email' => $holder->email,
                'role' => $holderIsFirstInsured ? 'Tomador e 1.ª pessoa segura' : 'Tomador',
                'covers_insured_id' => $holderIsFirstInsured ? (int) ($insured->first()?->id ?? 0) ?: null : null,
            ]);
        }

        foreach ($insured as $index => $person) {
            if ($holderIsFirstInsured && $index === 0) {
                continue;
            }
            $people->push([
                'key' => self::PERSON_INSURED.':'.$person->id,
                'type' => self::PERSON_INSURED,
                'id' => (int) $person->id,
                'name' => $person->name,
                'email' => $person->email,
                'role' => ($index + 1).'.ª pessoa segura',
                'covers_insured_id' => null,
            ]);
        }

        return $people;
    }

    /**
     * A linha de consentimento que cobre uma pessoa: a 1.ª pessoa segura que é
     * também o tomador usa a do tomador. Devolve [tipo, id] canónicos, ou null
     * quando a pessoa não pertence a esta proposta.
     *
     * @return array{0: string, 1: int}|null
     */
    public static function canonicalPerson(Proposal $proposal, string $type, int $personId): ?array
    {
        $person = self::peopleFor($proposal)->first(
            fn ($p) => ($p['type'] === $type && $p['id'] === $personId)
                || ($type === self::PERSON_INSURED && (int) $p['covers_insured_id'] === $personId)
        );

        return $person ? [$person['type'], $person['id']] : null;
    }

    /** O consentimento ativo (não substituído) de uma pessoa canónica, ou null. */
    public static function activeFor(Proposal $proposal, string $type, int $personId): ?self
    {
        return self::where('proposal_id', $proposal->id)
            ->whereNull('superseded_at')
            ->where($type === self::PERSON_POLICYHOLDER ? 'policyholder_id' : 'insured_person_id', $personId)
            ->latest('id')
            ->first();
    }

    /**
     * A política única do leitor do CC no seguro — a mesma de
     * Proposal::citizenCardOcrConsentRefusal() (crédito): positiva, falha
     * fechada. Só passa com o consentimento mais recente DESSA pessoa assinado
     * e não retirado; qualquer recusa ou retirada de qualquer pessoa da
     * proposta recusa a leitura a todas (P3). Devolve a frase fixa (sem dados)
     * ou null quando a leitura é permitida.
     *
     * Com $lock (os endpoints de leitura, dentro da transação) é uma leitura
     * corrente com lock: uma retirada confirmada depois de a transação abrir é
     * vista, ou o MariaDB recusa com 1020, que o endpoint responde como 409.
     */
    public static function ocrRefusal(Proposal $proposal, string $personType, int $personId, bool $lock = false): ?string
    {
        $live = self::where('proposal_id', $proposal->id)
            ->whereNull('superseded_at')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->orderByDesc('id')
            ->get();

        if ($live->contains(fn (self $c) => $c->rejected_at !== null)) {
            return 'O consentimento RGPD foi recusado ou retirado nesta proposta: a leitura automática do CC não está disponível.';
        }

        $canonical = self::canonicalPerson($proposal, $personType, $personId);
        if ($canonical === null) {
            return 'Esta pessoa ainda não assinou o consentimento RGPD: a leitura automática do CC só fica disponível depois da assinatura.';
        }

        $column = $canonical[0] === self::PERSON_POLICYHOLDER ? 'policyholder_id' : 'insured_person_id';
        $consent = $live->first(fn (self $c) => (int) $c->{$column} === $canonical[1]);

        if ($consent === null || $consent->signed_at === null) {
            return 'Esta pessoa ainda não assinou o consentimento RGPD: a leitura automática do CC só fica disponível depois da assinatura.';
        }

        // LF-1925: signed → only a contested wizard reading blocks this person.
        return $consent->ownCcReadingRefusal();
    }

    /**
     * Cria (ou atualiza) o consentimento ativo de UMA pessoa e põe o pedido na
     * caixa do cliente, só pelo EmailNotificationService (Admin → Definições de
     * Email). Quem já assinou ou recusou não é perguntado outra vez: a linha é
     * devolvida intacta e nada é enviado (a mesma regra de
     * ProposalRgpdConsent::dispatchForHolder). `sent_at` fica nulo quando o
     * email não saiu (endereço inválido, tipo desligado, falha no envio).
     *
     * LF-101093: a pending request whose person now has another email is
     * superseded (its link stops working) and a new one, with its own token,
     * goes to the new address. A send that did not go out points the consent
     * to the proposal_email_logs row that says why (send_failure_log_id); a
     * real failure (not a type switched off) is reported to the error tracker
     * and rings the proposal's creator once per request.
     *
     * @param  array{type: string, id: int, name: ?string, email: ?string}  $person
     */
    public static function dispatchForPerson(Proposal $proposal, array $person, ?int $consultantId = null): self
    {
        $column = $person['type'] === self::PERSON_POLICYHOLDER ? 'policyholder_id' : 'insured_person_id';

        $email = trim((string) ($person['email'] ?? ''));

        // Dois reenvios ao mesmo tempo não podem criar duas linhas ativas: a
        // linha da proposta fica trancada enquanto se procura/cria a da pessoa
        // (o lock vem antes de qualquer leitura: snapshot isolation do MariaDB).
        [$consent, $final] = DB::transaction(function () use ($proposal, $person, $column, $email, $consultantId) {
            Proposal::whereKey($proposal->id)->lockForUpdate()->first();

            $active = self::where('proposal_id', $proposal->id)
                ->whereNull('superseded_at')
                ->where($column, $person['id'])
                ->latest('id')
                // Review #1: accept/reject lock the consent row; locking it here
                // too makes an answer and a resend wait for each other.
                ->lockForUpdate()
                ->first();

            if ($active && ($active->signed_at !== null || $active->rejected_at !== null)) {
                return [$active, true];
            }

            // And every write is conditional on the row still being unanswered:
            // an answer that landed anyway is returned as it is — never
            // superseded, never asked again.
            $unanswered = fn () => self::whereKey($active->id)->whereNull('signed_at')->whereNull('rejected_at')->whereNull('superseded_at');

            if ($active && mb_strtolower(trim((string) $active->client_email)) === mb_strtolower($email)) {
                // MySQL counts changed rows, not matched ones (same second, same
                // values = 0): the answer is read back instead of counted.
                $unanswered()->update([
                    'sent_at' => now(),
                    'client_email' => $email,
                    'client_name' => $person['name'],
                    'updated_at' => now(),
                ]);
                $fresh = $active->fresh();

                return [$fresh, $fresh->signed_at !== null || $fresh->rejected_at !== null];
            }

            // LF-101093: the person's email changed — the request sent to the
            // old address stops counting (its link answers 404, as an unknown
            // token) and a new one goes to the new address, as credit and real
            // estate do. The wizard's CC reading is about the person, not the
            // request: it follows.
            if ($active && $unanswered()->update(['superseded_at' => now(), 'updated_at' => now()]) === 0) {
                return [$active->fresh(), true];
            }

            return [self::create([
                'proposal_id' => $proposal->id,
                $column => $person['id'],
                'consultant_id' => $consultantId ?? $proposal->creator_id,
                'client_email' => $email,
                'client_name' => $person['name'],
                'sent_at' => now(),
                'emission_cc_read_at' => $active?->emission_cc_read_at,
                'emission_cc_read_by' => $active?->emission_cc_read_by,
            ]), false];
        });

        if ($final) {
            return $consent;
        }

        // LF-1773 (19/11): the policyholder gets ONE message — «a tua proposta
        // foi recebida — falta um passo», whose link is this RGPD page (which
        // also asks how they prefer to be contacted) — in place of the plain
        // RGPD request; with WhatsApp «Sim», the template goes too. Insured
        // persons keep the plain request.
        $holder = $person['type'] === self::PERSON_POLICYHOLDER && ClientContactConsent::insuranceEnabled()
            ? Policyholder::find($person['id'])
            : null;
        // LF-101106: after issue, the holder's message is the policy variant (its own type).
        $typeKey = $holder ? \App\Services\Insurance\ProposalReceivedMessage::typeFor($proposal, true) : 'insurance_rgpd_consent_request';
        if ($holder) {
            // Independent of the email: a holder whose email fails can still
            // be reached on WhatsApp when they said «Sim».
            \App\Services\Insurance\ProposalReceivedMessage::sendWhatsApp($proposal, $holder, $consent->publicUrl(), true);
        }

        // Whether this request was already failing (the pointer is the last
        // attempt's; sent_at was just stamped): the creator is rung once per request.
        $wasFailing = ($previous = $consent->sendFailureRow()) !== null
            && ($previous->context['reason'] ?? null) !== ProposalEmailLog::REASON_TYPE_OFF;

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $consent->update(['sent_at' => null, 'send_failure_log_id' => null]);
            Log::warning('RGPD seguro NÃO enviado — email inválido', ['proposal_id' => $proposal->id, 'consent_id' => $consent->id]);
            ProposalEmailLog::recordClientFailure(
                $proposal,
                $typeKey,
                $email,
                $person['name'],
                ProposalEmailLog::invalidAddressReason($email)
            );

            return $consent->fresh();
        }

        $proposal->loadMissing('creator');
        $details = self::details($proposal);
        // A relay or template failure is recorded by EmailNotificationService
        // itself, with the relay's message: compared before and after.
        $mark = fn () => ($row = ProposalEmailLog::openFailure($proposal, $typeKey, $consent->client_email)) ? $row->id.':'.($row->context['attempts'] ?? 1) : null;
        $before = $mark();
        $sent = false;
        $thrown = null;
        try {
            $sent = $holder
                ? \App\Services\Insurance\ProposalReceivedMessage::sendEmailOrThrow($proposal, $holder, $consent->publicUrl(), true, $consent->client_email)
                : EmailNotificationService::send(
                    'insurance_rgpd_consent_request',
                    [
                        'client_name' => $consent->client_name,
                        'client_email' => $consent->client_email,
                        'consultant_name' => $proposal->creator?->name,
                        'insurance_type' => $details?->insuranceType?->name,
                        'proposal_id' => $proposal->id,
                        'signing_url' => $consent->publicUrl(),
                        // LF-101106 — «Reenviar pedido» after issue (annulled included, as on the page): about the policy.
                        'policy_issued' => Policy::where('proposal_id', $proposal->id)->exists(),
                    ],
                    $proposal,
                    $consent->client_email
                );
        } catch (\Throwable $e) {
            $thrown = $e;
            Log::warning('RGPD seguro: falha ao enviar o pedido', ['consent_id' => $consent->id, 'error' => $e->getMessage()]);
        }

        if ($sent) {
            if ($consent->send_failure_log_id !== null) {
                $consent->update(['send_failure_log_id' => null]);
            }

            return $consent->fresh();
        }

        $typeOff = false;
        if ($before !== $mark()) {
            // The relay's own reason, already on the proposal (one row, attempts right).
            $row = ProposalEmailLog::openFailure($proposal, $typeKey, $consent->client_email);
        } elseif ($thrown !== null) {
            $row = ProposalEmailLog::recordClientFailure($proposal, $typeKey, $consent->client_email, $consent->client_name, $thrown->getMessage());
        } elseif (! EmailNotificationService::isEnabled($typeKey)) {
            // Switched off on purpose in Admin → Definições de Email: «não
            // enviado — tipo desligado», never the red failure.
            $typeOff = true;
            $row = ProposalEmailLog::recordClientFailure($proposal, $typeKey, $consent->client_email, $consent->client_name, self::typeOffReason($typeKey), null, true, ProposalEmailLog::REASON_TYPE_OFF);
        } else {
            $row = ProposalEmailLog::recordClientFailure($proposal, $typeKey, $consent->client_email, $consent->client_name, self::noRecipientReason($typeKey));
        }

        $consent->update(['sent_at' => null, 'send_failure_log_id' => $row?->id]);
        Log::warning('RGPD seguro: o email do pedido não saiu', ['proposal_id' => $proposal->id, 'consent_id' => $consent->id, 'type_off' => $typeOff]);

        if (! $typeOff) {
            // No personal data: the relay's message may quote the address.
            report(new \RuntimeException("Insurance RGPD consent request did not go out ({$typeKey}, consent {$consent->id}, proposal {$proposal->id})"));
            if (! $wasFailing) {
                self::notifyFollowUpOfFailure($proposal, $consent->fresh());
            }
        }

        return $consent->fresh();
    }

    /**
     * LF-101093 — the bell when a request stops going out: to the creator if
     * they can follow it up (open the proposal with the client's data and
     * resend), else to the assigned user, else nobody (InsuranceRgpdResendAccess).
     * Bell only (no email type: the email is what failed); names the person's
     * role, never the person.
     */
    private static function notifyFollowUpOfFailure(Proposal $proposal, self $consent): void
    {
        try {
            $recipient = \App\Support\InsuranceRgpdResendAccess::followUpRecipient(Proposal::find($proposal->id) ?? $proposal);
            $recipient?->notify(new \App\Notifications\InsuranceRgpdRequestFailedNotification([
                'proposal_id' => $proposal->id,
                'proposal_number' => $proposal->number ?: 'Nº '.$proposal->id,
                'role' => self::roleOf($proposal, $consent),
                // UX review #3: the reason as staff read it (never the raw text).
                'reason' => $consent->sendFailureReason(),
            ], $proposal));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
