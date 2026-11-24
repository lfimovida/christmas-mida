<?php
/**
 * LF-100907 — seed idempotente do processo de imobiliário por trás da spec
 * e2e/regression/write/escritorio/team-communications.spec.ts (LF-1772,
 * «Comunicações»: linha do tempo, filtros, janela de 24 h).
 *
 * Repõe UM processo sintético (marcador: owner_email
 * e2e+wa-comunicacoes@invalid.example), dono = a conta indicada:
 *   - SEM mensagens de WhatsApp das equipas (apaga as do próprio processo, de
 *     corridas anteriores): a janela de 24 h começa FECHADA a cada corrida;
 *   - com UM lembrete por email registado (manual, há 2 dias), que a linha do
 *     tempo mostra no filtro «Email»;
 *   - lembretes automáticos desligados (nada é enviado ao proprietário).
 *
 * Só stagings (lf-staging-*.outsmartis.dev) com a flag WHATSAPP_TEAMS_ENABLED
 * ligada, ou um servidor LOCAL de teste. Nenhum email sai (MAIL=array no
 * processo; @invalid.example). Só apaga mensagens do processo marcado.
 *
 * Corre dentro do contentor da app, lido do stdin:
 *   docker exec -i -e E2E_WA_COMMS_OWNER_EMAIL=<E2E_WRITE_CEO_EMAIL> -w /var/www/html <app> php < e2e/seed/seed-staging-wa-comms.php
 * A última linha do stdout é `E2E_WRITE_WA_COMMS_PROCESS_ID=<id>`: é o valor
 * que a spec lê do ambiente (sem ele, a spec é SALTADA, como a do #1025).
 *   E2E_SEED_DRY_RUN=1  (opcional) só mostra o que faria
 */

$base = getcwd();
require $base . '/vendor/autoload.php';
$app = require $base . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\RealEstateProcess;
use App\Models\RealEstateReminderLog;
use App\Models\WhatsAppMessage;
use App\Models\User;
use App\Services\TeamWhatsApp\TeamWhatsApp;
use App\Support\Features;
use Illuminate\Support\Facades\DB;

const OWNER_EMAIL_MARKER = 'e2e+wa-comunicacoes@invalid.example';
const OWNER_NAME = 'Proprietária Comunicações E2E';
const OWNER_PHONE = '+351900000009';
const REMINDER_DEDUPE = 'e2e-wa-comunicacoes';
const REMINDER_SUBJECT = 'E2E Comunicações — lembrete de teste';

function refuse(string $why): never
{
    file_put_contents('php://stderr', "[seed-e2e-wa-comms] RECUSADO: {$why}\n");
    exit(2);
}

function say(string $msg): void
{
    echo "[seed-e2e-wa-comms] {$msg}\n";
}

// ---- Guardas: as do seed-staging-detail-pages.php (nunca DEV nem produção). ----
$envUrl = trim((string) getenv('APP_URL'));
$appUrl = (string) config('app.url');
if ($envUrl === '' && $appUrl === '') {
    refuse('APP_URL ilegível (falha fechada)');
}
foreach ([$envUrl, $appUrl] as $u) {
    if ($u !== '' && preg_match('~//(lf\.outsmartis\.dev|([a-z0-9-]+\.)?lfimovida\.pt)(?=[:/?#]|$)~i', $u)) {
        refuse("APP_URL {$u} é DEV ou produção");
    }
}
if ((string) config('app.env') === 'production') {
    refuse('APP_ENV=production');
}
if (in_array((string) getenv('COOLIFY_RESOURCE_UUID'), ['bbo06wn4h3qix4r3qj5crp20', 'r9n59otj4oqyb8zhosmunqpb'], true)) {
    refuse('este contentor é o DEV');
}
$host = strtolower((string) parse_url($appUrl, PHP_URL_HOST));
$isStaging = (bool) preg_match('~^lf-staging-[a-z0-9-]+\.outsmartis\.dev$~', $host);
$isLocal = in_array($host, ['127.0.0.1', 'localhost'], true)
    && in_array((string) config('app.env'), ['local', 'testing'], true)
    && in_array(strtolower((string) config('database.connections.' . config('database.default') . '.host')), ['127.0.0.1', 'localhost'], true);
if (! $isStaging && ! $isLocal) {
    refuse("APP_URL {$appUrl} não é uma staging (lf-staging-*.outsmartis.dev) nem um servidor local de teste");
}
if (! Features::whatsappTeams()) {
    refuse('WHATSAPP_TEAMS_ENABLED desligada nesta app: a spec das Comunicações precisa dela');
}

config(['mail.default' => 'array']);
$dry = getenv('E2E_SEED_DRY_RUN') === '1';

$ownerEmail = strtolower(trim((string) getenv('E2E_WA_COMMS_OWNER_EMAIL')));
if ($ownerEmail === '') {
    refuse('defina E2E_WA_COMMS_OWNER_EMAIL (a conta CEO de escrita, E2E_WRITE_CEO_EMAIL)');
}
$owner = User::where('email', $ownerEmail)->first();
if (! $owner || ! $owner->hasAnyRole(RealEstateProcess::CLOSE_ROLES)) {
    refuse("a conta {$ownerEmail} não existe ou não tem um papel que escreva em qualquer processo (" . implode('/', RealEstateProcess::CLOSE_ROLES) . ')');
}

$rows = RealEstateProcess::where('owner_email', OWNER_EMAIL_MARKER)->get();
if ($rows->count() > 1) {
    refuse("{$rows->count()} processos com o marcador " . OWNER_EMAIL_MARKER . ' — limpa à mão antes de repetir');
}
$process = $rows->first();

if ($dry) {
    // LF-100389 phase 2: the panel lives in whatsapp_messages, by sector + subject.
    $n = $process ? WhatsAppMessage::where('sector', WhatsAppMessage::SECTOR_REAL_ESTATE)->where('subject_type', TeamWhatsApp::SUBJECT_REAL_ESTATE)->where('subject_id', $process->id)->count() : 0;
    say('dry-run: processo ' . ($process ? "#{$process->id} existe (seria reposto; {$n} mensagens WhatsApp a apagar)" : 'seria criado'));
    exit(0);
}

$id = DB::transaction(function () use ($process, $owner) {
    if (! $process) {
        $process = RealEstateProcess::create([
            'owner_name' => OWNER_NAME, 'owner_email' => OWNER_EMAIL_MARKER, 'owner_phone' => OWNER_PHONE,
            'stage' => 'Novo', 'priority' => 'media',
            'creator_id' => $owner->id, 'assigned_user_id' => $owner->id,
        ])->fresh();
        say("processo #{$process->id} ({$process->number}) criado");
    } else {
        say("processo #{$process->id} ({$process->number}) reposto");
    }
    $process->forceFill([
        'owner_name' => OWNER_NAME, 'owner_phone' => OWNER_PHONE,
        'creator_id' => $owner->id, 'assigned_user_id' => $owner->id,
        'reminders_enabled' => false,
    ])->save();

    // A janela começa fechada: nenhuma mensagem (recebida ou não) deste processo.
    $deleted = WhatsAppMessage::where('sector', WhatsAppMessage::SECTOR_REAL_ESTATE)->where('subject_type', TeamWhatsApp::SUBJECT_REAL_ESTATE)
        ->where('subject_id', $process->id)->delete();
    say("mensagens WhatsApp do processo apagadas: {$deleted}");

    // Um lembrete por email, para o filtro «Email».
    $logs = RealEstateReminderLog::where('real_estate_process_id', $process->id)->get();
    $log = $logs->firstWhere('dedupe_key', REMINDER_DEDUPE) ?? new RealEstateReminderLog();
    $log->forceFill([
        'real_estate_process_id' => $process->id, 'kind' => RealEstateReminderLog::KIND_MANUAL,
        'sent_by' => $owner->id, 'email_type_key' => 'real_estate_owner_reminder',
        'recipient_email' => OWNER_EMAIL_MARKER, 'subject' => REMINDER_SUBJECT,
        'dedupe_key' => REMINDER_DEDUPE, 'sent_at' => now()->subDays(2),
    ])->save();
    // Só o lembrete do seed: outros (de corridas manuais) baralhavam o filtro.
    RealEstateReminderLog::where('real_estate_process_id', $process->id)->where('id', '!=', $log->id)->delete();

    return $process->id;
});

say('feito.');
echo "E2E_WRITE_WA_COMMS_PROCESS_ID={$id}\n";
