<?php
/**
 * EFEITO NA STAGING (adv-1 LOW-2): publica o mês de comissões do extrato sintético
 * (GeneralSetting::publishCommissionMonth), uma definição GLOBAL. Uma spec que conte
 * com esse mês por publicar tem de o saber.
 *
 * LF-100936 — seed idempotente dos registos sintéticos por trás da spec
 * e2e/regression/write/comissoes/commission-panel-links.spec.ts
 * (#1281 / LF-100932: o painel de comissões só liga os processos que o
 * coordenador abre):
 *
 *   - um «consultor» sintético (e2e+comissoes-extrato@) debaixo do Coordenador
 *     e2e+coordinator@, dono de UM extrato de comissões (mês publicado) com
 *     duas linhas de processo de crédito;
 *   - E2E-COMLINK-DENTRO: processo criado por esse consultor (na estrutura do
 *     Coordenador: abre-se);
 *   - E2E-COMLINK-FORA: processo criado por outro utilizador sintético
 *     (e2e+comissoes-fora@, sem estrutura; o Coordenador não o abre, 404),
 *     mas com a linha no MESMO extrato (o painel mostra-o);
 *   - a linha de cada um em `fundings` (número -> proposta), que é o que o
 *     painel lê para ligar.
 *
 * Valores sintéticos e marcados (números E2E-COMLINK-*), sem semântica real.
 * Tudo @invalid.example, achado por marcadores estáveis, idempotente: cada
 * corrida repõe criadores, linhas e o mês publicado (o mês é o anterior ao da
 * corrida; fica no JSON). Nenhum email sai: MAIL_MAILER=array no processo.
 * Os utilizadores sintéticos NÃO têm papéis nem password usável.
 *
 * Os ids saem na última linha do stdout, `E2E_COMMISSION_LINKS_JSON=<json>`
 * (o seed-staging.sh grava-a no ficheiro que a spec lê) e, se definida, em
 * E2E_COMMISSION_LINKS_OUT. Corre DENTRO do contentor da app (staging), lido
 * do stdin: ver e2e/seed/seed-staging.sh.
 *   E2E_SEED_DRY_RUN=1  (opcional) só mostra o que faria
 */

$base = getcwd();
require $base . '/vendor/autoload.php';
$app = require $base . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Commission;
use App\Models\CommissionFunding;
use App\Models\CommissionStatus;
use App\Models\Funding;
use App\Models\FundingProposal;
use App\Models\GeneralSetting;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

const COORDINATOR_EMAIL = 'e2e+coordinator@invalid.example';
const EXTRACT_USER_EMAIL = 'e2e+comissoes-extrato@invalid.example';
const OUTSIDER_EMAIL = 'e2e+comissoes-fora@invalid.example';
const IN_NUMBER = 'E2E-COMLINK-DENTRO';
const OUT_NUMBER = 'E2E-COMLINK-FORA';

function refuse(string $why): never
{
    file_put_contents('php://stderr', "[seed-e2e-commission-links] RECUSADO: {$why}\n");
    exit(2);
}

function say(string $msg): void
{
    echo "[seed-e2e-commission-links] {$msg}\n";
}

// ---- Guardas: só stagings (lf-staging-*.outsmartis.dev), nunca o DEV nem a produção. ----
$envUrl = trim((string) getenv('APP_URL'));
$appUrl = (string) config('app.url');
if ($envUrl === '' && $appUrl === '') {
    refuse('APP_URL ilegível (falha fechada)');
}
foreach ([$envUrl, $appUrl] as $u) {
    if ($u !== '' && stripos($u, 'lf.outsmartis.dev') !== false) {
        refuse("APP_URL {$u} é o DEV (lf.outsmartis.dev)");
    }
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
if (! preg_match('~^lf-staging-[a-z0-9-]+\.outsmartis\.dev$~', $host)) {
    refuse("APP_URL {$appUrl} não é uma staging (lf-staging-*.outsmartis.dev)");
}

// Nenhum email sai deste processo, aconteça o que acontecer nos observers.
config(['mail.default' => 'array']);

$dry = getenv('E2E_SEED_DRY_RUN') === '1';

/** Uma só linha com o marcador, ou nenhuma; mais de uma é recusa. */
function oneOrNone($query, string $what)
{
    $rows = $query->get();
    if ($rows->count() > 1) {
        refuse("{$what}: {$rows->count()} linhas com o mesmo marcador (esperava 0 ou 1) — limpa à mão antes de repetir");
    }

    return $rows->first();
}

// A conta e2e+ do Coordenador tem de existir com o papel certo: o seed nunca a cria.
$coordinator = User::where('email', COORDINATOR_EMAIL)->first();
if (! $coordinator || ! $coordinator->hasRole('Coordinator')) {
    refuse(COORDINATOR_EMAIL . ' não existe ou não tem o papel Coordinator (corre antes o seed de utilizadores)');
}

$period = now()->startOfMonth()->subMonth();
$year = (int) $period->format('Y');
$month = (int) $period->format('n');

if ($dry) {
    foreach ([EXTRACT_USER_EMAIL, OUTSIDER_EMAIL] as $e) {
        say('dry-run: ' . $e . ' ' . (User::where('email', $e)->exists() ? 'existe' : 'seria criado'));
    }
    foreach ([IN_NUMBER, OUT_NUMBER] as $n) {
        say("dry-run: processo {$n} " . (Proposal::where('number', $n)->count() === 1 ? 'existe (seria reposto)' : 'seria criado'));
    }
    say('dry-run: mês publicado ' . sprintf('%04d-%02d', $year, $month));
    exit(0);
}

// Dados de referência: nas stagings sintéticas podem faltar.
$funStatus = ProposalStatus::where('slug', 'funding-pending-validation')->first();
if (! $funStatus) {
    $funStatus = new ProposalStatus();
    $funStatus->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2])->save();
}
$statusId = static function (string $slug, string $name): int {
    $s = CommissionStatus::where('slug', $slug)->first();
    if (! $s) {
        $s = new CommissionStatus();
        $s->forceFill(['slug' => $slug, 'name' => $name])->save();
    }

    return $s->id;
};
$pendingId = $statusId('pending-receipt', 'Pendente de Recibo');
$statusId('paid', 'Pago');

$OUT = [];

DB::transaction(function () use (&$OUT, $coordinator, $funStatus, $pendingId, $year, $month) {
    $syntheticUser = static function (string $email, string $name, ?int $supervisorId): User {
        $u = User::where('email', $email)->first() ?? new User();
        $u->forceFill(['name' => $name, 'email' => $email, 'email_verified_at' => now(), 'supervisor_id' => $supervisorId]);
        if (! $u->exists) {
            $u->forceFill(['password' => Hash::make(bin2hex(random_bytes(24)))]);
            say("conta sintética {$email} criada");
        }
        $u->save();

        return $u;
    };
    $extractUser = $syntheticUser(EXTRACT_USER_EMAIL, 'E2E Comissões Extrato (sintético)', $coordinator->id);
    $outsider = $syntheticUser(OUTSIDER_EMAIL, 'E2E Comissões Fora (sintético)', null);

    $proposalFor = static function (string $number, User $creator) use ($funStatus, $year, $month): Proposal {
        $p = oneOrNone(Proposal::where('number', $number), "processo {$number}");
        if (! $p) {
            $p = new Proposal();
            $p->forceFill([
                'business_sector_id' => 2, 'proposal_status_id' => $funStatus->id, 'creator_id' => $creator->id, 'number' => $number,
            ])->save();
            FundingProposal::create(['proposal_id' => $p->id, 'financing_type' => 'Nova Aquisição', 'requested_capital' => 150000]);
            say("processo {$number}: #{$p->id} criado");
        } else {
            $p->forceFill(['creator_id' => $creator->id, 'assigned_id' => null])->save();
            say("processo {$number}: #{$p->id} reposto");
        }
        // O painel liga pelo número em `fundings`.
        $f = oneOrNone(Funding::where('number', $number), "fundings {$number}") ?? new Funding();
        $f->forceFill([
            'number' => $number, 'deed_date' => sprintf('%04d-%02d-10', $year, $month), 'deed_amount' => 150000, 'proposal_id' => $p->id,
        ])->save();

        return $p;
    };
    $inside = $proposalFor(IN_NUMBER, $extractUser);
    $outside = $proposalFor(OUT_NUMBER, $outsider);

    // Um extrato (mês anterior, por pagar) do consultor sintético, com as duas linhas.
    $statement = oneOrNone(Commission::where('user_id', $extractUser->id)->where('year', $year)->where('month', $month), 'extrato');
    $statement ??= new Commission();
    $statement->forceFill([
        'user_id' => $extractUser->id, 'year' => $year, 'month' => $month, 'commission_status_id' => $pendingId,
        'total_api' => 0, 'gross_commission' => 3, 'retention_fund' => 0, 'net_amount' => 3,
    ])->save();
    foreach ([IN_NUMBER => 1, OUT_NUMBER => 2] as $number => $amount) {
        $line = oneOrNone(CommissionFunding::where('commission_id', $statement->id)->where('number', $number), "linha {$number}") ?? new CommissionFunding();
        $line->forceFill([
            'commission_id' => $statement->id, 'type' => 'P', 'number' => $number,
            'deed_date' => sprintf('%04d-%02d-10', $year, $month), 'deed_amount' => 150000,
            'commission_rate' => 0.01, 'commission' => $amount, 'user_id' => $extractUser->id,
        ])->save();
    }
    GeneralSetting::publishCommissionMonth($year, $month);

    $OUT = [
        'period' => sprintf('%04d-%02d', $year, $month),
        'coordinatorId' => $coordinator->id, 'extractUserId' => $extractUser->id, 'outsiderId' => $outsider->id,
        'statementId' => $statement->id,
        'inside' => ['number' => IN_NUMBER, 'proposalId' => $inside->id],
        'outside' => ['number' => OUT_NUMBER, 'proposalId' => $outside->id],
    ];
});

$json = json_encode($OUT, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$out = trim((string) getenv('E2E_COMMISSION_LINKS_OUT'));
if ($out !== '') {
    file_put_contents($out, $json . "\n");
    say("ids em {$out}");
}
say('feito.');
echo 'E2E_COMMISSION_LINKS_JSON=' . $json . "\n";
