/**
 * Offline qualification checks for the Laravel/worker deployment contract.
 * Inputs are text snapshots so this module never loads .env files or contacts a service.
 */
export function qualify({ laravelServices, laravelRoutes, laravelSchedule, laravelWorkerClient = '', laravelJobs = '', laravelUsage = '', workerConfig, workerApp = '', workerUsage = '', workerAuthorization = '', workerRecall = '', workerReadme, dockerfile, dockerignore = '', deployment = '', compose = '' }) {
    const checks = [];
    const check = (id, ok, detail) => checks.push({ id, ok: !!ok, detail });

    check('laravel-worker-url', /MIDA_MEET_WORKER_URL/.test(laravelServices), 'Laravel has a configurable worker URL');
    check('laravel-worker-token', /MIDA_MEET_WORKER_TOKEN/.test(laravelServices), 'Laravel has a worker token setting');
    check('worker-api-token', /workerToken/.test(workerConfig) && /MIDA_MEET_WORKER_TOKEN/.test(workerConfig), 'Worker config reads the platform bearer token');
    check('callback-routes', /events/.test(laravelRoutes) && /state/.test(laravelRoutes) && /minutes/.test(laravelRoutes), 'All three callback endpoints are present');
    check('callback-auth', /callback_token/.test(laravelRoutes) && /hash_equals|Hash::check|callbackToken/.test(laravelRoutes + laravelWorkerClient), 'Callback authentication is enforced by the platform');
    check('worker-api-contract', /generation/.test(laravelWorkerClient) && /generation/.test(workerApp) && /\/api\/meetings/.test(laravelWorkerClient), 'Laravel and worker exchange generation-aware meeting requests');
    check('generation-fences', [laravelWorkerClient + laravelJobs, workerApp].every((s) => /generation/.test(s)) && /generationGuard/.test(workerApp) && /generation mismatch/.test(workerApp), 'Generation fences protect requests and worker handlers');
    check('scheduler-purge', /mida-meetings:purge/.test(laravelSchedule) && /mida-meetings:sync --creates/.test(laravelSchedule) && /mida-meetings:sync --copies/.test(laravelSchedule) && /mida-meetings:sync --reconcile/.test(laravelSchedule), 'Laravel schedules purge, create recovery, copies and reconciliation');
    check('queued-jobs', /ShouldQueue|Queueable/.test(laravelJobs), 'Meeting jobs use the Laravel queue contract');
    check('retention-contract', /MIDA_MEET_RETENTION_DAYS/.test(workerConfig) && /recording_days/.test(laravelServices) && /transcript_days/.test(laravelServices), 'Worker and Laravel retain separate configured lifetimes');
    check('persistent-data-volume', /DATA_DIR/.test(workerConfig) && /-v .*data.*:\/data/i.test(deployment + compose) && /DATA_DIR=\/data/.test(dockerfile), 'Meeting state has a persistent data volume');
    check('persistent-assets-volume', /ASSETS_DIR/.test(workerConfig) && /-v .*assets.*:\/assets:ro\b/i.test(deployment + compose) && /ASSETS_DIR=\/assets/.test(dockerfile), 'Approved assets have a read-only mounted volume');
    const activeDeployment = (needle) => (deployment + '\n' + compose).split('\n').some((line) => !line.trim().startsWith('#') && new RegExp(`${needle}=(?:1|true)\\b`, 'i').test(line));
    check('imap-disabled', /invites\s*:\s*flag\(['"]MIDA_MEET_INVITES['"]\)/.test(workerConfig) && !activeDeployment('MIDA_MEET_INVITES'), 'IMAP remains disabled by default/deployment');
    check('unsafe-switches-disabled', /allowUnsignedRecall|MIDA_MEET_ALLOW_UNSIGNED_RECALL/.test(workerConfig) && !activeDeployment('MIDA_MEET_ALLOW_UNSIGNED_RECALL') && !activeDeployment('MIDA_MEET_LEGACY_ADMIN'), 'Unsigned Recall and legacy admin are not activated in deployment');
    check('usage-ledger', /usage/.test(laravelWorkerClient + laravelJobs + laravelUsage) && /usage/.test(workerApp + workerUsage) && /session/.test(workerUsage) && /estimated/.test(laravelUsage + workerUsage), 'Usage/session/estimated fields exist on both sides');

    const service = (name) => compose.split(new RegExp(`^  ${name}:\\s*$`, 'm'))[1]?.split(/^  \S/m)[0] || '';
    check('scheduler-worker-config', ['app', 'scheduler'].every((name) => ['MIDA_MEET_WORKER_URL:', 'MIDA_MEET_WORKER_TOKEN:'].every((key) => service(name).includes(key))), 'App and scheduler declare the same meeting worker URL/token names');
    check('docker-secret-exclusion', ['.env', '.env.*', 'data', '.local-validation'].every((pattern) => dockerignore.split(/\r?\n/).includes(pattern)), 'Worker build excludes env files and local meeting data');
    check('capture-hold', /provider_pre_capture_unverified/.test(workerAuthorization) && /syntheticOnly === true/.test(workerAuthorization) && /requireAuthorization\(\{\}\)/.test(workerRecall) && /requireAuthorization/.test(workerApp), 'Real capture remains held independently of payload/environment claims');

    return { ok: checks.every(({ ok }) => ok), checks, operationalReady: false,
        blockers: ['Approved authorization procedure and verified provider pre-capture mechanism missing', 'Target installation, secret store, volumes/restore and release pair not qualified', 'Real assets/knowledge, billing and controlled Zoom pilot pending approval'] };
}
