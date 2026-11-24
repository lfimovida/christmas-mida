<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Ledger of every email sent in the context of a credit process (proposal).
 * Rows are written automatically by the NotificationSent listener registered
 * in AppServiceProvider, so any BaseNotification tied to a Proposal is
 * registered here — client-facing and internal alike. The detail page renders
 * this as the "Emails enviados" section.
 *
 * LF-1133: the ledger also holds the emails to the CLIENT that did NOT go
 * out, under their own key (CLIENT_EMAIL_FAILED_TYPE) — the client-side twin
 * of the bank's `bank_email_failed` (LF-1118). Kept under a separate key on
 * purpose: everything that reads this table by `email_type_key` (reminder
 * dedupe, "already contacted" checks, the Mida) must never mistake a failed
 * attempt for a delivered email.
 */
class ProposalEmailLog extends Model
{
    /**
     * Key of a client email that did not leave. The key it was trying to be
     * (e.g. `funding_documents_request`) lives in context.attempted_type_key.
     */
    public const CLIENT_EMAIL_FAILED_TYPE = 'client_email_failed';

    /**
     * LF-100438 — context.reason of a failed row that is not a delivery
     * failure. TYPE_OFF: the client type is switched off (or unavailable) in
     * Admin → Definições de Email; the row is history only, never the red
     * «não entregue» warning (whose advice — fix the titular's email — would be
     * wrong). NO_HOLDER: the process had no titular; it stops counting once
     * the process has one.
     */
    public const REASON_TYPE_OFF = 'type_off';
    public const REASON_NO_HOLDER = 'no_holder';

    /** What a failed row stores as recipient when there was no address. */
    private const NO_ADDRESS = '—';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(fn (self $email) => app(\App\Services\Mida\MidaEmailLifecycle::class)->invalidate('proposal_email_log', (int) $email->id));
        static::updated(fn (self $email) => app(\App\Services\Mida\MidaEmailLifecycle::class)->invalidate('proposal_email_log', (int) $email->id));
        static::deleting(fn (self $email) => app(\App\Services\Mida\MidaEmailLifecycle::class)->invalidate('proposal_email_log', (int) $email->id));
        static::deleted(fn (self $email) => app(\App\Services\Mida\MidaEmailLifecycle::class)->invalidate('proposal_email_log', (int) $email->id));
    }

    protected $casts = [
        'context' => 'array',
        'sent_at' => 'datetime',
    ];

    /**
     * Failures recorded during the current PHP request, so the controller that
     * triggered the send can tell the GC about it on the spot (toast), on top
     * of the persistent row. Keyed by nothing — a flat list.
     *
     * @var array<int, array{proposal_id:int, type_key:string, email:?string, error:string}>
     */
    private static array $recordedFailures = [];

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }

    /**
     * Persist one client email that did not reach the client — transport
     * exception, relay rejection, or an address that does not even validate.
     *
     * One pending failure per (attempted key, address): a reminder that fails
     * every morning against the same broken mailbox updates the same row
     * (attempts++, latest error, latest attempt time) instead of filling the
     * history with thirty identical lines. A later SUCCESSFUL send of the same
     * key to the same address is what resolves it (see pendingFor()).
     *
     * Best effort, like the rest of the ledger: a logging failure never breaks
     * the flow that called it. It does, however, feed the per-request
     * collector whatever the insert does (unless $collect is false) — the
     * toast must not depend on the insert.
     */
    public static function recordClientFailure(
        Proposal $proposal,
        string $attemptedTypeKey,
        ?string $email,
        ?string $name,
        string $error,
        ?string $subject = null,
        bool $collect = true,
        ?string $reason = null
    ): ?self {
        $email = $email !== null ? trim($email) : null;
        $error = mb_substr(trim($error) ?: 'Erro desconhecido no envio', 0, 1000);

        // $collect = false: the caller already tells the GC on the spot in its
        // own words (LF-100438, a client type switched off) and only needs the
        // persistent row.
        if ($collect) {
            self::$recordedFailures[] = [
                'proposal_id' => $proposal->id,
                'type_key'    => $attemptedTypeKey,
                'email'       => $email,
                'error'       => $error,
            ];
        }

        try {
            // Compared in the form it is stored: a row with no address holds
            // NO_ADDRESS, and comparing it against '' made every repeat a new row.
            $stored = mb_strtolower($email ?: self::NO_ADDRESS);
            $existing = self::unresolvedFor($proposal)
                ->first(fn (self $row) => ($row->context['attempted_type_key'] ?? null) === $attemptedTypeKey
                    && ($row->context['reason'] ?? null) === $reason
                    && mb_strtolower((string) $row->recipient_email) === $stored);

            if ($existing) {
                $context = $existing->context ?? [];
                $context['error'] = $error;
                $context['attempts'] = (int) ($context['attempts'] ?? 1) + 1;
                $existing->forceFill([
                    'context'        => $context,
                    'recipient_name' => $name ?: $existing->recipient_name,
                    'subject'        => $subject ?: $existing->subject,
                    'sent_at'        => now(),
                ])->save();

                return $existing;
            }

            return self::create([
                'proposal_id'     => $proposal->id,
                'email_type_key'  => self::CLIENT_EMAIL_FAILED_TYPE,
                'recipient_email' => $email ?: self::NO_ADDRESS,
                'recipient_name'  => $name,
                'subject'         => $subject,
                'context'         => array_filter([
                    'failed'             => true,
                    'audience'           => 'client',
                    'attempted_type_key' => $attemptedTypeKey,
                    'error'              => $error,
                    'attempts'           => 1,
                    'reason'             => $reason,
                    // Which titular this address belonged to at the time. It
                    // is what lets a later send to that titular's CORRECTED
                    // address resolve the failure (see pendingFor()).
                    'holder_id'          => self::holderIdForAddress($proposal, $email),
                ], fn ($v) => $v !== null),
                'sent_at'         => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Email ao cliente falhou e a falha NÃO ficou registada no histórico', [
                'proposal_id' => $proposal->id,
                'type_key'    => $attemptedTypeKey,
                'error'       => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The reason recorded when a client address never reaches the mailer
     * because it does not validate — the same sentence everywhere, so the GC
     * learns to recognise it.
     */
    public static function invalidAddressReason(?string $email): string
    {
        $email = trim((string) $email);

        return $email === ''
            ? 'O titular não tem email registado.'
            : 'Endereço de email inválido: «' . $email . '».';
    }

    /**
     * Client emails still undelivered on this process: every failed row that
     * no later successful send (same attempted key, same address) has
     * superseded. Newest first. This is what the red warning at the top of
     * the process shows, so a type switched off in the settings (TYPE_OFF) is
     * left out: nothing about the client's address needs fixing there.
     *
     * @return Collection<int, self>
     */
    public static function pendingFor(Proposal $proposal): Collection
    {
        return self::unresolvedFor($proposal)
            ->reject(fn (self $row) => ($row->context['reason'] ?? null) === self::REASON_TYPE_OFF)
            ->values();
    }

    /**
     * LF-101093 — the delivery failure still open for this attempted type and
     * address (a type switched off is not one), or null. A caller compares it
     * before and after a send to learn whether that send recorded a failure
     * (EmailNotificationService writes the relay's message itself).
     */
    public static function openFailure(Proposal $proposal, string $attemptedTypeKey, ?string $email): ?self
    {
        $email = mb_strtolower(trim((string) $email));

        return self::pendingFor($proposal)->first(
            fn (self $row) => ($row->context['attempted_type_key'] ?? null) === $attemptedTypeKey
                && mb_strtolower((string) $row->recipient_email) === $email
        );
    }

    /**
     * Every failed row still open, whatever its reason — the set a repeat
     * failure updates instead of adding a line. A NO_HOLDER row closes as soon
     * as the process has a titular: what it asked for has been done, and a
     * send to the new titular never matches its empty address.
     *
     * @return Collection<int, self>
     */
    private static function unresolvedFor(Proposal $proposal): Collection
    {
        $failed = self::where('proposal_id', $proposal->id)
            ->where('email_type_key', self::CLIENT_EMAIL_FAILED_TYPE)
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->get();

        if ($failed->isEmpty()) {
            return $failed;
        }

        $attemptedKeys = $failed->map(fn (self $r) => $r->context['attempted_type_key'] ?? null)->filter()->unique()->values();

        $successes = self::where('proposal_id', $proposal->id)
            ->whereIn('email_type_key', $attemptedKeys->all())
            ->get(['id', 'email_type_key', 'recipient_email', 'sent_at', 'context']);

        // The titulares' CURRENT addresses, by holder id. The most common
        // failure of all is garbage in the `email` column that the GC then
        // corrects: the retry goes to the new address, so "same address" alone
        // would keep the warning red forever, exactly after she did what it
        // asked. A send to another titular never resolves this one's failure.
        $currentHolderEmails = self::currentHolderEmails($proposal);

        $hasHolder = $failed->contains(fn (self $r) => ($r->context['reason'] ?? null) === self::REASON_NO_HOLDER)
            && AccountHolder::whereIn('funding_proposal_id', FundingProposal::where('proposal_id', $proposal->id)->select('id'))->exists();

        return $failed->filter(function (self $row) use ($successes, $currentHolderEmails, $hasHolder) {
            if ($hasHolder && ($row->context['reason'] ?? null) === self::REASON_NO_HOLDER) {
                return false;
            }
            $key = $row->context['attempted_type_key'] ?? null;
            $addresses = array_filter([
                mb_strtolower((string) $row->recipient_email),
                $currentHolderEmails[(int) ($row->context['holder_id'] ?? 0)] ?? null,
            ]);

            return !$successes->contains(fn (self $ok) => $ok->email_type_key === $key
                && in_array(mb_strtolower((string) $ok->recipient_email), $addresses, true)
                && !($ok->context['failed'] ?? false)
                && $ok->sent_at !== null
                && $row->sent_at !== null
                // Later than the failure; within the same second the row id
                // decides, so a retry right after the failure still resolves
                // it and a send that preceded it does not.
                && ($ok->sent_at->greaterThan($row->sent_at)
                    || ($ok->sent_at->equalTo($row->sent_at) && $ok->id > $row->id)));
        })->values();
    }

    /**
     * Current email of every titular of the process, keyed by holder id
     * (lowercased, trimmed; empty addresses omitted). Explicit query — no lazy
     * loading — because preventLazyLoading is on outside production.
     *
     * @return array<int, string>
     */
    private static function currentHolderEmails(Proposal $proposal): array
    {
        $details = FundingProposal::where('proposal_id', $proposal->id)->first();
        if (!$details) {
            return [];
        }

        return $details->accountHolders()->get(['id', 'email'])
            ->mapWithKeys(fn (AccountHolder $h) => [(int) $h->id => mb_strtolower(trim((string) $h->email))])
            ->filter()
            ->all();
    }

    /**
     * The titular whose address this is right now, if any — resolved when the
     * failure is recorded, because that is the only moment the (address →
     * titular) link is still true.
     */
    private static function holderIdForAddress(Proposal $proposal, ?string $email): ?int
    {
        $email = mb_strtolower(trim((string) $email));
        if ($email === '') {
            return null;
        }

        $id = array_search($email, self::currentHolderEmails($proposal), true);

        return $id === false ? null : (int) $id;
    }

    /**
     * Drain the failures recorded during this request (optionally only those
     * of one process). Read once by the controller that owns the response.
     *
     * @return array<int, array{proposal_id:int, type_key:string, email:?string, error:string}>
     */
    public static function takeRecordedFailures(?int $proposalId = null): array
    {
        $all = self::$recordedFailures;
        if ($proposalId === null) {
            self::$recordedFailures = [];

            return $all;
        }

        $taken = array_values(array_filter($all, fn ($f) => $f['proposal_id'] === $proposalId));
        self::$recordedFailures = array_values(array_filter($all, fn ($f) => $f['proposal_id'] !== $proposalId));

        return $taken;
    }

    /**
     * Human label for a failed email's ORIGINAL type, for the GC's screen.
     * Resolved through email_notification_types when the key is managed there;
     * the two direct sends (client report, process note) get a fixed label.
     */
    public static function attemptedTypeName(string $attemptedTypeKey, ?array $typeNames = null): string
    {
        $fixed = [
            'client_report_sent' => 'Relatório ao cliente',
            // A nota ao cliente tem chave PRÓPRIA (`process_note_alert`), não a
            // do aviso interno (`process_note_added`): são emails diferentes e
            // partilhar a chave punha os dois no painel com o mesmo título — foi
            // essa confusão que fez a L&F ler os avisos internos como tentativas
            // ao cliente. Ver ProcessManagementController::PROCESS_NOTE_EMAIL_TYPE.
            'process_note_alert' => 'Nota do processo (email ao cliente)',
            'process_note_added' => 'Nota do processo (email ao cliente)',
        ];

        // O rótulo fixo manda nos dois envios directos. Consultar primeiro os
        // nomes geridos fazia `process_note_added` resolver para «Nova Nota em
        // Processo de Financiamento» — o nome do aviso INTERNO — e a linha de
        // falha do cliente passava a identificar-se pelo email errado.
        if (isset($fixed[$attemptedTypeKey])) {
            return $fixed[$attemptedTypeKey];
        }

        if ($typeNames !== null && isset($typeNames[$attemptedTypeKey])) {
            return $typeNames[$attemptedTypeKey];
        }

        return EmailNotificationType::where('key', $attemptedTypeKey)->value('name')
            ?? \Illuminate\Support\Str::headline($attemptedTypeKey);
    }

    /**
     * Title of a failed client row in «Emails enviados» and the timeline. A
     * type switched off never «falhou»: it was not sent on purpose, and the
     * title says where that is decided (LF-100438).
     */
    public static function failedRowTitle(self $row, ?array $typeNames = null): string
    {
        $name = self::attemptedTypeName((string) ($row->context['attempted_type_key'] ?? ''), $typeNames);

        return (($row->context['reason'] ?? null) === self::REASON_TYPE_OFF
            ? 'Não enviado — tipo desligado em Admin → Definições de Email — '
            : 'Envio ao cliente falhou — ') . $name;
    }

    /**
     * LF-100416: o motivo entra a meio de uma frase — seguido de «; » ou do
     * «. Verifica…» final. Os motivos já vêm com ponto final (o do endereço
     * inválido, o do relay: «…with message "550 …".»), e a frase lia-se com
     * «..». Tira-se o ponto do motivo, não o da frase.
     */
    private static function withoutFinalStop(string $error): string
    {
        return rtrim(trim($error), ". \t\n\r\0\x0B") ?: trim($error);
    }

    /**
     * One sentence the GC can act on, built from the failures recorded in this
     * request. Null when nothing failed. Used as the 'warning' flash.
     */
    public static function failureWarning(array $failures): ?string
    {
        if (empty($failures)) {
            return null;
        }

        $parts = [];
        foreach ($failures as $f) {
            $label = self::attemptedTypeName($f['type_key']);
            $parts[] = '«' . $label . '»' . ($f['email'] ? ' para ' . $f['email'] : '') . ' — ' . self::withoutFinalStop($f['error']);
        }

        $plural = count($parts) > 1;

        return ($plural ? 'Os emails ao cliente NÃO foram enviados: ' : 'O email ao cliente NÃO foi enviado: ')
            . implode('; ', $parts)
            . '. Verifica o email do titular e reenvia — a falha fica registada em «Emails enviados».';
    }
}
