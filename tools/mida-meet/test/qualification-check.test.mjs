import test from 'node:test';
import assert from 'node:assert/strict';
import { qualify } from '../lib/qualification.js';

const fixture = (overrides = {}) => ({
    laravelServices: "'worker_url' => env('MIDA_MEET_WORKER_URL'), 'worker_token' => env('MIDA_MEET_WORKER_TOKEN'), 'recording_days' => 30, 'transcript_days' => 90",
    laravelRoutes: 'events state minutes callback_token',
    laravelSchedule: "Schedule::command('mida-meetings:purge')->daily() mida-meetings:sync --creates mida-meetings:sync --copies mida-meetings:sync --reconcile",
    laravelWorkerClient: '/api/meetings generation callbackToken hash_equals usage',
    laravelJobs: 'ShouldQueue Queueable generation usage',
    laravelUsage: 'usage session estimated',
    workerConfig: 'workerToken: env(\'MIDA_MEET_WORKER_TOKEN\'), invites: flag(\'MIDA_MEET_INVITES\'), allowUnsignedRecall: env(\'MIDA_MEET_ALLOW_UNSIGNED_RECALL\'), retentionDays: num(\'MIDA_MEET_RETENTION_DAYS\'), dataDir: env(\'DATA_DIR\'), assetsDir: env(\'ASSETS_DIR\')',
    workerApp: 'generation generationGuard generation mismatch usage session estimated /api/meetings requireAuthorization',
    workerUsage: 'usage session estimated',
    workerReadme: 'Authorization: Bearer token. MIDA_MEET_INVITES=0',
    workerAuthorization: 'provider_pre_capture_unverified; syntheticOnly === true',
    workerRecall: 'requireAuthorization({})',
    dockerignore: '.env\n.env.*\ndata\n.local-validation',
    dockerfile: 'ENV DATA_DIR=/data ASSETS_DIR=/assets',
    deployment: 'docker run -v /persist/data:/data -v /persist/assets:/assets:ro\n',
    compose: 'services:\n  app:\n    environment:\n      MIDA_MEET_WORKER_URL: unset\n      MIDA_MEET_WORKER_TOKEN: unset\n  scheduler:\n    environment:\n      MIDA_MEET_WORKER_URL: unset\n      MIDA_MEET_WORKER_TOKEN: unset\n',
    ...overrides,
});

test('synthetic Laravel/worker contract qualifies without network access', () => {
    const result = qualify(fixture());
    assert.equal(result.ok, true, JSON.stringify(result.checks.filter(check => !check.ok)));
    assert.ok(result.checks.every((check) => check.ok));
    assert.equal(result.operationalReady, false, 'static compatibility never means operational GO');
});

test('missing capture hold, scheduler contract or Docker env exclusions prevents qualification', () => {
    const result = qualify(fixture({ workerRecall: 'call provider directly', compose: '', dockerignore: 'node_modules' }));
    for (const id of ['capture-hold', 'scheduler-worker-config', 'docker-secret-exclusion']) assert.equal(result.checks.find(check => check.id === id).ok, false);
});

test('missing callback auth or persistent data fails closed', () => {
    const result = qualify(fixture({ laravelRoutes: 'events state minutes' , dockerfile: '', deployment: '' }));
    assert.equal(result.ok, false);
    assert.equal(result.checks.find((c) => c.id === 'callback-auth').ok, false);
    assert.equal(result.checks.find((c) => c.id === 'persistent-data-volume').ok, false);
});

test('IMAP activation is never accepted as qualification evidence', () => {
    const result = qualify(fixture({ workerReadme: 'MIDA_MEET_INVITES=1 Authorization: Bearer token', deployment: 'MIDA_MEET_INVITES=1' }));
    assert.equal(result.ok, false);
    assert.equal(result.checks.find((c) => c.id === 'imap-disabled').ok, false);
});

test('unsafe deployment switches and incomplete generation/queue contracts fail closed', () => {
    const result = qualify(fixture({
        deployment: 'MIDA_MEET_INVITES=true MIDA_MEET_LEGACY_ADMIN=1',
        workerApp: 'generation usage session estimated',
        laravelJobs: 'generation usage',
    }));
    assert.equal(result.checks.find((c) => c.id === 'imap-disabled').ok, false);
    assert.equal(result.checks.find((c) => c.id === 'generation-fences').ok, false);
    assert.equal(result.checks.find((c) => c.id === 'queued-jobs').ok, false);
});
