<?php

use App\Support\EnvDefault;

/*
|--------------------------------------------------------------------------
| LF-1560 — documentos obtidos automaticamente dos portais (AT / SS Direta)
|--------------------------------------------------------------------------
|
| O robô (tools/portal-robot) corre num Chrome onde uma PESSOA já fez o login
| e devolve um manifest + PDFs. Esta parte arquiva-os nos documentos do
| titular (App\Services\PortalRobot\PortalRobotImportService).
|
| Desligado por omissão (PORTAL_ROBOT_ENABLED=true para ligar): com a flag
| desligada o import não escreve nada — nem documentos, nem auditoria, nem
| avisos. A validação legal (LF-1372) vem antes de produção.
|
*/

return [
    'enabled' => filter_var(EnvDefault::get('PORTAL_ROBOT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
];
