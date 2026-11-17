// LF-100373: a timeline do detalhe pede-se pela chave do URL (número), não pelo
// id: com ids a chegar a 5001, o id de um processo pode ser o número de outro.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const detail = readFileSync('resources/js/Pages/ProcessManagement/Detail.jsx', 'utf8');
const timeline = readFileSync('resources/js/Components/ProcessManagement/ProcessTimeline.jsx', 'utf8');

test('Detail passa a chave do URL à ProcessTimeline', () => {
    assert.match(detail, /<ProcessTimeline[^>]*?detailKey=\{proposal\?\.number \|\| proposal\?\.id\}/s);
});

test('ProcessTimeline pede a rota process.timeline pela chave, com o id só de recurso', () => {
    assert.match(timeline, /route\("process\.timeline", \{ processId: detailKey \|\| proposalId \}\)/);
});

test('as ligações «mesmo telefone, outros processos» usam a chave crua, não a etiqueta', () => {
    const links = detail.match(/creditRoute\("process\.detail", \{ processId: [^}]*\}\)/g) || [];
    assert.equal(links.filter((l) => l.includes('p.key')).length, 2);
    assert.ok(!links.some((l) => l.includes('p.number')), 'p.number é a etiqueta «N° GC …»');
});

test('o polling do estado ao vivo também usa a chave do URL, não o id', () => {
    assert.match(detail, /useLiveProcessState\(\{\s*processId: proposal\?\.number \|\| proposal\?\.id \|\| processId,/);
    assert.ok(!/useLiveProcessState\(\{\s*processId: proposal\?\.id/.test(detail));
});
