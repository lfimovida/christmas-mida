// LF-1772 (fatia 2) — página pública do consentimento de gravação.
// Prova: pendente = autorizar ou «Não autorizo»; dado = só retirar; retirado =
// pode voltar a autorizar; nunca mostra nome, registo nem reunião.
// Correr: `node tests/js/teamRecordingConsent.test.mjs`.
import assert from 'node:assert';
import { loadModule, renderPage } from './renderPage.mjs';

let passed = 0;
async function test(name, fn) {
    await fn();
    passed++;
    console.log('  ok -', name);
}

const Page = (await loadModule('Pages/Public/TeamRecordingConsent.jsx')).default;
const token = 'a'.repeat(64);

await test('pendente: caixa de autorização, «Autorizo a gravação» desligado sem a caixa, e «Não autorizo»', () => {
    const html = renderPage(Page, { token, state: 'pending' });
    assert.ok(html.includes('data-state="pending"'), html);
    assert.ok(html.includes('Autorizo que a Mida grave e transcreva'), html);
    assert.ok(/<button[^>]*type="submit"[^>]*disabled=""/.test(html), html);
    assert.ok(/>\s*Não autorizo\s*<\/button>/.test(html), html);
    assert.ok(!html.includes('Retirar a autorização'), html);
});

await test('dado: mostra a data e só oferece retirar', () => {
    const html = renderPage(Page, { token, state: 'given', acceptedAt: '2026-07-01T08:30:00Z' });
    assert.ok(html.includes('Autorizou a gravação'), html);
    assert.ok(html.includes('01/07/2026') && html.includes('09:30'), html);
    assert.ok(html.includes('Retirar a autorização'), html);
    assert.ok(!html.includes('Autorizo que a Mida grave'), html);
});

// #1247 validation: having said yes and then taken it back is a withdrawal,
// told as one («Retirou…», like the other public pages' «Retirado em …»), never
// «Não autorizou».
await test('retirado: «Retirou a autorização em …», a Mida não entra neste processo, pode voltar a autorizar', () => {
    const html = renderPage(Page, { token, state: 'withdrawn', subjectLabel: 'este processo', withdrawnAt: '2026-07-02T10:00:00Z' });
    assert.ok(html.includes('Retirou a autorização em 02/07/2026'), html);
    assert.ok(!html.includes('Não autorizou'), html);
    assert.ok(html.includes('A Mida não entra nas reuniões deste processo'), html);
    assert.ok(html.includes('Autorizo que a Mida grave'), html);
    assert.ok(!/>\s*Não autorizo\s*<\/button>/.test(html), html);
});

await test('recusado (nunca autorizou): «Não autorizou a gravação», nunca «Retirou»', () => {
    const html = renderPage(Page, { token, state: 'refused', subjectLabel: 'esta apólice', withdrawnAt: '2026-07-02T10:00:00Z' });
    assert.ok(html.includes('Não autorizou a gravação'), html);
    assert.ok(!html.includes('Retirou'), html);
    assert.ok(html.includes('A Mida não entra nas reuniões desta apólice'), html);
    assert.ok(html.includes('Autorizo que a Mida grave'), html);
});

// #1247 validation: the consent is per record, so the text says so.
await test('o texto diz o âmbito: as reuniões sobre este processo / esta apólice', () => {
    const proc = renderPage(Page, { token, state: 'pending', subjectLabel: 'este processo' });
    assert.ok(proc.includes('reuniões que marcarmos consigo sobre este processo'), proc);
    assert.ok(proc.includes('as reuniões com o Grupo L&amp;F sobre este processo'), proc);
    const pol = renderPage(Page, { token, state: 'pending', subjectLabel: 'esta apólice' });
    assert.ok(pol.includes('sobre esta apólice'), pol);
});

// #1247 validation: after any answer the «Autorizo…» box starts empty again, so
// a stray tap after withdrawing cannot re-authorise.
await test('depois de cada resposta a caixa volta vazia', async () => {
    const src = (await import('node:fs')).readFileSync(new URL('../../resources/js/Pages/Public/TeamRecordingConsent.jsx', import.meta.url), 'utf8');
    assert.ok(/onSuccess:\s*\(\)\s*=>\s*reset\("confirmed"\)/.test(src), 'reset after accept/withdraw');
    assert.ok(/useEffect\(\(\)\s*=>\s*\{\s*reset\("confirmed"\);\s*\},\s*\[state\]\)/.test(src), 'reset when the state changes');
    assert.ok(/post\(route\("public\.team-recording-consent\.accept"[^)]*\),\s*done\)/.test(src) && /post\(route\("public\.team-recording-consent\.withdraw"[^)]*\),\s*done\)/.test(src), 'both answers use it');
});

console.log(`${passed} passed`);
