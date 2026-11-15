#!/usr/bin/env node
// LF-1560 — CLI for the post-login portal robot.
//
//   node tools/portal-robot/run.mjs --cdp http://127.0.0.1:9222 \
//        --docs at_irs,at_liquidacao,at_domicilio --out /tmp/lf1560-out [--allow-issue] [--year 2025]
//
// The Chrome on --cdp must already be logged in BY A HUMAN. The robot never
// types credentials and stops a document with `login_required` when the
// session is gone. Output: <out>/manifest.json + one PDF per document.
// Exit code: 0 when every document is ok, 2 when some are not, 1 on a crash.
import fs from 'node:fs';
import { parseArgs } from 'node:util';
import { DOC_IDS } from './lib/collectors.mjs';
import { runRobot } from './lib/robot.mjs';

const USAGE = `usage: node run.mjs --cdp <ws|http endpoint> --docs <ids|all> --out <dir> [--allow-issue] [--year YYYY] [--hosts file.json] [--no-logout]
docs: ${DOC_IDS.join(', ')}`;

let args;
try {
    ({ values: args } = parseArgs({
        options: {
            cdp: { type: 'string' },
            docs: { type: 'string' },
            out: { type: 'string' },
            'allow-issue': { type: 'boolean', default: false },
            year: { type: 'string' },
            hosts: { type: 'string' },
            'no-logout': { type: 'boolean', default: false },
            help: { type: 'boolean', default: false },
        },
        strict: true,
    }));
} catch (e) {
    process.stderr.write(`${e.message}\n${USAGE}\n`);
    process.exit(64);
}
if (args.help || !args.cdp || !args.docs || !args.out) {
    process.stderr.write(USAGE + '\n');
    process.exit(args.help ? 0 : 64);
}

try {
    const hosts = args.hosts ? JSON.parse(fs.readFileSync(args.hosts, 'utf8')) : undefined;
    const year = args.year ? parseInt(args.year, 10) : undefined;
    const { manifest } = await runRobot({
        cdp: args.cdp,
        docs: args.docs,
        outDir: args.out,
        allowIssue: args['allow-issue'],
        hosts,
        year,
        logout: !args['no-logout'],
    });
    // stdout: one line per document, statuses only
    for (const r of manifest.results) {
        process.stdout.write(`${r.doc}${r.part ? `#${r.part}` : ''}\t${r.status}\t${r.file || ''}\t${r.note || ''}\n`);
    }
    process.exit(manifest.results.every((r) => r.status === 'ok') ? 0 : 2);
} catch (e) {
    process.stderr.write(`portal-robot failed: ${e && e.message ? e.message.split('\n')[0] : e}\n`);
    process.exit(1);
}
