<?php
/**
 * LF-100370 — seed idempotente de utilizadores de teste E2E numa STAGING.
 *
 * Garante um utilizador `e2e+<papel>@invalid.example` por papel pedido, com o
 * papel atribuído e a password dada. Nunca altera nem reutiliza outros
 * utilizadores. A password é gravada por SQL directo (bcrypt): o modelo User
 * recusa escritas de password fora das rotas de reset/update
 * (ver memória lf-password-change-guard).
 *
 * Corre DENTRO do contentor da app da staging, lido do stdin — ver
 * e2e/seed/seed-staging.sh, que é quem o chama. Variáveis:
 *   E2E_SEED_PASSWORD  (obrigatória) password das contas criadas
 *   E2E_SEED_ROLES     (opcional) papéis separados por vírgulas, ou `all`
 *                      (os 21). Por omissão os que não têm conta dev+ na
 *                      staging sanitizada: CEO, NorthCoordinator,
 *                      SouthCoordinator, RealEstateManager, e um 2.º
 *                      RealEstateAgent (sob o Gestor Imobiliário).
 *   E2E_SEED_DRY_RUN=1 (opcional) só mostra o que faria
 */

$base = getcwd();
require $base . '/vendor/autoload.php';
$app = require $base . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

function e2eEmail(string $roleName): string
{
    return 'e2e+' . strtolower(preg_replace('/[^A-Za-z]/', '', $roleName)) . '@invalid.example';
}

function refuse(string $why): never
{
    // STDERR não existe quando o script chega pelo stdin.
    file_put_contents('php://stderr', "[seed-e2e] RECUSADO: {$why}\n");
    exit(2);
}

// ---- Guardas: só stagings. -------------------------------------------------
// APP_URL tal como o contentor o tem (config pode vir em cache); sem ele, recusa.
$envUrl = trim((string) getenv('APP_URL'));
$appUrl = (string) config('app.url');
if ($envUrl === '' && $appUrl === '') {
    refuse('APP_URL ilegível (falha fechada)');
}
$appEnv = (string) config('app.env');
$resource = (string) getenv('COOLIFY_RESOURCE_UUID');
$dbName = (string) config('database.connections.' . config('database.default') . '.database');

foreach ([$envUrl, $appUrl] as $u) {
    if ($u !== '' && stripos($u, 'lf.outsmartis.dev') !== false) {
        refuse("APP_URL {$u} é o DEV (lf.outsmartis.dev)");
    }
}
if (preg_match('~//(lf\.outsmartis\.dev|([a-z0-9-]+\.)?lfimovida\.pt)\b~i', $appUrl)) {
    refuse("APP_URL {$appUrl} é DEV ou produção");
}
if (! preg_match('~//lf-staging-[a-z0-9-]+\.outsmartis\.dev\b~i', $appUrl)) {
    refuse("APP_URL {$appUrl} não é uma staging (lf-staging-*.outsmartis.dev)");
}
if ($appEnv === 'production') {
    refuse('APP_ENV=production');
}
// O DEV mudou de Coolify a 26/10 (uuid novo): a lista tem os dois; o domínio acima é a guarda real.
if (in_array($resource, ['bbo06wn4h3qix4r3qj5crp20', 'r9n59otj4oqyb8zhosmunqpb'], true)) {
    refuse("este contentor é o DEV ({$resource})");
}

$password = (string) getenv('E2E_SEED_PASSWORD');
if (strlen($password) < 8) {
    refuse('E2E_SEED_PASSWORD em falta ou curta');
}

// Ordem = ordem de criação: cada supervisor antes de quem está por baixo.
const ALL_ROLES = [
    'CEO', 'SuperAdmin', 'OperationsDirector', 'NationalCoordinator', 'Coordinator', 'NorthCoordinator',
    'SouthCoordinator', 'MarketingDirector', 'FinancialDirector', 'AdministrativeCoordinator', 'CreditManager',
    'CreditTeamManager', 'TeamDirector', 'JuniorDistrictDirector', 'Consultant', 'Trainee', 'AcademyDirector',
    'Trainer', 'RealEstateManager', 'RealEstateAgent', 'Inactive',
];

// Estrutura mínima: o supervisor de uma conta e2e+ é SEMPRE outra conta
// e2e+. O Consultor fica sob o DDJ, o Formando sob o DE, o Agente sob o
// Gestor Imobiliário (na staging é um 2.º agente, para o teste «a casa de
// outro agente não aparece»).
const SUPERVISOR_OF = [
    'Consultant' => 'JuniorDistrictDirector',
    'Trainee' => 'TeamDirector',
    'RealEstateAgent' => 'RealEstateManager',
];

// Contas extra, com papel e email próprios (não um por papel):
//   DeactivationTarget — Consultor que o teste de arquivo a meio da sessão
//   (e2e/regression/write/auth/deactivation.spec.ts) arquiva e repõe. Correr
//   o seed também o repõe como Consultor, se um teste falhar a meio.
const EXTRA_ACCOUNTS = [
    'DeactivationTarget' => ['role' => 'Consultant', 'email' => 'e2e+desactivar@invalid.example'],
];

$rolesEnv = trim((string) getenv('E2E_SEED_ROLES'));
$wanted = $rolesEnv === 'all'
    ? ALL_ROLES
    : array_values(array_filter(array_map('trim', explode(',', $rolesEnv ?: 'CEO,NorthCoordinator,SouthCoordinator,RealEstateManager,RealEstateAgent'))));
// Supervisores primeiro, seja qual for a ordem pedida.
usort($wanted, fn ($a, $b) => (array_search($a, ALL_ROLES) === false ? 99 : array_search($a, ALL_ROLES))
    <=> (array_search($b, ALL_ROLES) === false ? 99 : array_search($b, ALL_ROLES)));
$dry = getenv('E2E_SEED_DRY_RUN') === '1';

echo "[seed-e2e] alvo: {$appUrl} (env={$appEnv}, db={$dbName}, recurso={$resource})" . ($dry ? ' [DRY RUN]' : '') . "\n";

$roles = DB::table('roles')->where('guard_name', 'web')->pluck('id', 'name');
$hash = Hash::make($password);

foreach ($wanted as $wantedName) {
    $extra = EXTRA_ACCOUNTS[$wantedName] ?? null;
    $roleName = $extra['role'] ?? $wantedName;
    if (! isset($roles[$roleName])) {
        refuse("papel desconhecido: {$roleName}");
    }
    $email = $extra['email'] ?? e2eEmail($roleName);
    $name = "E2E {$wantedName}";

    $user = DB::table('users')->where('email', $email)->first();

    if ($dry) {
        echo "[seed-e2e] {$wantedName}: " . ($user ? "existe (id {$user->id}) — actualizaria password e papel" : "criaria {$email}") . "\n";
        continue;
    }

    $supervisorId = null;
    if (! $extra && isset(SUPERVISOR_OF[$roleName])) {
        $supervisorId = DB::table('users')->where('email', e2eEmail(SUPERVISOR_OF[$roleName]))->value('id');
        if (! $supervisorId) {
            refuse("{$roleName} precisa de " . e2eEmail(SUPERVISOR_OF[$roleName]) . ' (inclui ' . SUPERVISOR_OF[$roleName] . ' em E2E_SEED_ROLES)');
        }
    }

    DB::transaction(function () use ($user, $email, $name, $hash, $roles, $roleName, $supervisorId, &$id) {
        if ($user) {
            // Só utilizadores e2e+ desta suite são tocados (o where acima é por email e2e+).
            DB::table('users')->where('id', $user->id)->update(['password' => $hash, 'supervisor_id' => $supervisorId, 'updated_at' => now()]);
            $id = $user->id;
        } else {
            $id = DB::table('users')->insertGetId([
                'name' => $name,
                'email' => $email,
                'password' => $hash,
                'email_verified_at' => now(),
                'supervisor_id' => $supervisorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        // Um só papel por utilizador (regra do produto, 24/09): substitui o dele.
        DB::table('model_has_roles')->where('model_type', 'App\\Models\\User')->where('model_id', $id)->delete();
        DB::table('model_has_roles')->insert([
            'role_id' => $roles[$roleName],
            'model_type' => 'App\\Models\\User',
            'model_id' => $id,
        ]);
    });

    echo "[seed-e2e] {$wantedName}: {$email} (id {$id}) " . ($user ? 'actualizado' : 'criado') . "\n";
}

// O spatie/permission guarda os papéis em cache.
try {
    app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
} catch (\Throwable $e) {
    // sem cache de permissões: nada a limpar
}
echo "[seed-e2e] feito.\n";
