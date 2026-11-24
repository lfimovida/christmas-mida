<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use App\Models\MidaDataSource;

// Privacy cleanup runs even with the MIDA UI/provider switched off.
Schedule::command('mida:retry-withdrawal-purges --limit=25')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->onFailure(fn () => Log::error('MIDA withdrawal cleanup remains pending; retry required.'));

// LF-1773 (A): one reminder 7 days after an insurance RGPD refusal the team has not erased.
Schedule::command('insurance:remind-rgpd-erasures')
    ->dailyAt('09:00')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping(10)
    ->onFailure(fn () => Log::error('Insurance RGPD erasure reminders failed; retry required.'));

// Write-confirmation rows: expired previews and orphans (hashes and ids only).
Schedule::command('mida:prune-write-actions')
    ->dailyAt('03:15')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->onFailure(fn () => Log::error('MIDA write-confirmation cleanup failed; retry required.'));

// LF-1661 (D2) — anexos do chat da Mida nunca arquivados: 30 dias. Corre
// sempre, também com MIDA_CHAT_UPLOADS_ENABLED desligada (só apaga).
Schedule::command('mida:purge-attachments')
    ->dailyAt('03:45')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping(30)
    ->runInBackground()
    ->onFailure(fn () => Log::error('MIDA chat attachments cleanup failed; retry required.'));

// LF-101089 — as chamadas da Mida ao telefone (conversa cifrada) ficam 90 dias.
Schedule::command('mida-phone:prune')
    ->dailyAt('03:20')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->onFailure(fn () => Log::error('Mida phone-call retention prune failed; retry required.'));

// Activation requires approved scope, a first dry-run and a runtime opt-in.
Schedule::command('mida:prune-private-history')
    ->dailyAt('03:30')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping(30)
    ->when(fn () => \App\Console\Commands\PruneMidaPrivateHistory::purgeEnabled())
    ->runInBackground()
    ->onFailure(fn () => Log::error('MIDA retention cleanup failed; retry required.'));

// LF-1628: portal robot sessions the stream service never reported back on
// (past the 20-minute ceiling, or no `closed` 5 minutes after the end) get
// their history row and the client email.
Schedule::command('portal-robot:sweep')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(5);

// LF-100706: portal robot alerts (lf-alerts) every 5 min and the daily digest;
// silent while PORTAL_ROBOT_ENABLED is off or DISCORD_ALERTS_WEBHOOK is empty.
Schedule::command('portal-robot:monitor')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping(10);
Schedule::command('portal-robot:monitor --digest')
    ->dailyAt('08:00')
    ->timezone('Europe/Lisbon')
    ->onOneServer();

// #691 F5: crash leftovers of the OCR/FINE temp dirs (client document pages),
// swept even when no later OCR run would do it. Per server: the dirs are local.
Schedule::command('fine:sweep-ocr-temp')
    ->hourly()
    ->withoutOverlapping(30)
    ->runInBackground()
    ->onFailure(fn () => Log::error('OCR temp cleanup failed; retry required.'));

Schedule::command('settings:detect-external')
    ->dailyAt('18:30')->timezone('Europe/Lisbon')
    ->onOneServer()->withoutOverlapping(180)
    // LF-100597 — atrás de DYNAMIC_FINANCIAL_SETTINGS_ENABLED (desligado por omissão).
    ->when(fn () => \App\Support\Features::dynamicFinancialSettings());

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

// Every environment (dev, PR stagings and production) runs these entries from
// the app's own Coolify scheduler container (`php artisan schedule:work`, same
// image as the app, proc_open enabled — checked on production 29/09/2026). No
// host cron is needed; adding one would run each task twice.

// LF-100912 (LOW-1): failed_jobs is never emptied otherwise. The mida_tickets
// and accounting queues (database driver) keep each failure forever, with the
// whole exception text and trace. 30 days is enough to look into a failure.
Schedule::command('queue:prune-failed --hours=720')
    ->dailyAt('04:25')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// LF-100521: expired rows of the mail login guard's own store (MailGuardStore).
Schedule::command('mail-guard:prune')
    ->dailyAt('04:20')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('rgpd:check-expired')
    ->dailyAt('07:00')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// Docs-window expiry (LF-100081): cancels every process whose documentation is
// not COMPLETE 30 days after the request — partial submissions included. Day 30
// still belongs to the client and gets the final reminder below; the
// cancellation fires on the day-31 run, the first one after 30 full days have
// actually elapsed. Runs before the reminders, like rgpd:check-expired.
//
// Antes da PRIMEIRA corrida agendada em produção: `php artisan
// docs:check-expired --dry-run` (não escreve nem envia nada) e põe
// DOCS_CANCEL_NOT_BEFORE na data do deploy. O comando já se recusa a cancelar
// processos com mais de 7 dias para lá do prazo — nunca receberam a escada de
// lembretes — mas o corte explícito é o que garante que nenhuma janela aberta
// sob a regra antiga dos 90 dias é apanhada. Ver CheckExpiredDocsRequests.
Schedule::command('docs:check-expired')
    ->dailyAt('07:05')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// Credit-process client reminders (RGPD consent day 2/4/6/7; documents upload
// day 5/10/15/20/25 + daily on 26-30). Idempotent via proposal_email_logs
// dedupe keys. Runs after rgpd:check-expired so a consent expired today (day
// 8+) is already terminal before reminders are evaluated.
Schedule::command('reminders:credit-process')
    ->dailyAt('07:10')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// Client birthday reminders. Runs daily; the command itself applies the
// weekend/holiday "previous business day" shift and the lead + day-of offsets,
// and is idempotent via the reminder_logs ledger.
// LF-1635: hourly through the day, so an email postponed because the mail server
// was down at 07:15 goes out when it returns (the reminder is only due that day).
Schedule::command('reminders:send-birthdays')
    ->cron('15 7-20 * * *') // 07:15 (as before), then hourly until 20:15
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping(55);

// LF-1654 — curso PDEADS: aviso à Diretora Financeira de quem entrou na janela
// de renovação e de quem expirou. Idempotente (uma vez por pessoa e por data de
// curso, ver o comando); sem novidades não sai nada.
Schedule::command('pdeads:renewal-alerts')
    ->dailyAt('08:00')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// Email dos processos (LF-100372): lê as caixas ligadas pelas gestoras. Cada
// caixa tem a sua vez (next_poll_at, PROCESS_EMAIL_POLL_MINUTES) e a sua espera
// depois de uma falha; o comando a cada minuto só apanha as que chegaram à vez.
// withoutOverlapping: uma leitura lenta (primeira sincronização) não se
// sobrepõe à seguinte — e a reserva por caixa (next_poll_at) protege também
// contra o «Sincronizar agora» da página.
Schedule::command('process-email:poll')
    ->everyMinute()
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping(15)
    // In the background: a slow read (several mailboxes, a first sync, a
    // server timing out) must not delay banks:send-scheduled and the daily
    // reminders that share this schedule:run (as whatsapp:retry-media).
    ->runInBackground();

// LF-100454 — a retenção dos emails da caixa sem processo (90 dias, desligar,
// perda de acesso), para todas as caixas, também as paradas em auth_failed
// que o poller já não lê. Ver MailboxRetention.
Schedule::command('process-email:sweep-mailboxes')
    ->dailyAt('03:40')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// LF-100456 — emails perdidos: os emails da caixa sem processo que parecem de
// um processo da dona ficam como sugestão (ela confirma ou rejeita). Só com
// PROCESS_EMAIL_TRIAGE=true (o comando também recusa sem ele); no máximo
// process_email.triage.max_per_run emails por corrida.
Schedule::command('process-email:triage')
    ->everyFifteenMinutes()
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping(30)
    ->runInBackground()
    ->when(fn () => \App\Services\ProcessEmail\EmailTriage::enabled());

// LF-1469 — SÓ DEV (PROCESS_EMAIL_DEV_AUTOLINK=true): a caixa de testes ligada
// a quem passar a ter cargo de gestão de crédito. O comando recusa em produção;
// o `when` nem o deixa correr com o interruptor desligado.
Schedule::command('process-email:dev-autolink')
    ->hourly()
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping()
    ->when(fn () => (bool) config('process_email.dev_autolink'));

// LF-1409 — lembrete mensal (dia 1, 08:30 de Lisboa) para rever a Euribor, a
// TAEG e o Imposto do Selo dos simuladores. Liga-se, desliga-se e escolhe-se
// quem recebe em Definições de Email («Lembrete Mensal — Euribor, TAEG e
// Imposto do Selo»). 08:30 e não de madrugada: é um pedido a uma pessoa, e
// fica longe das limpezas das 06:30-06:55 e dos lembretes das 07:00-07:25.
Schedule::command('reminders:simulator-rates')
    ->monthlyOn(1, '08:30')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// Envios agendados de documentos aos bancos. Corre a cada minuto para respeitar
// a hora escolhida pela GC; só processa agendamentos "pending" já vencidos.
Schedule::command('banks:send-scheduled')
    ->everyMinute()
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// Lembrete diário aos bancos que ainda não responderam (LF-118). Corre a cada
// minuto para respeitar a hora diária de cada processo; o dedupe é a coluna
// banks_daily_reminder_last_sent_on (1 envio por processo por dia).
Schedule::command('banks:send-daily-reminders')
    ->everyMinute()
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// Envio automático do teste de avaliação da academia (LF-258). Corre com
// frequência para apanhar as aulas cuja hora de fim já passou; marca-as como
// concluídas e atribui os testes do módulo aos formandos. Idempotente (só
// processa aulas ainda não concluídas e não re-atribui testes já atribuídos).
// The 10-min overlap expiry stops a hard-killed run from leaving a 24h lock that silently pauses sends.
Schedule::command('academy:auto-send-tests')
    ->everyFiveMinutes()
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping(10);

// LF-100185 — retenção da cópia do BI/CC entregue com o contrato de consultor.
// As entregas decididas (validadas ou rejeitadas) são purgadas na hora pelo
// próprio fluxo; isto apanha as que ninguém decidiu, ao fim de
// ACADEMY_CONTRACT_ID_RETENTION_DAYS dias (30 por defeito). Como o
// academy:auto-send-tests, em produção esta entrada tem de ser espelhada num
// cron direto do artisan (o schedule:run não dispara lá — proc_open desativado).
// Antes da primeira corrida em produção: `php artisan
// academy:purge-contract-id-documents --dry-run`.
Schedule::command('academy:purge-contract-id-documents')
    ->dailyAt('07:20')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// LF-319 — retenção do currículo do formulário público de recrutamento: o de
// candidatos não inscritos é apagado ao fim de ACADEMY_CANDIDATE_CV_RETENTION_DAYS
// dias (180 por defeito). Antes da primeira corrida: `php artisan
// academy:purge-candidate-cvs --dry-run`.
Schedule::command('academy:purge-candidate-cvs')
    ->dailyAt('07:25')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// LF-16 — arranque automático das turmas: uma turma "Agendada" passa a "Em
// Curso" na data de início. Sem isto, a turma ficava presa em "Agendada" mesmo
// depois de a data de início passar, e o acesso/entrega dos testes na área do
// formador ficava bloqueado. Idempotente (só toca em turmas ainda "scheduled").
// Corre de hora a hora (aos 10 minutos): a primeira corrida do dia (00:10 de
// Lisboa) põe a turma "Em Curso" desde o início do seu primeiro dia, e as
// seguintes apanham uma corrida perdida (contentor a reiniciar num deploy) ou
// uma turma criada já com data de início passada, sem esperar pelo dia seguinte.
// NOTE (prod): como o academy:auto-send-tests e os banks:send-*, onde o
// schedule:run não dispara esta entrada TEM de ser espelhada como cron direto
// de artisan no host. Ver o checklist de deploy do PR.
Schedule::command('academy:advance-class-states')
    ->hourlyAt(10)
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    // 10 min, como o academy:auto-send-tests: uma corrida morta a meio (deploy)
    // não pode deixar o bloqueio de 24 h por omissão calar a corrida de hora a hora.
    ->withoutOverlapping(10);

// O índice único em proposals.number é o que faz o token [LF-n] de um email a um
// banco resolver para UM processo. A migração não o cria quando já há duplicados
// — e não pode rebentar, porque a produção migra à mão e o contentor migra em
// cada arranque —, mas isso deixava a falta do índice invisível a partir daí.
// Esta verificação é a repetição: cria-o assim que for possível e, enquanto não
// for, volta a dizer que falta, todos os dias, em vez de ficar esquecida.
Schedule::command('bancos:indice-numero-processo --quiet-when-ok')
    ->dailyAt('06:40')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// Retenção das mensagens WhatsApp por associar (LF-152 fase 2). A tabela de
// espera guarda o número e o texto de quem escreveu sem que o processo o
// reconheça — gente sem relação connosco e sem consentimento — e ninguém a lê
// dentro do produto. Sem esta limpeza cresceria para sempre, em silêncio. A
// janela está em services.whatsapp.unmatched_retention_days (90 dias).
// Ver PurgeWhatsAppUnmatchedMessages e a LF-1132 (vista de administração).
Schedule::command('whatsapp:purge-unmatched')
    ->dailyAt('06:30')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// Ficheiros WhatsApp por descarregar (LF-100371). O webhook pede a descarga logo
// a seguir a responder à Meta (e, se esse pedido morrer, é isto que a apanha no
// minuto seguinte); uma falha de rede, um 5xx, um 429 ou um 401 deixam a
// mensagem à espera, com a hora da próxima tentativa, e é isto que a cumpre. A
// Meta guarda o ficheiro cerca de 30 dias, mas o URL de descarga dura minutos —
// cada tentativa volta a pedi-lo. Sem worker de filas (dev e prod usam `sync`),
// é este agendamento que dá as repetições.
// Limite de 10 por minuto: cada tentativa pode demorar até ~135 s (15 s para
// pedir o URL + 120 s de descarga), por isso corre em segundo plano — uma
// execução lenta não atrasa os lembretes de minuto a minuto que partilham este
// schedule:run. O bloqueio de sobreposição expira ao fim de 15 minutos (a
// reserva de uma tentativa), não das 24 h por omissão: um contentor morto a
// meio de uma execução não pode parar as repetições um dia inteiro.
Schedule::command('whatsapp:retry-media --limit=10')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(15)
    ->runInBackground();

// Lembrete diário ao proprietário dos processos de imobiliário (LF-1166).
// Corre a cada minuto para respeitar a hora escolhida em cada processo; o
// dedupe é last_reminder_sent_on + a dedupe_key única do registo (1 por dia).
// NOTE (prod): como os banks:send-*, precisa de entrada de cron directa no host.
Schedule::command('reminders:real-estate-owner')
    ->everyMinute()
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// LF-100391 — tickets que não chegaram ao ProjectsTasks (quadro em baixo, rede,
// segredo trocado): repete o envio. Inerte sem PROJECTSTASKS_TICKETS_URL/SECRET.
// Corre no serviço `scheduler` (schedule:work), que recebe as mesmas variáveis.
Schedule::command('tickets:sync-projectstasks')
    ->everyFifteenMinutes()
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping(10);

// LF-100391 Slice 2 (PR-2) — um ticket que espera pela MIDA há 30 minutos passa a humano
// (mida_stale). Corre sempre, também com a flag desligada (D8): só toca tickets já admitidos.
Schedule::command('tickets:escalate-stale-mida')
    ->everyFifteenMinutes()
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping(10);

// LF-100391 Slice 2 (PR-4) — lembrete 120 h depois de uma resposta da MIDA sem reação e fecho
// (closure_reason=no_reply) às 168 h. Corre sempre, também com a flag desligada (D8).
Schedule::command('tickets:close-unanswered-mida')
    ->everyFifteenMinutes()
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping(10);

// Fontes oficiais da Mida (LF-100285 / LF-100417). Sem estas entradas nada
// corria as sincronizações: em dev só houve uma corrida manual (23/09), e a
// produção, que só tem o agendador, nunca teria legislação. Só com a Mida
// ligada (os próprios comandos também se recusam sem ela). Ambas são
// idempotentes: um documento com o mesmo checksum e embeddings completos fica
// «inalterado» e não volta a gerar embeddings.
//  - DRE: o feed RSS só traz o número do DIA (medido a 29/09: todos os itens
//    das duas séries eram desse dia) e não há recuperação: uma corrida falhada
//    ou um suplemento da tarde perdiam-se de vez. Por isso três tentativas por
//    dia (05:30, 13:30, 21:30); as repetidas só voltam a descarregar os poucos
//    atos relevantes do dia e saltam-nos pelo checksum. O --limit é o teto de
//    atos RELEVANTES (a política LF filtra o feed antes de descarregar qualquer
//    PDF); 20 só trava um dia anómalo.
//  - IMPIC: circulares e orientações são raras; semanal chega, e cada corrida
//    descarrega no máximo os 5 PDFs mais recentes das duas listagens.
// Cada documento pode levar até ~1 min (download + pdftotext + embeddings), por
// isso correm em segundo plano, como o whatsapp:retry-media: não atrasam os
// lembretes de minuto a minuto que partilham este schedule:run. O bloqueio de
// sobreposição expira ao fim de 60 min, não das 24 h por omissão.
// Em segundo plano a saída iria para /dev/null e as falhas (feed em baixo,
// embeddings sem chave, PDF sem texto) ficariam invisíveis: a saída fica em
// storage/logs/mida-sync.log e uma saída ≠ 0 deixa um Log::error (o nível
// que o LOG_STACK reencaminha para o GlitchTip; um warning ninguém lê).
// ASF e Banco de Portugal ficam de fora: estão bloqueados por proteções
// anti-automação (ver config/services.php) e falhariam todos os dias.
Schedule::command('mida:sync-dre --limit=20')
    ->cron('30 5,13,21 * * *')
    ->timezone('Europe/Lisbon')
    ->when(fn () => (bool) config('services.mida.enabled') && MidaDataSource::isEnabled('dre'))
    ->onOneServer()
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/mida-sync.log'))
    ->onFailure(fn () => Log::error('Mida: mida:sync-dre terminou com falhas — ver storage/logs/mida-sync.log.'));

Schedule::command('mida:sync-impic --limit=5')
    ->weeklyOn(1, '05:45')
    ->timezone('Europe/Lisbon')
    ->when(fn () => (bool) config('services.mida.enabled') && MidaDataSource::isEnabled('impic'))
    ->onOneServer()
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/mida-sync.log'))
    ->onFailure(fn () => Log::error('Mida: mida:sync-impic terminou com falhas — ver storage/logs/mida-sync.log.'));

// Análises de FINE abandonadas (LF-100130). O PDF é gravado antes da
// confirmação; «Cancelar» apaga-o, mas um separador fechado nunca o envia. Esta
// passagem diária apaga os que têm mais de 24 h e nenhuma FINE submetida usa.
Schedule::command('fines:purge-abandoned')
    ->dailyAt('06:50')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// Ficheiros temporários dos assistentes de criação (LF-100376): o CC dos
// titulares e o «Documento Importante» ficam em temp/ com o caminho só na
// sessão; um assistente abandonado deixava-os no disco para sempre. Esta
// passagem diária apaga os que têm mais de 24 h (ou mais do que a sessão).
Schedule::command('proposals:purge-abandoned-uploads')
    ->dailyAt('06:55')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// LF-100054 — lead ads da Meta: lê na Graph API as leads que o webhook registou
// e põe-nas no Centro de Leads; apaga as linhas (só ids) tratadas há mais de
// 90 dias. Com META_LEADS_ENABLED desligado nem chega a correr.
Schedule::command('meta-leads:process --limit=25')
    ->everyMinute()
    ->when(fn () => (bool) config('services.meta_leads.enabled'))
    ->onOneServer()
    ->withoutOverlapping(10);

// LF-324 — rascunhos da emissão guardados na conta (proposal_drafts): 30 dias
// desde a última gravação, depois apagados (decisão do André, 26/10).
Schedule::command('proposals:purge-expired-drafts')
    ->dailyAt('06:50')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// LF-1404 — retenção do histórico do simulador de crédito interno
// (internal_credit_simulations). Desligado enquanto
// CREDIT_SIM_INTERNAL_RETENTION_MONTHS não tiver prazo (LF-100135): corre e não
// apaga nada. Ver PurgeInternalCreditSimulations e RgpdRetentionInventoryTest.
Schedule::command('credit-simulator:purge-internal-history')
    ->dailyAt('06:30')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// Reuniões da Mida (LF-100512): retenção do inventário RGPD — gravação 30 dias,
// transcrição, eventos, participantes e link 90 dias; a ata não tem prazo (fica
// enquanto a reunião existir, apagada só à mão). Corre sempre, com ou sem worker configurado: o que já está no disco tem de
// sair na data. Ver PurgeMidaMeetings e RgpdRetentionInventoryTest.
Schedule::command('mida-meetings:purge')
    ->dailyAt('06:40')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// Estúdio de Marketing (LF-1558): retenção do inventário RGPD — os pedidos e as
// imagens saem ao fim de MARKETING_STUDIO_RETENTION_DAYS (365). Corre sempre,
// com o Estúdio ligado ou não. Ver PurgeMarketingStudio e RgpdRetentionInventoryTest.
Schedule::command('marketing-studio:purge')
    ->dailyAt('06:50')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// LF-100445 — vídeos de formação gerados pela Mida: volta a entregar ao worker
// os pedidos em espera e fecha os perdidos. Sem worker configurado só fecha.
// NOTE (prod): como o academy:auto-send-tests, onde o schedule:run não dispara
// esta entrada tem de ser espelhada num cron direto do artisan.
Schedule::command('academy:video-generations-sync')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(10)
    ->runInBackground()
    // LF-100597 — atrás de ACADEMY_VIDEO_GENERATION_ENABLED (desligado por omissão).
    ->when(fn () => \App\Support\Features::academyVideoGeneration());

// Reuniões da Mida (LF-100512): o worker responde 202 enquanto a Recall cria o
// bot (até ~5 min) — a plataforma volta a pedir com o mesmo uuid a cada minuto;
// e, terminadas, copia gravação/transcrição e liberta o worker (a cada 15 min,
// enquanto faltar). Sem worker configurado o comando não faz nada.
Schedule::command('mida-meetings:sync --creates')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(10)
    ->runInBackground();
Schedule::command('mida-meetings:sync --copies')
    ->everyFifteenMinutes()
    ->onOneServer()
    ->withoutOverlapping(60)
    ->runInBackground();
// Reconciliação: reuniões em joining/live sem callback há 30 min → a plataforma
// pergunta ao worker o estado (404 ou 24 h sem resposta → falhada).
Schedule::command('mida-meetings:sync --reconcile')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping(30)
    ->runInBackground();

// Finish existing authorised erasure plans even when Mida/email AI is disabled.
// A crashed worker's lease is released by MySQL; active peers keep their lease.
Schedule::command('mida:reconcile-erasures --limit=100')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping(10);

// LF-100457 — automatic answers to «Dúvida» tickets run on the `mida_tickets`
// database queue (AnalyzeSupportTicket), which had no worker: with the flag on,
// every ticket stayed «A MIDA está a analisar o pedido…» with no answer and no
// escalation. Each minute this drains the queue and exits (--stop-when-empty;
// --max-time stops picking new jobs after 50 s). A job may run up to 240 s (its
// own $timeout), hence the background run and the 10-min overlap lock. Off with
// MIDA_TICKET_SCHEDULED_WORKER=false when a dedicated worker runs instead.
Schedule::command('queue:work mida_tickets --queue=mida-tickets --stop-when-empty --max-time=50 --sleep=1 --tries=3')
    ->everyMinute()
    ->when(fn () => (bool) config('mida_ticket_support.enabled') && (bool) config('mida_ticket_support.scheduled_worker'))
    ->onOneServer()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->onFailure(fn () => Log::error('MIDA ticket queue worker failed; queued tickets wait for the next run.'));

// LF-1656 — a leitura por IA dos documentos da «Contabilidade» corre na fila
// `accounting` (ReadAccountingDocument). O dispatch-reads põe-nos na fila com
// ritmo (quota do Azure partilhada) e arruma os parados; o worker, como o dos
// tickets, drena a cada minuto e sai — um documento pode levar até 280 s (OCR
// + modelo), daí o background e o bloqueio de 10 min. Só com ACCOUNTING_PACK_ENABLED.
// LF-1657: o dispatch-reads corre sempre — com a flag desligada só descarta os
// anexos do email ainda escondidos (bytes que nenhuma leitura vai classificar).
Schedule::command('accounting:dispatch-reads')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(5);
Schedule::command('queue:work accounting --queue=accounting --stop-when-empty --max-time=50 --sleep=1 --tries=1 --timeout=290')
    ->everyMinute()
    ->when(fn () => \App\Support\Features::accounting())
    ->onOneServer()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->onFailure(fn () => Log::error('Accounting queue worker failed; documents stay «por ler» until the next run.'));
