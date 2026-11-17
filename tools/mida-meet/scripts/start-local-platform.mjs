// Explicit private Laravel launcher. --check never boots Laravel or connects to DB.
import { spawn, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { localPlatformConfig, localRoot } from '../lib/local-env.js';

try {
    const args = process.argv.slice(2);
    if (args.length !== 1 || !['--check', '--ui', '--ui-private', '--callbacks'].includes(args[0])) throw Error();
    const config = localPlatformConfig();
    const privateUi = args[0] === '--ui-private';
    if (privateUi) {
        // DB preparation and UI review do not require a public callback origin.
        // Keep Meetings DARK: neither a worker URL nor bearer reaches Laravel.
        Object.assign(config.values, { MIDA_MEET_WORKER_URL: '', MIDA_MEET_WORKER_TOKEN: '', MIDA_MEET_CALLBACK_ORIGIN: '' });
    }
    console.log(JSON.stringify(config.report));
    const readiness = Object.entries(config.report).filter(([name]) => !privateUi || !['MIDA_MEET_WORKER_TOKEN', 'MIDA_MEET_CALLBACK_ORIGIN'].includes(name));
    if (readiness.some(([,status]) => status !== 'CONFIGURED')) process.exitCode = 1;
    else if (args[0] !== '--check') {
        const preflight = spawnSync(process.env.MIDA_LOCAL_PHP || 'php',
            [path.join(localRoot, 'tools/mida-meet/local-pilot/platform-db.php'), '--preflight'],
            { cwd: localRoot, env: { ...process.env, ...config.values }, windowsHide: true, stdio: 'inherit' });
        if (preflight.status !== 0) throw Error();
        for (const dir of ['cache', 'storage/framework/sessions', 'storage/framework/views', 'storage/framework/cache/data', 'storage/logs', 'storage/app/private']) {
            fs.mkdirSync(path.join(localRoot, '.local-validation/pilot-platform', dir), { recursive: true });
        }
        const port = args[0] === '--callbacks' ? '8444' : '8440';
        if (privateUi) console.log('PRIVATE_UI_DARK: http://127.0.0.1:8440; worker disconnected; no bot admission.');
        // Run the single PHP server directly: killing artisan serve on Windows
        // can otherwise leave its PHP server subprocess listening after shutdown.
        const child = spawn(process.env.MIDA_LOCAL_PHP || 'php', ['-S', `127.0.0.1:${port}`, '-t', path.join(localRoot, 'public'),
            path.join(localRoot, 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')],
        { cwd: path.join(localRoot, 'public'), env: { ...process.env, ...config.values }, windowsHide: true, stdio: 'inherit' });
        child.on('error', () => { console.error('INVALID_CONFIGURATION'); process.exitCode = 1; });
        const stop = () => child.kill();
        process.on('SIGINT', stop); process.on('SIGTERM', stop);
        child.on('exit', code => { process.exitCode = code ?? 1; process.off('SIGINT', stop); process.off('SIGTERM', stop); });
    }
} catch {
    console.log('INVALID_CONFIGURATION'); process.exitCode = 1;
}
