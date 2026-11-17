// Default: local configuration only. --verify-read performs exactly one documented GET.
import { spawnSync } from 'node:child_process';
import { localRoot, localRecallConfig, verifyRecallReadAccess } from '../lib/local-env.js';

try {
    const args = process.argv.slice(2);
    if (args.some(arg => arg !== '--verify-read') || args.length > 1) throw Error();
    const config = localRecallConfig();
    const ignored = spawnSync('git', ['check-ignore', '-q', '--', '.env'], { cwd: localRoot, windowsHide: true });
    const tracked = spawnSync('git', ['ls-files', '--error-unmatch', '--', '.env'], { cwd: localRoot, windowsHide: true });
    const report = { RECALL_API_KEY: config.keyStatus, RECALL_BASE: config.baseStatus,
        ENV_GIT_EXCLUDED: ignored.status === 0 && tracked.status === 1 ? 'CONFIGURED' : 'INVALID_CONFIGURATION' };
    if (args[0] === '--verify-read' && report.ENV_GIT_EXCLUDED === 'CONFIGURED') report.verification = await verifyRecallReadAccess(config);
    console.log(JSON.stringify(report));
    process.exitCode = Object.values(report).some(value => value === 'MISSING' || value === 'INVALID_CONFIGURATION')
        || (report.verification && report.verification.result !== 'CONFIGURED') ? 1 : 0;
} catch {
    console.log('INVALID_CONFIGURATION');
    process.exitCode = 1;
}
