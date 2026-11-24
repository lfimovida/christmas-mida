<?php
/**
 * LF-100873 — seed idempotente dos processos sintéticos por trás das três
 * páginas públicas de links do cliente, para a spec
 * e2e/regression/write/publico/links-cliente.spec.ts.
 *
 * Cria (ou repõe no estado inicial) 4 processos de crédito e 1 de imobiliário,
 * todos sintéticos (@invalid.example, NIF/telefone de teste),
 * achados por um marcador estável (number E2E-LINKS-*, ou recipient_email), com
 * tokens NOVOS (aleatórios) a cada corrida — os da anterior deixam de abrir:
 *
 *   docsOpen        /publico/docs/{token}      «Documentos requisitados», RGPD assinado
 *   docsClosed      /publico/docs/{token}      «Escriturado» (link fechado)
 *   docsFlowA/B     /publico/docs/{token}      dois pedidos abertos para links-docs-fluxo.spec.ts
 *                   (LF-101053): a spec CARREGA ficheiros; cada corrida apaga-os
 *   choiceOpen      /publico/escolha/{token}   mapa de 2 bancos (CGD, BPI), FINE nos dois
 *   choiceClosed    /publico/escolha/{token}   «Cancelado» (link fechado)
 *   cpcvPending     /publico/cpcv-imobiliario/{token}  pedido aberto, sem ficheiro
 *   cpcvExpired     /publico/cpcv-imobiliario/{token}  pedido substituído (superseded)
 *
 * Repor, não só criar: a spec CONSOME dois destes (escolhe o banco; envia o
 * CPCV), por isso cada corrida do seed volta a pôr tudo como no início. Nunca
 * toca noutros processos.
 *
 * Nenhum email sai: o seed força MAIL_MAILER=array no próprio processo, e
 * todas as pessoas são @invalid.example.
 *
 * Os tokens vão para o JSON de E2E_LINKS_OUT (se definida) e, sempre, para a
 * última linha do stdout, `E2E_CLIENT_LINKS_JSON=<json>` — é o que o
 * seed-staging.sh (a correr fora do contentor) grava no ficheiro que a spec lê.
 *
 * Corre DENTRO do contentor da app (staging) ou da árvore local, lido do
 * stdin: ver e2e/seed/seed-staging.sh. Variáveis:
 *   E2E_LINKS_OUT      (opcional) onde escrever o JSON dos tokens
 *   E2E_SEED_DRY_RUN=1 (opcional) só mostra o que faria
 */

$base = getcwd();
require $base . '/vendor/autoload.php';
$app = require $base . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AccountHolder;
use App\Models\BankFine;
use App\Models\BusinessSector;
use Illuminate\Support\Facades\Artisan;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\FundingSimulationMap;
use App\Models\House;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\RealEstateCpcvSignatureRequest;
use App\Models\RealEstateProcess;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

const SEED_USER_EMAIL = 'e2e+links@invalid.example';

function refuse(string $why): never
{
    file_put_contents('php://stderr', "[seed-e2e-links] RECUSADO: {$why}\n");
    exit(2);
}

function say(string $msg): void
{
    echo "[seed-e2e-links] {$msg}\n";
}

// ---- Guardas: só stagings, ou um servidor LOCAL de teste. ------------------
// As de seed-staging-users.php (nunca o DEV, nunca produção) + o local.
$envUrl = trim((string) getenv('APP_URL'));
$appUrl = (string) config('app.url');
if ($envUrl === '' && $appUrl === '') {
    refuse('APP_URL ilegível (falha fechada)');
}
foreach ([$envUrl, $appUrl] as $u) {
    if ($u !== '' && stripos($u, 'lf.outsmartis.dev') !== false) {
        refuse("APP_URL {$u} é o DEV (lf.outsmartis.dev)");
    }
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
// Local: o host é exactamente 127.0.0.1/localhost (não «localhost.outro.dominio»),
// APP_ENV local/testing e a base de dados também local — um servidor local
// apontado a uma base remota não é «local».
$isLocal = in_array($host, ['127.0.0.1', 'localhost'], true)
    && in_array((string) config('app.env'), ['local', 'testing'], true)
    && in_array(strtolower((string) config('database.connections.' . config('database.default') . '.host')), ['127.0.0.1', 'localhost'], true);
if (! $isStaging && ! $isLocal) {
    refuse("APP_URL {$appUrl} não é uma staging (lf-staging-*.outsmartis.dev) nem um servidor local de teste");
}

// Nenhum email sai deste processo, aconteça o que acontecer nos observers.
config(['mail.default' => 'array']);

$dry = getenv('E2E_SEED_DRY_RUN') === '1';

// Tokens NOVOS (64 caracteres aleatórios, como os reais) a cada corrida: um
// token fixo era um URL público de envio de ficheiros permanente em cada
// staging semeada. As linhas acham-se por um marcador estável (`number` nos
// processos de crédito, `recipient_email` nos pedidos de CPCV), nunca pelo
// token, e cada reposição SOBRESCREVE o token — os da corrida anterior morrem.
$KEYS = ['docsOpen', 'docsClosed', 'docsFlowA', 'docsFlowB', 'choiceOpen', 'choiceClosed', 'cpcvPending', 'cpcvExpired'];
$T = [];
foreach ($KEYS as $k) {
    $T[$k] = bin2hex(random_bytes(32));
}
function creditNumber(string $key): string
{
    return 'E2E-LINKS-' . strtoupper($key);
}
function cpcvEmail(string $key): string
{
    return 'e2e+' . $key . '@invalid.example';
}

/** Uma só linha com o marcador, ou nenhuma; mais de uma é recusa (nunca duplicar nem adivinhar qual). */
function oneOrNone($query, string $what)
{
    $rows = $query->get();
    if ($rows->count() > 1) {
        refuse("{$what}: {$rows->count()} linhas com o mesmo marcador (esperava 0 ou 1) — limpa à mão antes de repetir");
    }

    return $rows->first();
}

if ($dry) {
    foreach (['docsOpen', 'docsClosed', 'docsFlowA', 'docsFlowB', 'choiceOpen', 'choiceClosed'] as $k) {
        $n = Proposal::where('number', creditNumber($k))->count();
        say("dry-run: {$k} " . ($n === 1 ? 'existe (seria reposto, token novo)' : ($n === 0 ? 'seria criado' : "RECUSARIA ({$n} linhas)")));
    }
    foreach (['cpcvPending', 'cpcvExpired'] as $k) {
        $n = RealEstateCpcvSignatureRequest::where('recipient_email', cpcvEmail($k))->count();
        say("dry-run: {$k} " . ($n === 1 ? 'existe (seria reposto, token novo)' : ($n === 0 ? 'seria criado' : "RECUSARIA ({$n} linhas)")));
    }
    exit(0);
}

// ---- Dados de referência: nas stagings já existem; num servidor local vazio, semeiam-se. ----
if (Role::count() === 0) {
    Artisan::call('db:seed', ['--class' => 'RolesSeeder', '--force' => true]);
}
if (FundingRequiredDocument::forType('Nova Aquisição')->count() === 0) {
    Artisan::call('db:seed', ['--class' => 'FundingRequiredDocumentsSeeder', '--force' => true]);
}
if (BusinessSector::count() === 0) {
    Artisan::call('db:seed', ['--class' => 'BusinessSectorSeeder', '--force' => true]);
}
BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
$status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
if (! $status) {
    $status = new ProposalStatus();
    $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2])->save();
}

$toDelete = [];
DB::transaction(function () use ($T, $status, &$toDelete) {
    // Quem «cria» os processos: uma conta sintética, sem password utilizável.
    $creator = User::where('email', SEED_USER_EMAIL)->first();
    if (! $creator) {
        $creator = new User();
        $creator->forceFill([
            'name' => 'E2E Links (sintético)', 'email' => SEED_USER_EMAIL,
            'email_verified_at' => now(), 'password' => Hash::make(bin2hex(random_bytes(24))),
        ])->save();
        say('conta sintética ' . SEED_USER_EMAIL . ' criada');
    }
    foreach (['CreditManager', 'RealEstateAgent'] as $r) {
        Role::findOrCreate($r, 'web');
    }
    if (! $creator->hasRole('CreditManager')) {
        $creator->assignRole('CreditManager');
    }
    if (! $creator->hasRole('RealEstateAgent')) {
        $creator->assignRole('RealEstateAgent');
    }

    /** Um processo de crédito com um titular e o RGPD assinado, no estado inicial. */
    $credit = function (string $key, string $tokenColumn, string $stage, string $holderName) use ($T, $status, $creator): Proposal {
        $proposal = oneOrNone(Proposal::where('number', creditNumber($key)), "processo {$key}");
        if ($proposal) {
            // Repor: etapa e escolha como no início.
            $proposal->forceFill([
                $tokenColumn => $T[$key],
                'stage' => $stage, 'selected_bank_name' => null, 'bank_selected_at' => null,
                'docs_submitted_at' => null, 'docs_approved_at' => null,
            ])->save();
            say("{$key}: reposto (#{$proposal->id})");
        } else {
            $proposal = Proposal::create([
                'business_sector_id' => 2, 'proposal_status_id' => $status->id,
                'creator_id' => $creator->id, 'credit_manager_id' => $creator->id,
                'stage' => $stage, 'priority' => 'media',
                'number' => creditNumber($key),
                $tokenColumn => $T[$key],
            ]);
            $details = FundingProposal::create([
                'proposal_id' => $proposal->id, 'financing_type' => 'Nova Aquisição', 'requested_capital' => 150000,
            ]);
            $holder = new AccountHolder();
            $holder->forceFill([
                'funding_proposal_id' => $details->id, 'name' => $holderName,
                'email' => cpcvEmail($key), 'phone_number' => '910000000', 'first_holder' => true,
            ])->save();
            (new ProposalRgpdConsent())->forceFill([
                'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
                'client_email' => $holder->email, 'client_name' => $holder->name, 'client_nif' => '999999990',
                'token' => 'e2e-rgpd-' . $key . '-' . bin2hex(random_bytes(8)),
                'sent_at' => now()->subDays(3), 'signed_at' => now()->subDays(2),
            ])->save();
            say("{$key}: criado (#{$proposal->id})");
        }
        // O stage é «sempre» o pedido, mas as datas dependem do que a página lê.
        $proposal->forceFill($tokenColumn === 'docs_request_token'
            ? ['docs_request_sent_at' => now()->subDay()]
            : ['bank_choice_sent_at' => now(), 'bank_choice_scenario_index' => 0])->save();

        return $proposal->fresh();
    };

    $credit('docsOpen', 'docs_request_token', 'Documentos requisitados', 'Docs Aberto E2E');
    $credit('docsClosed', 'docs_request_token', 'Escriturado', 'Docs Fechado E2E');

    // LF-101053 — os dois links que links-docs-fluxo.spec.ts usa para CARREGAR e
    // remover ficheiros. Repor = apagar os ficheiros da corrida anterior (só os
    // destes dois processos), depois do commit: o disco não faz rollback.
    foreach (['docsFlowA' => 'Docs Fluxo A E2E', 'docsFlowB' => 'Docs Fluxo B E2E'] as $key => $name) {
        $p = $credit($key, 'docs_request_token', 'Documentos requisitados', $name);
        foreach (\App\Models\Document::where('proposal_id', $p->id)->get() as $old) {
            $toDelete[] = [$key, $old];
        }
    }

    foreach (['choiceOpen' => ['Simulação de Bancos Enviada', 'Escolha Aberta E2E'], 'choiceClosed' => ['Cancelado', 'Escolha Fechada E2E']] as $key => [$stage, $name]) {
        $p = $credit($key, 'bank_choice_token', $stage, $name);
        // Mapa de 2 bancos, com FINE nos dois (um banco sem FINE não é selecionável).
        // Apaga-e-recria, como o autosave da gestora, para a corrida voltar ao início.
        FundingSimulationMap::where('proposal_id', $p->id)->delete();
        BankFine::where('proposal_id', $p->id)->delete();
        foreach (['CGD', 'BPI'] as $bank) {
            FundingSimulationMap::create([
                'proposal_id' => $p->id, 'scenario_index' => 0, 'scenario_name' => 'Cenário 1', 'bank_name' => $bank,
                'prestacao' => $bank === 'CGD' ? '650,00€' : '640,00€', 'duracao' => '35',
                'seguro_vida' => '40,00€', 'multirriscos' => '20,00€',
            ]);
            BankFine::create(['proposal_id' => $p->id, 'bank_name' => $bank, 'path' => 'e2e/fake-fine.pdf']);
        }
    }

    // ---- Imobiliário: um processo, dois pedidos de CPCV (um activo, um substituído). ----
    $house = House::where('location', 'Rua E2E Links 1, Vila Sintética')->first()
        ?? House::create([
            'listing_type' => 'buy', 'location' => 'Rua E2E Links 1, Vila Sintética', 'city' => 'Vila Real',
            'district' => 'Vila Real', 'property_type' => 'Moradia T3', 'price' => 240000, 'bedrooms' => 3,
            'bathrooms' => 2, 'area' => 108, 'status' => 'pending', 'is_active' => false,
        ]);
    $process = RealEstateProcess::where('owner_email', 'e2e+cpcv-dono@invalid.example')->first();
    if (! $process) {
        $process = RealEstateProcess::create([
            'owner_name' => 'Dono E2E', 'owner_email' => 'e2e+cpcv-dono@invalid.example', 'owner_phone' => '910000000',
            'stage' => 'Anúncio do Imóvel', 'priority' => 'media', 'house_id' => $house->id,
            'creator_id' => $creator->id, 'assigned_user_id' => $creator->id,
        ])->fresh();
        say("cpcv: processo #{$process->id} criado");
    } elseif ($process->stage !== 'Anúncio do Imóvel') {
        $process->forceFill(['stage' => 'Anúncio do Imóvel'])->save();
    }

    foreach (['cpcvPending' => null, 'cpcvExpired' => now()->subHour()] as $key => $supersededAt) {
        $req = oneOrNone(RealEstateCpcvSignatureRequest::where('recipient_email', cpcvEmail($key)), "pedido CPCV {$key}");
        $old = $req?->document;
        $fields = [
            'real_estate_process_id' => $process->id, 'consultant_id' => $creator->id,
            'recipient_name' => $key === 'cpcvPending' ? 'Comprador E2E' : 'Antigo Comprador E2E',
            'recipient_email' => cpcvEmail($key), 'sent_at' => now()->subDay(),
            // Sobrescreve o token: o da corrida anterior deixa de abrir.
            'token' => $T[$key],
            // Repor: sem ficheiro, sem validação.
            'document_id' => null, 'uploaded_at' => null, 'uploaded_ip' => null, 'uploaded_user_agent' => null,
            'validated_at' => null, 'validated_by' => null, 'superseded_at' => $supersededAt,
        ];
        if ($req) {
            $req->forceFill($fields)->save();
            say("{$key}: reposto");
        } else {
            $req = new RealEstateCpcvSignatureRequest();
            $req->forceFill($fields)->save();
            say("{$key}: criado");
        }
        // O ficheiro que a spec enviou na corrida anterior (só os desta fixture):
        // apaga-se DEPOIS do commit (o disco não faz rollback).
        if ($old && $old->document_type === 'cpcv_received' && (int) $old->real_estate_process_id === (int) $process->id) {
            $toDelete[] = [$key, $old];
        }
    }
});

foreach ($toDelete as [$key, $old]) {
    if (\App\Services\DocumentStorageService::deleteDocument($old) === false) {
        say("{$key}: AVISO — não consegui apagar o ficheiro do envio anterior (documento #{$old->id})");
    }
}

$json = json_encode($T, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
$out = trim((string) getenv('E2E_LINKS_OUT'));
if ($out !== '') {
    file_put_contents($out, $json . "\n");
    say("tokens em {$out}");
}
say('feito.');
echo 'E2E_CLIENT_LINKS_JSON=' . json_encode($T, JSON_UNESCAPED_SLASHES) . "\n";
