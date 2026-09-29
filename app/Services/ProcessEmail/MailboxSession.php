<?php

namespace App\Services\ProcessEmail;

/**
 * O que o poller e o envio precisam de uma caixa aberta. Existe como contrato
 * para os testes do poller correrem sem servidor (FakeMailbox); o IMAP a sério
 * é o ImapClient, testado contra um servidor de teste.
 */
interface MailboxSession
{
    /**
     * As pastas a ler: a caixa de entrada e, se o servidor a indicar, a dos
     * enviados (onde ficam as respostas que ela escreve no seu programa de
     * email). Chave = papel ('inbox' | 'sent'), valor = nome da pasta.
     *
     * @return array<string, string>
     */
    public function folders(): array;

    /**
     * Abre a pasta só para leitura (EXAMINE: nada muda de estado — um email
     * lido pela plataforma continua «não lido» no programa dela).
     *
     * @return array{uidvalidity: int, uidnext: int|null}
     */
    public function examine(string $folder): array;

    /**
     * UIDs acima de $afterUid (incremental), ou desde $since na 1.ª leitura.
     *
     * @return array<int, int> ordenados
     */
    public function searchUids(int $afterUid, ?\DateTimeInterface $since = null): array;

    /**
     * Só os cabeçalhos que servem para casar um email com um processo
     * (Subject, Message-ID, In-Reply-To, References, From), os que permitem
     * guardá-lo sem corpo (Date e os de resposta automática) e o tamanho.
     * Nada do corpo sai do servidor para um email que não case.
     *
     * @param  array<int, int>  $uids
     * @return array<int, array{headers: string, size: int}>
     */
    public function fetchHeaders(array $uids): array;

    /** A mensagem inteira (RFC 822), sem a marcar como lida. */
    public function fetchRaw(int $uid): string;

    /** Guarda uma cópia do que enviámos na pasta dos enviados dela. */
    public function append(string $folder, string $raw): void;

    public function logout(): void;
}
