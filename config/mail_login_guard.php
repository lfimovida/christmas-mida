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
| 02/11: o servidor (mail.lfimovida.pt) passou a permitir-nos (palavra do
| André), por isso os tetos subiram de 1/1/2 para 5/3/10. Se essa permissão
| for retirada, voltar a pôr MAIL_LOGIN_MAX_FAILURES_PER_ACCOUNT=1,
| MAIL_LOGIN_MAX_FAILURES_PLATFORM=1 e MAIL_LOGIN_MAX_FAILURES_MAILBOXES=2
| (o banimento do IP partilhado era ao 5.º falhado numa hora).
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
    'max_failures_per_account' => min(MailLoginGuard::CEILING_PER_ACCOUNT, max(1, (int) EnvDefault::get('MAIL_LOGIN_MAX_FAILURES_PER_ACCOUNT', 5))),

    // Por pool: a plataforma (MAIL_HOST / MAIL_USERNAME) e as caixas das
    // gestoras (todas juntas), para que um lado não gaste o orçamento do outro.
    'max_failures_platform' => min(MailLoginGuard::CEILING_PER_POOL, max(1, (int) EnvDefault::get('MAIL_LOGIN_MAX_FAILURES_PLATFORM', 3))),
    'max_failures_mailboxes' => min(MailLoginGuard::CEILING_PER_POOL, max(1, (int) EnvDefault::get('MAIL_LOGIN_MAX_FAILURES_MAILBOXES', 10))),

    // A janela deslizante, em segundos (mínimo 300: um login em curso conta
    // até 120 s, MailLoginGuard::IN_FLIGHT_SECONDS; máximo 1 dia).
    'window_seconds' => min(MailLoginGuard::CEILING_WINDOW_SECONDS, max(300, (int) EnvDefault::get('MAIL_LOGIN_WINDOW_SECONDS', 3600))),
];
