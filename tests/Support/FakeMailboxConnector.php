<?php

namespace Tests\Support;

use App\Services\ProcessEmail\ImapClient;
use App\Services\ProcessEmail\MailboxConnector;
use App\Services\ProcessEmail\MailboxException;
use App\Services\ProcessEmail\MailboxSession;
use App\Services\ProcessEmail\MimeParser;

/**
 * Um servidor IMAP em memória para os testes do poller e do envio.
 *
 * Guarda o que o código lhe PEDE — que UIDs pediu só pelos cabeçalhos e de que
 * UIDs pediu o corpo — para os testes provarem que o resto da caixa nunca é
 * descarregado.
 */
class FakeMailboxConnector implements MailboxConnector
{
    /** @var array<string, array{password: string, folders: array<string, array{role: string, uidvalidity: int, messages: array<int, string>}>}> */
    public array $accounts = [];

    /** Se não for null, open() lança esta falha. */
    public ?string $failWith = null;

    /** UIDs cujo corpo o servidor recusa (UID FETCH responde NO). */
    public array $refuseRawUids = [];

    public int $opens = 0;

    /** @var array<int, array{email: string, folder: string, uids: array<int, int>}> */
    public array $headerFetches = [];

    /** @var array<int, array{email: string, uid: int}> */
    public array $rawFetches = [];

    /** @var array<int, array{email: string, folder: string, raw: string}> */
    public array $appended = [];

    public function account(string $email, string $password, bool $withSent = true): void
    {
        $folders = ['INBOX' => ['role' => 'inbox', 'uidvalidity' => 1000, 'messages' => []]];
        if ($withSent) {
            $folders['Sent'] = ['role' => 'sent', 'uidvalidity' => 2000, 'messages' => []];
        }
        $this->accounts[mb_strtolower($email)] = ['password' => $password, 'folders' => $folders];
    }

    public function deliver(string $email, string $raw, string $folder = 'INBOX'): int
    {
        $email = mb_strtolower($email);
        $messages = &$this->accounts[$email]['folders'][$folder]['messages'];
        $uid = $messages === [] ? 1 : max(array_keys($messages)) + 1;
        $messages[$uid] = $raw;

        return $uid;
    }

    public function resetUidValidity(string $email, string $folder, int $validity): void
    {
        $this->accounts[mb_strtolower($email)]['folders'][$folder]['uidvalidity'] = $validity;
    }

    public function setPassword(string $email, string $password): void
    {
        $this->accounts[mb_strtolower($email)]['password'] = $password;
    }

    public function open(string $email, string $password): MailboxSession
    {
        $this->opens++;
        if ($this->failWith !== null) {
            throw new MailboxException($this->failWith, 'falha simulada');
        }
        $account = $this->accounts[mb_strtolower($email)] ?? null;
        if ($account === null || ! hash_equals($account['password'], $password)) {
            throw new MailboxException(MailboxException::AUTH, 'credenciais recusadas');
        }

        return new FakeMailboxSession($this, mb_strtolower($email));
    }
}

class FakeMailboxSession implements MailboxSession
{
    private ?string $selected = null;

    public function __construct(private FakeMailboxConnector $server, private string $email)
    {
    }

    public function folders(): array
    {
        $out = [];
        foreach ($this->server->accounts[$this->email]['folders'] as $name => $folder) {
            $out[$folder['role']] = $name;
        }

        return $out;
    }

    public function examine(string $folder): array
    {
        $this->selected = $folder;
        $f = $this->server->accounts[$this->email]['folders'][$folder];

        return ['uidvalidity' => $f['uidvalidity'], 'uidnext' => ($f['messages'] ? max(array_keys($f['messages'])) : 0) + 1];
    }

    public function searchUids(int $afterUid, ?\DateTimeInterface $since = null): array
    {
        $messages = $this->server->accounts[$this->email]['folders'][$this->selected]['messages'];
        $uids = array_values(array_filter(array_keys($messages), fn ($u) => $u > $afterUid));
        // SINCE, como o servidor: pela data do email.
        if ($since !== null) {
            $uids = array_values(array_filter($uids, function ($u) use ($messages, $since) {
                $date = MimeParser::parseHeaderBlock(preg_split("/\r?\n\r?\n/", $messages[$u], 2)[0])['date'] ?? null;

                return $date === null || strtotime($date) >= strtotime($since->format('Y-m-d'));
            }));
        }
        sort($uids);

        return $uids;
    }

    public function fetchHeaders(array $uids): array
    {
        $this->server->headerFetches[] = ['email' => $this->email, 'folder' => $this->selected, 'uids' => $uids];
        $wanted = array_map('strtolower', explode(' ', ImapClient::MATCH_HEADERS));
        $out = [];
        foreach ($uids as $uid) {
            $raw = $this->server->accounts[$this->email]['folders'][$this->selected]['messages'][$uid] ?? null;
            if ($raw === null) {
                continue;
            }
            [$block] = preg_split("/\r?\n\r?\n/", $raw, 2);
            $lines = [];
            foreach (MimeParser::parseHeaderBlock($block) as $name => $value) {
                if (in_array($name, $wanted, true)) {
                    $lines[] = $name . ': ' . $value;
                }
            }
            $out[$uid] = ['headers' => implode("\r\n", $lines) . "\r\n", 'size' => strlen($raw)];
        }

        return $out;
    }

    public function fetchRaw(int $uid): string
    {
        $this->server->rawFetches[] = ['email' => $this->email, 'uid' => $uid];
        if (in_array($uid, $this->server->refuseRawUids, true)) {
            throw new MailboxException(MailboxException::PROTOCOL, 'Comando IMAP UID recusado: NO');
        }

        return $this->server->accounts[$this->email]['folders'][$this->selected]['messages'][$uid];
    }

    public function append(string $folder, string $raw): void
    {
        $this->server->appended[] = ['email' => $this->email, 'folder' => $folder, 'raw' => $raw];
        $this->server->deliver($this->email, $raw, $folder);
    }

    public function logout(): void
    {
    }
}
