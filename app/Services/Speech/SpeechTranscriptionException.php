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
        'unauthorized' => 'O serviço de transcrição recusou as credenciais. Avisa a equipa técnica.',
        'rate_limited' => 'O serviço de transcrição está ocupado. Tenta novamente daqui a um minuto.',
        'timeout' => 'O serviço de transcrição demorou demasiado. Tenta novamente.',
        'unavailable' => 'O serviço de transcrição não está disponível neste momento. Tenta novamente mais tarde.',
        'bad_audio' => 'O serviço de transcrição não conseguiu ler este áudio.',
        'no_speech' => 'Não foi possível perceber fala neste áudio.',
        'invalid_response' => 'O serviço de transcrição devolveu uma resposta inválida. Tenta novamente mais tarde.',
        'empty' => 'O serviço de transcrição não devolveu texto.',
    ];

    public readonly string $reason;

    public readonly ?int $httpStatus;

    public readonly int $elapsedMs;

    public function __construct(#[\SensitiveParameter] string $reason, ?int $httpStatus = null, int $elapsedMs = 0)
    {
        $this->reason = array_key_exists($reason, self::MESSAGES) ? $reason : 'unavailable';
        $this->httpStatus = $httpStatus;
        $this->elapsedMs = $elapsedMs;
        parent::__construct(self::MESSAGES[$this->reason]);
    }
}
