import { test } from 'node:test';
import assert from 'node:assert/strict';
import { validateNotes, assembleMinutes } from '../lib/grounded-minutes.js';

const line = (id, text, extra = {}) => ({ id, text, rel: 10, speaker: 'Francisco', ...extra });
const cite = (s, extra = {}) => ({ linha: s.id, citacao: s.text, ...extra });
test('rewritten quotes, invented decisions and unrelated evidence IDs are rejected', () => {
    const s = line('L1', 'Na segunda-feira vamos rever a proposta e definir os próximos passos.');
    const out = validateNotes({ decisoes: [cite(s, { citacao: 'Resolver o projeto na segunda-feira.' }), { linha: 'L99', citacao: s.text }, cite(s)] }, [s]);
    assert.equal(out.decisoes.length, 0);
    assert.equal(out.rejected, 3);
    assert.equal(out.questoes_em_aberto[0].citacao, s.text);
});
test('quotes must include negation and decisions cannot be made by the assistant', () => {
    const s = line('L1', 'Não decidimos criar o projeto.'), bot = line('L2', 'Decidimos criar o projeto.', { mida: true });
    const out = validateNotes({ decisoes: [cite(s), cite(s, { citacao: 'decidimos criar o projeto.' }), cite(bot)] }, [s, bot]);
    assert.equal(out.decisoes.length, 0); assert.equal(out.rejected, 3);
});
test('explicit decision is retained, with its original spelling and full evidence', () => {
    const s = line('L1', 'Decidimos criar o projeto Auraora.');
    const out = validateNotes({ decisoes: [cite(s)] }, [s]);
    assert.equal(out.decisoes[0].citacao, s.text);
    assert.equal(out.decisoes[0].linha, 'L1');
});
test('task owner must be explicit subject; date conversion and substring guesses are rejected', () => {
    const s = line('L1', 'O Francisco prepara a proposta até sexta-feira.');
    const out = validateNotes({ tarefas: [cite(s, { responsavel: 'Francisco', prazo: 'até sexta-feira' })] }, [s]);
    assert.equal(out.tarefas[0].responsavel, 'Francisco');
    assert.equal(out.tarefas[0].prazo, 'até sexta-feira');
    const wrong = validateNotes({ tarefas: [cite(s, { responsavel: 'Francis', prazo: '23/10/2026' })] }, [s]);
    assert.equal(wrong.tarefas[0].responsavel, null); assert.equal(wrong.tarefas[0].prazo, null);
    const recipient = line('L2', 'Vamos enviar a proposta à Ana até sexta-feira.');
    assert.equal(validateNotes({ tarefas: [cite(recipient, { responsavel: 'Ana' })] }, [recipient]).tarefas[0].responsavel, null);
});
test('deterministic merge keeps early and late evidence and declares recognition limitations', () => {
    const a = line('L1', 'Tema do início.'), b = line('L99', 'Tema do fim.');
    const report = assembleMinutes([validateNotes({ temas: [cite(a)] }, [a]), validateNotes({ temas: [cite(b)] }, [b])], { participants: ['Francisco'], source: 'fixture', counts: {}, lines: 2 });
    assert.match(report.resumo, /Tema do início/); assert.match(report.resumo, /Tema do fim/);
    assert.equal(report.quality.requiresHumanReview, true); assert.equal(report.blocks, 2);
});
