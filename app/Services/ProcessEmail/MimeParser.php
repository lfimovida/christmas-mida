<?php

namespace App\Services\ProcessEmail;

/**
 * Lê uma mensagem de email (RFC 822 / MIME) para o que a plataforma guarda:
 * cabeçalhos de correlação, remetente e destinatários, o TEXTO e os anexos.
 *
 * O HTML nunca chega ao ecrã: quando a mensagem só tem HTML, é convertido em
 * texto aqui, e o texto é desenhado como texto (sem dangerouslySetInnerHTML).
 * Um email é conteúdo de terceiros; desenhá-lo como HTML na nossa origem era
 * uma porta aberta a XSS e a píxeis de rastreio.
 *
 * Limites: 10 níveis de multipart e 100 partes; o corpo guardado fica nos
 * 200 000 caracteres.
 */
class MimeParser
{
    private const MAX_DEPTH = 10;

    private const MAX_PARTS = 100;

    public const MAX_TEXT_CHARS = 200000;

    private int $partCount = 0;

    public static function parse(string $raw): ParsedEmail
    {
        return (new self)->parseMessage($raw);
    }

    /**
     * Só os cabeçalhos (o que o IMAP devolve para decidir se um email casa).
     *
     * @return array<string, string> nome em minúsculas => valor descodificado
     */
    public static function parseHeaderBlock(string $block): array
    {
        $headers = [];
        foreach (self::splitHeaders($block) as [$name, $value]) {
            $key = strtolower($name);
            if (! isset($headers[$key])) {
                $headers[$key] = $value;
            }
        }

        return $headers;
    }

    private function parseMessage(string $raw): ParsedEmail
    {
        [$headerBlock, $body] = self::splitHeaderBody($raw);
        $headers = self::headerMap($headerBlock);

        $text = null;
        $html = null;
        $attachments = [];
        $this->walk($headers, $body, 0, $text, $html, $attachments);

        if ($text === null && $html !== null) {
            $text = self::htmlToText($html);
        }
        $text = self::cleanText((string) $text);

        $from = self::parseAddresses($headers['from'][0] ?? '');
        $messageId = self::firstMessageId($headers['message-id'][0] ?? '');
        $inReplyTo = self::firstMessageId($headers['in-reply-to'][0] ?? '');
        $references = array_values(array_unique(array_merge(
            self::messageIds($headers['in-reply-to'][0] ?? ''),
            self::messageIds($headers['references'][0] ?? '')
        )));

        return new ParsedEmail(
            messageId: $messageId,
            inReplyTo: $inReplyTo,
            references: $references,
            subject: self::cleanLine(self::decodeHeader($headers['subject'][0] ?? ''), 500),
            fromEmail: $from[0]['email'] ?? null,
            fromName: $from[0]['name'] ?? null,
            to: self::parseAddresses(implode(', ', $headers['to'] ?? [])),
            cc: self::parseAddresses(implode(', ', $headers['cc'] ?? [])),
            date: self::parseDate($headers['date'][0] ?? null),
            text: $text,
            attachments: $attachments,
        );
    }

    /**
     * @param  array<string, array<int, string>>  $headers
     */
    private function walk(array $headers, string $body, int $depth, ?string &$text, ?string &$html, array &$attachments): void
    {
        if (++$this->partCount > self::MAX_PARTS || $depth > self::MAX_DEPTH) {
            return;
        }

        [$type, $params] = self::parseContentType($headers['content-type'][0] ?? 'text/plain');
        [$disposition, $dispParams] = self::parseDisposition($headers['content-disposition'][0] ?? '');
        $filename = $dispParams['filename'] ?? $params['name'] ?? null;
        $filename = $filename !== null ? self::cleanLine(self::decodeHeader($filename), 255) : null;

        if (str_starts_with($type, 'multipart/') && isset($params['boundary']) && $params['boundary'] !== '') {
            foreach (self::splitMultipart($body, $params['boundary']) as $part) {
                [$partHeaderBlock, $partBody] = self::splitHeaderBody($part);
                $this->walk(self::headerMap($partHeaderBlock), $partBody, $depth + 1, $text, $html, $attachments);
            }

            return;
        }

        $decoded = self::decodeTransfer($body, $headers['content-transfer-encoding'][0] ?? '');
        $isAttachment = $disposition === 'attachment' || ($filename !== null && $filename !== '');

        if (! $isAttachment && $type === 'text/plain' && $text === null) {
            $text = self::toUtf8($decoded, $params['charset'] ?? null);

            return;
        }
        if (! $isAttachment && $type === 'text/html' && $html === null) {
            $html = self::toUtf8($decoded, $params['charset'] ?? null);

            return;
        }
        if (! $isAttachment && str_starts_with($type, 'text/')) {
            return;
        }

        // Imagens embutidas no corpo (logótipos de assinatura, com Content-ID
        // e sem nome de ficheiro) não são anexos de ninguém.
        if (! $isAttachment && isset($headers['content-id'])) {
            return;
        }

        if ($decoded === '') {
            return;
        }

        $attachments[] = [
            'filename' => $filename ?: ($type === 'message/rfc822' ? 'mensagem.eml' : null),
            'mime'     => $type,
            'content'  => $decoded,
        ];
    }

    // ------------------------------------------------------------------
    // Cabeçalhos
    // ------------------------------------------------------------------

    /** @return array{0: string, 1: string} */
    private static function splitHeaderBody(string $raw): array
    {
        if (preg_match("/\r?\n\r?\n/", $raw, $m, PREG_OFFSET_CAPTURE)) {
            $pos = $m[0][1];

            return [substr($raw, 0, $pos), substr($raw, $pos + strlen($m[0][0]))];
        }

        return [$raw, ''];
    }

    /** @return array<int, array{0: string, 1: string}> */
    private static function splitHeaders(string $block): array
    {
        $block = preg_replace("/\r?\n[ \t]+/", ' ', $block);
        $out = [];
        foreach (preg_split("/\r?\n/", (string) $block) as $line) {
            if (! str_contains($line, ':')) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $name = trim($name);
            if ($name === '' || preg_match('/[^\x21-\x39\x3B-\x7E]/', $name)) {
                continue;
            }
            $out[] = [$name, trim($value)];
        }

        return $out;
    }

    /** @return array<string, array<int, string>> */
    private static function headerMap(string $block): array
    {
        $map = [];
        foreach (self::splitHeaders($block) as [$name, $value]) {
            $map[strtolower($name)][] = $value;
        }

        return $map;
    }

    /** Palavras codificadas (=?UTF-8?B?...?=) → UTF-8. */
    public static function decodeHeader(string $value): string
    {
        if (! str_contains($value, '=?')) {
            return self::toUtf8($value, null);
        }

        $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
        if ($decoded === false) {
            $decoded = mb_decode_mimeheader($value);
        }

        return self::toUtf8((string) $decoded, 'UTF-8');
    }

    /** @return array{0: string, 1: array<string, string>} */
    private static function parseContentType(string $value): array
    {
        [$main, $params] = self::parseParams($value);
        $type = strtolower($main);
        if (! preg_match('#^[a-z0-9!\#$&^_.+-]+/[a-z0-9!\#$&^_.+-]+$#', $type)) {
            $type = 'application/octet-stream';
        }

        return [$type, $params];
    }

    /** @return array{0: string, 1: array<string, string>} */
    private static function parseDisposition(string $value): array
    {
        [$main, $params] = self::parseParams($value);

        return [strtolower($main), $params];
    }

    /**
     * «text/plain; charset="utf-8"; name*=UTF-8''rel%C3%B3rio.pdf» →
     * ['text/plain', ['charset' => 'utf-8', 'name' => 'relatório.pdf']].
     * Trata os parâmetros partidos e codificados da RFC 2231.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private static function parseParams(string $value): array
    {
        $parts = [];
        $current = '';
        $inQuotes = false;
        $len = strlen($value);
        for ($i = 0; $i < $len; $i++) {
            $ch = $value[$i];
            if ($ch === '\\' && $inQuotes && $i + 1 < $len) {
                $current .= $value[++$i];
                continue;
            }
            if ($ch === '"') {
                $inQuotes = ! $inQuotes;
                continue;
            }
            if ($ch === ';' && ! $inQuotes) {
                $parts[] = $current;
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        $parts[] = $current;

        $main = trim((string) array_shift($parts));
        $params = [];
        $continuations = [];
        foreach ($parts as $part) {
            if (! str_contains($part, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $part, 2);
            $k = strtolower(trim($k));
            $v = trim($v);

            if (preg_match('/^([a-z0-9_-]+)\*(\d+)?(\*)?$/', $k, $m)) {
                $continuations[$m[1]][(int) ($m[2] ?? 0)] = ['value' => $v, 'encoded' => isset($m[3]) || ! isset($m[2])];
                continue;
            }
            $params[$k] = $v;
        }

        foreach ($continuations as $name => $pieces) {
            ksort($pieces);
            $charset = null;
            $joined = '';
            foreach ($pieces as $index => $piece) {
                $v = $piece['value'];
                if ($piece['encoded']) {
                    if ($index === 0 && preg_match("/^([^']*)'[^']*'(.*)$/", $v, $m)) {
                        $charset = $m[1] ?: null;
                        $v = $m[2];
                    }
                    $v = rawurldecode($v);
                }
                $joined .= $v;
            }
            $params[$name] = self::toUtf8($joined, $charset);
        }

        return [$main, $params];
    }

    // ------------------------------------------------------------------
    // Corpo
    // ------------------------------------------------------------------

    /** @return array<int, string> */
    private static function splitMultipart(string $body, string $boundary): array
    {
        $delimiter = '--' . $boundary;
        $parts = [];
        $lines = preg_split("/\r?\n/", $body);
        $current = null;

        foreach ($lines as $line) {
            $trimmed = rtrim($line, " \t");
            if ($trimmed === $delimiter . '--') {
                if ($current !== null) {
                    $parts[] = implode("\r\n", $current);
                }
                $current = null;
                break;
            }
            if ($trimmed === $delimiter) {
                if ($current !== null) {
                    $parts[] = implode("\r\n", $current);
                }
                $current = [];
                continue;
            }
            if ($current !== null) {
                $current[] = $line;
            }
        }
        if ($current !== null && $current !== []) {
            $parts[] = implode("\r\n", $current);
        }

        return $parts;
    }

    private static function decodeTransfer(string $body, string $encoding): string
    {
        return match (strtolower(trim($encoding))) {
            'base64'           => (string) base64_decode(preg_replace('/[^A-Za-z0-9+\/=]/', '', $body), false),
            'quoted-printable' => quoted_printable_decode($body),
            default            => $body,
        };
    }

    /** Qualquer charset declarado → UTF-8 válido. */
    public static function toUtf8(string $value, ?string $charset): string
    {
        $charset = $charset !== null ? strtoupper(trim($charset, " \t\"'")) : null;
        if ($charset === 'UTF8') {
            $charset = 'UTF-8';
        }

        if (($charset === null || $charset === 'UTF-8' || $charset === 'US-ASCII') && mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        if ($charset !== null && $charset !== 'UTF-8') {
            try {
                $converted = @mb_convert_encoding($value, 'UTF-8', $charset);
                if (is_string($converted) && mb_check_encoding($converted, 'UTF-8')) {
                    return $converted;
                }
            } catch (\ValueError) {
                // charset que o mbstring não conhece: tenta o iconv
            }
            $converted = @iconv($charset, 'UTF-8//IGNORE', $value);
            if (is_string($converted) && $converted !== '') {
                return mb_scrub($converted, 'UTF-8');
            }
        }

        // Sem charset (ou um charset mentiroso): o mais comum em Portugal fora
        // do UTF-8 é o Windows-1252.
        if (! mb_check_encoding($value, 'UTF-8')) {
            $converted = @mb_convert_encoding($value, 'UTF-8', 'Windows-1252');

            return is_string($converted) ? mb_scrub($converted, 'UTF-8') : mb_scrub($value, 'UTF-8');
        }

        return $value;
    }

    public static function htmlToText(string $html): string
    {
        $html = preg_replace('#<(script|style|head|title)\b[^>]*>.*?</\1\s*>#is', '', $html) ?? '';
        $html = preg_replace('#<br\s*/?>#i', "\n", $html) ?? '';
        $html = preg_replace('#</(p|div|tr|li|h[1-6]|blockquote|table)\s*>#i', "\n", $html) ?? '';
        $html = preg_replace('#<li\b[^>]*>#i', '• ', $html) ?? '';
        $text = strip_tags($html);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return str_replace("\u{00A0}", ' ', $text);
    }

    private static function cleanText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        // Caracteres de controlo fora (menos o \n e o \t).
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';
        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? '';
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? '';

        return mb_substr(trim($text), 0, self::MAX_TEXT_CHARS);
    }

    /** Uma linha de cabeçalho para mostrar: sem controlo, sem quebras. */
    public static function cleanLine(string $value, int $max): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';

        return mb_substr(trim(preg_replace('/\s+/u', ' ', $value) ?? ''), 0, $max);
    }

    // ------------------------------------------------------------------
    // Endereços, ids e datas
    // ------------------------------------------------------------------

    /**
     * «"Silva, Ana" <ana@banco.pt>, joao@x.pt» → [{email, name}, ...].
     * Endereços que não validam ficam de fora.
     *
     * @return array<int, array{email: string, name: ?string}>
     */
    public static function parseAddresses(string $value): array
    {
        $value = self::decodeHeader($value);
        $items = [];
        $current = '';
        $inQuotes = false;
        $inAngle = false;
        $len = strlen($value);
        for ($i = 0; $i < $len; $i++) {
            $ch = $value[$i];
            if ($ch === '"' && ($i === 0 || $value[$i - 1] !== '\\')) {
                $inQuotes = ! $inQuotes;
            } elseif ($ch === '<' && ! $inQuotes) {
                $inAngle = true;
            } elseif ($ch === '>' && ! $inQuotes) {
                $inAngle = false;
            } elseif (($ch === ',' || $ch === ';') && ! $inQuotes && ! $inAngle) {
                $items[] = $current;
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        $items[] = $current;

        $out = [];
        foreach ($items as $item) {
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            if (preg_match('/^(.*)<([^<>]+)>\s*$/s', $item, $m)) {
                $email = trim($m[2]);
                $name = trim(trim($m[1]), " \"'");
            } else {
                $email = trim($item, " <>\"'");
                $name = '';
            }
            $email = mb_strtolower($email);
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            $name = self::cleanLine(stripslashes($name), 255);
            $out[] = ['email' => $email, 'name' => $name !== '' ? $name : null];
            if (count($out) >= 50) {
                break;
            }
        }

        return $out;
    }

    /** @return array<int, string> sem <> */
    public static function messageIds(string $value): array
    {
        preg_match_all('/<([^<>\s]{1,900})>/', $value, $m);

        return array_values(array_unique(array_slice($m[1], -50)));
    }

    private static function firstMessageId(string $value): ?string
    {
        $ids = self::messageIds($value);
        if ($ids !== []) {
            return $ids[0];
        }
        $value = trim($value);

        return ($value !== '' && ! preg_match('/\s/', $value) && strlen($value) <= 900) ? $value : null;
    }

    private static function parseDate(?string $value): ?\DateTimeImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        // «Mon, 29 Sep 2026 10:15:00 +0100 (WEST)» — o comentário final atrapalha.
        $value = trim(preg_replace('/\([^)]*\)\s*$/', '', $value) ?? $value);
        try {
            $date = new \DateTimeImmutable($value);
        } catch (\Throwable) {
            return null;
        }

        return $date;
    }
}
