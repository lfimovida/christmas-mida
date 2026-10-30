import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';

test('pilot PHP guard rejects unsafe connection targets before PDO, Laravel bootstrap or migrations', () => {
    const base = { APP_ENV: 'local', DB_CONNECTION: 'mysql', DB_HOST: '127.0.0.1', DB_PORT: '3310',
        DB_DATABASE: 'mida_meet_pilot_local', DB_USERNAME: 'mida_meet_pilot', DB_URL: '', DATABASE_URL: '', DB_SOCKET: '' };
    for (const [name, value] of Object.entries({ DB_PORT: '3306', DB_DATABASE: 'lf_seguros', DB_USERNAME: 'root',
        DB_HOST: 'localhost', DB_URL: 'mysql://unsafe.invalid', DATABASE_URL: 'mysql://unsafe.invalid', DB_SOCKET: 'unsafe-pipe', APP_ENV: 'production' })) {
        const result = spawnSync(process.env.MIDA_LOCAL_PHP || 'php', ['local-pilot/platform-db.php', '--migrate'],
            { env: { ...process.env, ...base, [name]: value }, encoding: 'utf8', windowsHide: true, timeout: 10000 });
        assert.equal(result.status, 1, result.error?.code || result.stderr);
        assert.equal(result.stdout, '');
        assert.equal(result.stderr.trim(), `PILOT_BLOCKED: configuration-${name}`);
    }
});
