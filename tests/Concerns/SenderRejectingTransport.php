<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\MessageConverter;

/**
 * Transporte de teste que faz o que o relay de produção faz a uma mailbox de
 * GC inexistente (LF-1118): recusa o ENVELOPE quando o remetente é um dos
 * endereços rejeitados, com o texto real do Exim; tudo o resto «sai» e fica em
 * $delivered, com os cabeçalhos tal como seguiriam.
 */
class SenderRejectingTransport extends AbstractTransport
{
    /** @var array<int, Email> */
    public array $delivered = [];

    /** @var array<int, string> remetentes recusados, pela ordem */
    public array $rejected = [];

    /** @param array<int, string> $rejectedSenders */
    public function __construct(public array $rejectedSenders = [])
    {
        parent::__construct();
    }

    /** Põe este transporte como mailer por omissão do teste e devolve-o. */
    public static function install(array $rejectedSenders): self
    {
        $transport = new self($rejectedSenders);
        Mail::extend('sender-rejecting', fn () => $transport);
        config([
            'mail.mailers.sender-rejecting' => ['transport' => 'sender-rejecting'],
            'mail.default' => 'sender-rejecting',
        ]);
        Mail::purge('sender-rejecting');
        Mail::forgetMailers();

        return $transport;
    }

    protected function doSend(SentMessage $message): void
    {
        $sender = $message->getEnvelope()->getSender()->getAddress();

        if (in_array(strtolower($sender), array_map('strtolower', $this->rejectedSenders), true)) {
            $this->rejected[] = $sender;
            throw new TransportException(
                "Expected response code \"250\" but got code \"550\", with message \"550 Verification failed for <{$sender}>\n"
                . "550-No Such User Here\n550 Sender verify failed\"."
            );
        }

        $this->delivered[] = MessageConverter::toEmail($message->getOriginalMessage());
    }

    /** Emails entregues a $to. @return array<int, Email> */
    public function deliveredTo(string $to): array
    {
        return array_values(array_filter(
            $this->delivered,
            fn (Email $email) => in_array($to, array_map(fn ($a) => $a->getAddress(), $email->getTo()), true)
        ));
    }

    public function __toString(): string
    {
        return 'sender-rejecting://';
    }
}
