// LF-100454 — a página Email é a caixa de email da gestora dentro da app.
// Render real da página (renderPage) em cada estado — sem caixa (ecrã de
// ligar), lista, email aberto (com e sem processo), compositor — e a lógica
// pura de lib/mailbox.js. Os testes renderizam a PÁGINA, não só a biblioteca:
// é a página que decide o que a gestora vê (lição lf-tests-that-protect-nothing).
//
// Correr: `node tests/js/mailboxInbox.test.mjs`.
import assert from 'node:assert';
import React from 'react';
import { readFileSync } from 'node:fs';
import { renderToStaticMarkup } from 'react-dom/server';
import { loadModule, loadPageModule, renderPage } from './renderPage.mjs';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}
async function testAsync(name, fn) {
    await fn();
    passed++;
    console.log('  ok -', name);
}

const lib = await loadModule('lib/mailbox.js');
const page = await loadPageModule('ProcessEmail/Inbox.jsx');
const Inbox = page.default;

const mailbox = (over = {}) => ({
    connected: true, email: 'gc@lfimovida.pt', status: 'active', imap_host: 'mail.lfimovida.pt',
    needs_reconnect: false, last_success_iso: null, refresh_pending: false, ...over,
});
const send = { allowed: true, reason: null, from: 'gc@lfimovida.pt' };
const listItem = (over = {}) => ({
    id: 1, direction: 'in', from: 'Banco BPI', to: ['gc@lfimovida.pt'], subject: 'Simulação', snippet: 'Bom dia',
    sent_at: '2026-10-07T10:00:00+01:00', sent_label: '10:00', unread: true, attachments_count: 0, process: null, linked: false, ...over,
});
const detail = (over = {}) => ({
    ...listItem(), from_email: 'gestor@bpi.test', from_name: 'Banco BPI', to_emails: ['gc@lfimovida.pt', 'colega@lfimovida.pt'],
    cc_emails: ['chefe@bpi.test'], body: 'Olá\n\nEm 06-10-2026, Tu escreveu:\n> pedido', truncated: false, date_label: '07-10-2026 10:00',
    can_reply: true, can_link: true, attachments: [], ...over,
});
const emails = (data) => ({ data, current_page: 1, last_page: data.length > 25 ? 2 : 1, total: data.length, prev_url: null, next_url: null });
const props = (over = {}) => ({
    auth: { user: { name: 'Gestora Teste', roles: [] } },
    mailbox: mailbox(), emails: emails([listItem()]), selected: null,
    filters: { pasta: 'todos', q: '' }, unread: 1, send, ...over,
});
const html = (over) => renderPage(Inbox, props(over));

// ---------------------------------------------------------------- estados

test('primeiro acesso sem caixa: só o ecrã de ligar, com o campo da palavra-passe, sem lista', () => {
    const out = html({ mailbox: mailbox({ connected: false, status: null, email: 'gc@lfimovida.pt' }), emails: null, send: { allowed: false, reason: 'Liga a tua caixa', from: null } });
    assert.match(out, /data-testid="connect-screen"/);
    assert.match(out, /type="password"/);
    assert.match(out, /Ligar a caixa/);
    assert.doesNotMatch(out, /data-testid="email-list"/);
    assert.doesNotMatch(out, /Escrever/);
});

test('caixa ligada: lista com remetente, assunto, por ler e o número do processo', () => {
    const out = html({ emails: emails([
        listItem(),
        listItem({ id: 2, unread: false, subject: '[LF-5001] FINE', process: { id: 9, number: '5001', url: '/p/9' }, linked: true }),
        listItem({ id: 3, direction: 'out', from: 'Tu', to: ['cliente@fora.test'], subject: 'Enviado', unread: false }),
    ]) });
    assert.match(out, /data-testid="email-list"/);
    assert.match(out, /Banco BPI/);
    assert.match(out, /aria-label="por ler"/);
    assert.match(out, /Processo 5001/);
    assert.match(out, /Para: cliente@fora\.test/);
    assert.doesNotMatch(out, /type="password"/, 'ligada e a funcionar: o campo não abre');
    // (o stub do Link desenha só o texto)
    assert.match(out, /aria-label="Pastas">TodosRecebidosEnviadosPor ler</);
    assert.match(out, /role="search"/);
    assert.match(out, /Atualizar agora/);
});

test('«atualizado há X» vem da última leitura do scheduler', () => {
    const iso = new Date(Date.now() - 3 * 60000).toISOString();
    assert.match(html({ mailbox: mailbox({ last_success_iso: iso }) }), /atualizado há 3 minutos/);
    // pedido: as duas coisas; nunca só «a ler…» (scheduler parado = sem fim)
    const pending = html({ mailbox: mailbox({ refresh_pending: true, last_success_iso: iso }) });
    assert.match(pending, /atualizado há 3 minutos · a ler a caixa…/);
    const old = new Date(Date.now() - 3 * 24 * 3600000).toISOString();
    assert.match(html({ mailbox: mailbox({ last_success_iso: old }) }), /atualizado há 3 dias/);
    assert.match(html(), /à espera da primeira leitura/);
});

test('lista vazia e pesquisa sem resultados dizem o que se passa', () => {
    assert.match(html({ emails: emails([]) }), /Ainda não há emails nesta pasta\./);
    assert.match(html({ emails: emails([]), filters: { pasta: 'todos', q: 'xyz' } }), /Nenhum email encontrado\./);
    assert.match(html({ emails: emails([]), filters: { pasta: 'por_ler', q: '' } }), /Não há emails por ler\./);
});

test('email aberto sem processo: texto, anexos, responder/encaminhar e «Ligar a um processo»', () => {
    const out = html({ selected: detail({ attachments: [
        { id: 7, name: 'FINE.pdf', status: 'stored', url: '/a/7', download_url: '/a/7?download=1', size_label: '80 KB' },
        { id: 8, name: 'setup.exe', status: 'refused', refusal: 'parece um programa ou um script', url: null },
    ] }) });
    assert.match(out, /data-testid="email-detail"/);
    assert.match(out, /Olá/);
    assert.match(out, /Mostrar texto citado/);
    assert.match(out, /FINE\.pdf/);
    assert.match(out, /parece um programa ou um script/);
    assert.match(out, />Responder</);
    assert.match(out, />Responder a todos</);
    assert.match(out, />Encaminhar</);
    assert.match(out, /data-testid="link-to-process"/);
    assert.doesNotMatch(out, /data-testid="process-link"/);
});

test('email aberto de um processo: link para o processo, sem «Ligar»', () => {
    const out = html({ selected: detail({ process: { id: 9, number: '5001', url: '/p/9#email-do-processo' }, linked: true, can_link: false }) });
    assert.match(out, /data-testid="process-link"/);
    assert.match(out, /Processo 5001 — abrir/);
    assert.doesNotMatch(out, /data-testid="link-to-process"/);
});

test('o estado de envio de cada email vem do servidor (o caminho por onde sai)', () => {
    const out = html({ selected: detail({ send: { allowed: true, reason: null, from: 'gc@lfimovida.pt' } }), send: { allowed: false, reason: 'caixa desligada', from: 'gc@lfimovida.pt' } });
    assert.match(out, />Responder</);
    const off = html({ selected: detail({ send: { allowed: false, reason: 'O envio de emails a partir dos processos está desligado em Definições de Email.', from: 'gc@lfimovida.pt' } }) });
    assert.doesNotMatch(off, />Responder</);
    assert.match(off, /a partir dos processos está desligado/);
});

test('envio desligado: sem botões de resposta, com o motivo', () => {
    const out = html({ selected: detail(), send: { allowed: false, reason: 'O envio de emails a partir da caixa está desligado em Definições de Email.', from: 'gc@lfimovida.pt' } });
    assert.doesNotMatch(out, />Responder</);
    assert.match(out, /está desligado em Definições de Email/);
});

test('compositor: responder a todos pré-preenche destinatários (sem ela) e cita o original', () => {
    const out = renderToStaticMarkup(React.createElement(page.ComposerForm, { mode: 'reply_all', email: detail(), send, onCancel() {}, onSent() {} }));
    assert.match(out, /data-testid="composer"/);
    assert.match(out, /value="gestor@bpi\.test, colega@lfimovida\.pt"/);
    assert.match(out, /value="chefe@bpi\.test"/);
    assert.match(out, /Assunto:<\/span> Re: Simulação/);
    assert.match(out, /&gt; Olá/);
    assert.doesNotMatch(out, /value="[^"]*gc@lfimovida\.pt/);
});

test('compositor: novo email tem campo de assunto; encaminhar lista os anexos que seguem', () => {
    const fresh = renderToStaticMarkup(React.createElement(page.ComposerForm, { mode: 'new', email: null, send, onCancel() {}, onSent() {} }));
    assert.match(fresh, /Novo email/);
    assert.match(fresh, /maxLength="200"/);
    const fwd = renderToStaticMarkup(React.createElement(page.ComposerForm, { mode: 'forward', email: detail({ attachments: [{ id: 7, name: 'FINE.pdf', status: 'stored', url: '/a/7' }] }), send, onCancel() {}, onSent() {} }));
    assert.match(fwd, /Enc: Simulação/);
    assert.match(fwd, /Anexos: FINE\.pdf/);
    assert.match(fwd, /Mensagem encaminhada/);
});

test('regra do André: o texto de um email sem processo é lido do servidor; falha = mensagem', () => {
    const live = html({ selected: detail({ live: true, live_error: null }) });
    assert.match(live, /Lido agora do teu servidor de email \(não fica guardado na plataforma\)/);
    const failed = html({ selected: detail({ live: true, live_error: 'Não foi possível ler este email no servidor de email agora. Tenta de novo dentro de instantes.', body: '', can_link: false }) });
    assert.match(failed, /data-testid="live-error"/);
    assert.match(failed, /Tenta de novo dentro de instantes/);
    assert.doesNotMatch(failed, /data-testid="link-to-process"/);
});

test('um email ligado à mão pode ser desligado; um ligado pelo token não', () => {
    const manual = html({ selected: detail({ process: { id: 9, number: '5001', url: '#' }, linked: true, can_link: false, can_unlink: true, live: false }) });
    assert.match(manual, /data-testid="unlink-from-process"/);
    const token = html({ selected: detail({ process: { id: 9, number: '5001', url: '#' }, linked: true, can_link: false, can_unlink: false, live: false }) });
    assert.doesNotMatch(token, /data-testid="unlink-from-process"/);
});

test('a pesquisa diz o que procura (assunto, remetente, data) e o índice marca anexos', () => {
    const out = html({ emails: emails([listItem({ has_attachments: true, attachments_count: 0 })]) });
    assert.match(out, /data-testid="search-scope"/);
    assert.match(out, /procura no assunto, no remetente e na data/);
    assert.match(out, /type="date"/);
    assert.match(out, /aria-label="tem anexos"/);
});

// ---------------------------------------------------------------- lib

test('updatedAgo', () => {
    const now = Date.parse('2026-10-07T10:00:00Z');
    assert.strictEqual(lib.updatedAgo(null, now), null);
    assert.strictEqual(lib.updatedAgo('2026-10-07T09:59:40Z', now), 'atualizado agora mesmo');
    assert.strictEqual(lib.updatedAgo('2026-10-07T09:59:00Z', now), 'atualizado há 1 minuto');
    assert.strictEqual(lib.updatedAgo('2026-10-07T09:55:00Z', now), 'atualizado há 5 minutos');
    assert.strictEqual(lib.updatedAgo('2026-10-07T07:00:00Z', now), 'atualizado há 3 horas');
    assert.strictEqual(lib.updatedAgo('2026-10-05T10:00:00Z', now), 'atualizado há 2 dias');
});

test('composeDefaults: responder a um enviado escreve aos destinatários dele', () => {
    const sent = detail({ direction: 'out', to_emails: ['cliente@fora.test', 'gc@lfimovida.pt'], cc_emails: [] });
    assert.deepStrictEqual(lib.composeDefaults('reply', sent, 'gc@lfimovida.pt'), { to: ['cliente@fora.test'], cc: [] });
    assert.deepStrictEqual(lib.composeDefaults('forward', sent, 'gc@lfimovida.pt'), { to: [], cc: [] });
    assert.deepStrictEqual(lib.composeDefaults('reply', detail(), 'GC@lfimovida.pt'), { to: ['gestor@bpi.test'], cc: [] });
});

test('composeSubject não repete prefixos', () => {
    assert.strictEqual(lib.composeSubject('reply', { subject: 'RE: Fwd: Reunião' }), 'Re: Reunião');
    assert.strictEqual(lib.composeSubject('forward', { subject: 'Re: Reunião' }), 'Enc: Reunião');
});

// ---------------------------------------------------------------- LF-101049: diálogo da plataforma

test('LF-101049: rascunho = qualquer campo mudado; sem nada escrito não é rascunho', () => {
    const initial = { to: 'a@b.pt', cc: '', body: '\n\n> Olá' };
    assert.strictEqual(page.composerIsDirty(initial, { ...initial, subject: '' }), false);
    assert.strictEqual(page.composerIsDirty(initial, { ...initial, subject: '  ' }), false);
    assert.strictEqual(page.composerIsDirty(initial, { ...initial, subject: 'Olá' }), true);
    assert.strictEqual(page.composerIsDirty(initial, { ...initial, subject: '', body: 'Bom dia\n\n> Olá' }), true);
    assert.strictEqual(page.composerIsDirty(initial, { ...initial, subject: '', to: '' }), true);
    assert.strictEqual(page.composerIsDirty(initial, { ...initial, subject: '', cc: 'c@d.pt' }), true);
});

await testAsync('LF-101049: fechar sem rascunho fecha sem perguntar; com rascunho pergunta e só fecha se ela confirmar', async () => {
    let asked = 0, closed = 0;
    const ask = (answer) => async (q) => { asked++; assert.strictEqual(q.title, 'Descartar o email?'); return answer; };
    assert.strictEqual(await page.closeComposer({ dirty: false, ask: ask(false), onClose: () => closed++ }), true);
    assert.deepStrictEqual([asked, closed], [0, 1]);
    assert.strictEqual(await page.closeComposer({ dirty: true, ask: ask(false), onClose: () => closed++ }), false);
    assert.deepStrictEqual([asked, closed], [1, 1]);
    assert.strictEqual(await page.closeComposer({ dirty: true, ask: ask(true), onClose: () => closed++ }), true);
    assert.deepStrictEqual([asked, closed], [2, 2]);
});

test('LF-101049: o compositor é o Dialog da plataforma (Esc/fora passam pelo guarda), sem overlay feito à mão, ✕ de 44 px', () => {
    const src = readFileSync(new URL('../../resources/js/Pages/ProcessEmail/Inbox.jsx', import.meta.url), 'utf8');
    const composer = src.slice(src.indexOf('export function Composer('), src.indexOf('export function ComposerForm('));
    assert.match(composer, /<Dialog open onOpenChange=\{\(open\) => \{ if \(!open\) requestClose\(\); \}\}>/);
    assert.match(composer, /<DialogOverlay \/>/);
    assert.match(composer, /onCancel=\{requestClose\}/);
    assert.match(composer, /\{askDialog\}/);
    assert.doesNotMatch(src, /role="dialog"/);
    assert.doesNotMatch(src, /fixed inset-0/);
    const form = renderToStaticMarkup(React.createElement(page.ComposerForm, { mode: 'reply', email: detail(), send, onCancel() {}, onSent() {} }));
    assert.match(form, /<button type="button" class="[^"]*\bh-11 w-11\b[^"]*" aria-label="Fechar">/);
});

test('LF-101049 (Chrome 604f601): o foco volta ao botão que abriu o compositor; com o aviso de cookies aberto o topo não sai do ecrã', () => {
    const src = readFileSync(new URL('../../resources/js/Pages/ProcessEmail/Inbox.jsx', import.meta.url), 'utf8');
    const composer = src.slice(src.indexOf('export function Composer('), src.indexOf('export function ComposerForm('));
    // sem DialogTrigger o Radix devolvia o foco ao <body>
    assert.match(composer, /const \[opener\] = useState\(\(\) => \(typeof document !== "undefined" \? document\.activeElement : null\)\)/);
    assert.match(composer, /onCloseAutoFocus=\{\(e\) => \{\s*if \(opener instanceof HTMLElement && opener\.isConnected\) \{ e\.preventDefault\(\); opener\.focus\(\); \}/);
    // a altura desconta o aviso; o centro (sm:) é o da faixa acima do aviso, não o da janela
    assert.match(composer, /\[html\.lf-cookie-notice-open_&\]:max-h-\[calc\(95dvh_-_var\(--lf-cookie-notice-height,0px\)\)\]/);
    assert.match(composer, /sm:\[--lf-lift-base:calc\(\(100vh_-_var\(--lf-cookie-notice-height,0px\)\)\/2\)\]/);
    assert.doesNotMatch(composer, /sm:\[--lf-lift-base:50vh\]/);
});

// ---------------------------------------------------------------- fonte

test('a página nunca lê a caixa: só pede a vez ao scheduler e recarrega a lista', () => {
    const src = readFileSync(new URL('../../resources/js/Pages/ProcessEmail/Inbox.jsx', import.meta.url), 'utf8');
    assert.match(src, /route\("process-email\.sync"\)/);
    assert.match(src, /router\.reload\(\{ only: \["emails", "mailbox", "unread"\]/);
    // o envelope do topo acompanha a contagem da página
    assert.match(src, /process-email:unread/);
});

for (const [name, address, expected] of [
    [null, 'remetente@example.test', '&lt;remetente@example.test&gt;'],
    ['Nome conhecido', null, 'Nome conhecido'],
    [null, null, 'Remetente desconhecido'],
    [' ', '', 'Remetente desconhecido'],
    [null, 'endereço inválido', 'Remetente desconhecido'],
    ['Banco BPI', 'gestor@bpi.test', 'Banco BPI &lt;gestor@bpi.test&gt;'],
]) {
    test(`remetente no detalhe: ${name ?? 'sem nome'} / ${address ?? 'sem endereço'}`, () => {
        const selected = detail({ from_name: name, from_email: address });
        const out = html({ selected });
        assert.ok(out.includes(expected));
        assert.doesNotMatch(out, /&lt;&gt;/);
        assert.equal(selected.from_name, name);
        assert.equal(selected.from_email, address);
    });
}

for (const recipients of [[], ['destinatario@example.test']]) {
    test(`destinatário no detalhe: ${recipients.length ? 'conhecido' : 'indisponível'}`, () => {
        const selected = detail({ to_emails: recipients });
        const out = html({ selected });
        assert.ok(out.includes(recipients[0] || 'Destinatário não disponível'));
        assert.doesNotMatch(out, /<dd[^>]*>—<\/dd>/);
        assert.deepEqual(selected.to_emails, recipients);
    });
}

// ---------------------------------------------------------------- LF-100456

test('sugestão da triagem: o email aberto diz de que processo parece, com confirmar e rejeitar', () => {
    const out = html({ selected: detail({ suggestion: { proposal_id: 9, number: '5001', holder: 'Joana Martins', confidence: 82, reason: 'o nome do titular aparece no email' } }) });
    assert.match(out, /data-testid="process-suggestion"/);
    assert.match(out, /processo 5001<\/strong> — Joana Martins/);
    assert.match(out, /o nome do titular aparece no email · 82%/);
    assert.match(out, /data-testid="suggestion-confirm"/);
    assert.match(out, /data-testid="suggestion-reject"/);
    assert.match(out, /Sugestão automática/);
    // «Ligar a um processo» continua lá: ela pode escolher outro.
    assert.match(out, /data-testid="link-to-process"/);
});

test('sem sugestão, ou num email já ligado, não há caixa de sugestão', () => {
    assert.doesNotMatch(html({ selected: detail() }), /process-suggestion/);
    assert.doesNotMatch(html({ selected: detail({ suggestion: { proposal_id: 9, number: '5001', holder: null, confidence: 80, reason: 'x' }, process: { id: 9, number: '5001', url: '/p/9' }, linked: true, can_link: false }) }), /process-suggestion/);
});

test('a lista marca os emails com sugestão (e não os já ligados)', () => {
    const out = html({ emails: emails([listItem({ suggested: true }), listItem({ id: 2, suggested: true, process: { id: 9, number: '5001', url: '/p/9' }, linked: true })]) });
    assert.equal((out.match(/data-testid="suggested-badge"/g) || []).length, 1);
});

console.log(`\n${passed} testes passaram`);
