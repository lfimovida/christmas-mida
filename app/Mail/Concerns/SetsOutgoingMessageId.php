<?php

namespace App\Mail\Concerns;

/**
 * Puts a Message-ID of our own making on the message before it leaves
 * (BankEmailCorrelation::messageId), instead of letting the transport generate
 * one we would then have to scrape back out. The same id is recorded in
 * proposal_email_logs.message_id: a reply quotes it in In-Reply-To, and that is
 * how ProcessEmailMatcher brings the reply back to its process.
 *
 * The using Mailable declares a public ?string $outgoingMessageId.
 */
trait SetsOutgoingMessageId
{
    public function build(): static
    {
        if ($this->outgoingMessageId) {
            $this->withSymfonyMessage(function ($message) {
                $headers = $message->getHeaders();
                if ($headers->has('Message-ID')) {
                    $headers->remove('Message-ID');
                }
                $headers->addIdHeader('Message-ID', $this->outgoingMessageId);
            });
        }

        return $this;
    }
}
