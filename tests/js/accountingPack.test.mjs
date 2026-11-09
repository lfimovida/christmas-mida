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
    anyBusy, changedFields, dateLabel, monthInputValue, parseMonthInput, readStatus, sizeLabel,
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
    assert.equal((text.match(/Apagar/g) ?? []).length, 2);
    assert.match(text, /Incluir/);
    assert.doesNotMatch(text, /não está configurada/);
});

test('without AI configured the page says the fields are filled by hand; an empty month says so', () => {
    const text = plain(renderPage(Month, monthProps({ aiConfigured: false, documents: [], checks: [] })));
    assert.match(text, /A leitura por IA não está configurada/);
    assert.match(text, /Ainda não há documentos neste mês/);
    assert.match(text, /Nada a assinalar/);
});

test('the index lists the months with their unread count', () => {
    const text = plain(renderPage(Index, {
        auth: { user: { id: 1 } },
        months: [{ year: 2026, month: 10, label: 'Outubro 2026', documents: 1, unread: 0 }, { year: 2026, month: 9, label: 'Setembro 2026', documents: 42, unread: 7 }],
        maxFiles: 60,
    }));
    assert.match(text, /Outubro 2026 1 documento/);
    assert.match(text, /Setembro 2026 42 documentos · 7 por ler/);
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
