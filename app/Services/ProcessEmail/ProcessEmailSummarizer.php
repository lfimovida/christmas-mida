<?php

namespace App\Services\ProcessEmail;

use App\Models\ProcessEmail;
use App\Models\ProcessEmailSummary;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaProviderFactory;
use App\Support\EmailSummaryCertaintyGuard;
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

    /**
     * The emails of a process on a day (application time, Lisbon) that go to
     * the model, oldest first. LF-1550: all of them (at most MAX_PER_DAY + 1,
     * so summarize() can refuse a day over the ceiling), in batches.
     */
    public static function emailsOf(Proposal $proposal, string $day)
    {
        return self::dayQuery($proposal, $day)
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
     * @return array{count: int, last_id: int}
     */
    public static function dayFingerprint(Proposal $proposal, string $day): array
    {
        $row = self::dayQuery($proposal, $day)->selectRaw('COUNT(*) AS c, MAX(id) AS m')->first();

        return ['count' => (int) ($row->c ?? 0), 'last_id' => (int) ($row->m ?? 0)];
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

        $emails = self::emailsOf($proposal, $day);
        if ($emails->isEmpty()) {
            throw ValidationException::withMessages(['summary' => 'Não há emails deste processo nesse dia.']);
        }
        if ($emails->count() > self::MAX_PER_DAY) {
            throw ValidationException::withMessages(['summary' => 'Este dia tem mais de ' . self::MAX_PER_DAY . ' emails: o resumo por IA não está disponível para ele.']);
        }
        // Taken before the model call: an email arriving meanwhile leaves the
        // summary stale instead of silently «up to date».
        $fingerprint = self::dayFingerprint($proposal, $day);
        $key = ['proposal_id' => $proposal->id, 'day' => Carbon::parse($day)->toDateString()];
        $base = ['email_count' => $fingerprint['count'], 'last_email_id' => $fingerprint['last_id'], 'generated_by' => $by->id];

        if ($emails->count() <= self::MAX_EMAILS) {
            // One batch: exactly the old synchronous request.
            $prompt = self::promptFor($emails, self::holderTerms($proposal));
            $summary = $this->ask([
                ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                ['role' => 'user', 'content' => $prompt],
            ], [$prompt]);

            return self::writeUnlessWithdrawn($proposal, function () use ($key, $base, $summary) {
                return ProcessEmailSummary::updateOrCreate($key, $base + [
                    'summary' => mb_substr($summary, 0, 3000), 'status' => ProcessEmailSummary::STATUS_COMPLETED,
                    'generation' => null, 'coverage' => null,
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
     */
    public function generate(int $id, string $generation): void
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
            $emails = self::emailsOf($proposal, $row->day->toDateString())->take(self::MAX_PER_DAY);
            $batches = $emails->chunk(self::MAX_EMAILS)->values();
            $terms = self::holderTerms($proposal);
            $total = $emails->count();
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
                        ], [$prompt])];
                    $prompts[] = $prompt;
                } catch (\Throwable) {
                    // A failed batch: the summary says which emails it did not read.
                    $missing = array_merge($missing, $batch->pluck('id')->map(fn ($v) => (int) $v)->all());
                }
            }
            if ($partials === []) {
                throw new \RuntimeException('every batch failed');
            }
            $summary = count($partials) === 1 ? $partials[0]['summary']
                : EmailSummaryBatcher::reduce($partials, function (array $messages) use ($beat, $batches, $prompts) {
                    EmailSummaryBatcher::pause();
                    $beat($batches->count());

                    return $this->ask($messages, $prompts);
                });

            self::writeUnlessWithdrawn($proposal, function () use ($id, $generation, $summary, $total, $missing, $batches, $fingerprint) {
                $current = ProcessEmailSummary::whereKey($id)->lockForUpdate()->first();
                if (! $current || $current->generation !== $generation || $current->status !== ProcessEmailSummary::STATUS_PENDING) {
                    return $current;
                }
                $current->update(['summary' => mb_substr($summary, 0, 3000), 'status' => ProcessEmailSummary::STATUS_COMPLETED,
                    'email_count' => $fingerprint['count'], 'last_email_id' => $fingerprint['last_id'],
                    'coverage' => ['total' => $total, 'selected' => $total - count($missing), 'failed' => count($missing),
                        'batches' => $batches->count(), 'missing' => $missing]]);

                return $current;
            });
        } catch (\Throwable $e) {
            // One categorical line; no email content, prompt or provider text.
            $failed = ProcessEmailSummary::whereKey($id)->where('generation', $generation)->where('status', ProcessEmailSummary::STATUS_PENDING)
                ->update(['status' => ProcessEmailSummary::STATUS_FAILED]); // the previous summary, if any, stays
            if ($failed) {
                Log::warning('Resumo do dia por IA falhou', ['summary_id' => $id, 'exception' => get_class($e)]);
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
                throw ValidationException::withMessages(['summary' => 'O titular retirou o consentimento RGPD: o resumo não foi guardado.']);
            }

            return $write();
        });
    }

    /** Um pedido ao modelo (um lote ou um passo do reduce), com as verificações do texto. */
    private function ask(array $messages, #[\SensitiveParameter] array $grounding): string
    {
        $response = EmailSummaryBatcher::chat($this->provider, $messages);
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
