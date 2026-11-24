import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

import { toastTiming, TOAST_MIN_MS, TOAST_MAX_MS } from '../../resources/js/lib/flashToast.js';

/**
 * LF-100848 — avisos e erros ficam o tempo de serem lidos.
 * Antes: o <Toaster /> não tinha `duration` e tudo fechava aos 4 s do sonner,
 * incluindo avisos do servidor com ~250 caracteres e uma ação no fim.
 */
const LONG_WARNING = 'Titular atualizado e links anteriores desativados, mas o email com o novo link de retirada do RGPD não saiu: o cliente não tem esse link até ao próximo email do processo. Verifique as Definições de Email e avise o cliente.';

test('um aviso longo do servidor fica mais de 4 s, com botão de fechar', () => {
    const t = toastTiming({ type: 'warning', message: LONG_WARNING });
    assert.ok(t.duration >= 14000, `~250 caracteres precisam de ~15 s, deu ${t.duration}`);
    assert.ok(t.duration <= TOAST_MAX_MS);
    assert.equal(t.closeButton, true);
});

test('a descrição também conta para o tempo de leitura', () => {
    const only = toastTiming({ type: 'warning', message: 'Atenção: 2 processos a decorrer passam a usar esta lista.' });
    const withDesc = toastTiming({ type: 'warning', message: 'Atenção: 2 processos a decorrer passam a usar esta lista.', description: 'Lista de documentos guardada.' });
    assert.ok(withDesc.duration > only.duration);
});

test('erros curtos ficam pelo menos o mínimo, e com fechar', () => {
    const t = toastTiming({ type: 'error', message: 'Erro.' });
    assert.equal(t.duration, TOAST_MIN_MS);
    assert.equal(t.closeButton, true);
});

test('nada fica mais do que o máximo sem ação', () => {
    assert.equal(toastTiming({ type: 'error', message: 'x'.repeat(5000) }).duration, TOAST_MAX_MS);
});

test('com um botão de ação o toast fica até ser fechado', () => {
    const t = toastTiming({ type: 'warning', message: 'Sem ligação.', action: { label: 'Tentar novamente', onClick() {} } });
    assert.equal(t.duration, Infinity);
    assert.equal(t.closeButton, true);
});

test('sucesso e info ficam como estavam (4 s do sonner, sem fechar)', () => {
    for (const type of ['success', 'info']) {
        const t = toastTiming({ type, message: LONG_WARNING });
        assert.equal(t.duration, undefined, type);
        assert.equal(t.closeButton, undefined, type);
    }
});

test('quem pede uma duração ganha (incluindo Infinity e 0 de fechar)', () => {
    assert.deepEqual(toastTiming({ type: 'warning', message: LONG_WARNING, duration: 3000 }), { duration: 3000, closeButton: undefined });
    assert.equal(toastTiming({ type: 'error', message: 'x', duration: Infinity }).duration, Infinity);
    assert.equal(toastTiming({ type: 'error', message: 'x', closeButton: false }).closeButton, false);
});

test('título em JSX (não texto) conta como curto, não rebenta', () => {
    assert.equal(toastTiming({ type: 'warning', message: { $$typeof: 'react' } }).duration, TOAST_MIN_MS);
});

test('o renderToast aplica a regra e o «×» tem estilo e nome', () => {
    const src = readFileSync(new URL('../../resources/js/Components/toast.jsx', import.meta.url), 'utf8');
    assert.match(src, /toastTiming\(\{ type, message, description, action, duration: askedDuration, closeButton: askedClose \}\)/);
    assert.equal((src.match(/closeButton: CLOSE_BUTTON_CLASSES/g) || []).length, 4, 'os 4 tipos de toast');
    const app = readFileSync(new URL('../../resources/js/app.jsx', import.meta.url), 'utf8');
    assert.match(app, /closeButtonAriaLabel: 'Fechar aviso'/);
});
