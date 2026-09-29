<?php

namespace App\Services\ProcessEmail;

use App\Models\ProcessEmail;
use App\Models\ProcessEmailSummary;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use Illuminate\Support\Carbon;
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
 * dia, no máximo 20: a hora; se foi a gestora que escreveu ou se chegou, e de
 * que banco quando o remetente é um banco do processo; o assunto sem o token;
 * o texto, sem as linhas citadas de emails anteriores e cortado a 2 000
 * caracteres; quantos anexos. Antes de sair, os endereços de email, os NIF
 * (9 algarismos), os IBAN e os números de telefone são substituídos por
 * marcadores. Não vão nomes de ficheiros, destinatários, nem o número do
 * processo.
 *
 * O resumo é dado do processo: fica em process_email_summaries e é apagado
 * na retirada de consentimento (RgpdConsentWithdrawalService).
 */
class ProcessEmailSummarizer
{
    public const MAX_EMAILS = 20;

    public const MAX_CHARS_PER_EMAIL = 2000;

    public const SYSTEM_PROMPT = 'És assistente de uma gestora de crédito à habitação em Portugal. '
        . 'Recebes os emails de UM processo de crédito trocados num dia (com bancos, com o cliente ou com colegas). '
        . 'Escreve em português de Portugal um resumo de 2 a 5 frases curtas: o que cada parte pediu, enviou ou decidiu, '
        . 'e o que fica pendente e de quem. Só factos que estão nos emails; não inventes valores, prazos nem nomes. '
        . 'Não repitas marcadores como [email] ou [NIF]. Sem saudações nem conclusões.';

    public function __construct(private readonly MidaProvider $provider)
    {
    }

    public static function enabled(): bool
    {
        return (bool) config('process_email.ai_summaries')
            && ! empty(config('services.mida.azure.endpoint'))
            && ! empty(config('services.mida.azure.api_key'));
    }

    /** Os emails de um processo num dia (hora da aplicação, Lisboa), mais antigos primeiro. */
    public static function emailsOf(Proposal $proposal, string $day)
    {
        $start = Carbon::parse($day)->startOfDay();
        $end = $start->copy()->addDay();

        return ProcessEmail::where('proposal_id', $proposal->id)
            ->whereNull('purged_at')
            ->where('sent_at', '>=', $start)
            ->where('sent_at', '<', $end)
            ->orderBy('sent_at')
            ->orderBy('id')
            ->withCount('attachments')
            ->limit(self::MAX_EMAILS)
            ->get();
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

        $response = $this->provider->chat([
            ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
            ['role' => 'user', 'content' => self::promptFor($emails)],
        ]);

        $summary = trim((string) ($response['content'] ?? ''));
        if ($summary === '') {
            throw ValidationException::withMessages(['summary' => 'O serviço de IA não devolveu um resumo. Tenta de novo.']);
        }

        return ProcessEmailSummary::updateOrCreate(
            ['proposal_id' => $proposal->id, 'day' => Carbon::parse($day)->toDateString()],
            [
                'summary'       => mb_substr($summary, 0, 3000),
                'email_count'   => $emails->count(),
                'last_email_id' => (int) $emails->max('id'),
                'generated_by'  => $by->id,
            ]
        );
    }

    /** O texto que vai para o modelo — público para o teste dizer o que sai. */
    public static function promptFor($emails): string
    {
        $blocks = [];
        foreach ($emails as $email) {
            $who = $email->direction === ProcessEmail::DIRECTION_OUT
                ? 'Enviado pela gestora'
                : ($email->bank_name ? 'Recebido do banco ' . $email->bank_name : 'Recebido de um remetente externo');
            $subject = trim((string) preg_replace(\App\Services\BankEmailCorrelation::TOKEN_PATTERN, '', (string) $email->subject));

            $lines = [
                '[' . ($email->sent_at?->format('H:i') ?? '--:--') . '] ' . $who,
                'Assunto: ' . self::redact($subject),
                'Texto: ' . self::redact(mb_substr(self::withoutQuotes((string) $email->body_text), 0, self::MAX_CHARS_PER_EMAIL)),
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
    public static function redact(string $text): string
    {
        $text = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', $text) ?? '';
        $text = preg_replace('/\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]{4}){3,7}(?:[ ]?[A-Z0-9]{1,4})?\b/i', '[IBAN]', $text) ?? '';
        // Telefone: com o indicativo, ou com os grupos separados («912 345 678»).
        // Nove algarismos seguidos ficam para a regra seguinte (NIF) — as duas
        // tapam o número, que é o que conta.
        $text = preg_replace('/\+351[ ]?\d{3}[ .]?\d{3}[ .]?\d{3}\b|\b[29]\d{2}[ .]\d{3}[ .]\d{3}\b/', '[telefone]', $text) ?? '';
        $text = preg_replace('/\b\d{9}\b/', '[NIF]', $text) ?? '';

        return $text;
    }
}
