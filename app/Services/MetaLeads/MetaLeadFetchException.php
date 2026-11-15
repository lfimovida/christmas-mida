<?php

namespace App\Services\MetaLeads;

/**
 * LF-100054 — a Graph API não deu a lead. A mensagem é um código técnico curto
 * (vai para meta_lead_events.last_error), nunca o corpo da resposta, que pode
 * trazer dados da pessoa.
 */
class MetaLeadFetchException extends \RuntimeException
{
}
