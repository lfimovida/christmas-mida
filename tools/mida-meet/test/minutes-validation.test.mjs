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

// Review #79 MEDIUM 1: one bad instant used to throw for the whole meeting, and temperature 0 repeats it on every
// retry. Now only that instant is lost: the item, the other instants and the other blocks are kept.
test('a bad instant is dropped (null) and its item kept: not mm:ss, "--:--", outside the block, not near an utterance, not text', async () => {
    const report = await run({ ...ok,
        decisoes: [{ texto: 'Avançar', instante: 'ontem' }, { texto: 'Sem hora', instante: '--:--' }, { texto: 'Válida', instante: '00:04' }],
        tarefas: [{ tarefa: 'Enviar a minuta', responsavel: 'Rui', prazo: 'amanhã', instante: '45:00' }, { tarefa: 'Rever', responsavel: null, prazo: null, instante: 75 }],
        questoes_em_aberto: [{ texto: 'Qual o prazo?', instante: '30:00' }, { texto: 'Qual o orçamento?', instante: { mm: 1 } }] });
    assert.deepEqual(report.decisoes, ['Avançar', 'Sem hora', 'Válida (00:04)']);
    assert.deepEqual(report.tarefas, [{ tarefa: 'Enviar a minuta', responsavel: 'Rui', prazo: 'amanhã' }, { tarefa: 'Rever', responsavel: null, prazo: null }]);
    assert.deepEqual(report.questoes_em_aberto, ['Qual o prazo?', 'Qual o orçamento?']);
    assert.equal(report.quality.requiresHumanReview, true);
});

test('a bad instant in one block leaves the other blocks and their instants intact', async () => {
    const id = h.uuidFor(++n).replaceAll('-', '');
    for (const line of [{ rel: 0, end: 5, speaker: 'Ana', text: 'Primeiro bloco.' }, { rel: 960, end: 965, speaker: 'Rui', text: 'Segundo bloco.' }]) h.lib.store.append(id, 'live.jsonl', line);
    const answers = [
        { resumo: 'Bloco 1.', decisoes: [{ texto: 'Decisão 1', instante: '--:--' }], tarefas: [], questoes_em_aberto: [] },
        { resumo: 'Bloco 2.', decisoes: [{ texto: 'Decisão 2', instante: '16:02' }], tarefas: [{ tarefa: 'Tarefa 2', responsavel: 'Rui', prazo: null, instante: '16:03' }], questoes_em_aberto: [] },
    ];
    let call = 0;
    const report = await generateReport(id, { createdAt: '2026-10-15T09:00:00Z' }, { chat: async () => answers[call++] });
    assert.equal(call, 2);
    assert.equal(report.blocks, 2);
    assert.equal(report.resumo, 'Bloco 1.\n\nBloco 2.');
    assert.deepEqual(report.decisoes, ['Decisão 1', 'Decisão 2 (16:02)']);
    assert.deepEqual(report.tarefas, [{ tarefa: 'Tarefa 2 (16:03)', responsavel: 'Rui', prazo: null }]);
});
