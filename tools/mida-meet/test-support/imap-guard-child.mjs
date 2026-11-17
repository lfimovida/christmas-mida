// No sockets: separate processes exercise the durable guard with a fake authentication attempt.
import fs from 'node:fs';
import path from 'node:path';
import { ImapLoginGuard } from '../lib/imap-login-guard.js';

const [dir, mode] = process.argv.slice(2);
await new ImapLoginGuard(dir, { log: () => {} }).run({ host: 'mail.example.invalid', password: 'fake-password-A' }, async (attempt) => {
    attempt.beforeAuth();
    fs.appendFileSync(path.join(dir, 'fake-auths.txt'), 'fake LOGIN\n');
    if (mode === 'crash') process.exit(0);
    await new Promise((resolve) => setTimeout(resolve, 100));
    throw Object.assign(new Error('fake refusal'), { authenticationFailed: true });
});
