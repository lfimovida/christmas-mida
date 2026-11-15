<?php

namespace App\Services\PortalRobot;

/**
 * LF-1560 — o import recusado sem escrever nada (nem documentos, nem linha de
 * auditoria): hoje só o processo com o consentimento retirado, que já foi
 * expurgado e não pode voltar a ganhar dados.
 */
class PortalRobotRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Import recusado: {$reason}");
    }
}
