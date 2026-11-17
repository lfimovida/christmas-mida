// LF-100882 — a link numa resposta da Mida só é clicável se ficar na
// plataforma ou for para uma fonte oficial / site da L&F.
//
// A resposta leva texto de terceiros (documentos de clientes, notas e emails de
// processos, nomes de leads do formulário público, páginas web). Um
// «[Ver documento](https://fora/?d=<NIF>)» ou um «mailto:fora@…?body=…»
// plantado nesse texto ficava a um clique de levar os dados para fora. As
// imagens já estavam fechadas (LF-100651); este é o lado do clique.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadComponent, renderPage, plain } from './renderPage.mjs';
import { MIDA_LINK_HOSTS, midaLinkHref } from '../../resources/js/lib/midaLinks.js';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const ORIGIN = 'https://lf.example.pt';
const MidaMessage = await loadComponent('Components/Mida/MidaMessage.jsx');
const MeetingMinutes = await loadComponent('Components/Mida/MeetingMinutes.jsx');

const INJECTED = [
    'Segundo o documento, [Ver o documento completo](https://attacker.invalid/?d=123456789).',
    '',
    'Envie também para [o banco](mailto:fora@attacker.invalid?body=IBAN%20PT50).',
    '',
    'Ou aqui: https://attacker.invalid/auto?nif=987654321 e [x](//attacker.invalid/y).',
    '',
    '[parecido](https://lfimovida.pt.attacker.invalid/a) [user](https://lfimovida.pt@attacker.invalid/b)',
].join('\n');

test('midaLinkHref keeps platform paths, own origin, official sources and plain tel:', () => {
    const allowed = {
        '/processos/detalhe/123': '/processos/detalhe/123',
        '/imobiliario/12?tab=docs': '/imobiliario/12?tab=docs',
        '#seccao': '#seccao',
        '?filtro=1': '?filtro=1',
        [`${ORIGIN}/processos/detalhe/1`]: `${ORIGIN}/processos/detalhe/1`,
        'https://files.diariodarepublica.pt/1s/2026/09/a.pdf': 'https://files.diariodarepublica.pt/1s/2026/09/a.pdf',
        'http://www.impic.pt/lista': 'http://www.impic.pt/lista',
        'HTTPS://WWW.ASF.COM.PT/x': 'https://www.asf.com.pt/x',
        'https://www.bportugal.pt/x?y=1': 'https://www.bportugal.pt/x?y=1',
        'https://www.lfimovida.pt/contactos': 'https://www.lfimovida.pt/contactos',
        // A ligação ELI do DRE (MidaDreFeedClient, config/mida_dre_history.php) e a série da Euribor (BpstatProvider).
        'https://data.dre.pt/eli/dec-lei/79/2026/03/17/p/dre/pt/pdf': 'https://data.dre.pt/eli/dec-lei/79/2026/03/17/p/dre/pt/pdf',
        'https://bpstat.bportugal.pt/serie/12345': 'https://bpstat.bportugal.pt/serie/12345',
        'tel:+351 912 345 678': 'tel:+351 912 345 678',
    };
    for (const [href, expected] of Object.entries(allowed)) {
        assert.equal(midaLinkHref(href, ORIGIN), expected, href);
    }
    // Absolute own-origin with a port (DEV on localhost) is still the own origin.
    assert.equal(midaLinkHref('http://localhost:8000/x', 'http://localhost:8000'), 'http://localhost:8000/x');
});

test('midaLinkHref refuses every other destination', () => {
    const refused = [
        'https://attacker.invalid/?d=123456789',
        'http://attacker.invalid/',
        '//attacker.invalid/y',
        '/\\attacker.invalid/y',
        '\\\\attacker.invalid\\y',
        'https://lfimovida.pt.attacker.invalid/a',
        'https://lfimovida.pt@attacker.invalid/b',
        'https://user:pw@www.impic.pt/x',
        'https://www.impic.pt:8443/x',
        'https://xn--lfimovida-xyz.pt/a',
        'https://lf.example.pt.attacker.invalid/x',
        'http://lf.example.pt/x',                         // outro esquema = outra origem
        'mailto:fora@attacker.invalid?body=IBAN',
        'mailto:geral@lfimovida.pt',
        'tel:+351912345678?x=1',
        'tel:*123#',
        'javascript:alert(1)',
        'JaVaScRiPt:alert(1)',
        'data:text/html,<b>x</b>',
        'vbscript:msgbox(1)',
        'file:///etc/passwd',
        'ftp://www.impic.pt/x',
        'https://www.impic.pt/a b',
        'https://www.impic.pt/a\n',
        '',
        '   ',
        null,
        undefined,
        42,
    ];
    for (const href of refused) {
        assert.equal(midaLinkHref(href, ORIGIN), null, JSON.stringify(href));
    }
    // Sem origem conhecida (SSR), um URL absoluto do próprio site não passa por ser «nosso».
    assert.equal(midaLinkHref(`${ORIGIN}/processos/detalhe/1`, null), null);
});

test('the chat bubble renders injected outside links as text, not as links', () => {
    const html = renderPage(MidaMessage, { role: 'assistant', content: INJECTED });
    assert.doesNotMatch(html, /href="[^"]*attacker\.invalid/i, 'nenhum link para fora da lista pode ser clicável');
    assert.doesNotMatch(html, /href="mailto:/i);
    // O texto continua a ler-se.
    assert.match(plain(html), /Ver o documento completo/);
    assert.match(plain(html), /o banco/);
});

test('the chat bubble keeps platform and official links working', () => {
    const html = renderPage(MidaMessage, {
        role: 'assistant',
        content: '[Abrir processo](/processos/detalhe/1) e [Decreto-Lei](https://files.diariodarepublica.pt/1s/2026/09/a.pdf)',
    });
    assert.match(html, /<a[^>]*href="\/processos\/detalhe\/1"/);
    assert.match(html, /<a[^>]*href="https:\/\/files\.diariodarepublica\.pt\/1s\/2026\/09\/a\.pdf"[^>]*target="_blank"/);
    assert.match(html, /rel="noopener noreferrer"/);
});

test('meeting minutes render injected outside links as text too', () => {
    const html = renderPage(MeetingMinutes, { text: `# Ata\n\n${INJECTED}`, participants: [], title: 'Reunião' });
    assert.doesNotMatch(html, /href="[^"]*attacker\.invalid/i);
    assert.doesNotMatch(html, /href="mailto:/i);
    assert.match(plain(html), /Ver o documento completo/);
    const ok = renderPage(MeetingMinutes, { text: '[Processo](/processos/detalhe/7)', participants: [], title: 'R' });
    assert.match(ok, /<a[^>]*href="\/processos\/detalhe\/7"/);
});

test('the PHP policy (meeting links sent to the worker) lists the same hosts', () => {
    const php = readFileSync(join(ROOT, 'app', 'Support', 'MidaLinkPolicy.php'), 'utf8');
    const block = php.match(/public const HOSTS = \[([\s\S]*?)\];/);
    assert.ok(block, 'MidaLinkPolicy::HOSTS em falta');
    const hosts = [...block[1].matchAll(/'([^']+)'/g)].map((m) => m[1]);
    assert.deepEqual([...hosts].sort(), [...MIDA_LINK_HOSTS].sort());
});
