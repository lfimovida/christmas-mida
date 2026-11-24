import { test } from 'node:test';
import assert from 'node:assert/strict';
import { normalizeBlock, assembleMinutes } from '../lib/grounded-minutes.js';

test('model output is reduced to clean, bounded fields; malformed items are dropped', () => {
    const out = normalizeBlock({
        resumo: '  Falou-se   da proposta. ',
        decisoes: [{ texto: 'Avançar com a proposta.', instante: '12:30' }, { texto: '' }, 'lixo', { texto: 'Sem hora', instante: 'ontem' }],
        tarefas: [{ tarefa: 'Enviar a proposta', responsavel: ' Ana ', prazo: 'até sexta', instante: '3:05' }, { tarefa: 'Rever', responsavel: 42, prazo: '' }],
        questoes_em_aberto: [{ texto: 'Qual o orçamento?', instante: '20:00' }],
    });
    assert.equal(out.resumo, 'Falou-se da proposta.');
    assert.deepEqual(out.decisoes, [{ texto: 'Avançar com a proposta.', instante: '12:30' }, { texto: 'Sem hora', instante: null }]);
    assert.deepEqual(out.tarefas[0], { tarefa: 'Enviar a proposta', responsavel: 'Ana', prazo: 'até sexta', instante: '3:05' });
    assert.deepEqual(out.tarefas[1], { tarefa: 'Rever', responsavel: null, prazo: null, instante: null });
    assert.equal(out.questoes_em_aberto.length, 1);
});

test('non-object or empty model output yields empty notes instead of throwing', () => {
    for (const bad of [null, undefined, 'x', {}, { decisoes: 'não é lista' }]) {
        const out = normalizeBlock(bad);
        assert.equal(out.resumo, ''); assert.deepEqual([out.decisoes, out.tarefas, out.questoes_em_aberto], [[], [], []]);
    }
});

test('blocks merge in order, items keep their instant, and the ata is flagged for human review', () => {
    const a = normalizeBlock({ resumo: 'Início.', decisoes: [{ texto: 'Decisão A', instante: '01:00' }], tarefas: [{ tarefa: 'Tarefa A', instante: '02:00' }] });
    const b = normalizeBlock({ resumo: 'Fim.', questoes_em_aberto: [{ texto: 'Dúvida B', instante: '40:00' }] });
    const r = assembleMinutes([a, b], { participants: ['Ana'], source: 'fixture', counts: {}, lines: 2 });
    assert.equal(r.resumo, 'Início.\n\nFim.');
    assert.deepEqual(r.decisoes, ['Decisão A (01:00)']);
    assert.deepEqual(r.tarefas, [{ tarefa: 'Tarefa A (02:00)', responsavel: null, prazo: null }]);
    assert.deepEqual(r.questoes_em_aberto, ['Dúvida B (40:00)']);
    assert.equal(r.blocks, 2); assert.equal(r.quality.requiresHumanReview, true);
});

test('«Participante» and Mida are never a task owner (LF-1780)', () => {
    const out = normalizeBlock({ resumo: 'r', decisoes: [], questoes_em_aberto: [], tarefas: [
        { tarefa: 'a', responsavel: 'Participante', prazo: null, instante: '01:00' },
        { tarefa: 'b', responsavel: ' mida ', prazo: null, instante: '01:00' },
        { tarefa: 'c', responsavel: 'Rui', prazo: null, instante: '01:00' },
    ] });
    assert.deepEqual(out.tarefas.map((t) => t.responsavel), [null, null, 'Rui']);
});

test('LF-100897: decisions, tasks and questions come out in transcript order across blocks; untimed items stay with their neighbour', () => {
    const a = normalizeBlock({ resumo: 'A.',
        decisoes: [{ texto: 'D 02:52', instante: '02:52' }, { texto: 'D 03:11', instante: '03:11' }, { texto: 'D 00:55', instante: '00:55' }],
        tarefas: [{ tarefa: 'T 57:21', instante: '57:21' }, { tarefa: 'T sem hora' }, { tarefa: 'T 54:20', instante: '54:20' }],
        questoes_em_aberto: [{ texto: 'Q 11:55', instante: '11:55' }] });
    const b = normalizeBlock({ resumo: 'B.', questoes_em_aberto: [{ texto: 'Q 10:00', instante: '10:00' }, { texto: 'Q 100:05', instante: '100:05' }] });
    const r = assembleMinutes([a, b], { participants: [], source: 'fixture', counts: {}, lines: 0 });
    assert.deepEqual(r.decisoes, ['D 00:55 (00:55)', 'D 02:52 (02:52)', 'D 03:11 (03:11)']);
    assert.deepEqual(r.tarefas.map(t => t.tarefa), ['T 54:20 (54:20)', 'T 57:21 (57:21)', 'T sem hora']);
    assert.deepEqual(r.questoes_em_aberto, ['Q 10:00 (10:00)', 'Q 11:55 (11:55)', 'Q 100:05 (100:05)']);
    assert.equal(r.resumo, 'A.\n\nB.');
});
