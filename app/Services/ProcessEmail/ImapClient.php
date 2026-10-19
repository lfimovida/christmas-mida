<?php

namespace App\Services\ProcessEmail;

/**
 * Um cliente IMAP mínimo, só com o que a leitura das caixas precisa.
 *
 * Porque não uma biblioteca: a extensão imap do PHP saiu do núcleo (8.4) e não
 * está na imagem, e as bibliotecas em PHP puro trazem uma árvore de
 * dependências para fazer muito mais do que isto. Aqui são nove comandos, e
 * todos só de LEITURA salvo o APPEND da cópia do que ela enviou:
 *
 *  - ligação só por TLS implícito (993), com o certificado verificado (a
 *    staging com o servidor de teste é a única exceção, por configuração);
 *  - AUTHENTICATE PLAIN (base64: nenhuma palavra-passe precisa de ser citada
 *    ou escapada numa linha de comando);
 *  - EXAMINE e não SELECT: a pasta abre só para leitura, por isso ler um
 *    email aqui não o marca como lido no programa de email dela;
 *  - BODY.PEEK sempre, pela mesma razão;
 *  - dos emails que não casam com um processo só se pedem cinco cabeçalhos.
 */
class ImapClient implements MailboxSession
{
    /** Nomes comuns da pasta dos enviados, quando o servidor não a marca (\Sent). */
    private const SENT_NAMES = ['sent', 'sent items', 'sent messages', 'enviados', 'itens enviados', 'mensagens enviadas', 'elementos enviados'];

    /**
     * Os cabeçalhos que se pedem para decidir se um email é de um processo e,
     * desde o LF-100454, para a linha de índice da caixa (TO; CONTENT-TYPE diz
     * se tem anexos).
     */
    public const MATCH_HEADERS = 'SUBJECT FROM TO MESSAGE-ID IN-REPLY-TO REFERENCES DATE AUTO-SUBMITTED PRECEDENCE CONTENT-TYPE X-AUTOREPLY';

    /** @var resource|null */
    private $stream;

    private int $tagCounter = 0;

    private ?array $folderCache = null;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly bool $verifyTls,
        private readonly int $timeout,
        private readonly int $maxLiteralBytes,
        // LF-100454: hora-limite (microtime) da sessão INTEIRA — a leitura na
        // hora de um email do índice não pode passar dela, mesmo com um
        // servidor que manda um byte de cada vez (o timeout acima é por leitura).
        private readonly ?float $deadline = null,
    ) {
    }

    // ------------------------------------------------------------------
    // Ligação
    // ------------------------------------------------------------------

    /** @throws MailboxException */
    public function connect(): void
    {
        $context = stream_context_create(['ssl' => [
            'verify_peer'       => $this->verifyTls,
            'verify_peer_name'  => $this->verifyTls,
            'allow_self_signed' => ! $this->verifyTls,
            'peer_name'         => $this->host,
            'SNI_enabled'       => true,
            'crypto_method'     => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ]]);

        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client(
            'ssl://' . $this->host . ':' . $this->port,
            $errno,
            $errstr,
            $this->deadline !== null ? max(0.1, min($this->timeout, $this->deadline - microtime(true))) : $this->timeout,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if (! is_resource($stream)) {
            throw new MailboxException(MailboxException::CONNECTION, 'Ligação IMAP falhou: ' . ($errstr ?: 'erro ' . $errno));
        }

        stream_set_timeout($stream, $this->timeout);
        $this->stream = $stream;

        $greeting = $this->readLine();
        if (! str_starts_with($greeting, '* OK') && ! str_starts_with($greeting, '* PREAUTH')) {
            $this->close();

            throw new MailboxException(MailboxException::CONNECTION, 'O servidor IMAP recusou a ligação.');
        }
    }

    /**
     * AUTHENTICATE PLAIN quando o servidor o anuncia (base64: nenhuma
     * palavra-passe precisa de ser citada numa linha de comando — é o caso do
     * Dovecot de mail.lfimovida.pt); LOGIN com as strings citadas quando não.
     * Uma recusa de qualquer dos dois é uma recusa das credenciais.
     *
     * @throws MailboxException
     */
    public function login(string $user, string $password): void
    {
        if ($user === '' || $password === '' || preg_match('/[\x00\r\n]/', $user . $password)) {
            throw new MailboxException(MailboxException::AUTH, 'Credenciais inválidas.');
        }

        $capabilities = $this->capabilities();

        if (in_array('AUTH=PLAIN', $capabilities, true)) {
            $tag = $this->nextTag();
            $this->write("{$tag} AUTHENTICATE PLAIN\r\n");
            $line = $this->readLine();

            if (str_starts_with($line, '+')) {
                $this->write(base64_encode("\0" . $user . "\0" . $password) . "\r\n");
                [$status] = $this->readResponse($tag);
            } else {
                $status = $this->statusOf($line, $tag) ?? $this->readResponse($tag, $line)[0];
            }
        } elseif (in_array('LOGINDISABLED', $capabilities, true)) {
            throw new MailboxException(MailboxException::PROTOCOL, 'O servidor não aceita autenticação por palavra-passe.');
        } else {
            [$status] = $this->command('LOGIN ' . $this->quote($user) . ' ' . $this->quote($password), allowFailure: true);
        }

        if (! str_starts_with($status, 'OK')) {
            throw new MailboxException(self::loginFailureKind($status), 'O servidor recusou o início de sessão: ' . mb_substr($status, 0, 120));
        }

        // As capacidades mudam depois de autenticar.
        $this->capabilityCache = null;
    }

    private ?array $capabilityCache = null;

    /**
     * Um NO ao login é uma palavra-passe recusada quando o servidor o diz
     * ([AUTHENTICATIONFAILED]/[AUTHORIZATIONFAILED]/[EXPIRED], RFC 5530) ou não
     * diz nada. [SERVERBUG], [INUSE], [LIMIT] são falhas do servidor: contá-las
     * como palavra-passe errada desligava TODAS as caixas e mandava a cada
     * gestora um aviso falso.
     *
     * LF-100519: [UNAVAILABLE] (Dovecot's «Temporary authentication failure»)
     * counts as a refused login. That is the answer the poller kept retrying
     * in October 2026 until the mail host banned the IP: to the server's
     * fail2ban it is a failed login like any other, and treating it as a
     * connection failure (never giving up) is what must not happen again.
     */
    public static function loginFailureKind(string $status): string
    {
        if (preg_match('/^(NO|BAD)\s+\[([A-Z-]+)/i', $status, $m)) {
            return in_array(strtoupper($m[2]), ['AUTHENTICATIONFAILED', 'AUTHORIZATIONFAILED', 'EXPIRED', 'UNAVAILABLE'], true)
                ? MailboxException::AUTH
                : MailboxException::CONNECTION;
        }

        return MailboxException::AUTH;
    }

    /** @return array<int, string> em maiúsculas */
    private function capabilities(): array
    {
        if ($this->capabilityCache !== null) {
            return $this->capabilityCache;
        }

        [, $items] = $this->command('CAPABILITY');
        $caps = [];
        foreach ($items as $item) {
            if (preg_match('/^\* CAPABILITY (.*)$/i', $item['text'], $m)) {
                $caps = array_merge($caps, preg_split('/\s+/', strtoupper(trim($m[1]))));
            }
        }

        return $this->capabilityCache = $caps;
    }

    public function logout(): void
    {
        if (! is_resource($this->stream)) {
            return;
        }

        try {
            $this->command('LOGOUT', allowFailure: true);
        } catch (\Throwable) {
            // A sessão acaba de qualquer maneira.
        }
        $this->close();
    }

    private function close(): void
    {
        if (is_resource($this->stream)) {
            @fclose($this->stream);
        }
        $this->stream = null;
    }

    // ------------------------------------------------------------------
    // MailboxSession
    // ------------------------------------------------------------------

    public function folders(): array
    {
        if ($this->folderCache !== null) {
            return $this->folderCache;
        }

        [, $items] = $this->command('LIST "" "*"');

        $sentByFlag = null;
        $sentByName = null;
        foreach ($items as $item) {
            $parsed = self::parseListItem($item);
            if ($parsed === null) {
                continue;
            }
            [$flags, $delimiter, $name] = $parsed;
            if (in_array('\\noselect', $flags, true) || in_array('\\nonexistent', $flags, true)) {
                continue;
            }
            if ($sentByFlag === null && in_array('\\sent', $flags, true)) {
                $sentByFlag = $name;
            }
            $leaf = $delimiter !== null && $delimiter !== '' ? substr(strrchr($delimiter . $name, $delimiter), 1) : $name;
            if ($sentByName === null && in_array(mb_strtolower($leaf), self::SENT_NAMES, true)) {
                $sentByName = $name;
            }
        }

        $folders = ['inbox' => 'INBOX'];
        $sent = $sentByFlag ?? $sentByName;
        if ($sent !== null && strtoupper($sent) !== 'INBOX') {
            $folders['sent'] = $sent;
        }

        return $this->folderCache = $folders;
    }

    public function examine(string $folder): array
    {
        [, $items] = $this->command('EXAMINE ' . $this->quote($folder));

        $uidvalidity = null;
        $uidnext = null;
        foreach ($items as $item) {
            if (preg_match('/\[UIDVALIDITY (\d+)\]/i', $item['text'], $m)) {
                $uidvalidity = (int) $m[1];
            }
            if (preg_match('/\[UIDNEXT (\d+)\]/i', $item['text'], $m)) {
                $uidnext = (int) $m[1];
            }
        }

        if ($uidvalidity === null) {
            throw new MailboxException(MailboxException::PROTOCOL, 'A pasta não indicou UIDVALIDITY.');
        }

        return ['uidvalidity' => $uidvalidity, 'uidnext' => $uidnext];
    }

    public function searchUids(int $afterUid, ?\DateTimeInterface $since = null): array
    {
        $criteria = $since !== null
            ? 'SINCE ' . self::imapDate($since)
            : 'UID ' . ($afterUid + 1) . ':*';

        [, $items] = $this->command('UID SEARCH ' . $criteria);

        $uids = [];
        foreach ($items as $item) {
            if (preg_match('/^\* SEARCH\b(.*)$/i', $item['text'], $m)) {
                foreach (preg_split('/\s+/', trim($m[1])) as $uid) {
                    if (ctype_digit($uid) && (int) $uid > $afterUid) {
                        $uids[] = (int) $uid;
                    }
                }
            }
        }

        $uids = array_values(array_unique($uids));
        sort($uids);

        return $uids;
    }

    public function fetchHeaders(array $uids): array
    {
        $result = [];
        foreach (array_chunk($uids, 200) as $chunk) {
            [, $items] = $this->command(
                'UID FETCH ' . implode(',', array_map('intval', $chunk))
                . ' (UID RFC822.SIZE BODY.PEEK[HEADER.FIELDS (' . self::MATCH_HEADERS . ')])'
            );
            foreach ($items as $item) {
                if (! preg_match('/^\* \d+ FETCH /i', $item['text']) || ! preg_match('/\bUID (\d+)/i', $item['text'], $m)) {
                    continue;
                }
                $uid = (int) $m[1];
                if (! in_array($uid, $chunk, true)) {
                    continue;
                }
                $size = preg_match('/RFC822\.SIZE (\d+)/i', $item['text'], $s) ? (int) $s[1] : 0;
                $result[$uid] = [
                    'headers' => $item['literals'][0] ?? self::quotedBody($item['text']),
                    'size'    => $size,
                ];
            }
        }

        return $result;
    }

    public function fetchRaw(int $uid): string
    {
        [, $items] = $this->command('UID FETCH ' . $uid . ' (UID BODY.PEEK[])');

        foreach ($items as $item) {
            if (preg_match('/^\* \d+ FETCH /i', $item['text'])
                && preg_match('/\bUID (\d+)/i', $item['text'], $m)
                && (int) $m[1] === $uid
                && isset($item['literals'][0])) {
                return $item['literals'][0];
            }
        }

        throw new MailboxException(MailboxException::PROTOCOL, 'O servidor não devolveu a mensagem pedida.');
    }

    public function append(string $folder, string $raw): void
    {
        $raw = rtrim($raw, "\r\n") . "\r\n";
        $tag = $this->nextTag();
        $this->write($tag . ' APPEND ' . $this->quote($folder) . ' (\\Seen) {' . strlen($raw) . "}\r\n");

        $line = $this->readLine();
        if (! str_starts_with($line, '+')) {
            $status = $this->statusOf($line, $tag);
            if ($status === null) {
                [$status] = $this->readResponse($tag, $line);
            }

            throw new MailboxException(MailboxException::PROTOCOL, 'O servidor recusou guardar a cópia: ' . mb_substr($status, 0, 120));
        }

        $this->write($raw . "\r\n");
        [$status] = $this->readResponse($tag);
        if (! str_starts_with($status, 'OK')) {
            throw new MailboxException(MailboxException::PROTOCOL, 'O servidor recusou guardar a cópia: ' . mb_substr($status, 0, 120));
        }
    }

    // ------------------------------------------------------------------
    // Protocolo
    // ------------------------------------------------------------------

    /**
     * Um comando e a sua resposta. Devolve [linha de estado sem a tag, itens
     * não marcados]. Um NO/BAD lança, salvo com $allowFailure.
     *
     * @return array{0: string, 1: array<int, array{text: string, literals: array<int, string>}>}
     */
    private function command(string $command, bool $allowFailure = false): array
    {
        $tag = $this->nextTag();
        $this->write($tag . ' ' . $command . "\r\n");
        [$status, $items] = $this->readResponse($tag);

        if (! $allowFailure && ! str_starts_with($status, 'OK')) {
            $verb = strtok($command, ' ');
            throw new MailboxException(MailboxException::PROTOCOL, "Comando IMAP {$verb} recusado: " . mb_substr($status, 0, 120));
        }

        return [$status, $items];
    }

    /**
     * Lê até à linha marcada com $tag. Cada resposta não marcada é um item com
     * o texto (os literais substituídos por um marcador) e os literais à parte.
     *
     * @return array{0: string, 1: array<int, array{text: string, literals: array<int, string>}>}
     */
    private function readResponse(string $tag, ?string $firstLine = null): array
    {
        $items = [];
        $line = $firstLine ?? $this->readLine();

        while (true) {
            $status = $this->statusOf($line, $tag);
            if ($status !== null) {
                return [$status, $items];
            }

            if (str_starts_with($line, '* BYE')) {
                // O servidor fecha a sessão; o LOGOUT também o diz antes do OK.
                $items[] = ['text' => rtrim($line, "\r\n"), 'literals' => []];
                $line = $this->readLine();
                continue;
            }

            $text = '';
            $literals = [];
            while (true) {
                if (preg_match('/\{(\d+)\+?\}\r\n$/', $line, $m)) {
                    $text .= substr($line, 0, -strlen($m[0])) . '{LITERAL}';
                    $literals[] = $this->readBytes((int) $m[1]);
                    $line = $this->readLine();
                    continue;
                }
                $text .= rtrim($line, "\r\n");
                break;
            }
            $items[] = ['text' => $text, 'literals' => $literals];
            $line = $this->readLine();
        }
    }

    /** O resto da linha depois da tag («OK …», «NO …»), ou null se não for dela. */
    private function statusOf(string $line, string $tag): ?string
    {
        return str_starts_with($line, $tag . ' ') ? trim(substr($line, strlen($tag) + 1)) : null;
    }

    private function nextTag(): string
    {
        return 'L' . (++$this->tagCounter);
    }

    private function write(string $data): void
    {
        if (! is_resource($this->stream)) {
            throw new MailboxException(MailboxException::CONNECTION, 'Sem ligação IMAP.');
        }

        $total = strlen($data);
        $sent = 0;
        while ($sent < $total) {
            $n = @fwrite($this->stream, substr($data, $sent, 65536));
            if ($n === false || $n === 0) {
                $this->failIfTimedOut();

                throw new MailboxException(MailboxException::CONNECTION, 'A ligação IMAP caiu durante o envio.');
            }
            $sent += $n;
        }
    }

    private function readLine(): string
    {
        if (! is_resource($this->stream)) {
            throw new MailboxException(MailboxException::CONNECTION, 'Sem ligação IMAP.');
        }
        $this->checkDeadline();

        $line = @fgets($this->stream);
        if ($line === false) {
            $this->failIfTimedOut();

            throw new MailboxException(MailboxException::CONNECTION, 'A ligação IMAP fechou.');
        }

        return $line;
    }

    /**
     * Passada a hora-limite da sessão, pára; antes dela, cada leitura espera
     * no máximo o que falta.
     */
    private function checkDeadline(): void
    {
        if ($this->deadline === null) {
            return;
        }
        $left = $this->deadline - microtime(true);
        if ($left <= 0) {
            throw new MailboxException(MailboxException::CONNECTION, 'Tempo esgotado a falar com o servidor de email.');
        }
        if (is_resource($this->stream)) {
            stream_set_timeout($this->stream, (int) floor(min($this->timeout, $left)), (int) ((min($this->timeout, $left) - floor(min($this->timeout, $left))) * 1000000));
        }
    }

    private function readBytes(int $length): string
    {
        if ($length > $this->maxLiteralBytes) {
            throw new MailboxException(MailboxException::PROTOCOL, 'Resposta do servidor acima do limite.');
        }

        $buffer = '';
        while (strlen($buffer) < $length) {
            $this->checkDeadline();
            $chunk = @fread($this->stream, min(1024 * 1024, $length - strlen($buffer)));
            if ($chunk === false || $chunk === '') {
                $this->failIfTimedOut();
                if (feof($this->stream)) {
                    throw new MailboxException(MailboxException::CONNECTION, 'A ligação IMAP fechou a meio de uma mensagem.');
                }
                continue;
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }

    private function failIfTimedOut(): void
    {
        if (is_resource($this->stream) && (stream_get_meta_data($this->stream)['timed_out'] ?? false)) {
            $this->close();

            throw new MailboxException(MailboxException::CONNECTION, 'O servidor IMAP não respondeu a tempo.');
        }
    }

    /** Uma string IMAP citada. Nunca aceita CR, LF ou NUL (injeção de comandos). */
    private function quote(string $value): string
    {
        if (preg_match('/[\x00\r\n]/', $value)) {
            throw new MailboxException(MailboxException::PROTOCOL, 'Valor inválido num comando IMAP.');
        }

        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }

    // ------------------------------------------------------------------
    // Leitura das respostas (públicas para os testes)
    // ------------------------------------------------------------------

    /**
     * «* LIST (\HasNoChildren \Sent) "." "Sent"» → [[flags], delimitador, nome].
     *
     * @param  array{text: string, literals: array<int, string>}  $item
     * @return array{0: array<int, string>, 1: ?string, 2: string}|null
     */
    public static function parseListItem(array $item): ?array
    {
        if (! preg_match('/^\* LIST \(([^)]*)\) (NIL|"(?:[^"\\\\]|\\\\.)*") (.+)$/i', $item['text'], $m)) {
            return null;
        }

        $flags = array_values(array_filter(array_map('strtolower', preg_split('/\s+/', trim($m[1])))));
        $delimiter = strtoupper($m[2]) === 'NIL' ? null : stripcslashes(substr($m[2], 1, -1));
        $rawName = trim($m[3]);

        if ($rawName === '{LITERAL}') {
            $name = $item['literals'][0] ?? '';
        } elseif (str_starts_with($rawName, '"') && str_ends_with($rawName, '"')) {
            $name = preg_replace('/\\\\(.)/', '$1', substr($rawName, 1, -1));
        } else {
            $name = $rawName;
        }

        return $name === '' ? null : [$flags, $delimiter, $name];
    }

    private static function quotedBody(string $text): string
    {
        if (preg_match('/BODY\[[^\]]*\] "((?:[^"\\\\]|\\\\.)*)"/i', $text, $m)) {
            return preg_replace('/\\\\(.)/', '$1', $m[1]);
        }

        return '';
    }

    /** «1-Sep-2026»: o formato de data do IMAP, com o mês em inglês. */
    public static function imapDate(\DateTimeInterface $date): string
    {
        return $date->format('j-M-Y');
    }
}
