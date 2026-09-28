import test from 'node:test';
import assert from 'node:assert/strict';

import { flashToastPayload as toastFlash } from '../../resources/js/lib/flashToast.js';

/**
 * A regra de qual toast sai do `flash` do servidor — LF-100242.
 *
 * Importa a função REAL (`resources/js/lib/flashToast.js`), não uma cópia: é
 * por isso que ela vive fora do `Components/toast.jsx`, que arrasta `sonner` e
 * JSX e não se carregaria aqui.
 *
 * Esta regra já falhou duas vezes em revisão — um aviso composto no servidor
 * que o ecrã tapava com um toast verde genérico —, e nas duas o código parecia
 * certo em revisão enquanto o utilizador não era avisado de nada.
 */
test('um aviso do servidor nunca sai como toast verde', () => {
    const out = toastFlash(
        { props: { flash: { success: 'Lista de documentos guardada.', warning: 'Atenção: 2 processos a decorrer passam a usar esta lista.' } } },
        'Lista guardada.'
    );

    assert.equal(out.type, 'warning');
    assert.equal(out.message, 'Atenção: 2 processos a decorrer passam a usar esta lista.');
    // O «guardada» não se perde: fica como subtítulo.
    assert.equal(out.description, 'Lista de documentos guardada.');
});

test('a mensagem do servidor ganha ao texto fixo do cliente', () => {
    const out = toastFlash(
        { props: { flash: { success: 'Etapa atualizada. O processo avançou sozinho até «Marketing do Imóvel».' } } },
        'Etapa atualizada para «Requisição de Documentos do Imóvel».'
    );

    assert.equal(out.type, 'success');
    assert.match(out.message, /avançou sozinho/);
});

test('sem flash nenhum vale o texto do cliente', () => {
    assert.deepEqual(toastFlash({ props: { flash: {} } }, 'Documento carregado.'), {
        type: 'success',
        message: 'Documento carregado.',
    });

    // E nada rebenta quando o Inertia não passa página nenhuma.
    assert.deepEqual(toastFlash(undefined, 'Documento carregado.'), {
        type: 'success',
        message: 'Documento carregado.',
    });
});

test('um aviso sozinho, sem sucesso, cai no texto do cliente como subtítulo', () => {
    const out = toastFlash({ props: { flash: { warning: 'Atenção: 1 processo a decorrer passa a usar esta lista.' } } }, 'Lista guardada.');

    assert.equal(out.type, 'warning');
    assert.equal(out.description, 'Lista guardada.');
});
