<?php

namespace Tests\Feature;

use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;

/**
 * LF-100519 — a scripted SMTP server for the tests: answers EHLO with the
 * AUTH methods it advertises, refuses (or accepts) every authentication,
 * and records every command written so the tests can count the AUTH attempts.
 * LF-100521: the message body after DATA gets one reply (at the final dot),
 * so a connection can be reused; $failNoop makes a NOOP fail like a dropped
 * connection.
 */
class FakeSmtpStream extends AbstractStream
{
    /** @var list<string> every command line the client wrote */
    public array $commands = [];

    /** @var list<string> queued server lines */
    private array $responses = [];

    private bool $expectingLoginUsername = false;
    private bool $expectingLoginPassword = false;

    private bool $inData = false;

    public bool $failNoop = false;

    public function __construct(
        public string $advertisedAuth = 'PLAIN LOGIN',
        public bool $acceptAuth = false,
    ) {
    }

    public function initialize(): void
    {
        $this->responses = ["220 fake.example.invalid ESMTP\r\n"];
    }

    public function isTLS(): bool
    {
        return true; // no STARTTLS dance in the tests
    }

    public function write(string $bytes, bool $debug = true): void
    {
        $this->commands[] = $bytes;

        if ($this->inData) {
            if ($bytes === "\r\n.\r\n") {
                $this->inData = false;
                $this->responses[] = "250 2.0.0 queued\r\n";
            }

            return;
        }
        if ($this->expectingLoginUsername) {
            $this->expectingLoginUsername = false;
            $this->expectingLoginPassword = true;
            $this->responses[] = "334 UGFzc3dvcmQ6\r\n";

            return;
        }
        if ($this->expectingLoginPassword) {
            $this->expectingLoginPassword = false;
            $this->responses[] = $this->authOutcome();

            return;
        }

        $this->responses[] = match (true) {
            str_starts_with($bytes, 'EHLO') => "250-fake.example.invalid\r\n250-AUTH {$this->advertisedAuth}\r\n250 OK\r\n",
            str_starts_with($bytes, 'AUTH LOGIN') => $this->beginLogin(),
            str_starts_with($bytes, 'AUTH ') => $this->authOutcome(),
            str_starts_with($bytes, 'DATA') => $this->beginData(),
            str_starts_with($bytes, 'NOOP') && $this->failNoop => "421 4.4.2 connection dropped\r\n",
            str_starts_with($bytes, 'QUIT') => "221 bye\r\n",
            default => "250 OK\r\n",
        };
    }

    private function beginData(): string
    {
        $this->inData = true;

        return "354 go ahead\r\n";
    }

    private function beginLogin(): string
    {
        $this->expectingLoginUsername = true;

        return "334 VXNlcm5hbWU6\r\n";
    }

    private function authOutcome(): string
    {
        return $this->acceptAuth ? "235 2.7.0 Authentication successful\r\n" : "535 5.7.8 Authentication failed\r\n";
    }

    public function flush(): void
    {
    }

    public function terminate(): void
    {
        $this->responses = [];
        $this->inData = false;
    }

    public function readLine(): string
    {
        $queued = array_shift($this->responses);
        if ($queued === null) {
            return '';
        }
        // A multi-line reply is queued as one string: hand it back line by line.
        $lines = explode("\r\n", rtrim($queued, "\r\n"));
        $first = array_shift($lines);
        if ($lines !== []) {
            array_unshift($this->responses, implode("\r\n", $lines) . "\r\n");
        }

        return $first . "\r\n";
    }

    /** How many AUTH commands the client sent (one per method tried). */
    public function authAttempts(): int
    {
        return count(array_filter($this->commands, fn (string $c) => str_starts_with($c, 'AUTH ')));
    }

    protected function getReadConnectionDescription(): string
    {
        return 'fake.example.invalid:465';
    }
}
