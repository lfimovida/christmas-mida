// Live local DB identity check / guarded migrations, never a provider call.
import { spawnSync } from 'node:child_process';
import path from 'node:path';
import { localPlatformConfig, localRoot } from '../lib/local-env.js';

try {
    const [mode, ...extra] = process.argv.slice(2);
    if (extra.length || !['--preflight', '--migrate', '--profile'].includes(mode)) throw Error();
    const config = localPlatformConfig();
    const names = ['APP_ENV', 'APP_KEY', 'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'LARAVEL_CONFIG_CACHE'];
    if (names.some(name => config.report[name] !== 'CONFIGURED')) {
        console.log(JSON.stringify(Object.fromEntries(names.map(name => [name, config.report[name]]))));
        process.exitCode = 1;
    } else {
        const env = { ...process.env, ...config.values };
        delete env.MIDA_PILOT_ADMIN_PASSWORD;
        const result = spawnSync(process.env.MIDA_LOCAL_PHP || 'php', [path.join(localRoot, 'tools/mida-meet/local-pilot/platform-db.php'), mode],
            { cwd: localRoot, env, stdio: 'inherit', windowsHide: true });
        process.exitCode = result.status ?? 1;
    }
} catch { console.log('INVALID_CONFIGURATION'); process.exitCode = 1; }
