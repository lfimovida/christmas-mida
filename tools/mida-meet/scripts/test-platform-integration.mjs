// Explicit offline qualification: real Laravel HTTP/queue + worker + a fresh browser profile.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { spawn } from 'node:child_process';
import crypto from 'node:crypto';
import { chromium } from 'playwright';

if (process.env.LF_MIDA_INTEGRATED_OFFLINE !== '1') throw Error('Explicit LF_MIDA_INTEGRATED_OFFLINE=1 required');
const root = fileURLToPath(new URL('../../../', import.meta.url));
const run = path.join(root, '.local-validation/integrated');
fs.mkdirSync(run, { recursive: true });
if (fs.existsSync(path.join(run, 'result.json'))) fs.unlinkSync(path.join(run, 'result.json'));
const phpEntry = path.join(root, 'tools/mida-meet/test-support/integrated-laravel.php');
const workerEntry = path.join(root, 'tools/mida-meet/test-support/integrated-worker.mjs');
const guard = path.join(root, 'tools/mida-meet/test-support/offline-guard.mjs');
const phpBinary = process.env.MIDA_TEST_PHP || 'C:/php82/php.exe';
const browserPath = process.env.MIDA_TEST_BROWSER_EXECUTABLE || 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';
if (!fs.existsSync(browserPath)) throw Error('Installed test browser required; no browser is downloaded');
const base = 'http://127.0.0.1:8431', controlBase = 'http://127.0.0.1:8433';
const token = 'test-worker-token-not-a-secret';
const workerData = fs.mkdtempSync(path.join(run, 'worker-run-'));
const env = { ...process.env, LF_MIDA_INTEGRATED_OFFLINE: '1', WORKER_PORT: '8432', CTRL_PORT: '8433', MIDA_LOCAL_DATA_DIR: workerData };
fs.writeFileSync(path.join(run, 'worker-data-dir.txt'), workerData);
const checks = [];
const pass = name => { checks.push(name); console.log('PASS ' + name); };
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
async function until(fn, name, timeout = 40000) {
    const end = Date.now() + timeout;
    while (Date.now() < end) { const value = await fn(); if (value) return value; await sleep(200); }
    throw Error('Timed out: ' + name);
}
function child(command, args, label) {
    const log = fs.createWriteStream(path.join(run, label + '.log'), { flags: 'a' });
    const proc = spawn(command, args, { cwd: root, env, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'] });
    proc.stdout.pipe(log); proc.stderr.pipe(log);
    proc.on('error', error => log.write(error.message));
    return proc;
}
async function php(...args) {
    const proc = spawn(phpBinary, [phpEntry, ...args], { cwd: root, env, windowsHide: true });
    let output = '';
    proc.stdout.on('data', chunk => output += chunk); proc.stderr.on('data', chunk => output += chunk);
    const code = await new Promise((resolve, reject) => { proc.once('exit', resolve); proc.once('error', reject); });
    assert.equal(code, 0, output);
    return output;
}
async function control(pathname, body) {
    const response = await fetch(controlBase + pathname, { method: body ? 'POST' : 'GET', headers: { authorization: 'Bearer ' + token, 'content-type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
    const json = await response.json(); assert.equal(response.status, 200, JSON.stringify(json)); return json;
}
async function stop(proc) {
    if (!proc || proc.exitCode !== null) return;
    const done = new Promise(resolve => proc.once('exit', resolve));
    proc.kill(); await done;
}
let server, callbackServer, worker, queue, browser;
const startServer = () => child(phpBinary, ['-S', '127.0.0.1:8431', '-t', path.join(root, 'public'), phpEntry], 'laravel');
// Two PHP processes reproduce a server worker pool on Windows (the CLI server is single threaded).
const startCallbacks = () => child(phpBinary, ['-S', '127.0.0.1:8434', '-t', path.join(root, 'public'), phpEntry], 'callbacks');
const startWorker = () => child(process.execPath, ['--import', pathToFileURL(guard).href, workerEntry], 'worker');
async function login(role) {
    const context = await browser.newContext({ locale: 'pt-PT', timezoneId: 'Europe/Lisbon' });
    await context.route('**/*', route => {
        const url = new URL(route.request().url());
        return url.protocol === 'blob:' || (['http:', 'ws:'].includes(url.protocol) && url.hostname === '127.0.0.1' && [8431, 8432].includes(Number(url.port))) ? route.continue() : route.abort();
    });
    const page = await context.newPage();
    page.on('pageerror', error => console.log('BROWSER ERROR ' + error.message));
    page.on('console', message => { if (message.type() === 'error') console.log('BROWSER CONSOLE ' + message.text().slice(0, 200)); });
    await page.goto(base + '/iniciar-sessao');
    await page.locator('#email').fill(role + '@synthetic.test');
    await page.locator('#password').fill('synthetic-qualification-only');
    await page.locator('form button[type=submit]').click();
    await page.waitForURL(url => url.pathname !== '/iniciar-sessao', { waitUntil: 'domcontentloaded', timeout: 60000 });
    return { context, page };
}
try {
    console.log('STEP isolated Laravel schema and synthetic accounts');
    await php('bootstrap'); await php('seed');
    worker = startWorker(); server = startServer(); callbackServer = startCallbacks();
    queue = child(phpBinary, [phpEntry, 'artisan', 'queue:work', '--sleep=1', '--tries=1', '--timeout=120'], 'queue');
    await until(async () => { try { return (await fetch(base + '/iniciar-sessao')).ok; } catch { return false; } }, 'Laravel HTTP startup');
    await until(async () => { try { return (await fetch('http://127.0.0.1:8432/healthz')).ok; } catch { return false; } }, 'worker startup');
    browser = await chromium.launch({ executablePath: browserPath, headless: true, args: ['--disable-background-networking', '--disable-component-update', '--disable-sync', '--no-first-run', '--disable-background-timer-throttling', '--disable-renderer-backgrounding', '--disable-backgrounding-occluded-windows', '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1, EXCLUDE localhost', '--autoplay-policy=no-user-gesture-required', '--use-angle=swiftshader', '--enable-unsafe-swiftshader'] });
    const ceo = await login('ceo');
    async function create(title, number, variant, invitees = '') {
        const page = await ceo.context.newPage();
        await page.goto(base + '/mida/reunioes');
        await page.getByLabel(/Título/).fill(title);
        await page.getByLabel(/Link/).fill('https://zoom.us/j/' + number);
        await page.getByLabel('Variante').selectOption(variant);
        if (invitees) await page.getByLabel(/^Emails dos convidados/).fill(invitees);
        await page.getByRole('checkbox', { name: /^Confirmo que informei previamente/ }).check();
        assert.equal(await page.getByRole('checkbox', { name: /^Confirmo que informei previamente/ }).isChecked(), true);
        const invalid = await page.locator('form').evaluate(form => [...form.elements]
            .filter(field => field.willValidate && !field.checkValidity())
            .map(field => ({ type: field.type, message: field.validationMessage })));
        assert.deepEqual(invalid, [], 'invitation must pass native form validation before submit');
        await page.getByRole('button', { name: 'Enviar a Mida' }).click();
        await page.waitForURL(/\/mida\/reunioes\/[a-f0-9-]{36}$/, { waitUntil: 'domcontentloaded', timeout: 60000 });
        const uuid = new URL(page.url()).pathname.split('/').at(-1);
        return { page, uuid };
    }
    const a = await create('Ensaio Alfa sintético', '100001', 'web_gpu', 'consultant@synthetic.test');
    const b = await create('Ensaio Beta sintético', '100002', 'web_4_core');
    const state = async meeting => (await (await ceo.context.request.get(base + '/mida/reunioes/' + meeting.uuid + '/estado')).json());
    await until(async () => (await control('/snapshot')).meetings.length === 2, 'two created worker bots');
    pass('Laravel browser creation -> database queue -> actual worker HTTP: two bots');
    assert.equal((await state(a)).meeting.information.ready, true);
    assert.equal((await state(a)).meeting.information.sent_count, 2);
    assert.equal((await state(b)).meeting.information.sent_count, 1);
    assert.equal((await state(a)).meeting.information.capture_authorized, false);
    pass('versioned organizer declarations and database notices are ready before explicit capture');
    await Promise.all([control('/live', { uuid: a.uuid }), control('/live', { uuid: b.uuid })]);
    await until(async () => (await state(a)).meeting.status === 'live' && (await state(b)).meeting.status === 'live', 'real state callbacks');
    const beforeCapture = await control('/snapshot');
    assert.equal(beforeCapture.starts.length, 0);
    assert.ok(beforeCapture.creates.every(bot => bot.recording_config === null));
    assert.ok(beforeCapture.meetings.every(m => m.capture.state === 'awaiting_authorization' && m.usage.stt_seconds === 0));
    await a.page.getByRole('button', { name: 'Pedir verificação', exact: true }).click();
    await until(async () => (await state(a)).meeting.capture.state === 'capturing', 'Alfa confirmed capture');
    assert.equal((await state(b)).meeting.capture.state, 'awaiting_authorization');
    await b.page.getByRole('button', { name: 'Pedir verificação', exact: true }).click();
    await until(async () => (await state(b)).meeting.capture.state === 'capturing', 'Beta confirmed capture');
    pass('unrecorded entry -> server verification -> explicit start -> provider-confirmed capture, isolated between meetings');
    await a.page.getByRole('button', { name: 'Silenciar', exact: true }).click();
    await until(async () => (await state(a)).meeting.muted, 'mute Alfa');
    assert.equal((await state(b)).meeting.muted, false);
    await a.page.getByRole('button', { name: 'Ativar som', exact: true }).click();
    await until(async () => !(await state(a)).meeting.muted && !(await control('/snapshot')).meetings.find(m => m.uuid === a.uuid).muted, 'unmute confirmed by both processes');
    pass('UI actions/states isolated between simultaneous meetings');
    const avatars = [];
    for (const [meeting, mode] of [[a, '3d'], [b, '2d']]) {
        const snapshot = await control('/snapshot');
        const avatarUrl = snapshot.meetings.find(m => m.uuid === meeting.uuid).avatar_url;
        const avatar = await ceo.context.newPage();
        avatar.on('console', message => { if (message.type() === 'error' || message.text().startsWith('[mida]')) console.log(`AVATAR ${mode} ${message.text()}`); });
        const messages = [];
        const acknowledgements = [];
        avatar.on('websocket', socket => {
            socket.on('framereceived', frame => { try { messages.push(JSON.parse(frame.payload)); } catch {} });
            socket.on('framesent', frame => { try {
                const message = JSON.parse(frame.payload);
                acknowledgements.push(message);
                if (message.type === 'ended') console.log(`AVATAR ${mode} ended #${message.id}: ${message.outcome}`);
            } catch {} });
        });
        await avatar.goto(avatarUrl + (mode === '2d' && !avatarUrl.includes('mode=2d') ? '&mode=2d' : ''));
        await avatar.waitForFunction(expected => window.__mida?.mode === expected, mode);
        avatars.push({ page: avatar, messages, acknowledgements, mode });
    }
    assert.equal(await avatars[0].page.evaluate(() => window.__mida.visemes), 2);
    // Each Recall renderer owns a foreground page. A single Edge process otherwise defers
    // background-tab audio.play(), producing an artificial playback timeout in the second bot.
    for (const [index, meeting] of [a, b].entries()) {
        const avatar = avatars[index];
        await avatar.page.bringToFront();
        const mouthMoves = avatar.mode === '3d'
            ? avatar.page.waitForFunction(() => window.__mida.mouth() > .1, null, { timeout: 10000 }) : Promise.resolve();
        await Promise.all([control('/feed', { uuid: meeting.uuid, speaker: index ? 'Bruno Beta' : 'Ana Alfa',
            text: `Mida, ficou decidido rever o documento ${index ? 'Beta' : 'Alfa'}.` }), mouthMoves]);
        await until(() => {
            const response = avatar.messages.find(m => m.type === 'speak' && /documento/.test(m.text));
            const outcome = response && avatar.acknowledgements.find(m => m.type === 'ended' && m.id === response.id);
            if (outcome && outcome.outcome !== 'completed') throw Error(`${avatar.mode} playback ${outcome.outcome}`);
            return outcome?.outcome === 'completed';
        }, `${avatar.mode} actual MP3 completion`);
    }
    await until(async () => (await state(a)).events.some(e => /documento Alfa/.test(e.text)) && (await state(b)).events.some(e => /documento Beta/.test(e.text)), 'both transcript callbacks');
    await until(() => avatars.every(avatar => avatar.messages.some(m => m.type === 'speak' && /documento/.test(m.text))), 'spoken synthetic responses');
    assert.ok(!avatars[0].messages.some(m => /Beta/.test(m.text || '')) && !avatars[1].messages.some(m => /Alfa/.test(m.text || '')));
    pass('signed Recall streams -> synthetic STT -> responses/TTS -> actual 2D/3D avatar browser');
    assert.ok((await state(a)).meeting.participants.includes('Ana Alfa'));
    assert.ok((await state(b)).meeting.participants.includes('Bruno Beta'));
    await a.page.locator('section[aria-label="Participantes"]').getByText('Ana Alfa', { exact: true }).waitFor();
    assert.doesNotMatch(await a.page.locator('section[aria-label="Decisões e intervenções relevantes"]').innerText(), /\[(?:addressed|answer)\]|LLM \d+ ms/);
    await a.page.getByRole('button', { name: 'Sugestões: ligadas', exact: true }).click();
    await until(async () => !(await state(a)).meeting.suggestions_enabled, 'suggestions off');
    assert.equal((await state(b)).meeting.suggestions_enabled, true);
    await a.page.getByRole('button', { name: 'Sugestões: desligadas', exact: true }).click();
    await until(async () => (await state(a)).meeting.suggestions_enabled, 'suggestions on');
    await a.page.getByPlaceholder('Texto que a Mida diz na reunião').fill('Comando Dizer Alfa sintético.');
    await a.page.getByRole('button', { name: 'Dizer', exact: true }).click();
    await avatars[0].page.bringToFront();
    await until(async () => (await state(a)).events.some(e => e.kind === 'mida_said' && e.text === 'Comando Dizer Alfa sintético.'), 'say completed through UI');
    await b.page.getByPlaceholder('Pergunta simulada (como se alguém falasse)').fill('Mida, validar comandos Beta.');
    await b.page.getByRole('button', { name: 'Simular', exact: true }).click();
    await avatars[1].page.bringToFront();
    await until(async () => (await state(b)).events.some(e => e.kind === 'transcript' && e.text === 'Mida, validar comandos Beta.'), 'simulate through UI');
    pass('updated browser UX: identified speakers, separated diagnostics, suggestions, say and simulate');
    await control('/feed', { uuid: a.uuid, speaker: 'Ana Alfa', text: 'Recuperação Alfa persistente.' });
    for (const meeting of [a, b]) {
        await meeting.page.getByRole('button', { name: 'Parar captação', exact: true }).click();
        await until(async () => (await state(meeting)).meeting.capture.state === 'stopped', 'confirmed provider stop');
    }
    a.page.once('dialog', dialog => dialog.accept());
    await a.page.getByRole('button', { name: 'Tirar da reunião', exact: true }).click();
    await until(async () => (await state(a)).events.some(e => e.kind === 'decision' && e.text.startsWith('[leave]')), 'leave after capture stop');
    await Promise.all([control('/end', { uuid: a.uuid }), control('/end', { uuid: b.uuid })]);
    assert.equal((await control('/snapshot')).starts.length, 2);
    pass('explicit provider stop precedes leave/end; no automatic restart of capture');
    for (const meeting of [a, b]) { await control('/media', { uuid: meeting.uuid }); await control('/poll', { uuid: meeting.uuid }); }
    await until(async () => (await state(a)).meeting.has_minutes && (await state(b)).meeting.has_minutes, 'both generated minutes');
    await php('artisan', 'mida-meetings:sync', '--copies');
    let syncAt = 0;
    const receipts = await until(async () => {
        const rows = JSON.parse(await php('inspect', 'receipts'));
        if (rows.length === 2 && rows.every(m => m.worker_released_at)) return rows;
        if (Date.now() - syncAt > 5000) { syncAt = Date.now(); await php('artisan', 'mida-meetings:sync', '--copies'); }
        return false;
    }, 'artifact hashes/ACK/release');
    for (const meeting of receipts) {
        for (const kind of ['recording', 'transcript', 'minutes']) assert.equal(meeting.artifact_receipts[kind].status, 'ready');
        assert.equal(meeting.artifact_receipts.recording.content_type, 'audio/mpeg');
        assert.match(meeting.recording_path, /\.mp3$/);
    }
    const alfa = await state(a), beta = await state(b);
    assert.match(alfa.meeting.minutes, /Alfa/); assert.doesNotMatch(alfa.meeting.minutes, /Beta/);
    assert.match(beta.meeting.minutes, /Beta/); assert.doesNotMatch(beta.meeting.minutes, /Alfa/);
    await a.page.reload(); await b.page.reload();
    await a.page.locator('section[aria-label="Ata"] h3').first().waitFor();
    assert.equal(await a.page.locator('section[aria-label="Ata"] pre').count(), 0);
    for (const meeting of [a, b]) {
        const receipt = receipts.find(row => row.uuid === meeting.uuid);
        const links = await meeting.page.locator('a').evaluateAll(nodes => nodes.map(node => node.href).filter(href => /\/(recording|transcript|minutes)$/.test(new URL(href).pathname)));
        assert.equal(links.length, 3);
        for (const link of links) {
            const kind = new URL(link).pathname.split('/').at(-1);
            const response = await ceo.context.request.get(link);
            assert.equal(response.status(), 200);
            const bytes = await response.body();
            assert.equal(receipt.copied_sha256[kind], receipt.artifact_receipts[kind].sha256);
            if (kind === 'recording') {
                assert.equal(response.headers()['content-type'], 'audio/mpeg');
                assert.match(response.headers()['content-disposition'], /\.mp3/);
                assert.equal(crypto.createHash('sha256').update(bytes).digest('hex'), receipt.artifact_receipts[kind].sha256);
            }
            else {
                assert.equal(new URL(link).searchParams.get('pdf'), '1');
                assert.equal(response.headers()['content-type'], 'application/pdf');
                assert.equal(bytes.subarray(0, 5).toString(), '%PDF-');
                fs.writeFileSync(path.join(run, `${kind}-${meeting === a ? 'alfa' : 'beta'}.pdf`), bytes);
                const raw = await ceo.context.request.get(link.split('?')[0]);
                assert.equal(raw.status(), 200);
                const original = await raw.body();
                if (kind === 'minutes') assert.equal(original.toString(), meeting === a ? alfa.meeting.minutes : beta.meeting.minutes);
                else assert.equal(crypto.createHash('sha256').update(original).digest('hex'), receipt.artifact_receipts[kind].sha256);
                assert.ok(!original.toString().includes(meeting === a ? 'Beta' : 'Alfa'));
            }
        }
    }
    await a.page.screenshot({ path: path.join(run, 'meeting-alfa.png'), fullPage: true });
    pass('actual minutes callbacks, artifact copy, ready receipts, ACKs and worker release');
    fs.writeFileSync(path.join(run, 'receipts.json'), JSON.stringify(receipts, null, 2));
    const before = await ceo.context.request.get(base + '/mida/financeiro/estado');
    assert.equal(before.status(), 200);
    assert.equal((await before.json()).finance.cost_status, 'unknown');
    await ceo.page.goto(base + '/mida/financeiro');
    await ceo.page.screenshot({ path: path.join(run, 'finance-unknown.png'), fullPage: true });
    await php('price');
    const partial = (await (await ceo.context.request.get(base + '/mida/financeiro/estado')).json()).finance;
    assert.equal(partial.cost_status, 'partial');
    await ceo.page.reload();
    await ceo.page.screenshot({ path: path.join(run, 'finance-partial.png'), fullPage: true });
    await php('price-stt');
    let finance = (await (await ceo.context.request.get(base + '/mida/financeiro/estado')).json()).finance;
    assert.equal(finance.cost_status, 'estimated', JSON.stringify(finance.unknown));
    await php('reconcile');
    finance = (await (await ceo.context.request.get(base + '/mida/financeiro/estado')).json()).finance;
    assert.equal(finance.reconciliation.status, 'matched', JSON.stringify(finance.reconciliation));
    await ceo.page.goto(base + '/mida/financeiro');
    await ceo.page.getByText('Estado: Reconciliado', { exact: false }).waitFor();
    await ceo.page.screenshot({ path: path.join(run, 'finance-matched.png'), fullPage: true });
    await php('reconcile', '2'); await php('reconcile', '2');
    finance = (await (await ceo.context.request.get(base + '/mida/financeiro/estado')).json()).finance;
    assert.ok(finance.reconciliation.rows.some(row => row.status === 'difference'));
    assert.match(finance.reconciliation.totals.EUR.difference, /^0\.03(?:0*)$/);
    assert.equal(finance.history.alerts.length, 1);
    assert.equal(finance.history.alerts[0].attempts, 1);
    await ceo.page.reload();
    await ceo.page.getByText(/Recall.*Com diferenças/).waitFor();
    await ceo.page.screenshot({ path: path.join(run, 'finance-difference.png'), fullPage: true });
    fs.writeFileSync(path.join(run, 'finance.json'), JSON.stringify(finance, null, 2));
    pass('financial UI: unknown -> partial -> estimated -> synthetic matched/difference; replayed correction holds one alert preparation');
    for (const role of ['superadmin', 'consultant', 'creditmanager']) {
        const user = await login(role);
        assert.equal((await user.context.request.get(base + '/mida/reunioes/' + a.uuid)).status(), 403);
        const response = await user.context.request.get(base + '/mida/financeiro/estado');
        assert.equal(response.status(), role === 'superadmin' ? 200 : 403);
        if (role === 'superadmin') assert.ok(!(await response.text()).includes(a.uuid));
        if (role === 'superadmin') {
            await user.page.goto(base + '/mida/financeiro');
            assert.ok(await user.page.locator('a[href$="/mida/reunioes"]').count() > 0);
            await user.page.screenshot({ path: path.join(run, 'finance-superadmin.png'), fullPage: true });
        }
        if (role === 'consultant') {
            await user.page.goto(base + '/notificacoes');
            await user.page.getByText('Informação sobre reunião com a MIDA', { exact: true }).waitFor();
            await user.page.getByText(/O áudio será processado para criar uma transcrição e uma ata/).waitFor();
        }
        await user.context.close();
    }
    pass('CEO/SuperAdmin operational panel, meeting ownership preserved and other roles blocked');
    const resumed = await create('Ensaio Retoma sintético', '100003', 'web_4_core');
    await until(async () => (await control('/snapshot')).meetings.some(m => m.uuid === resumed.uuid && m.bot_id), 'restart fixture queued creation');
    await control('/live', { uuid: resumed.uuid });
    await resumed.page.getByRole('button', { name: 'Pedir verificação', exact: true }).click();
    await until(async () => (await state(resumed)).meeting.capture.state === 'capturing', 'restart fixture capture');
    await stop(callbackServer);
    await control('/feed', { uuid: resumed.uuid, speaker: 'Synthetic', text: 'Conteúdo retido após reinício.' });
    await until(async () => (await control('/snapshot')).meetings.some(m => m.uuid === resumed.uuid && m.outbox > 0), 'durable pending private callback');
    await stop(worker); worker = startWorker();
    await until(async () => { try { return (await control('/snapshot')).meetings.some(m => m.uuid === resumed.uuid && m.capture.state === 'blocked'); } catch { return false; } }, 'restart fails closed');
    callbackServer = startCallbacks();
    await until(async () => (await state(resumed)).meeting.capture.state === 'blocked', 'safe restart state bypasses held content');
    const recovered = await control('/snapshot');
    assert.equal(recovered.creates.length, 3);
    assert.equal(recovered.starts.length, 3);
    assert.ok(recovered.stops.some(stop => stop.id === recovered.meetings.find(m => m.uuid === resumed.uuid).bot_id));
    assert.ok(!(await state(resumed)).events.some(e => e.text === 'Conteúdo retido após reinício.'));
    pass('restart: no duplicate creation/start, provider safety stop, private outbox held and safe control callback delivered');
    fs.writeFileSync(path.join(run, 'result.json'), JSON.stringify({ checks, uuids: [a.uuid, b.uuid], offline: true }, null, 2));
} catch (error) {
    console.error('FAIL ' + error.message);
    throw error;
} finally {
    for (const context of browser?.contexts() || []) for (const [i, page] of context.pages().entries()) {
        fs.writeFileSync(path.join(run, `last-page-${i}.html`), await page.content().catch(() => 'closed'));
        await page.screenshot({ path: path.join(run, `last-page-${i}.png`), timeout: 5000 }).catch(() => {});
    }
    await browser?.close(); await stop(queue); await stop(server); await stop(callbackServer); await stop(worker);
}
