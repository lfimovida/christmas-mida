// LF-100401 — a recusa da entrega (fora da janela, já submetido) chega em
// errors.error; a página do teste tem de a mostrar, junto ao botão de submeter.
// Sem isto a tentativa ficava «A submeter...» → nada, sem explicação.
import test from 'node:test';
import assert from 'node:assert';
import { readFileSync } from 'node:fs';

const page = readFileSync(new URL('../../resources/js/Pages/Academy/Trainee/QuizAttempt.jsx', import.meta.url), 'utf8');

test('a página do teste desenha errors.error', () => {
    assert.match(page, /\{errors\.error && \(/, 'errors.error não é desenhado');
    assert.match(page, /\{errors\.error\}/, 'o texto da recusa não é mostrado');
});

test('o aviso fica no bloco do botão de submeter, antes dele', () => {
    const alert = page.indexOf('{errors.error && (');
    const submit = page.indexOf('Submeter Teste de Avaliação');
    const block = page.lastIndexOf('{/* Navigation and Submit */}', submit);
    assert.ok(block !== -1 && alert > block && alert < submit, 'o aviso não está junto ao botão de submeter');
});
