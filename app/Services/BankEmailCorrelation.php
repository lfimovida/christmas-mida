<?php

namespace App\Services;

use App\Models\Proposal;
use Illuminate\Support\Str;

/**
 * How an email to a bank says which process it belongs to — and how, one day,
 * the reply finds its way back.
 *
 * This class is the whole contract in one place, on purpose: the subject is
 * written here and will be READ somewhere else entirely (the inbound poller
 * that lands after the `bancos@` mailbox exists). Splitting the two halves
 * across the codebase is how a format quietly drifts and stops matching.
 *
 * Three things travel out with every automatic email to a bank:
 *
 *  1. A DELIMITED process token, `[LF-5001]`. The delimiters are the point.
 *     Process numbers are bare integers now, so a loose `5001` in a subject is
 *     indistinguishable from a value, a date or an amount and cannot be used to
 *     match anything later. Square brackets make it searchable without
 *     ambiguity, and they survive the `Re:` / `Fwd:` prefixes and the
 *     `[EXTERNAL]` banners that mail systems staple on (the pattern looks for
 *     the token anywhere in the line, never at the start).
 *  2. The holders' full name and NIF (LF-1094 / LF-100079) — the second way
 *     home when a bank manager rewrites the subject and loses the token, and
 *     the key that lets a received FINE be matched to a client.
 *  3. A Message-ID we generate ourselves rather than let the transport invent,
 *     stored on the send's log row. A reply quotes it in `In-Reply-To`, which
 *     is the most reliable of the three because no human can retype it.
 *
 * OPEN QUESTION, for the L&F and not for us: whether the subject should carry
 * the full NIF or only its last digits. A subject travels in clear text through
 * systems we do not control. LF-1094/LF-1095 as written ask for the full
 * number, which is what this does; narrowing it is a one-line change here.
 */
class BankEmailCorrelation
{
    /**
     * The token, and the pattern that reads it back.
     *
     * Documented together so the inbound side has one authority to point at.
     * Case-insensitive on the prefix because mail clients and humans will not
     * be careful about it.
     */
    public const TOKEN_PATTERN = '/\[\s*LF-\s*([A-Za-z0-9._\-\/]+?)\s*\]/i';

    /** The bracketed process token, e.g. "[LF-5001]". */
    public static function token(Proposal $proposal): string
    {
        return '[LF-' . self::processReference($proposal) . ']';
    }

    /**
     * What the token carries: the number the team quotes to a bank.
     *
     * A process with no number falls back to its primary key, prefixed with a
     * `P`. The prefix is not decoration — without it `[LF-8]` would mean either
     * "the process numbered 8" or "the process with id 8", which are different
     * processes, and the reader would have no way to tell which.
     */
    public static function processReference(Proposal $proposal): string
    {
        $number = trim((string) $proposal->number);

        return $number !== '' ? $number : 'P' . $proposal->id;
    }

    /**
     * Pull the process reference out of a subject line — the inbound half of
     * the contract. Lives here, and is tested here, so the format can never be
     * changed on the outbound side alone.
     */
    public static function processReferenceFromSubject(?string $subject): ?string
    {
        if (!$subject || !preg_match(self::TOKEN_PATTERN, $subject, $matches)) {
            return null;
        }

        return trim($matches[1]) ?: null;
    }

    /**
     * "João Silva (NIF 123456789) e Maria Santos (NIF 987654321)".
     *
     * All holders, first holder first. A holder with no NIF on file still
     * contributes their name — a partial key beats none, and the token is
     * carrying the load anyway.
     */
    public static function holdersLabel(Proposal $proposal): ?string
    {
        $proposal->loadProposalDetails();
        $holders = $proposal->proposalDetails?->accountHolders;

        if (!$holders || $holders->isEmpty()) {
            return null;
        }

        $labels = $holders
            ->sortByDesc(fn ($h) => (bool) $h->first_holder)
            ->map(function ($holder) {
                $name = trim((string) $holder->name);
                if ($name === '') {
                    return null;
                }
                $nif = trim((string) $holder->nif);

                return $nif !== '' ? "{$name} (NIF {$nif})" : $name;
            })
            ->filter()
            ->values();

        if ($labels->isEmpty()) {
            return null;
        }

        // "A e B", "A, B e C" — Portuguese list, not a comma-joined dump.
        if ($labels->count() === 1) {
            return $labels->first();
        }

        $last = $labels->pop();

        return $labels->implode(', ') . ' e ' . $last;
    }

    /**
     * The subject of an email going out to a bank.
     *
     * $tail is what this particular email is about ("Documentação do processo",
     * "Pedido de simulação"). $override is the subject the Gestora de Crédito
     * typed for a custom email: her words always survive, as the tail, but the
     * correlation head is always this process's.
     *
     * The head is rebuilt rather than trusted, and any token already inside her
     * text is stripped first, because the two failure modes are both real and
     * both silent. A subject she wrote without a token produces a reply nothing
     * can match. A subject carrying ANOTHER process's token — pasted from the
     * previous email she wrote, which is exactly how it happens — produces a
     * reply that matches confidently to the WRONG process, which is worse: no
     * one notices, and a bank's simulation lands on someone else's file. Same
     * reasoning puts the holders' name and NIF back on a custom subject, since
     * they are the second way home when the token is lost in the thread.
     *
     * A GC who genuinely wants to point at another process can name it in
     * words; the bracketed form is reserved for the machine.
     *
     * $bankInternalNumber (LF-1755) is L&F's own number at the bank this email
     * goes to (App\Support\BankInternalNumber); null or empty = no change.
     */
    public static function subject(Proposal $proposal, string $tail, ?string $override = null, ?string $bankInternalNumber = null): string
    {
        $override = trim((string) $override);
        if ($override !== '') {
            $override = trim((string) preg_replace(self::TOKEN_PATTERN, '', $override));
        }

        $parts = array_filter([
            self::holdersLabel($proposal),
            $override !== '' ? $override : trim($tail),
        ]);

        // The token and the holders are joined by a space, the descriptive tail
        // by an em dash, so the machine-readable head reads as one unit.
        $head = self::token($proposal);

        // LF-1755: L&F's own number at THIS bank, right after the token. At the
        // front because Str::limit below cuts from the end; it does not match
        // TOKEN_PATTERN ("Nº L&F", never "[LF-"), so reply matching is unchanged.
        $bankInternalNumber = trim((string) $bankInternalNumber);
        $joiner = ' ';
        if ($bankInternalNumber !== '') {
            $head .= ' Nº L&F '.$bankInternalNumber;
            $joiner = ' — ';
        }
        $rest = implode(' — ', $parts);

        return Str::limit(trim($rest === '' ? $head : $head.$joiner.$rest), 240, '');
    }

    /**
     * A Message-ID of our own making, set on the outgoing message instead of
     * left to the transport.
     *
     * Generating it means it is known before the send rather than scraped
     * afterwards — it survives a queued or faked transport, and it cannot go
     * missing on the one path that mattered. The proposal id is embedded so a
     * reply is still traceable if the log row is ever lost.
     */
    public static function messageId(Proposal $proposal): string
    {
        return sprintf('lf.%d.%s@%s', $proposal->id, Str::lower(Str::random(24)), self::messageIdDomain());
    }

    /**
     * The proposal id encoded in one of our Message-IDs — ours meaning the
     * domain matches too, not merely the shape.
     *
     * IMPORTANT for whoever builds the inbound poller: this is a convenience
     * for logs and debugging, NOT an authentication step. `In-Reply-To` is a
     * header anyone can write, so an id that merely looks like ours proves
     * nothing about who sent the mail. The poller must match against the
     * indexed `proposal_email_logs.message_id` column — a row we wrote, with a
     * 24-character random local part nobody can guess — and treat a miss as a
     * miss. Parsing the id instead would let a forged header attach an
     * attachment to any process by number.
     */
    public static function proposalIdFromMessageId(?string $messageId): ?int
    {
        if (!$messageId) {
            return null;
        }

        $pattern = '/^<?lf\.(\d+)\.[a-z0-9]+@' . preg_quote(self::messageIdDomain(), '/') . '>?$/i';

        return preg_match($pattern, trim($messageId), $matches) ? (int) $matches[1] : null;
    }

    private static function messageIdDomain(): string
    {
        $from = (string) config('mail.from.address');
        $domain = Str::after($from, '@');

        if ($domain === '' || $domain === $from) {
            $domain = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'lfimovida.pt';
        }

        return $domain;
    }
}
