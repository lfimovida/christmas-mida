<?php

namespace App\Services\ProcessEmail;

use App\Http\Controllers\ProcessManagementController;
use App\Models\ProcessEmail;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\User;
use App\Services\ProcessClientEmailService;
use App\Support\ProcessEmailAccess;
use App\Support\ProcessManagementAccess;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The authorised, normalised input set for mailbox AI summaries.
 *
 * LF-1551 — two scopes for a period:
 *  - `mailbox`: every email of the user's OWN mailbox in the period (received
 *    and sent), linked to a process or not. Never another person's mailbox.
 *    An unlinked email is only an index row here: its text is read from the
 *    mail server at generation time (MailboxLiveReader, nothing stored) — the
 *    row comes back with `live` and an empty body.
 *  - `linked` (also when the criteria carry no scope: rows stored before
 *    LF-1551 and the MIDA process context): the old selection, emails of
 *    authorised processes and eligible platform previews.
 * A single email is allowed when it is the user's own (linked or not) or,
 * as before, an email of a process the user is authorised on.
 *
 * LF-1550 — the 40-email / 60 000-character budget is per model request
 * (`$maxEmails`, the MIDA context keeps it); the summariser asks for every
 * email (`null`) and splits them into batches, up to MAX_PER_REQUEST.
 */
final class EmailSummarySources
{
    public const MAX_EMAILS = 40;

    public const MAX_CHARS = 60000;

    /** LF-1550 — the cost ceiling of one summary request. */
    public const MAX_PER_REQUEST = 1000;

    public const CEILING_MESSAGE = 'Este período tem mais de 1000 emails: escolhe um período mais curto.';

    public const SCOPE_MAILBOX = 'mailbox';

    public const SCOPE_LINKED = 'linked';

    private const MAX_SUBJECT = 300;

    private const MAX_BODY = 2000;

    /**
     * @param  int|null  $maxEmails  the per-request budget (MAX_EMAILS and MAX_CHARS); null = every
     *                               available email, up to MAX_PER_REQUEST (LF-1550, the batch summariser)
     * @return array{fingerprint:string,coverage:array,payload:array,links:array,selected_links:array,live:array,unavailable_refs:array}
     */
    public function select(User $user, array $criteria, ?int $maxEmails = self::MAX_EMAILS): array
    {
        $user = $user->fresh();
        if (! $user || $user->hasRole('Inactive') || ! ProcessEmailAccess::canUseMailbox($user)) {
            throw ValidationException::withMessages(['summary' => 'Não tens acesso à caixa de email.']);
        }

        $single = isset($criteria['source_type'], $criteria['source_id']);
        if ($single) {
            $rows = $this->single($user, (string) $criteria['source_type'], (int) $criteria['source_id'], $criteria['proposal_id'] ?? null, (bool) ($criteria['allow_unavailable'] ?? false));
        } else {
            $rows = $this->period($user, $criteria);
        }

        $all = [];
        $recent = [];
        $seen = [];
        $total = 0;
        $unavailable = 0;
        $unavailableRows = [];
        $partialContent = false;
        // Scan versions in bounded DB pages. Retain content for at most 40 emails
        // (or, uncapped, for at most MAX_PER_REQUEST before refusing the request).
        foreach ($rows as $row) {
            $all[] = array_intersect_key($row, array_flip(['proposal_id', 'source_type', 'id', 'version', 'context_version']));
            $identity = $row['message_key'] ? $row['proposal_id'].':'.$row['message_key'] : $row['proposal_id'].':'.$row['source_type'].':'.$row['id'];
            if (isset($seen[$identity])) {
                if ($seen[$identity] || ! $row['available']) {
                    continue;
                }
                // Prefer an eligible preview to a duplicate with no local body.
                $total--;
                $unavailable--;
            }
            $seen[$identity] = $row['available'];
            $total++;
            if ($maxEmails === null && $total > self::MAX_PER_REQUEST) {
                throw ValidationException::withMessages(['summary' => self::CEILING_MESSAGE]);
            }
            if (! $row['available']) {
                $unavailable++;
                $unavailableRows[$identity] = $row;

                continue;
            }
            unset($unavailableRows[$identity]);
            $partialContent = $partialContent || $row['truncated'];
            $recent[] = $row;
            if ($maxEmails !== null) {
                usort($recent, fn ($a, $b) => [$b['sort'], $b['source_type'], $b['id']] <=> [$a['sort'], $a['source_type'], $a['id']]);
                if (count($recent) > $maxEmails) {
                    array_pop($recent);
                }
            }
        }
        usort($all, fn ($a, $b) => [$a['proposal_id'], $a['source_type'], $a['id']] <=> [$b['proposal_id'], $b['source_type'], $b['id']]);
        if ($maxEmails === null) {
            usort($recent, fn ($a, $b) => [$b['sort'], $b['source_type'], $b['id']] <=> [$a['sort'], $a['source_type'], $a['id']]);
        }
        $selected = [];
        $chars = 2; // JSON array brackets; include metadata/escaping in the budget.
        foreach ($recent as $row) {
            $size = mb_strlen(json_encode($this->payloadFor($row), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) + (count($selected) > 0 ? 1 : 0);
            if ($maxEmails !== null && (count($selected) >= $maxEmails || $chars + $size > self::MAX_CHARS)) {
                continue;
            }
            $selected[] = $row;
            $chars += $size;
        }
        usort($selected, fn ($a, $b) => [$a['sort'], $a['source_type'], $a['id']] <=> [$b['sort'], $b['source_type'], $b['id']]);
        $fingerprint = hash('sha256', json_encode(array_map(fn ($r) => [$r['proposal_id'], $r['source_type'], $r['id'], $r['version']], $all), JSON_UNESCAPED_UNICODE));

        return [
            'fingerprint' => $fingerprint,
            'coverage' => ['total' => $total, 'selected' => count($selected), 'unavailable' => $unavailable, 'truncated' => max(0, $total - $unavailable - count($selected)), 'partial' => max(0, $total - count($selected)) > 0 || $partialContent, 'characters' => $chars, 'max_emails' => $maxEmails ?? self::MAX_PER_REQUEST, 'max_characters' => $maxEmails === null ? null : self::MAX_CHARS],
            'payload' => array_map(fn ($r) => $this->payloadFor($r), $selected),
            'links' => array_map(fn ($r) => ['source_type' => $r['source_type'], 'source_id' => $r['id'], 'proposal_id' => $r['proposal_id'], 'version' => $r['version']], $all),
            'selected_links' => array_map(fn ($r) => ['source_type' => $r['source_type'], 'source_id' => $r['id'], 'proposal_id' => $r['proposal_id'], 'version' => $r['version'], 'context_version' => $r['context_version']], $selected),
            'context_links' => array_map(fn ($r) => ['source_type' => $r['source_type'], 'source_id' => $r['id'], 'proposal_id' => $r['proposal_id'], 'version' => $r['version'], 'context_version' => $r['context_version']], $all),
            // LF-1551 — payload index => process_emails id whose text is read live.
            'live' => array_filter(array_map(fn ($r) => $r['live'] ? $r['id'] : null, $selected)),
            // LF-1550 — what a summary says it could not read (date and the redacted subject).
            'unavailable_refs' => array_values(array_map(fn ($r) => ['source_type' => $r['source_type'], 'source_id' => $r['id'], 'sent_at' => $r['sent_at'], 'subject' => $r['subject']], $unavailableRows)),
        ];
    }

    /**
     * LF-1551 — the text of an unlinked email read from the mail server, cut
     * and redacted like a stored body (no process: no holder terms).
     *
     * @return array{body:string,truncated:bool}
     */
    public static function liveBody(string $text): array
    {
        $raw = ProcessEmailSummarizer::withoutQuotes($text);
        $body = ProcessEmailSummarizer::redact(mb_substr($raw, 0, self::MAX_BODY));

        return ['body' => mb_substr($body, 0, self::MAX_BODY), 'truncated' => mb_strlen($raw) > self::MAX_BODY || mb_strlen($body) > self::MAX_BODY];
    }

    private function payloadFor(array $row): array
    {
        return array_intersect_key($row, array_flip(['direction', 'sent_at', 'source_type', 'subject', 'body']));
    }

    private function single(User $user, string $type, int $id, mixed $proposalId, bool $allowUnavailable = false): array
    {
        // LF-1551 — an email of her OWN mailbox that is not linked to a process
        // (an index row: its text is read live). A linked email keeps the
        // process rule below, even in her own mailbox: losing the process (or a
        // consent withdrawal) still makes its summaries unavailable (#561).
        if ($type === 'process_email' && $proposalId === null) {
            $own = ProcessEmailAccess::ownEmails($user)->whereKey($id)->whereNull('proposal_id')->first();
            if ($own) {
                return [$this->normalise($own, $type, live: true)];
            }
        }
        if ($type === 'process_email') {
            $q = ProcessEmail::query()->whereKey($id)->whereNull('purged_at')->with('proposal');
        } elseif ($type === 'proposal_email_log') {
            $q = ProposalEmailLog::query()->whereKey($id)->whereNotNull('sent_at')->with('proposal');
        } else {
            throw ValidationException::withMessages(['summary' => 'Email não encontrado.']);
        }
        if ($proposalId !== null) {
            // The MIDA process guard has already authorised this exact process.
            // Do not load another process's email bytes before rejecting its ID.
            $q->where('proposal_id', (int) $proposalId);
        }
        $row = $q->first();
        if (! $row || ($proposalId !== null && (int) $row->proposal_id !== (int) $proposalId) || ! ProcessEmailAccess::allows($user, $row->proposal) || $row->proposal->rgpdWithdrawn() || (! $allowUnavailable && $type === 'process_email' && trim((string) $row->body_text) === '') || ($type === 'proposal_email_log' && ($row->email_type_key === ProcessClientEmailService::TYPE_KEY || ! $this->platformVisible($user, $row) || $this->failed($row) || (trim((string) $row->subject) === '' && trim((string) (($row->context ?? [])['body_preview'] ?? '')) === '')))) {
            throw ValidationException::withMessages(['summary' => 'Email não encontrado.']);
        }

        return [$this->normalise($row, $type)];
    }

    private function period(User $user, array $criteria): \Generator
    {
        if (($criteria['scope'] ?? self::SCOPE_LINKED) === self::SCOPE_MAILBOX && ! isset($criteria['proposal_id'])) {
            yield from $this->mailboxPeriod($user, ...$this->bounds($criteria));

            return;
        }
        $allowed = ProcessEmailAccess::scopeProposals(Proposal::query(), $user)
            ->where(fn ($q) => $q->whereNull('stage')->orWhere('stage', '!=', 'Recusado RGPD'))
            ->whereDoesntHave('proposalRgpdConsents', fn ($q) => $q->whereNull('superseded_at')->whereNotNull('signed_at')->whereNotNull('rejected_at'))
            ->pluck('id');
        if (isset($criteria['proposal_id'])) {
            $allowed = $allowed->filter(fn ($id) => (int) $id === (int) $criteria['proposal_id'])->values();
        }
        [$from, $to] = $this->bounds($criteria);
        // Same visibility as ProcessEmailController::thread: all mailbox owners
        // within proposals authorised for this user. Never query a global mailbox.
        $process = ProcessEmail::whereIn('proposal_id', $allowed)->whereNull('purged_at')->where('sent_at', '>', $from)->where('sent_at', '<=', $to)->with('proposal')->lazyById(100);
        $platformAllowed = ProcessManagementAccess::allows($user)
            ? ProcessManagementAccess::proposalsQuery($user)->whereIn('id', $allowed)->pluck('id') : [];
        $logs = ProposalEmailLog::whereIn('proposal_id', $platformAllowed)->where('sent_at', '>', $from)->where('sent_at', '<=', $to)->with('proposal')->lazyById(100);
        // Process emails take precedence over platform previews with the same Message-ID.
        foreach ($process as $row) {
            yield $this->normalise($row, 'process_email');
        }
        foreach ($logs as $row) {
            if ($row->email_type_key === ProcessClientEmailService::TYPE_KEY || $this->failed($row) || (trim((string) $row->subject) === '' && trim((string) (($row->context ?? [])['body_preview'] ?? '')) === '')) {
                continue; // A failed attempt is not a sent email.
            }
            yield $this->normalise($row, 'proposal_email_log');
        }
    }

    /**
     * LF-1551 — every email of her own mailbox in the period, as the inbox
     * lists them (ProcessEmailAccess::ownEmails). A linked one keeps the process
     * rule (a process she is authorised on today, holder consent not withdrawn),
     * exactly as in the `linked` scope and in single().
     */
    private function mailboxPeriod(User $user, Carbon $from, Carbon $to): \Generator
    {
        $allowed = [];
        $rows = ProcessEmailAccess::ownEmails($user)->where('sent_at', '>', $from)->where('sent_at', '<=', $to)->with('proposal')->lazyById(100);
        foreach ($rows as $row) {
            if ($row->proposal_id === null) {
                yield $this->normalise($row, 'process_email', live: true);

                continue;
            }
            $allowed[$row->proposal_id] ??= $row->proposal && ProcessEmailAccess::allows($user, $row->proposal) && ! $row->proposal->rgpdWithdrawn();
            if ($allowed[$row->proposal_id]) {
                yield $this->normalise($row, 'process_email');
            }
        }
    }

    /** @return array{0:Carbon,1:Carbon} */
    private function bounds(array $criteria): array
    {
        if (! isset($criteria['from'], $criteria['to'])) {
            throw ValidationException::withMessages(['summary' => 'Indica o período do resumo.']);
        }
        $from = Carbon::parse($criteria['from'])->setTimezone(config('app.timezone'));
        $to = Carbon::parse($criteria['to'])->setTimezone(config('app.timezone'));
        if ($from->gte($to)) {
            throw ValidationException::withMessages(['summary' => 'O início tem de ser anterior ao fim.']);
        }
        // Existing source timestamps have no offset. A bound in the repeated
        // autumn hour cannot distinguish the two instants; refuse false coverage.
        foreach ([$from, $to] as $bound) {
            if (self::repeatedHour($bound) !== null) {
                throw ValidationException::withMessages(['summary' => 'Escolhe limites fora da hora repetida da mudança de horário.']);
            }
        }

        return [$from, $to];
    }

    /**
     * The repeated autumn hour that makes $bound ambiguous against local source
     * timestamps, as [first, end) Unix seconds (both copies of the wall hour), or
     * null when $bound is unambiguous. LF-101146: callers that pick a default bound
     * use it to step out of the hour instead of having bounds() refuse it.
     *
     * @return array{0:int,1:int}|null
     */
    public static function repeatedHour(Carbon $bound): ?array
    {
        $bound = $bound->copy()->setTimezone(config('app.timezone'));
        $previousOffset = null;
        foreach ($bound->getTimezone()->getTransitions($bound->timestamp - 86400, $bound->timestamp + 86400) ?: [] as $transition) {
            $repeat = ($previousOffset ?? $transition['offset']) - $transition['offset'];
            if ($repeat > 0 && $bound->timestamp >= $transition['ts'] - $repeat && $bound->timestamp < $transition['ts'] + $repeat) {
                return [$transition['ts'] - $repeat, $transition['ts'] + $repeat];
            }
            $previousOffset = $transition['offset'];
        }

        return null;
    }

    private function platformVisible(User $user, ProposalEmailLog $row): bool
    {
        return ProcessManagementAccess::allows($user)
            && ProcessManagementAccess::proposalsQuery($user)->whereKey($row->proposal_id)->exists();
    }

    /** Same failed-attempt classification as the unified timeline PlatformSource. */
    private function failed(ProposalEmailLog $row): bool
    {
        return in_array($row->email_type_key, [ProcessManagementController::BANK_EMAIL_FAILED_TYPE,
            ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE, ProcessManagementController::PROCESS_NOTE_EMAIL_FAILED_TYPE], true)
            || (bool) (($row->context ?? [])['failed'] ?? false);
    }

    private function normalise($row, string $type, bool $live = false): array
    {
        $body = $type === 'process_email' ? (string) $row->body_text : (string) (($row->context ?? [])['body_preview'] ?? '');
        $rawOriginalBody = $body;
        $subject = trim((string) $row->subject);
        $terms = $row->proposal ? ProcessEmailSummarizer::holderTerms($row->proposal) : [];
        $subject = preg_replace(\App\Services\BankEmailCorrelation::TOKEN_PATTERN, '', $subject) ?? $subject;
        $rawSubject = $subject;
        $rawBody = ProcessEmailSummarizer::withoutQuotes($body);
        $truncated = $type === 'proposal_email_log' || mb_strlen($rawSubject) > self::MAX_SUBJECT || mb_strlen($rawOriginalBody) > self::MAX_BODY;
        $subject = ProcessEmailSummarizer::redact(mb_substr($rawSubject, 0, self::MAX_SUBJECT), $terms);
        $body = ProcessEmailSummarizer::redact(mb_substr($rawBody, 0, self::MAX_BODY), $terms);
        $truncated = $truncated || (bool) ($row->truncated ?? false)
            || mb_strlen($subject) > self::MAX_SUBJECT || mb_strlen($body) > self::MAX_BODY;
        $subject = mb_substr($subject, 0, self::MAX_SUBJECT);
        $body = mb_substr($body, 0, self::MAX_BODY);
        $message = $row->message_id ?? null;

        // Both summary and MIDA context versions represent the material source:
        // only mailbox read state and its update timestamp are non-material.
        $contextAttributes = $row->getRawOriginal();
        if ($type === 'process_email') {
            unset($contextAttributes['read_at'], $contextAttributes['updated_at']);
        }
        $contextVersion = hash('sha256', json_encode([$type, $contextAttributes, $terms], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        // `updated_at` changes when the mailbox marks a message as read. That
        // is presentation state, not a change to the authorised source. Keep
        // the fingerprint tied to content and material source metadata so a
        // cached summary survives opening the email and refreshing the page.
        return ['id' => (int) $row->id, 'source_type' => $type, 'proposal_id' => $row->proposal_id === null ? null : (int) $row->proposal_id, 'live' => $live, 'direction' => $type === 'process_email' ? $row->direction : ProcessEmail::DIRECTION_OUT, 'sent_at' => $row->sent_at?->toIso8601String(), 'sort' => $row->sent_at?->toIso8601String() ?? '', 'subject' => $subject, 'body' => $body, 'available' => $live || $type !== 'process_email' || trim($rawOriginalBody) !== '', 'truncated' => $truncated, 'context_version' => $contextVersion, 'version' => $contextVersion, 'message_key' => $message ? strtolower(trim($message, " <>\t")) : null];
    }
}
