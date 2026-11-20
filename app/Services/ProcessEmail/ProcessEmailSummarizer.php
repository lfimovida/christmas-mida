<?php

namespace App\Services\ProcessEmail;

use App\Models\ProcessEmail;
use App\Models\ProcessEmailSummary;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaProviderFactory;
use App\Support\EmailSummaryCertaintyGuard;
use App\Support\ProcessEmailAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Resumo por IA dos emails de um processo num dia (LF-100393).
 *
 * Só corre com PROCESS_EMAIL_AI_SUMMARIES ligado E o Azure OpenAI da Mida
 * configurado; desligado, nenhum dado sai. E só a pedido («Resumir»), nunca
 * sozinho: cada envio de dados de cliente ao serviço de IA é uma ação de
 * alguém que vê o processo.
 *
 * O QUE É ENVIADO (e é o que o ecrã diz a quem carrega no botão), por email do
 * dia (LF-1550: todos, em lotes de 20 — cada lote dá um resumo parcial e os
 * parciais juntam-se num só; teto de MAX_PER_DAY): a hora; se foi a gestora que escreveu ou se chegou, e de
 * que banco quando o remetente é um banco do processo; o assunto sem o token;
 * o texto, sem as linhas citadas de emails anteriores e cortado a 2 000
 * caracteres; quantos anexos. Antes de sair, os nomes e NIF dos titulares do
 * processo, os endereços de email, os NIF (9 algarismos, com ou sem PT e
 * separadores), os IBAN e os números de telefone são substituídos por
 * marcadores. Não vão nomes de ficheiros, destinatários, nem o número do
 * processo.
 *
 * O resumo é dado do processo: fica em process_email_summaries e é apagado
 * na retirada de consentimento (RgpdConsentWithdrawalService).
 */
class ProcessEmailSummarizer
{
    /** LF-1550 — emails por pedido ao modelo (um lote), já não o máximo do dia. */
    public const MAX_EMAILS = 20;

    /** LF-1550 — o teto de custo de um resumo de um dia. */
    public const MAX_PER_DAY = 200;

    public const MAX_CHARS_PER_EMAIL = 2000;

    public const SYSTEM_PROMPT = 'És assistente de uma gestora de crédito à habitação em Portugal. '
        . 'Recebes os emails de UM processo de crédito trocados num dia (com bancos, com o cliente ou com colegas). '
        . 'Escreve em português de Portugal um resumo de 2 a 5 frases curtas: o que cada parte pediu, enviou ou decidiu, '
        . 'e o que fica pendente e de quem. Só factos que estão nos emails; não inventes valores, prazos nem nomes. '
        . 'Não repitas marcadores como [email] ou [NIF]. Sem saudações nem conclusões. '
        . 'Atribui cada pedido e cada promessa a quem o fez, só quando a linha do email ou o texto o tornam explícito. '
        . 'Mantém a modalidade e o tempo verbal: «vai enviar» não é «enviou» nem «foi confirmado». '
        . 'Nunca escrevas confirmado, garantido ou acordado a não ser que um email o diga expressamente. '
        . 'Mantém datas e prazos tal como estão escritos.';

    public const WITHDRAWN = 'O titular retirou o consentimento RGPD: o resumo não foi guardado.';
    public const NOT_GIVEN = 'O consentimento RGPD deste processo expirou ou não foi dado: o resumo não foi guardado.';

    /** LF-100600: «retirou» só se assinou e saiu. */
    public static function closedMessage(int $proposalId): string
    {
        return Proposal::rgpdClosedRefusalFor($proposalId) === Proposal::RGPD_CLOSED_REFUSAL_WITHDRAWN ? self::WITHDRAWN : self::NOT_GIVEN;
    }

    public const UNSUPPORTED_CERTAINTY = 'O resumo da IA dava como confirmado algo que os emails não confirmam, por isso não foi guardado. Tenta de novo.';

    private readonly MidaProvider $provider;

    /**
     * LF-100059 — client email bodies: MIDA_EMAIL_SUMMARY_PROVIDER (default
     * azure), never the chat's MIDA_AI_PROVIDER. A fake bound by a test is kept.
     */
    public function __construct(MidaProvider $provider)
    {
        $this->provider = MidaProviderFactory::forConsumer(self::class, $provider);
    }

    public static function enabled(): bool
    {
        return (bool) config('process_email.ai_summaries')
            && ! empty(config('services.mida.azure.endpoint'))
            && ! empty(config('services.mida.azure.api_key'));
    }

    /** LF-100590 (R2) — what the manager sees when an email left the day during the summary. */
    public const EMAILS_CHANGED = 'Os emails deste dia mudaram durante o resumo: pede de novo.';

    /**
     * The emails of a process on a day (application time, Lisbon) that go to
     * the model, oldest first. LF-1550: all of them (at most MAX_PER_DAY + 1,
     * so summarize() can refuse a day over the ceiling), in batches.
     * #787 review MED-1 — $upToId: only the emails the fingerprint counted
     * (ids grow), so the counts stored with the text are the ones it read.
     */
    public static function emailsOf(Proposal $proposal, string $day, ?int $upToId = null)
    {
        return self::dayQuery($proposal, $day)
            ->when($upToId !== null, fn ($q) => $q->where('id', '<=', $upToId))
            ->orderBy('sent_at')
            ->orderBy('id')
            ->withCount('attachments')
            ->limit(self::MAX_PER_DAY + 1)
            ->get()
            ->values();
    }

    /**
     * How many emails the day has and the newest id — over ALL of them, not
     * only the ones summarised, so a summary goes stale when any new email
     * arrives, even past MAX_EMAILS.
     *
     * LF-100590 (R3 do #787) — and a hash of what promptFor() reads from each
     * of them (sender side, bank, subject, text, time, attachment count): a
     * change of content with the same count and newest id (bank_name written
     * after recording, an attachment stored later, one email swapped for
     * another) also leaves the summary stale. Computed in SQL, so no email
     * text is loaded for it.
     *
     * @return array{count: int, last_id: int, hash: string}
     */
    public static function dayFingerprint(Proposal $proposal, string $day): array
    {
        $row = self::dayQuery($proposal, $day)->selectRaw('COUNT(*) AS c, MAX(id) AS m')->first();

        $parts = self::dayQuery($proposal, $day)
            ->orderBy('id')
            // selectRaw BEFORE withCount: with no columns set, withCount adds
            // `process_emails.*` and every email body would be loaded.
            ->selectRaw("id, CONCAT_WS('|', id, COALESCE(direction, ''), COALESCE(bank_name, ''), COALESCE(sent_at, ''), MD5(COALESCE(subject, '')), MD5(COALESCE(body_text, ''))) AS part")
            ->withCount('attachments')
            ->get()
            ->map(fn ($e) => $e->part . '|' . (int) $e->attachments_count)
            ->implode("\n");

        return ['count' => (int) ($row->c ?? 0), 'last_id' => (int) ($row->m ?? 0), 'hash' => hash('sha256', $parts)];
    }

    /**
     * LF-100590 (R2 do #787) — at write time, with the process row locked:
     * every email the summary read is still on this process and day. An email
     * unlinked while the model was answering must not leave its text behind
     * in a summary nobody deletes afterwards.
     *
     * @param  list<int>  $readIds
     */
    private static function stillOnTheDay(Proposal $proposal, string $day, array $readIds): bool
    {
        return $readIds === []
            || self::dayQuery($proposal, $day)->whereIn('id', $readIds)->count() === count(array_unique($readIds));
    }

    private static function dayQuery(Proposal $proposal, string $day)
    {
        $start = Carbon::parse($day)->startOfDay();

        return ProcessEmail::where('proposal_id', $proposal->id)
            ->whereNull('purged_at')
            ->where('sent_at', '>=', $start)
            ->where('sent_at', '<', $start->copy()->addDay());
    }

    public function summarize(Proposal $proposal, string $day, User $by): ProcessEmailSummary
    {
        if (! self::enabled()) {
            throw ValidationException::withMessages(['summary' => 'Os resumos por IA não estão ligados neste ambiente.']);
        }

        // Taken before the emails are read and before the model call: an email
        // arriving meanwhile leaves the summary stale instead of silently
        // «up to date» (#787 review MED-1: and is not read without being counted).
        $fingerprint = self::dayFingerprint($proposal, $day);
        $emails = self::emailsOf($proposal, $day, $fingerprint['last_id']);
        if ($emails->isEmpty()) {
            throw ValidationException::withMessages(['summary' => 'Não há emails deste processo nesse dia.']);
        }
        if ($emails->count() > self::MAX_PER_DAY) {
            throw ValidationException::withMessages(['summary' => 'Este dia tem mais de ' . self::MAX_PER_DAY . ' emails: o resumo por IA não está disponível para ele.']);
        }
        $key = ['proposal_id' => $proposal->id, 'day' => Carbon::parse($day)->toDateString()];
        $base = ['email_count' => $fingerprint['count'], 'last_email_id' => $fingerprint['last_id'], 'content_hash' => $fingerprint['hash'], 'generated_by' => $by->id];

        if ($emails->count() <= self::MAX_EMAILS) {
            // One batch: exactly the old synchronous request.
            $prompt = self::promptFor($emails, self::holderTerms($proposal));
            try {
                $summary = $this->ask([
                    ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                    ['role' => 'user', 'content' => $prompt],
                ], [$prompt], fn () => self::guardRun($proposal->id, null, null, $by->id));
            } catch (EmailSummaryRunStopped $e) {
                throw ValidationException::withMessages(['summary' => $e->reason === EmailSummaryRunStopped::CONSENT
                    ? self::closedMessage((int) $proposal->id) : 'Já não tens acesso aos emails deste processo: o resumo não foi feito.']);
            }
            $read = $emails->count();
            $readIds = $emails->pluck('id')->map(fn ($v) => (int) $v)->all();

            return self::writeUnlessWithdrawn($proposal, function () use ($proposal, $day, $key, $base, $summary, $read, $readIds) {
                if (! self::stillOnTheDay($proposal, $day, $readIds)) {
                    throw ValidationException::withMessages(['summary' => self::EMAILS_CHANGED]);
                }

                return ProcessEmailSummary::updateOrCreate($key, $base + [
                    'summary' => mb_substr($summary, 0, 3000), 'status' => ProcessEmailSummary::STATUS_COMPLETED,
                    // #787 review MED-3 — a coverage on every new summary: null now means «saved before LF-1550».
                    // R5 — the emails actually read, not the count taken before reading them.
                    'generation' => null, 'coverage' => ['total' => $read, 'selected' => $read, 'failed' => 0, 'over_limit' => 0, 'partial' => false, 'batches' => 1, 'missing' => []],
                ]);
            });
        }

        // LF-1550 (revisão MED-2 do #787) — more than one batch: never inside the
        // HTTP request. The row goes «pending» with its progress and generate()
        // runs after the response (the controller schedules it); the card polls.
        return self::writeUnlessWithdrawn($proposal, function () use ($key, $base, $emails) {
            $current = ProcessEmailSummary::where($key)->lockForUpdate()->first();
            if ($current && $current->inProgress()) {
                return $current; // already being generated: no second run
            }

            $pending = ['status' => ProcessEmailSummary::STATUS_PENDING, 'generation' => (string) Str::uuid(),
                'coverage' => ['total' => $emails->count(), 'progress' => ['done' => 0, 'batches' => (int) ceil($emails->count() / self::MAX_EMAILS)]]];
            if ($current) {
                // Re-asking keeps the previous summary (text and the counts it
                // was made from) until a new one is written: if every batch
                // fails, the day still shows its last summary.
                $current->update($pending);

                return $current;
            }

            return ProcessEmailSummary::create($key + $base + ['summary' => null] + $pending);
        });
    }

    /**
     * LF-1550 — the batches of a pending day summary, after the response:
     * map (one request per MAX_EMAILS, a pause between them, the lease renewed
     * at every request), reduce, and a failed batch makes the summary partial
     * (coverage.missing lists its emails) instead of failing it. Never throws.
     *
     * #787 review: before EVERY request (map and reduce) the row must still be
     * this pending generation and the process must still allow AI processing
     * (guardRun), or the run stops (HIGH-1); the coverage counts every email of
     * the day, so a day past MAX_PER_DAY reads partial (MED-1); $by is who
     * asked for this generation and becomes generated_by when it completes (LOW-1).
     */
    public function generate(int $id, string $generation, ?int $by = null): void
    {
        $row = ProcessEmailSummary::whereKey($id)->where('generation', $generation)->where('status', ProcessEmailSummary::STATUS_PENDING)->first();
        if (! $row) {
            return;
        }
        try {
            $proposal = Proposal::findOrFail($row->proposal_id);
            if (! self::enabled() || $proposal->stage === 'Recusado RGPD') {
                throw new \RuntimeException('unavailable');
            }
            // Taken before the model calls, as in summarize(): stored with the new text only.
            $fingerprint = self::dayFingerprint($proposal, $row->day->toDateString());
            $read = self::emailsOf($proposal, $row->day->toDateString(), $fingerprint['last_id']);
            $emails = $read->take(self::MAX_PER_DAY);
            $batches = $emails->chunk(self::MAX_EMAILS)->values();
            $terms = self::holderTerms($proposal);
            // MED-1 — the day's real total, not the emails the cap let in.
            // R5 — from what is there when read (an email deleted after the
            // count is not «over the limit»): only a read past the cap counts
            // the rest, among the emails the fingerprint saw.
            $overLimit = $read->count() > self::MAX_PER_DAY
                ? max(0, self::dayQuery($proposal, $row->day->toDateString())->where('id', '<=', $fingerprint['last_id'])->count() - $emails->count())
                : 0;
            $total = $emails->count() + $overLimit;
            $requester = $by ?? ($row->generated_by === null ? null : (int) $row->generated_by);
            $guard = fn () => self::guardRun($proposal->id, $id, $generation, $requester);
            $beat = fn (int $done) => ProcessEmailSummary::whereKey($id)->where('generation', $generation)->where('status', ProcessEmailSummary::STATUS_PENDING)
                ->update(['coverage' => json_encode(['total' => $total, 'progress' => ['done' => $done, 'batches' => $batches->count()]]), 'updated_at' => now()]);

            $prompts = [];
            $partials = [];
            $missing = [];
            foreach ($batches as $n => $batch) {
                if ($n > 0) {
                    EmailSummaryBatcher::pause();
                }
                $beat($n);
                $prompt = self::promptFor($batch, $terms);
                try {
                    $partials[] = ['from' => $batch->first()->sent_at?->toIso8601String(), 'to' => $batch->last()->sent_at?->toIso8601String(),
                        'summary' => $this->ask([
                            ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                            ['role' => 'user', 'content' => $prompt],
                        ], [$prompt], $guard)];
                    $prompts[] = $prompt;
                } catch (EmailSummaryRunStopped $e) {
                    throw $e; // not a failed batch: the whole run ends here
                } catch (\Throwable) {
                    // A failed batch: the summary says which emails it did not read.
                    $missing = array_merge($missing, $batch->pluck('id')->map(fn ($v) => (int) $v)->all());
                }
            }
            if ($partials === []) {
                throw new \RuntimeException('every batch failed');
            }
            $summary = count($partials) === 1 ? $partials[0]['summary']
                : EmailSummaryBatcher::reduce($partials, function (array $messages) use ($beat, $batches, $prompts, $guard) {
                    EmailSummaryBatcher::pause();
                    $beat($batches->count());

                    return $this->ask($messages, $prompts, $guard);
                });

            $readIds = $emails->pluck('id')->map(fn ($v) => (int) $v)->all();
            self::writeUnlessWithdrawn($proposal, function () use ($id, $generation, $summary, $total, $overLimit, $missing, $batches, $fingerprint, $by, $proposal, $row, $readIds) {
                $current = ProcessEmailSummary::whereKey($id)->lockForUpdate()->first();
                if (! $current || $current->generation !== $generation || $current->status !== ProcessEmailSummary::STATUS_PENDING) {
                    return $current;
                }
                // LF-100590 (R2) — an email that left the day meanwhile: the run fails, nothing is written.
                if (! self::stillOnTheDay($proposal, $row->day->toDateString(), $readIds)) {
                    throw new \RuntimeException('emails changed');
                }
                $current->update(['summary' => mb_substr($summary, 0, 3000), 'status' => ProcessEmailSummary::STATUS_COMPLETED,
                    'email_count' => $fingerprint['count'], 'last_email_id' => $fingerprint['last_id'], 'content_hash' => $fingerprint['hash'],
                    'coverage' => ['total' => $total, 'selected' => $total - $overLimit - count($missing), 'failed' => count($missing),
                        'over_limit' => $overLimit, 'partial' => $overLimit > 0 || $missing !== [],
                        'batches' => $batches->count(), 'missing' => $missing]]
                    + ($by !== null ? ['generated_by' => $by] : []));

                return $current;
            });
        } catch (\Throwable $e) {
            // One categorical line; no email content, prompt or provider text.
            $failed = ProcessEmailSummary::whereKey($id)->where('generation', $generation)->where('status', ProcessEmailSummary::STATUS_PENDING)
                ->update(['status' => ProcessEmailSummary::STATUS_FAILED]); // the previous summary, if any, stays
            if ($failed) {
                Log::warning('Resumo do dia por IA falhou', ['summary_id' => $id, 'exception' => get_class($e)]
                    + ($e instanceof EmailSummaryRunStopped ? ['reason' => $e->reason] : []));
            }
        }
    }

    /**
     * O modelo demora segundos; o titular pode ter retirado o consentimento
     * entretanto. Grava-se com a linha do processo bloqueada e a etapa
     * relida (o padrão do writeUnlessRgpdWithdrawn): ou o resumo existe
     * antes da retirada e o expurgo apaga-o, ou a retirada acabou primeiro
     * e o resumo não chega a existir.
     */
    private static function writeUnlessWithdrawn(Proposal $proposal, \Closure $write): ?ProcessEmailSummary
    {
        return DB::transaction(function () use ($proposal, $write) {
            if (Proposal::whereKey($proposal->id)->lockForUpdate()->value('stage') === 'Recusado RGPD') {
                throw ValidationException::withMessages(['summary' => self::closedMessage((int) $proposal->id)]);
            }

            return $write();
        });
    }

    /**
     * #787 review HIGH-1 — antes de CADA pedido ao modelo de um resumo por
     * lotes: a linha ainda é esta geração pendente (o expurgo da retirada de
     * consentimento apaga-a) e o processo ainda existe e não tem o
     * consentimento retirado. Se não, o resumo para aqui: nada mais sai.
     */
    private static function guardRun(int $proposalId, ?int $id, ?string $generation, ?int $userId): void
    {
        // $id null: the one-batch day, inside the request (there is no row yet).
        if ($id !== null && ! ProcessEmailSummary::whereKey($id)->where('generation', $generation)->where('status', ProcessEmailSummary::STATUS_PENDING)->exists()) {
            throw new EmailSummaryRunStopped(EmailSummaryRunStopped::GONE);
        }
        $proposal = Proposal::find($proposalId);
        if ($proposal?->rgpdWithdrawn() !== false) {
            throw new EmailSummaryRunStopped(EmailSummaryRunStopped::CONSENT);
        }
        // #787 re-review R4 — whoever asked still sees this process's emails
        // (the page's check, ProcessEmailController::authorizeProcess).
        // Archived = the platform's own rule (the 403 of EnsureUserIsActive), not a copy of it.
        $user = $userId === null ? null : User::find($userId);
        if (! $user || \App\Http\Middleware\EnsureUserIsActive::isInactive($user) || (int) $proposal->business_sector_id !== 2 || ! ProcessEmailAccess::canUseMailbox($user) || ! ProcessEmailAccess::allows($user, $proposal)) {
            throw new EmailSummaryRunStopped(EmailSummaryRunStopped::ACCESS);
        }
    }

    /**
     * Um pedido ao modelo (um lote ou um passo do reduce), com as verificações do texto.
     * #787 re-review R1 — $guard corre antes de CADA tentativa, também as do adaptador.
     */
    private function ask(array $messages, #[\SensitiveParameter] array $grounding, \Closure $guard): string
    {
        try {
            $response = EmailSummaryBatcher::chat($this->provider, $messages, $guard);
        } catch (\Throwable $e) {
            throw EmailSummaryRunStopped::in($e) ?? $e;
        }
        $summary = trim((string) ($response['content'] ?? ''));
        if ($summary === '') {
            throw ValidationException::withMessages(['summary' => 'O serviço de IA não devolveu um resumo. Tenta de novo.']);
        }
        // B2 — the same lexical filter as the email summaries: «confirmado/garantido/
        // acordado» that no sentence of the day's emails affirms is not stored.
        if (EmailSummaryCertaintyGuard::unsupported($summary, $grounding)) {
            throw ValidationException::withMessages(['summary' => self::UNSUPPORTED_CERTAINTY]);
        }

        return $summary;
    }

    /** O texto que vai para o modelo — público para o teste dizer o que sai. */
    /**
     * Os nomes e NIF dos titulares deste processo, para saírem do texto antes
     * de ir para o modelo (o resumo não precisa de saber quem é o cliente).
     *
     * @return array<int, string>
     */
    public static function holderTerms(Proposal $proposal): array
    {
        $proposal->loadProposalDetails();

        return collect($proposal->proposalDetails?->accountHolders ?? [])
            ->flatMap(fn ($h) => [trim((string) $h->name), preg_replace('/\D/', '', (string) $h->nif)])
            ->filter(fn ($t) => mb_strlen((string) $t) >= 3)
            ->unique()
            ->values()
            ->all();
    }

    public static function promptFor($emails, array $holderTerms = []): string
    {
        $blocks = [];
        foreach ($emails as $email) {
            $who = $email->direction === ProcessEmail::DIRECTION_OUT
                ? 'Enviado pela gestora'
                : ($email->bank_name ? 'Recebido do banco ' . $email->bank_name : 'Recebido de um remetente externo');
            $subject = trim((string) preg_replace(\App\Services\BankEmailCorrelation::TOKEN_PATTERN, '', (string) $email->subject));

            $lines = [
                '[' . ($email->sent_at?->format('H:i') ?? '--:--') . '] ' . $who,
                'Assunto: ' . self::redact($subject, $holderTerms),
                'Texto: ' . self::redact(mb_substr(self::withoutQuotes((string) $email->body_text), 0, self::MAX_CHARS_PER_EMAIL), $holderTerms),
            ];
            if ((int) $email->attachments_count > 0) {
                $lines[] = 'Anexos: ' . (int) $email->attachments_count;
            }
            $blocks[] = implode("\n", $lines);
        }

        return "Emails do dia:\n\n" . implode("\n\n---\n\n", $blocks);
    }

    /**
     * Tira as linhas citadas («> …») e o email anterior que os programas
     * põem por baixo de uma resposta («Em … escreveu:», «-----Original
     * Message-----», «De: … Enviado: …»). O resumo é do que ESTE email diz.
     */
    public static function withoutQuotes(string $text): string
    {
        $out = [];
        foreach (explode("\n", $text) as $line) {
            $trim = trim($line);
            if (preg_match('/^(-{2,}\s*(original message|mensagem original)\s*-{2,}|_{5,})$/i', $trim)
                || preg_match('/^(em|on)\s.+(escreveu|wrote)\s*:$/iu', $trim)
                || preg_match('/^(de|from)\s*:\s.+/i', $trim) && $out !== [] && trim(end($out)) === '') {
                break;
            }
            if (str_starts_with($trim, '>')) {
                continue;
            }
            $out[] = $line;
        }

        return trim(implode("\n", $out));
    }

    /** Endereços, IBAN, NIF e telefones fora, antes de o texto sair. */
    public static function redact(string $text, array $holderTerms = []): string
    {
        // Os titulares do processo, pelo nome completo e pelo NIF (também com
        // espaços ou pontos entre os algarismos).
        foreach ($holderTerms as $term) {
            if (ctype_digit($term)) {
                $pattern = '/(?:PT)?' . implode('[ .]?', str_split($term)) . '/i';
                $text = preg_replace($pattern, '[NIF]', $text) ?? $text;
            } else {
                // O nome completo e cada palavra dele com 3+ letras, como
                // palavra inteira («Ana» não apaga «semana»).
                // As partículas dos apelidos («dos», «das», «del») não são o nome.
                $words = array_filter(preg_split('/\s+/u', $term), fn ($w) => mb_strlen($w) >= 3
                    && ! in_array(mb_strtolower($w), ['dos', 'das', 'del', 'van', 'von'], true));
                foreach (array_merge([$term], $words) as $piece) {
                    $text = preg_replace('/(?<!\pL)' . preg_quote($piece, '/') . '(?!\pL)/iu', '[titular]', $text) ?? $text;
                }
            }
        }

        $text = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', $text) ?? '';
        $text = preg_replace('/\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]{4}){3,7}(?:[ ]?[A-Z0-9]{1,4})?\b/i', '[IBAN]', $text) ?? '';
        // Telefone: com o indicativo, ou com os grupos separados («912 345 678»).
        // Nove algarismos seguidos ficam para a regra seguinte (NIF) — as duas
        // tapam o número, que é o que conta.
        $text = preg_replace('/(?:\+|00)351[ ]?\d{3}[ .]?\d{3}[ .]?\d{3}\b|\b[29]\d{2}[ .]\d{3}[ .]\d{3}\b/', '[telefone]', $text) ?? '';
        // NIF: nove algarismos, com ou sem o prefixo PT do IVA ou separadores.
        $text = preg_replace('/\b(?:PT[ ]?)?\d{3}[ .]?\d{3}[ .]?\d{3}\b/i', '[NIF]', $text) ?? '';

        return $text;
    }
}
