// LF-1772 (fatia 2) — página pública do consentimento de gravação.
// Prova: pendente = autorizar ou «Não autorizo»; dado = só retirar; retirado =
// pode voltar a autorizar; nunca mostra nome, registo nem reunião.
// Correr: `node tests/js/teamRecordingConsent.test.mjs`.
import assert from 'node:assert';
import { loadModule, renderPage } from './renderPage.mjs';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

const Page = (await loadModule('Pages/Public/TeamRecordingConsent.jsx')).default;
const token = 'a'.repeat(64);

test('pendente: caixa de autorização, «Autorizo a gravação» desligado sem a caixa, e «Não autorizo»', () => {
    const html = renderPage(Page, { token, state: 'pending' });
    assert.ok(html.includes('data-state="pending"'), html);
    assert.ok(html.includes('Autorizo que a Mida grave e transcreva'), html);
    assert.ok(/<button[^>]*type="submit"[^>]*disabled=""/.test(html), html);
    assert.ok(/>\s*Não autorizo\s*<\/button>/.test(html), html);
    assert.ok(!html.includes('Retirar a autorização'), html);
});

test('dado: mostra a data e só oferece retirar', () => {
    const html = renderPage(Page, { token, state: 'given', acceptedAt: '2026-07-01T08:30:00Z' });
    assert.ok(html.includes('Autorizou a gravação'), html);
    assert.ok(html.includes('01/07/2026') && html.includes('09:30'), html);
    assert.ok(html.includes('Retirar a autorização'), html);
    assert.ok(!html.includes('Autorizo que a Mida grave'), html);
});

test('retirado: diz que a Mida não entra e deixa voltar a autorizar, sem «Não autorizo»', () => {
    const html = renderPage(Page, { token, state: 'withdrawn', withdrawnAt: '2026-07-02T10:00:00Z' });
    assert.ok(html.includes('A Mida não entra nas suas reuniões'), html);
    assert.ok(html.includes('Autorizo que a Mida grave'), html);
    assert.ok(!/>\s*Não autorizo\s*<\/button>/.test(html), html);
});

console.log(`${passed} passed`);
