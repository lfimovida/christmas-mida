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

    /*
    | Fatia 2 — o login transmitido (tools/portal-robot/serve.mjs). A opção
    | «Obter automaticamente» só aparece na página do cliente com a flag ligada
    | E as três variáveis definidas: sem elas a página fica como hoje.
    |
    |  - url: o serviço visto da plataforma (rede interna), ex.: http://portal-stream:8790
    |  - public_url: o WebSocket visto pelo browser do cliente, ex.: wss://portal-stream.lfimovida.pt/ws
    |  - secret: partilhado com o serviço (PORTAL_STREAM_SECRET), ≥ 32 caracteres
    */
    'stream' => [
        'url'             => (string) EnvDefault::get('PORTAL_ROBOT_STREAM_URL', ''),
        'public_url'      => (string) EnvDefault::get('PORTAL_ROBOT_STREAM_PUBLIC_URL', ''),
        'secret'          => (string) EnvDefault::get('PORTAL_ROBOT_STREAM_SECRET', ''),
        // o bilhete da página: basta para abrir o WebSocket, uso único
        'ticket_seconds'  => 60,
        // tecto do lado da plataforma: uma sessão que não deu notícias até
        // aqui conta como expirada (o serviço tem os seus próprios tempos,
        // mais curtos: 10 min de login, 5 min de recolha)
        'session_minutes' => 20,
        // sessões por processo em 24 h (cada uma é um login no portal real)
        'daily_limit'     => 6,
    ],
];
