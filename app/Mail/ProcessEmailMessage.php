<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Symfony\Component\Mime\Email;

/**
 * O email que a gestora escreve no separador de email do processo
 * (LF-100372). Só texto — o que ela escreveu, tal e qual; nada de modelo da
 * plataforma à volta: sai da caixa DELA, como se o tivesse escrito no programa
 * de email.
 *
 * Os cabeçalhos do fio vão escritos por nós: o Message-ID que a plataforma
 * guarda (é contra ele que a resposta vai casar), e In-Reply-To/References do
 * email a que responde, para o programa do destinatário mostrar a conversa.
 * Todos passam pelo addIdHeader do Symfony, que recusa um id mal formado — um
 * CR/LF nunca chega a ser um cabeçalho novo.
 */
class ProcessEmailMessage extends Mailable
{
    /**
     * @param  array<int, string>  $references
     */
    public function __construct(
        public readonly string $bodyText,
        private readonly string $messageIdValue,
        private readonly ?string $inReplyToValue = null,
        private readonly array $references = [],
    ) {
    }

    public function build(): static
    {
        $this->text('emails.process-email.plain', ['bodyText' => $this->bodyText]);

        $this->withSymfonyMessage(function (Email $message) {
            $headers = $message->getHeaders();
            if ($headers->has('Message-ID')) {
                $headers->remove('Message-ID');
            }
            $headers->addIdHeader('Message-ID', $this->messageIdValue);
            if ($this->inReplyToValue !== null) {
                $headers->addIdHeader('In-Reply-To', $this->inReplyToValue);
            }
            if ($this->references !== []) {
                $headers->addIdHeader('References', $this->references);
            }
        });

        return $this;
    }
}
