<?php

namespace App\Services\Speech;

use RuntimeException;

/**
 * Falha do fornecedor de voz. A mensagem é a frase pt-PT que a gestora lê; o
 * código curto e o estado HTTP vão para o registo (nunca o texto transcrito).
 */
class SpeechTranscriptionException extends RuntimeException
{
    public const MESSAGES = [
        'not_configured' => 'A transcrição não está configurada neste ambiente.',
        'unauthorized'   => 'O serviço de transcrição recusou as credenciais. Avisa a equipa técnica.',
        'rate_limited'   => 'O serviço de transcrição está ocupado. Tenta novamente daqui a um minuto.',
        'timeout'        => 'O serviço de transcrição demorou demasiado. Tenta novamente.',
        'unavailable'    => 'O serviço de transcrição não está disponível neste momento. Tenta novamente mais tarde.',
        'bad_audio'      => 'O serviço de transcrição não conseguiu ler este áudio.',
        'no_speech'      => 'Não foi possível perceber fala neste áudio.',
        'empty'          => 'O serviço de transcrição não devolveu texto.',
    ];

    public function __construct(
        public readonly string $reason,
        public readonly ?int $httpStatus = null,
        public readonly int $elapsedMs = 0,
    ) {
        parent::__construct(self::MESSAGES[$reason] ?? self::MESSAGES['unavailable']);
    }
}
