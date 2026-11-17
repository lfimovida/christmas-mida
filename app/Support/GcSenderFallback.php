<?php

namespace App\Support;

use App\Models\Proposal;
use Illuminate\Support\Facades\Log;

/**
 * Os emails de crédito que saem em nome da Gestor(a) de Crédito — aos bancos
 * (decisão de 18/08) e ao cliente (decisão de 30/09) — dependem de o servidor
 * de email aceitar o endereço dela como remetente. Quando o relay o recusa
 * («550 Verification failed for gc2@lfimovida.pt … Sender verify failed»,
 * LF-1118), o email não pode morrer por isso: sai UMA vez de novo do endereço
 * dos financiamentos (Proposal::creditFromFallback) e fica um ERROR no log
 * (chega ao GlitchTip) a dizer de que GC é o endereço a corrigir — em
 * produção; numa caixa de testes com o desvio de destinatário é um warning
 * (LF-1548).
 */
final class GcSenderFallback
{
    /**
     * O erro do transporte é uma recusa do REMETENTE $senderEmail?
     *
     * A mensagem tem de nomear o próprio endereço: um relay produz o mesmo
     * texto sobre o DESTINATÁRIO («Verification failed for <gestor@bpi.pt>»),
     * e culpar a mailbox da GC por isso mandava-a corrigir um endereço que
     * está bem.
     */
    public static function isSenderRejection(\Throwable $e, ?string $senderEmail): bool
    {
        if (!$senderEmail) {
            return false;
        }

        $message = $e->getMessage();

        // Comparação EXACTA com os endereços que a mensagem nomeia — um
        // substring deixava ana@ casar com uma recusa sobre joana@.
        preg_match_all('/[A-Z0-9._%+\'-]+@[A-Z0-9-]+(?:\.[A-Z0-9-]+)+/i', $message, $matches);
        $named = array_map('strtolower', $matches[0]);
        if (!in_array(strtolower(trim($senderEmail)), $named, true)) {
            return false;
        }

        return stripos($message, 'verification failed') !== false
            || stripos($message, 'sender verify') !== false
            || stripos($message, 'sender address rejected') !== false
            || (str_contains($message, '550') && (bool) preg_match('/verif|sender|remetente|mail from/i', $message));
    }

    /**
     * O nível do registo do recurso: warning numa caixa de testes (o desvio
     * de destinatário está ligado, config mail.override.recipient), error em
     * produção. Lido por config(), nunca env(): com config:cache um env() fora
     * de config/ devolve null.
     */
    public static function fallbackLogLevel(): string
    {
        return empty(config('mail.override.recipient')) ? 'error' : 'warning';
    }

    /**
     * Envia o email construído por $send para o remetente $gcSender; se o relay
     * recusar a GC como remetente, regista um ERROR (warning numa caixa de
     * testes, fallbackLogLevel) e volta a enviar UMA vez
     * com o remetente dos financiamentos. Qualquer outro erro sobe para o
     * chamador, que já o trata; se o reenvio também falhar, sobe a recusa
     * original (a que nomeia a mailbox da GC) e a do reenvio fica no log.
     *
     * $send recebe o remetente a usar (array{address, name}) e faz o envio —
     * construindo um Mailable NOVO a cada chamada: um Mailable já enviado
     * guarda destinatários e callbacks (o Message-ID dos bancos) da primeira
     * tentativa.
     *
     * @param array{address: string, name: ?string}|null $gcSender null = não sai em nome de uma GC
     * @param callable(array{address: string, name: ?string}|null): void $send
     * @param array<string, mixed> $context para o log (proposal_id, tipo de email…)
     */
    public static function send(?array $gcSender, callable $send, array $context = []): void
    {
        try {
            $send($gcSender);
        } catch (\Throwable $e) {
            $fallback = Proposal::creditFromFallback();

            if (
                !$gcSender
                || !$fallback
                || strcasecmp($fallback['address'], $gcSender['address']) === 0
                || !self::isSenderRejection($e, $gcSender['address'])
            ) {
                throw $e;
            }

            // Em produção, error: é o nível que chega ao GlitchTip
            // (LOG_LEVEL_SENTRY=error) e a mailbox da GC tem de ser corrigida.
            // Numa caixa de testes (desvio MAIL_OVERRIDE_RECIPIENT ligado) todo
            // o email sai por uma só conta SMTP, que recusa QUALQUER GC como
            // remetente: o recurso é o previsto, não uma avaria — warning, para
            // não abrir um cartão por cada envio (LF-1548).
            $level = self::fallbackLogLevel();
            Log::$level('O servidor de email recusou o endereço da Gestora de Crédito como remetente; a reenviar dos financiamentos. Corrigir a mailbox da GC.', $context + [
                'gc_email'      => $gcSender['address'],
                'gc_name'       => $gcSender['name'] ?? null,
                'fallback_from' => $fallback['address'],
                'error'         => $e->getMessage(),
            ]);

            // rejected_gc: o Reply-To passa a ser o próprio recurso — responder
            // para a mailbox recusada devolvia o email.
            try {
                $send($fallback + ['rejected_gc' => $gcSender['address']]);
            } catch (\Throwable $retryFailure) {
                // Sobe a recusa ORIGINAL: é ela que diz ao chamador (e à GC,
                // bankSenderRejectionMessage) que a mailbox a corrigir é a
                // dela. A falha do recurso fica no log.
                Log::error('O reenvio dos financiamentos também falhou.', $context + [
                    'gc_email'      => $gcSender['address'],
                    'fallback_from' => $fallback['address'],
                    'error'         => $retryFailure->getMessage(),
                ]);

                throw $e;
            }
        }
    }
}
