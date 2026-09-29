<?php

namespace App\Services\ProcessEmail;

/** O que se tira de uma mensagem RFC 822 (MimeParser::parse). */
final class ParsedEmail
{
    /**
     * @param  array<int, string>  $references  Message-IDs de In-Reply-To + References, sem <>
     * @param  array<int, array{email: string, name: ?string}>  $to
     * @param  array<int, array{email: string, name: ?string}>  $cc
     * @param  array<int, array{filename: ?string, mime: string, content: string}>  $attachments
     */
    public function __construct(
        public readonly ?string $messageId,
        public readonly ?string $inReplyTo,
        public readonly array $references,
        public readonly string $subject,
        public readonly ?string $fromEmail,
        public readonly ?string $fromName,
        public readonly array $to,
        public readonly array $cc,
        public readonly ?\DateTimeImmutable $date,
        public readonly string $text,
        public readonly array $attachments,
    ) {
    }
}
