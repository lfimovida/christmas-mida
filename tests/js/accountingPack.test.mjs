// LF-1656 — «Contabilidade»: o pacote mensal para a contabilidade.
//
// (1) As regras da página sem servidor (lib/accounting.js): só se enviam os
//     campos que ela mudou (cada campo enviado fica «revisto» e nenhuma
//     releitura da IA o volta a escrever), o estado da leitura, o mês.
// (2) O HTML REAL das páginas: totais, verificações, documentos por ler, o
//     recibo do agente, e o cartão da página inicial só com routeAccess.
//
// Correr: `node tests/js/accountingPack.test.mjs`.
import test from 'node:test';
import assert from 'node:assert/strict';
import { writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { loadPage, loadComponent, renderPage, plain } from './renderPage.mjs';
import { bundleDir } from './bundleDir.mjs';
import {
    anyBusy, changedFields, dateLabel, emailOrigin, monthInputValue, nextReloadDelay, parseMonthInput, progressKey, readStatus,
    RELOAD_MAX_MS, RELOAD_MIN_MS, retryable, sizeLabel, zipSummary, zipSummaryText,
} from '../../resources/js/lib/accounting.js';

const dir = bundleDir('accounting-');
const layoutStub = join(dir, 'layout-stub.jsx');
writeFileSync(layoutStub, 'export default function Layout({ children }) { return children; }');

const doc = (extra = {}) => ({
    id: 1, source: 'upload', agent: null, original_name: 'fatura.pdf', mime: 'application/pdf', size: 2048, pages: 1,
    read_status: 'read', read_error: null, text_source: 'text', doc_type: 'fatura', direction: 'despesa',
    entity_name: 'Fornecedor Sintético', entity_nif: '500000000', doc_number: 'FT 1', doc_date: '2026-09-03',
    total: '1234.50', vat: '230.85', confidence: 0.9, reviewed_fields: [], low_confidence: false, follows_date: false, excluded: false,
    ...extra,
});

test('only the fields she changed are sent, blanks become null and amounts accept a comma', () => {
    const original = doc();
    const form = {
        doc_type: 'fatura', direction: 'despesa', entity_name: ' Fornecedor Certo ', entity_nif: '500000000',
        doc_number: '', doc_date: '2026-09-03', total: '1234,5', vat: '231,00',
    };
    assert.deepEqual(changedFields(original, form), { entity_name: 'Fornecedor Certo', doc_number: null, vat: '231.00' });
    assert.deepEqual(changedFields(original, {}), {});
    assert.deepEqual(changedFields(doc({ total: null }), { total: '' }), {});
});

test('read status: queued/reading are busy, failed is «Por ler» with the reason, low confidence asks for review', () => {
    assert.equal(readStatus(doc({ read_status: 'pending' })).busy, true);
    assert.equal(readStatus(doc({ read_status: 'processing' })).label, 'A ler…');
    assert.deepEqual(readStatus(doc({ read_status: 'failed', read_error: 'O ficheiro está vazio.' })),
        { label: 'Por ler', tone: 'danger', busy: false, detail: 'O ficheiro está vazio.' });
    assert.equal(readStatus(doc({ low_confidence: true })).label, 'Lido — rever');
    assert.equal(anyBusy([doc(), doc({ read_status: 'pending' })]), true);
    assert.equal(anyBusy([doc()]), false);
});

test('a stuck document is «Parado», not busy, and can be read again', () => {
    const stuck = doc({ read_status: 'processing', stale: true });
    assert.deepEqual(readStatus(stuck), { label: 'Parado', tone: 'warning', busy: false, detail: 'A leitura não avançou. Pode ler outra vez.' });
    assert.equal(anyBusy([stuck]), false);
    // Na fila com motivo (pausa da IA): continua em curso e mostra o motivo.
    assert.equal(readStatus(doc({ read_status: 'pending', read_error: 'À espera do serviço de IA' })).detail, 'À espera do serviço de IA');
    assert.notEqual(progressKey([doc({ read_status: 'pending' })]), progressKey([doc({ read_status: 'read' })]));
});

test('the auto-reload backs off without progress and stops when nothing is in flight', () => {
    const queued = [doc({ read_status: 'pending' })];
    assert.equal(nextReloadDelay(queued, null, false), RELOAD_MIN_MS);
    assert.equal(nextReloadDelay(queued, RELOAD_MIN_MS, false), RELOAD_MIN_MS * 2);
    assert.equal(nextReloadDelay(queued, RELOAD_MAX_MS, false), RELOAD_MAX_MS);
    assert.equal(nextReloadDelay(queued, 60000, true), RELOAD_MIN_MS);
    assert.equal(nextReloadDelay([doc()], RELOAD_MIN_MS, true), null);
    assert.equal(nextReloadDelay([doc({ read_status: 'processing', stale: true })], RELOAD_MIN_MS, false), null);
});

test('«read again» for the month takes the unread and the stuck, not the hopeless nor the excluded', () => {
    const docs = [
        doc({ id: 1, read_status: 'failed', read_error: 'Sem texto' }),
        doc({ id: 2, read_status: 'failed', read_error: 'O ficheiro está vazio.', not_retryable: true }),
        doc({ id: 3, read_status: 'processing', stale: true }),
        doc({ id: 4, read_status: 'pending' }),
        doc({ id: 5, read_status: 'failed', excluded: true }),
        doc({ id: 6 }),
    ];
    assert.deepEqual(retryable(docs).map((d) => d.id), [1, 3]);
});

test('month input, dates and sizes', () => {
    assert.deepEqual(parseMonthInput('2026-09'), { year: 2026, month: 9 });
    assert.equal(parseMonthInput('2026-13'), null);
    assert.equal(parseMonthInput(''), null);
    assert.equal(monthInputValue(2026, 9), '2026-09');
    assert.equal(dateLabel('2026-09-03'), '03/09/2026');
    assert.equal(dateLabel(null), '—');
    assert.equal(sizeLabel(0), 'vazio');
    assert.equal(sizeLabel(2048), '2 KB');
    assert.equal(sizeLabel(1.5 * 1024 * 1024), '1,5 MB');
});

// LF-101086 — a página desenha os documentos duas vezes (cartões abaixo de sm,
// tabela a partir de sm; o CSS mostra só um). Conta-se em cada layout, e os
// dois têm de dizer o mesmo.
const layouts = (html) => {
    const cards = html.indexOf('data-layout="cards"');
    const table = html.indexOf('data-layout="table"');
    assert.ok(cards >= 0 && table > cards, 'cartões e tabela desenhados');
    return { cards: plain(html.slice(cards, table)), table: plain(html.slice(table, html.indexOf('</table>', table))) };
};
const countInBoth = (html, re) => {
    const { cards, table } = layouts(html);
    const n = (t) => (t.match(re) ?? []).length;
    assert.equal(n(cards), n(table), `mesmo número de ${re} nos cartões e na tabela`);
    return n(table);
};

const Month = await loadPage('Accounting/Month.jsx', { stubModal: true, aliases: { '@/Layouts/AuthenticatedLayout': layoutStub } });
const Index = await loadPage('Accounting/Index.jsx', { aliases: { '@/Layouts/AuthenticatedLayout': layoutStub } });

const monthProps = (extra = {}) => ({
    auth: { user: { id: 1 } },
    period: { year: 2026, month: 9, label: 'Setembro 2026', previous: { year: 2026, month: 8 }, next: { year: 2026, month: 10 } },
    documents: [
        doc(),
        doc({ id: 2, source: 'commission_receipt', agent: 'Agente Sintético', original_name: 'recibo.pdf', entity_name: null, total: null, vat: null, doc_type: null, read_status: 'failed', read_error: 'Não foi possível ler texto do documento (nem por OCR).' }),
        doc({ id: 3, original_name: 'cliente.pdf', direction: 'receita', entity_name: 'Cliente Sintético', total: '250.00', vat: null, excluded: true }),
    ],
    checks: [
        { kind: 'duplicate', message: 'Ficheiros iguais: «a.pdf», «b.pdf».', document_ids: [1, 3] },
        { kind: 'missing_recurring', message: 'No mês anterior havia documentos de entidades que ainda não aparecem neste: Seguradora.', document_ids: [] },
    ],
    totals: { out: 1234.5, in: 0, profit: -1234.5 },
    types: { fatura: 'Fatura', outro: 'Outro' },
    directions: { despesa: 'Despesa', receita: 'Receita' },
    maxFiles: 60,
    aiConfigured: true,
    ...extra,
});

test('the month page shows totals, checks, unread reasons, the agent receipt and export links', () => {
    const html = renderPage(Month, monthProps());
    const text = plain(html);
    assert.match(text, /Setembro 2026/);
    assert.match(text, /Saídas 1\.234,50 €/);
    assert.match(text, /Lucro -1\.234,50 €/);
    assert.match(text, /Ficheiros iguais: «a\.pdf», «b\.pdf»\./);
    assert.match(text, /Seguradora/);
    assert.match(text, /Por ler Não foi possível ler texto do documento \(nem por OCR\)\./);
    assert.match(text, /Recibo do agente Agente Sintético \(na plataforma\)/);
    assert.match(text, /Excluído do pacote/);
    assert.match(html, /href="\/__route__\/accounting\.export\.zip"/);
    assert.match(html, /href="\/__route__\/accounting\.export\.xlsx"/);
    // O recibo do agente não se apaga daqui (exclui-se); o carregado sim.
    assert.equal(countInBoth(html, /Apagar/g), 2);
    assert.match(text, /Incluir/);
    assert.doesNotMatch(text, /não está configurada/);
});

test('the ZIP summary counts what goes in (not excluded, not awaiting confirmation) and how many are still unread', () => {
    const docs = [
        doc(),
        doc({ id: 2, read_status: 'failed' }),
        doc({ id: 3, excluded: true, read_status: 'queued' }),
        doc({ id: 4, email: { status: 'pending' } }),
        doc({ id: 5, email: { status: 'confirmed' }, read_status: 'queued' }),
        doc({ id: 6, email: { status: null } }),
    ];
    // Como scopeIncluded: email_status nulo também entra.
    assert.deepEqual(zipSummary(docs), { included: 4, unread: 2 });
    const many = zipSummaryText({ included: 3, unread: 2 });
    assert.match(many.contents, /Excel do mês e os 3 documentos incluídos/);
    assert.match(many.warning, /^2 ainda por ler: saem com o nome original/);
    const one = zipSummaryText({ included: 1, unread: 1 });
    assert.match(one.contents, /e o documento incluído/);
    assert.match(one.warning, /^1 ainda por ler: sai /);
    assert.equal(zipSummaryText({ included: 2, unread: 0 }).warning, null);
    assert.match(zipSummaryText({ included: 0, unread: 0 }).contents, /só o Excel do mês/);
});

test('the month page says what the ZIP carries and warns about the unread ones', () => {
    const html = renderPage(Month, monthProps());
    assert.match(html, /data-testid="zip-summary"/);
    const text = plain(html);
    // doc 1 (lido) e doc 2 (por ler) entram; doc 3 está excluído.
    assert.match(text, /O ZIP leva o Excel do mês e os 2 documentos incluídos/);
    assert.match(text, /1 ainda por ler: sai com o nome original e sem valores no Excel/);
    const allRead = plain(renderPage(Month, monthProps({ documents: [doc()] })));
    assert.match(allRead, /e o documento incluído/);
    assert.doesNotMatch(allRead, /ainda por ler/);
});

test('the month page offers «read again» for the unread, shows the AI pause and a withdrawn receipt', () => {
    const props = monthProps({
        aiPaused: true,
        documents: [
            doc({ id: 1, read_status: 'failed', read_error: 'Sem texto' }),
            doc({ id: 2, read_status: 'processing', stale: true }),
            doc({ id: 3, source: 'commission_receipt', agent: 'Agente Sintético', excluded: true, withdrawn: true, not_retryable: true,
                read_error: 'O agente retirou este recibo da plataforma.' }),
        ],
        checks: [{ kind: 'missing_file', message: 'Ficheiros que já não estão no servidor (o ZIP sai sem eles): «x.pdf».', document_ids: [1] }],
    });
    const html = renderPage(Month, props);
    const text = plain(html);
    assert.match(text, /Ler outra vez os por ler \(2\)/);
    assert.match(text, /a leitura está em pausa/);
    assert.match(text, /Parado/);
    assert.match(text, /Recibo retirado pelo agente — fora do pacote/);
    assert.match(text, /o ZIP sai sem eles/);
    // O retirado não tem «Incluir» nem «Ler outra vez»: só os outros dois têm o botão.
    assert.doesNotMatch(text, /Incluir/);
    assert.equal(countInBoth(html, /Ler outra vez(?! os)/g), 2);

    const quiet = plain(renderPage(Month, monthProps({ aiPaused: false, documents: [doc()] })));
    assert.doesNotMatch(quiet, /Ler outra vez os por ler/);
    assert.doesNotMatch(quiet, /em pausa/);
});

test('without AI configured the page says the fields are filled by hand; an empty month says so', () => {
    const text = plain(renderPage(Month, monthProps({ aiConfigured: false, documents: [], checks: [] })));
    assert.match(text, /A leitura por IA não está configurada/);
    assert.match(text, /Ainda não há documentos neste mês/);
    assert.match(text, /Nada a assinalar/);
});

// LF-1657 — documentos captados das caixas de email.
test('the email origin names sender, subject and date, and survives missing parts', () => {
    assert.equal(emailOrigin({ from: 'faturas@fornecedor.test', subject: 'Fatura 12', received_at: '2026-09-03 10:00' }),
        'Da caixa de email: faturas@fornecedor.test — «Fatura 12» (03/09/2026)');
    assert.equal(emailOrigin({ from: null, subject: null, received_at: null }), 'Da caixa de email: remetente desconhecido');
    assert.equal(emailOrigin(null), '');
});

test('a captured document awaiting confirmation offers Confirm and Reject, a confirmed one only Reject, neither Delete', () => {
    const email = (status) => ({ status, from: 'faturas@fornecedor.test', subject: 'Fatura setembro', received_at: '2026-09-03 10:00' });
    const html = renderPage(Month, monthProps({
        documents: [
            doc({ id: 1, source: 'email', original_name: 'fatura-email.pdf', email: email('pending') }),
            doc({ id: 2, source: 'email', original_name: 'confirmada.pdf', email: email('confirmed') }),
        ],
        checks: [{ kind: 'to_confirm', message: '1 documento da caixa de email por confirmar (só entram nos totais e na exportação depois de confirmados): «fatura-email.pdf».', document_ids: [1] }],
    }));
    const text = plain(html);
    assert.match(text, /Da caixa de email: faturas@fornecedor\.test — «Fatura setembro» \(03\/09\/2026\)/);
    assert.equal(countInBoth(html, /Por confirmar/g), 1);
    assert.equal(countInBoth(html, /Confirmar(?!\w)/g), 1);
    assert.equal(countInBoth(html, /Rejeitar/g), 2);
    assert.doesNotMatch(text, /Apagar/);
    assert.match(text, /por confirmar \(só entram nos totais/);
});

test('the index lists the months with their unread count', () => {
    const text = plain(renderPage(Index, {
        auth: { user: { id: 1 } },
        months: [{ year: 2026, month: 10, label: 'Outubro 2026', documents: 1, unread: 0 }, { year: 2026, month: 9, label: 'Setembro 2026', documents: 42, unread: 7, to_confirm: 3 }],
        maxFiles: 60,
    }));
    assert.match(text, /Outubro 2026 1 documento/);
    assert.match(text, /Setembro 2026 42 documentos · 7 por ler · 3 da caixa de email por confirmar/);
    assert.doesNotMatch(text, /Outubro 2026 1 documento ·/);
});

test('the homepage card is drawn only when routeAccess.accounting is true', async () => {
    for (const allowed of [true, false]) {
        const Card = await loadComponent('Components/Homepage/ResponsibilityCards/Accounting.jsx', {
            inertiaStub: `export const Link = ({ children }) => children ?? null; export const usePage = () => ({ props: { routeAccess: { accounting: ${allowed} } } });`,
        });
        const text = plain(renderPage(Card, {}));
        if (allowed) assert.match(text, /Contabilidade/);
        else assert.equal(text, '');
    }
});

// ---- Vitor 10/11 (FAIL do #949) ----

test('a refused upload shows its reason on the month page and on the index (flash drawn by the page)', async () => {
    // O Inertia 1.x não dispara `navigate` quando o redirect volta ao MESMO URL
    // (setPage com replace), e é do `navigate` que sai o toast global do flash:
    // o «Não aceites: …» do servidor nunca aparecia. A página desenha-o.
    const reason = 'Não aceites: notas.txt: Tipo de ficheiro não aceite (só PDF, JPG ou PNG).';
    const month = plain(renderPage(Month, monthProps({ flash: { error: reason } })));
    assert.match(month, /Não aceites: notas\.txt: Tipo de ficheiro não aceite/);
    const html = renderPage(Month, monthProps({ flash: { warning: '1 documento carregado. Não aceites: x.txt: tipo' } }));
    assert.match(html, /role="alert"/);
    assert.match(plain(html), /1 documento carregado\. Não aceites: x\.txt/);
    assert.match(plain(renderPage(Month, monthProps({ flash: { success: '2 documentos carregados.' } }))), /2 documentos carregados\./);
    assert.doesNotMatch(plain(renderPage(Month, monthProps({ flash: {} }))), /Não aceites/);

    const index = plain(renderPage(Index, { auth: { user: { id: 1 } }, months: [], maxFiles: 60, flash: { error: reason } }));
    assert.match(index, /Não aceites: notas\.txt/);

    // Desenhado pela página: o toast global não o repete quando o `navigate` dispara.
    const { INLINE_FLASH, globalFlashToasts } = await import('../../resources/js/lib/flashToast.js');
    for (const page of ['Accounting/Index', 'Accounting/Month']) {
        assert.deepEqual([...INLINE_FLASH[page]].sort(), ['error', 'success', 'warning']);
        assert.deepEqual(globalFlashToasts({ component: page, props: { flash: { error: reason, success: 'x', warning: 'y' } } }), []);
    }
});

test('the auto-refresh keeps polling when a poll returns the same read states (backing off), and stops when nothing is busy', async () => {
    const { createAutoReload } = await import('../../resources/js/lib/accounting.js');
    const timers = [];
    const cancelled = [];
    let reloads = 0;
    const auto = createAutoReload({
        schedule: (fn, ms) => { timers.push({ fn, ms }); return timers.length; },
        cancel: (id) => cancelled.push(id),
        reload: () => { reloads++; },
    });
    const queued = () => [doc({ id: 1, read_status: 'pending' }), doc({ id: 2 })];

    assert.equal(auto.onProps(queued(), true), RELOAD_MIN_MS);
    timers.at(-1).fn();
    assert.equal(reloads, 1);
    // A recarga volta com os MESMOS estados (array novo, igual): agenda outra, mais devagar.
    assert.equal(auto.onProps(queued(), true), RELOAD_MIN_MS * 2);
    assert.equal(auto.onProps(queued(), true), RELOAD_MIN_MS * 4);
    assert.equal(timers.length, 3);
    // Progresso: volta aos 15 s.
    assert.equal(auto.onProps([doc({ id: 1, read_status: 'processing' }), doc({ id: 2 })], true), RELOAD_MIN_MS);
    // Uma resposta nova cancela o temporizador anterior (nunca dois em paralelo).
    assert.deepEqual(cancelled, [1, 2, 3]);
    // Nada em curso, ou sem IA: pára.
    assert.equal(auto.onProps([doc()], true), null);
    assert.equal(auto.onProps(queued(), false), null);
    assert.equal(timers.length, 4);
    auto.stop();

    // A página chama-o a cada resposta (dependência `documents`, um array novo
    // em cada recarga), não só quando o progressKey muda — era isso que parava.
    const { readFileSync } = await import('node:fs');
    const source = readFileSync(new URL('../../resources/js/Pages/Accounting/Month.jsx', import.meta.url), 'utf8');
    assert.match(source, /onProps\(documents, aiConfigured\);?\s*\}, \[documents, aiConfigured\]\)/);
    assert.doesNotMatch(source, /\}, \[key, aiConfigured\]\)/);
});

// ---- LF-101086 — contabilidade a 390 px ----

test('below sm the documents are cards and from sm a table, with the same data, selection and actions', () => {
    const html = renderPage(Month, monthProps());
    assert.match(html, /data-layout="cards" class="sm:hidden/);
    assert.match(html, /data-layout="table" class="hidden sm:block/);
    const { cards, table } = layouts(html);
    for (const t of [cards, table]) {
        assert.match(t, /Fornecedor Sintético|Cliente Sintético/);
        assert.match(t, /Recibo do agente Agente Sintético/);
        assert.match(t, /250,00 €/);
        assert.match(t, /Por ler Não foi possível ler texto/);
    }
    assert.match(cards, /Saída .* Entrada .* IVA/);
    // A seleção: uma checkbox por documento em cada layout, com nome acessível.
    const boxes = (part) => (part.match(/type="checkbox" aria-label="Selecionar [^"]+"/g) ?? []).length;
    const split = html.indexOf('data-layout="table"');
    assert.equal(boxes(html.slice(0, split)), 3);
    assert.equal(boxes(html.slice(split)), 3);
    assert.equal(countInBoth(html, /Corrigir/g), 3);
    // A ligação para o ficheiro existe nos dois.
    assert.equal((html.match(/href="\/__route__\/accounting\.file"/g) ?? []).length, 6);
});

test('the controls named in the audit have a 44 × 44 px hit area and «Apagar» sits apart from «Excluir»', async () => {
    // O stub por omissão do Link não desenha o <a>: aqui desenha, com a classe.
    const { readFileSync } = await import('node:fs');
    const stub = readFileSync(new URL('./renderPage.mjs', import.meta.url), 'utf8').match(/const INERTIA_STUB = `([\s\S]*?)`;/)[1]
        .replace('export const Link = ({ children }) => children ?? null;',
            "import { createElement } from 'react'; export const Link = ({ children, href, className }) => createElement('a', { href, className }, children);");
    const WithLinks = await loadPage('Accounting/Month.jsx', { stubModal: true, inertiaStub: stub, aliases: { '@/Layouts/AuthenticatedLayout': layoutStub } });
    const html = renderPage(WithLinks, monthProps());
    const touch = /min-h-11 min-w-11/;
    for (const label of ['← Todos os meses', '← Mês anterior', 'Mês seguinte →', 'Corrigir', 'Excluir', 'Apagar']) {
        const at = html.indexOf(`>${label}<`);
        assert.ok(at > 0, label);
        const open = html.lastIndexOf('<', at);
        assert.match(html.slice(open, at), touch, `${label} sem área de 44 px`);
    }
    // A checkbox mantém o tamanho, dentro de um label de 44 × 44 px.
    assert.match(html, /<label class="[^"]*min-h-11 min-w-11[^"]*"><input type="checkbox" aria-label="Selecionar /);
    // Separador visível antes de «Apagar».
    assert.match(html, /border-s border-neutral-300"><button[^>]*>Apagar</);
});

test('an empty month still says it has no documents, without cards or table', () => {
    const html = renderPage(Month, monthProps({ documents: [] }));
    assert.match(plain(html), /Ainda não há documentos neste mês/);
    assert.doesNotMatch(html, /data-layout=/);
});
