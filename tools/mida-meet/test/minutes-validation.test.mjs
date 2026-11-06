import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as h from '../test-support/harness.mjs';
import { generateReport } from '../lib/report.js';

let n = 1700;
const lines = [{ rel: 0, end: 5, speaker: 'Ana', text: 'Vamos avançar com a proposta.' }, { rel: 60, end: 65, speaker: 'Rui', text: 'Envio a minuta amanhã.' }];
function sid() {
    const id = h.uuidFor(++n).replaceAll('-', '');
    for (const line of lines) h.lib.store.append(id, 'live.jsonl', line);
    return id;
}
const ok = { resumo: 'Falou-se da proposta.', decisoes: [], tarefas: [], questoes_em_aberto: [] };
const run = (output) => generateReport(sid(), { createdAt: '2026-10-15T09:00:00Z' }, { chat: async () => output });

// Each malformed response must reach the existing recovery path (the generation throws, reportStatus becomes
// "erro: …", automatic and manual retries follow) instead of producing an ata that looks complete.
for (const [label, output] of [
    ['decisoes is a string and tarefas an object (the reported reproduction)', { resumo: 'Tudo correu bem.', decisoes: 'malformado', tarefas: {} }],
    ['a required list is missing', { resumo: 'x', decisoes: [], tarefas: [] }],
    ['a list item is not an object', { ...ok, decisoes: ['avançar'] }],
    ['a decision has no text', { ...ok, decisoes: [{ texto: 42, instante: '00:10' }] }],
    ['a task has no description', { ...ok, tarefas: [{ responsavel: 'Rui', prazo: null, instante: '01:00' }] }],
    ['responsavel is not text', { ...ok, tarefas: [{ tarefa: 'Enviar a minuta', responsavel: { nome: 'Rui' }, instante: '01:00' }] }],
    ['an instant is not mm:ss', { ...ok, decisoes: [{ texto: 'Avançar', instante: 'ontem' }] }],
    ['an instant is outside the block', { ...ok, decisoes: [{ texto: 'Avançar', instante: '45:00' }] }],
    ['an instant does not point at any utterance', { ...ok, questoes_em_aberto: [{ texto: 'Qual o prazo?', instante: '30:00' }] }],
    ['more items than the limit would be silently cut', { ...ok, decisoes: Array.from({ length: 51 }, () => ({ texto: 'x', instante: '00:01' })) }],
]) {
    test(`malformed model output is rejected: ${label}`, async () => {
        await assert.rejects(run(output), /invalid minutes response/);
    });
}

test('genuinely empty lists are valid and still read "Nenhuma identificada."', async () => {
    const report = await run(ok);
    assert.deepEqual([report.decisoes, report.tarefas, report.questoes_em_aberto], [[], [], []]);
    assert.equal(report.resumo, 'Falou-se da proposta.');
    assert.equal(report.quality.requiresHumanReview, true);
});

test('well-formed items with instants near an utterance (or no instant) are accepted', async () => {
    const report = await run({ ...ok,
        decisoes: [{ texto: 'Avançar com a proposta', instante: '00:04' }],
        tarefas: [{ tarefa: 'Enviar a minuta', responsavel: 'Rui', prazo: 'amanhã', instante: '01:03' }, { tarefa: 'Rever', responsavel: null, prazo: null }],
        questoes_em_aberto: [{ texto: 'Qual o orçamento?', instante: null }] });
    assert.deepEqual(report.decisoes, ['Avançar com a proposta (00:04)']);
    assert.equal(report.tarefas.length, 2);
    assert.equal(report.questoes_em_aberto.length, 1);
});
