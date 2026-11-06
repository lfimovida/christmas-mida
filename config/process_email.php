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
| assunto, ou resposta a um Message-ID que nós escrevemos) são guardados e
| ficam ligados a ele; os outros são só uma linha de índice (o texto lê-se
| do servidor ao abrir), até ela os ligar a um processo.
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
        // LF-100506: o envio (SMTP) falha depressa se o servidor não responde;
        // o 'timeout' acima continua a valer para o IMAP.
        'timeout' => (int) EnvDefault::get('PROCESS_EMAIL_SMTP_TIMEOUT', 5),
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

    // LF-100454 — as linhas de ÍNDICE da caixa (emails sem processo: só
    // cabeçalhos, sem texto) são apagadas ao fim de tantos dias. Os de um
    // processo seguem o processo (expurgo RGPD).
    'mailbox_retention_days' => (int) EnvDefault::get('PROCESS_EMAIL_MAILBOX_RETENTION_DAYS', 90),

    // LF-1550 — pausa (milissegundos) entre dois pedidos ao modelo de um resumo
    // por lotes: um resumo de 1000 emails não esgota sozinho o TPM partilhado.
    'summary_batch_pause_ms' => max(0, (int) EnvDefault::get('PROCESS_EMAIL_SUMMARY_BATCH_PAUSE_MS', 1500)),

    // LF-100454 — teto de anexos de email GUARDADOS por processo (bytes). Acima
    // dele o anexo fica só no servidor de email (a linha diz porquê). 0 = sem teto.
    'max_attachment_bytes_per_process' => (int) EnvDefault::get('PROCESS_EMAIL_MAX_ATTACHMENT_BYTES_PER_PROCESS', 200 * 1024 * 1024),

    // LF-100454 — o resumo mensal de tamanho (linhas de índice, emails de
    // processo guardados, bytes dos anexos) vai para este webhook do Discord
    // (canal lf-alerts; o valor está no cofre como discord-lf-alerts-webhook).
    // Vazio = não envia.
    'size_report_webhook' => (string) EnvDefault::get('PROCESS_EMAIL_SIZE_REPORT_WEBHOOK', ''),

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

    // LF-100456 — emails perdidos: um email da caixa sem processo (sem token
    // no assunto, sem resposta a um email nosso) passa por uma 1.ª fase local
    // (sem IA) que diz se parece de um processo da dona e de quais; acima de
    // min_likelihood, o modelo da Mida (Azure, o mesmo deployment) escolhe um
    // dos candidatos ou nenhum. É só uma SUGESTÃO: a dona confirma ou rejeita.
    // Desligado por omissão: sem PROCESS_EMAIL_TRIAGE=true nada sai para a IA.
    // Ao modelo vai só o assunto, o nome e o DOMÍNIO do remetente, e dos
    // candidatos o nome dos titulares, os bancos contactados e a etapa.
    'triage' => [
        'enabled' => filter_var(EnvDefault::get('PROCESS_EMAIL_TRIAGE', false), FILTER_VALIDATE_BOOLEAN),
        // 1.ª fase: abaixo disto o email fica «não parece de um processo».
        'min_likelihood' => (int) EnvDefault::get('PROCESS_EMAIL_TRIAGE_MIN_LIKELIHOOD', 50),
        // Emails tratados por corrida (a cada 15 min): trava o custo.
        'max_per_run' => (int) EnvDefault::get('PROCESS_EMAIL_TRIAGE_MAX_PER_RUN', 40),
        // Só os emails recebidos nestes últimos dias.
        'lookback_days' => (int) EnvDefault::get('PROCESS_EMAIL_TRIAGE_LOOKBACK_DAYS', 14),
    ],

    // LF-1469 — SÓ DEV: liga a caixa de testes (MAIL_USERNAME/MAIL_PASSWORD)
    // a todas as pessoas que podem ter caixa (process-email:dev-autolink).
    // O comando recusa em produção (APP_ENV=production ou APP_URL em
    // lfimovida.pt), mesmo com isto ligado.
    'dev_autolink' => filter_var(EnvDefault::get('PROCESS_EMAIL_DEV_AUTOLINK', false), FILTER_VALIDATE_BOOLEAN),
];
