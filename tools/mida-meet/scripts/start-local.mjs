// No startup, provider access or filesystem mutation with --check.
import { localWorkerConfig, applyLocalPilotEnvironment } from '../lib/local-env.js';

try {
    const args = process.argv.slice(2);
    if (args.some(arg => !['--check', '--media-pending'].includes(arg)) || new Set(args).size !== args.length) throw Error();
    const config = localWorkerConfig();
    const pending = args.includes('--media-pending') && config.report.MIDA_MEET_MEDIA_HOSTS === 'MISSING';
    const { report } = config;
    console.log(JSON.stringify(report));
    if (Object.entries(report).some(([name,status]) => status !== 'CONFIGURED' && !(pending && name === 'MIDA_MEET_MEDIA_HOSTS'))) process.exitCode = 1;
    else if (!args.includes('--check')) {
        applyLocalPilotEnvironment(config, process.env, { pendingMedia: pending });
        // Dynamic import is essential: ESM config must read the environment AFTER loading.
        const { startWorker } = await import('../server.js');
        const { defaultDeps } = await import('../lib/meeting.js');
        const { localPilotAuthority } = await import('../lib/local-pilot-authority.js');
        await startWorker(localPilotAuthority(defaultDeps()));
    }
} catch {
    console.log('INVALID_CONFIGURATION');
    process.exitCode = 1;
}
