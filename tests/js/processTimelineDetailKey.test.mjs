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
