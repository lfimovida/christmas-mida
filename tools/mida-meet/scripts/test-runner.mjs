import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawn } from 'node:child_process';
const root = fileURLToPath(new URL('..', import.meta.url));
const files = fs.readdirSync(path.join(root, 'test'))
    .filter((n) => n.endsWith('.test.mjs') || n === 'replay.mjs')
    .map((n) => path.join(root, 'test', n));
const child = spawn(process.execPath, ['--test', '--test-timeout=30000', ...files], { stdio: 'inherit', cwd: root, env: process.env });
child.on('exit', (code, signal) => process.exit(code ?? (signal ? 1 : 0)));
