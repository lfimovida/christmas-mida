<?php

use App\Support\EnvDefault;

/*
|--------------------------------------------------------------------------
| Email dos processos (LF-100372 + LF-100393)
|--------------------------------------------------------------------------
|
| Cada gestora liga a SUA caixa @lfimovida.pt (IMAP para ler, SMTP para
| enviar do próprio endereço). Desde o LF-100454 a página Email é a caixa
| inteira (entrada e enviados): os emails de um processo (token `[LF-n]` no
| assunto, ou resposta a um Message-ID que nós escrevemos) ficam ligados a
| ele; os outros só a dona os vê, até ela os ligar a um processo.
|
| O servidor é fixo por configuração e NUNCA escolhido por quem liga a
| caixa: um anfitrião escrito pelo utilizador faria o servidor da
| plataforma ligar-se para onde ele quisesse (SSRF) e entregar-lhe a
| palavra-passe.
|
| `?:`/EnvDefault e não o default do env(): a Coolify passa uma variável não
| definida como "" (ver EnvDefault).
|
*/

return [
    // Interruptor geral, DESLIGADO por omissão: liga-se explicitamente no dia
    // (PROCESS_EMAIL_ENABLED=true). Variável ausente ou vazia (a Coolify passa
    // "" quando não está definida) = desligado. Desligado, ninguém liga caixas,
    // o poller não corre e o envelope e o separador não aparecem.
    // filter_var e não (bool): «off»/«no» são desligado, não uma string não vazia.
    'enabled' => filter_var(EnvDefault::get('PROCESS_EMAIL_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    'imap' => [
        'host' => EnvDefault::get('PROCESS_EMAIL_IMAP_HOST', 'mail.lfimovida.pt'),
        'port' => (int) EnvDefault::get('PROCESS_EMAIL_IMAP_PORT', 993),
    ],

    'smtp' => [
        'host' => EnvDefault::get('PROCESS_EMAIL_SMTP_HOST', 'mail.lfimovida.pt'),
        // 465 = TLS implícito; 587 = STARTTLS obrigatório (require_tls).
        'port' => (int) EnvDefault::get('PROCESS_EMAIL_SMTP_PORT', 465),
    ],

    // Verificação do certificado TLS do servidor de email. SEMPRE ligada em
    // produção; só a staging com o servidor de teste (certificado auto-
    // assinado) a desliga.
    'tls_verify' => filter_var(EnvDefault::get('PROCESS_EMAIL_TLS_VERIFY', true), FILTER_VALIDATE_BOOLEAN),

    // Domínios cujas caixas se podem ligar. O endereço tem ainda de ser o
    // email da própria utilizadora na plataforma.
    'domains' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) EnvDefault::get('PROCESS_EMAIL_DOMAINS', 'lfimovida.pt'))
    ))),

    // Primeira sincronização: quantos dias para trás se procura.
    'initial_sync_days' => (int) EnvDefault::get('PROCESS_EMAIL_INITIAL_SYNC_DAYS', 30),

    // De quantos em quantos minutos cada caixa é lida.
    'poll_minutes' => (int) EnvDefault::get('PROCESS_EMAIL_POLL_MINUTES', 5),

    // LF-100454 — os emails da caixa que NÃO estão ligados a um processo são
    // uma cópia da caixa dela (que continua no servidor de email): apagados ao
    // fim de tantos dias. Os de um processo seguem o processo (expurgo RGPD).
    'mailbox_retention_days' => (int) EnvDefault::get('PROCESS_EMAIL_MAILBOX_RETENTION_DAYS', 90),

    // Uma mensagem acima disto guarda-se só com o cabeçalho e um aviso. 20 MB
    // em bruto (base64) são ~15 MB de anexo — o limite de 16 MB dos
    // documentos já recusava o que viesse acima; e o PHP tem 512 MB.
    'max_message_bytes' => (int) EnvDefault::get('PROCESS_EMAIL_MAX_MESSAGE_BYTES', 20 * 1024 * 1024),

    // Tempo máximo de uma operação de rede com o servidor de email (segundos).
    'timeout' => (int) EnvDefault::get('PROCESS_EMAIL_TIMEOUT', 30),

    // Resumos por IA (LF-100393). Desligados por omissão: sem esta variável
    // NENHUM dado de cliente sai para o serviço de IA. Usam o Azure OpenAI da
    // Mida (services.mida.azure) e exigem que ele esteja configurado.
    'ai_summaries' => filter_var(EnvDefault::get('PROCESS_EMAIL_AI_SUMMARIES', false), FILTER_VALIDATE_BOOLEAN),
];
