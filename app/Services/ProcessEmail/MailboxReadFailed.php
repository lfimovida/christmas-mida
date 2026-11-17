<?php

namespace App\Services\ProcessEmail;

/** LF-100454 — o servidor de email não deu o email agora; a mensagem é para a página. */
class MailboxReadFailed extends \RuntimeException
{
}
