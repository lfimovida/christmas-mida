#!/usr/bin/env node
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { qualify } from '../lib/qualification.js';

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, '..', '..', '..');
const read = (name) => fs.readFileSync(path.join(root, name), 'utf8');
const result = qualify({
    laravelServices: read('config/services.php'),
    laravelRoutes: read('routes/mida_meet_callbacks.php'),
    laravelSchedule: read('routes/console.php'),
    laravelWorkerClient: read('app/Services/MidaMeet/WorkerClient.php'),
    laravelJobs: read('app/Jobs/CreateMidaMeetingBot.php') + read('app/Jobs/CopyMidaMeetingArtifacts.php'),
    laravelUsage: read('app/Services/MidaMeet/MeetingState.php'),
    workerConfig: read('tools/mida-meet/lib/config.js'),
    workerApp: read('tools/mida-meet/lib/app.js'),
    workerUsage: read('tools/mida-meet/lib/meeting.js'),
    workerAuthorization: read('tools/mida-meet/lib/authorization.js'),
    workerRecall: read('tools/mida-meet/lib/recall.js'),
    workerReadme: read('tools/mida-meet/README.md'),
    dockerfile: read('tools/mida-meet/Dockerfile'),
    dockerignore: read('tools/mida-meet/.dockerignore'),
    deployment: read('tools/mida-meet/deploy.sh'),
    compose: fs.existsSync(path.join(root, 'docker-compose.yml')) ? read('docker-compose.yml') : '',
});
for (const c of result.checks) console.log(`${c.ok ? 'PASS' : 'FAIL'} ${c.id}: ${c.detail}`);
console.log(`Operational GO: ${result.operationalReady ? 'YES' : 'NO'}`);
for (const blocker of result.blockers) console.log(`BLOCKED: ${blocker}`);
process.exitCode = result.ok ? 0 : 1;
