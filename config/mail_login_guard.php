<?php

use App\Support\EnvDefault;
use App\Support\MailLoginGuard;

/*
|--------------------------------------------------------------------------
| Teto de logins falhados por servidor de email (LF-100519 / LF-100521)
|--------------------------------------------------------------------------
|
| App\Support\MailLoginGuard conta, por servidor e numa janela deslizante,
| os logins recusados (SMTP da plataforma, SMTP e IMAP das gestoras, «ligar
| caixa»). Acima de um teto o login nem é tentado até a falha mais antiga
| sair da janela.
|
| A 08/10 o servidor (mail.lfimovida.pt) baniu o nosso IP partilhado ao 5.º
| login falhado numa hora; os tetos ficaram em 1 por conta, 1 plataforma e
| 2 caixas, e um só engano bloqueava a gestora uma hora.
|
| Por omissão: 2 por conta, 1 plataforma, 3 caixas (4 por hora no servidor):
| um engano já não bloqueia a gestora, os 2 de uma gestora deixam lugar às
| outras (caixas > conta), e nunca se chega ao 5.º falhado numa hora, haja ou
| não exceção no servidor. (O IMAP do mida-meet, só no servidor de dev e
| desligado por omissão, conta à parte: ligá-lo leva o dev a 5.) Valores mais
| altos (ex.: 5 / 3 / 10) só por env, depois de o alojamento confirmar por
| escrito a exceção para o IP de produção e para o do servidor de dev.
|
| O total por servidor NÃO se configura: é sempre a soma dos dois pools.
| Cada valor vale pelo menos 1 (um teto de 0 bloquearia tudo) e tem um
| máximo (20 por conta, 50 por pool, janela de 1 dia: MailLoginGuard::
| CEILING_*), para que o env não desligue o guarda na prática.
|
| `EnvDefault` e não o default do env(): a Coolify passa uma variável não
| definida como "" (ver EnvDefault).
|
*/

return [
    // Por conta (servidor + utilizador; para uma gestora, por versão da
    // palavra-passe guardada). SMTP e IMAP partilham-na.
    'max_failures_per_account' => min(MailLoginGuard::CEILING_PER_ACCOUNT, max(1, (int) EnvDefault::get('MAIL_LOGIN_MAX_FAILURES_PER_ACCOUNT', 2))),

    // Por pool: a plataforma (MAIL_HOST / MAIL_USERNAME) e as caixas das
    // gestoras (todas juntas), para que um lado não gaste o orçamento do outro.
    'max_failures_platform' => min(MailLoginGuard::CEILING_PER_POOL, max(1, (int) EnvDefault::get('MAIL_LOGIN_MAX_FAILURES_PLATFORM', 1))),
    'max_failures_mailboxes' => min(MailLoginGuard::CEILING_PER_POOL, max(1, (int) EnvDefault::get('MAIL_LOGIN_MAX_FAILURES_MAILBOXES', 3))),

    // A janela deslizante, em segundos (mínimo 300: um login em curso conta
    // até 120 s, MailLoginGuard::IN_FLIGHT_SECONDS; máximo 1 dia).
    'window_seconds' => min(MailLoginGuard::CEILING_WINDOW_SECONDS, max(300, (int) EnvDefault::get('MAIL_LOGIN_WINDOW_SECONDS', 3600))),
];
