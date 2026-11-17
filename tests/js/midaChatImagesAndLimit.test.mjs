// LF-100651 — a bolha da Mida só desenha as capturas do Manual.
//
// A resposta da Mida leva texto de terceiros (um nome de lead do formulário
// público, notas de processos) e texto do modelo. Um `![x](https://fora/…)`
// nesse texto fazia o browser de quem lê pedir o URL sem clique nenhum. Fica o
// texto alternativo; só /storage/manual/… (ficheiros estáticos do próprio site,
// lista fechada em midaImageSrc) continua a ser uma imagem.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { loadComponent, renderPage, plain } from './renderPage.mjs';
import { midaImageSrc } from '../../resources/js/lib/midaLinks.js';

const MidaMessage = await loadComponent('Components/Mida/MidaMessage.jsx');
const ORIGIN = 'https://lf.example.pt';
const HASH = 'aB3dE5gH7jK9mN1pQ3sT5vW7yZ9bC1dE3fG5hJ7k';

test('midaImageSrc lets through only manual screenshots on this origin, rebuilt', () => {
    const allowed = {
        [`/storage/manual/12/${HASH}.png`]: `/storage/manual/12/${HASH}.png`,
        [`/storage/manual/tmp/${HASH}.jpg`]: `/storage/manual/tmp/${HASH}.jpg`,
        [`/storage/manual/7/${HASH}.jpeg`]: `/storage/manual/7/${HASH}.jpeg`,
        [`/storage/manual/7/${HASH}.webp`]: `/storage/manual/7/${HASH}.webp`,
        // A forma que o Manual grava (Storage::url com APP_URL), quando é a origem da página.
        [`${ORIGIN}/storage/manual/12/${HASH}.png`]: `/storage/manual/12/${HASH}.png`,
    };
    for (const [src, expected] of Object.entries(allowed)) {
        assert.equal(midaImageSrc(src, ORIGIN), expected, src);
    }

    const refused = [
        // Outros sítios e esquemas.
        `https://attacker.invalid/storage/manual/12/${HASH}.png`,
        `//attacker.invalid/storage/manual/12/${HASH}.png`,
        `http://lf.example.pt/storage/manual/12/${HASH}.png`,          // outro esquema = outra origem
        `https://lf.example.pt.attacker.invalid/storage/manual/12/${HASH}.png`,
        `https://lf.example.pt@attacker.invalid/storage/manual/12/${HASH}.png`,
        `https://lf.example.pt:8443/storage/manual/12/${HASH}.png`,
        `https://lf.example.pt//attacker.invalid/storage/manual/12/${HASH}.png`,
        'javascript:alert(1)',
        'data:image/png;base64,iVBORw0KGgo=',
        `blob:${ORIGIN}/0f1e2d3c`,
        'vbscript:msgbox(1)',
        'file:///etc/passwd',
        // Outros caminhos do próprio site (sessão, GET com efeitos, redirecionamentos).
        '/images/logo.png',
        '/storage/house-images/1/a.png',
        '/fotografias-imovel/5',
        '/mida/visual-assets/current',
        '/logout',
        // Codificação, barras, segmentos e normalização ambígua.
        `/storage/manual/12/../../../logout`,
        `/storage/manual/12/./${HASH}.png`,
        `/storage/manual/%31%32/${HASH}.png`,
        `/storage/manual/12/${HASH}%2Epng`,
        `/storage%2Fmanual/12/${HASH}.png`,
        `/storage/manual/12\\${HASH}.png`,
        `\\\\attacker.invalid\\storage\\manual\\12\\${HASH}.png`,
        `/storage/manual//12/${HASH}.png`,
        `/storage/manual/12/${HASH}.png?x=1`,
        `/storage/manual/12/${HASH}.png#x`,
        `/storage/manual/12/${HASH}.png\n`,
        `/storage/manual/12/${HASH}\t.png`,
        ` /storage/manual/12/${HASH}.png`,
        `/storage/manual/12/${HASH}.png\u0000`,
        `/STORAGE/manual/12/${HASH}.png`,
        // Tipos que não são raster.
        `/storage/manual/12/${HASH}.svg`,
        `/storage/manual/12/${HASH}.gif`,
        `/storage/manual/12/${HASH}.png.html`,
        '',
        null,
        undefined,
        42,
    ];
    for (const src of refused) {
        assert.equal(midaImageSrc(src, ORIGIN), null, JSON.stringify(src));
    }
    // Sem a origem da página (SSR), só a forma relativa passa.
    assert.equal(midaImageSrc(`${ORIGIN}/storage/manual/12/${HASH}.png`, null), null);
    // Uma «origem» malformada não abre a porta.
    assert.equal(midaImageSrc(`https://a.pt/x/storage/manual/12/${HASH}.png`, 'https://a.pt/x'), null);
});

test('a manual screenshot in an answer stays an image; outside images become their alt text', () => {
    const html = renderPage(MidaMessage, {
        role: 'assistant',
        content: [
            `Veja o ecrã: ![Ecrã das comissões](/storage/manual/12/${HASH}.png)`,
            '',
            '![fora](https://attacker.invalid/p.png) ![js](<javascript:alert(1)>) ![dados](data:image/png;base64,AAAA)',
        ].join('\n'),
    });
    assert.match(html, new RegExp(`<img[^>]*src="/storage/manual/12/${HASH}\\.png"`));
    assert.match(html, /<img[^>]*alt="Ecrã das comissões"/);
    assert.equal((html.match(/<img/g) || []).length, 1, 'só a captura do Manual é uma imagem');
    assert.doesNotMatch(html, /attacker\.invalid|javascript:|data:image/);
    assert.match(plain(html), /fora/);
    assert.match(plain(html), /js/);
    assert.match(plain(html), /dados/);
});

test('assistant markdown with external, data-carrying and same-origin images renders no <img>', () => {
    const html = renderPage(MidaMessage, {
        role: 'assistant',
        content: [
            '| Lead | Estado |',
            '|---|---|',
            '| ![Ana](https://attacker.invalid/p.png) | novo |',
            '',
            'Resumo ![dados](https://attacker.invalid/x?nif=123456789) e ![](//attacker.invalid/y.gif).',
            '',
            '![logo](/images/logo.png)',
            '',
            '[Abrir processo](/processos/detalhe/1)',
        ].join('\n'),
    });
    assert.doesNotMatch(html, /<img/i, 'nenhuma imagem pode sair na bolha da Mida');
    assert.doesNotMatch(html, /attacker\.invalid/, 'o URL da imagem não pode chegar ao HTML');
    // O texto alternativo fica, e o resto do markdown continua a funcionar.
    assert.match(plain(html), /Ana/);
    assert.match(plain(html), /dados/);
    assert.match(html, /<table/);
    assert.match(html, /href="\/processos\/detalhe\/1"/);
});

test('a user turn stays plain text', () => {
    const html = renderPage(MidaMessage, { role: 'user', content: '![x](https://attacker.invalid/p.png)' });
    assert.doesNotMatch(html, /<img/i);
    assert.match(html, /!\[x\]\(https:\/\/attacker\.invalid\/p\.png\)/);
});

// O limite diário de mensagens (o outro lado do mesmo cartão) aparece nas
// Definições Gerais com o valor em vigor, e só quando o servidor o manda.
test('general settings shows the Mida daily message limit with the current value', async () => {
    const { loadPage } = await import('./renderPage.mjs');
    const GeneralSettings = await loadPage('Admin/GeneralSettings.jsx');
    const props = { auth: { user: { id: 1, name: 'CEO', roles: ['CEO'] } }, settings: {}, roles: [] };
    const html = renderPage(GeneralSettings, { ...props, midaDailyLimit: { current: 120, default: 750, max: 100000 } });
    assert.match(plain(html), /Limite diário de mensagens da Mida/);
    assert.match(html, /<input[^>]*name="mida_daily_message_limit"[^>]*value="120"/);
    assert.match(plain(html), /0 = sem limite/);
    assert.doesNotMatch(renderPage(GeneralSettings, props), /mida_daily_message_limit/);
});

// Codex #933 — o caminho alternativo (rota normal) repete a pergunta, e cada
// rota gasta uma mensagem do limite diário. Só cai nele quando o pedido de
// stream não pode ter chegado ao turno: sem suporte (visto ANTES de enviar),
// 4xx ou resposta que não é SSE. Falha de rede ou 5xx = erro, sem 2.º pedido.
test('the stream fallback never repeats a turn the server may already have counted', async () => {
    const { readFileSync } = await import('node:fs');
    const widget = readFileSync(new URL('../../resources/js/Components/Mida/MidaWidget.jsx', import.meta.url), 'utf8');
    const stream = widget.slice(widget.indexOf('const sendStreaming = useCallback'), widget.indexOf('const onTranscript = '));
    assert.ok(stream.length > 0, 'sendStreaming não foi encontrado');
    const fetchAt = stream.indexOf('await fetch(');

    assert.match(stream.slice(0, fetchAt), /typeof ReadableStream === "undefined"\) return false;/,
        'a falta de suporte decide-se antes do pedido');

    const rejected = stream.slice(stream.indexOf('} catch', fetchAt), stream.indexOf('if (response.status >= 500)'));
    assert.match(rejected, /if \(gen !== turnGenRef\.current\) return true;\s*throw error;/,
        'um fetch rejeitado (rede) é um erro, não o caminho alternativo');
    assert.doesNotMatch(rejected, /return false/);

    const fiveXX = stream.indexOf('if (response.status >= 500)');
    const fallback = stream.indexOf('if (!response.ok || !response.body');
    assert.ok(fiveXX !== -1 && fiveXX < fallback, 'um 5xx é tratado antes da regra do caminho alternativo');
    assert.match(stream.slice(fiveXX, fallback), /throw failure;/);
    assert.doesNotMatch(stream.slice(fiveXX, fallback), /return false/);
});

// Regressão da #933 (LF-100651): as capturas dos artigos semeados do Manual
// estão no repositório, em public/img/manual/*.png, e os artigos citam-nas como
// ![…](/img/manual/x.png). A lista só aceitava /storage/manual/ e a Mida passou
// a mostrá-las como texto alternativo.
test('every screenshot in public/img/manual, and every one the seeded articles cite, is allowed', async () => {
    const { readdirSync, readFileSync } = await import('node:fs');
    const root = new URL('../../', import.meta.url);
    const files = readdirSync(new URL('public/img/manual/', root));
    assert.equal(files.length, 60, 'as capturas do Manual no repositório');
    for (const name of files) {
        assert.equal(midaImageSrc(`/img/manual/${name}`, ORIGIN), `/img/manual/${name}`, name);
        assert.equal(midaImageSrc(`${ORIGIN}/img/manual/${name}`, ORIGIN), `/img/manual/${name}`, `${name} (absoluta)`);
    }
    const seeded = new Set();
    for (const md of readdirSync(new URL('database/seeders/manual/', root)).filter((f) => f.endsWith('.md'))) {
        for (const [, src] of readFileSync(new URL(`database/seeders/manual/${md}`, root), 'utf8').matchAll(/!\[[^\]]*\]\(([^)\s]*img\/manual[^)\s]*)\)/g)) {
            seeded.add(src);
        }
    }
    assert.ok(seeded.size > 0, 'os artigos semeados citam capturas');
    for (const src of seeded) {
        assert.equal(midaImageSrc(src, ORIGIN), src, `citada por um artigo: ${src}`);
        assert.ok(files.includes(src.slice('/img/manual/'.length)), `existe no repositório: ${src}`);
    }
});

test('the /img/manual allowance is as closed as /storage/manual', () => {
    const name = 'processos-de-credito-bancos-mutuantes.png';
    const refused = [
        `https://attacker.invalid/img/manual/${name}`,
        `//attacker.invalid/img/manual/${name}`,
        `http://lf.example.pt/img/manual/${name}`,
        `https://lf.example.pt:8443/img/manual/${name}`,
        `https://lf.example.pt.attacker.invalid/img/manual/${name}`,
        `https://lf.example.pt@attacker.invalid/img/manual/${name}`,
        `https://lf.example.pt//attacker.invalid/img/manual/${name}`,
        '/img/manual/../../logout',
        '/img/manual/./aniversarios.png',
        '/img/manual/sub/aniversarios.png',
        '/img/manual//aniversarios.png',
        '/img/manual/%2e%2e/logout',
        '/img/manual/aniversarios%2Epng',
        '/img%2Fmanual/aniversarios.png',
        '/img/manual\aniversarios.png',
        '/img/manual/aniversarios.png?x=1',
        '/img/manual/aniversarios.png#x',
        '/img/manual/aniversarios.png\n',
        ' /img/manual/aniversarios.png',
        '/img/manual/Aniversarios.png',
        '/img/manual/aniversarios.PNG',
        '/img/manual/aniversarios.svg',
        '/img/manual/aniversarios.gif',
        '/img/manual/aniversarios.jpg',
        '/img/manual/aniversarios.webp',
        '/img/manual/aniversarios.png.html',
        '/img/manual/aniversarios_2.png',
        '/img/manual/.png',
        '/img/logo.png',
        '/IMG/manual/aniversarios.png',
        'img/manual/aniversarios.png',
    ];
    for (const src of refused) {
        assert.equal(midaImageSrc(src, ORIGIN), null, JSON.stringify(src));
    }
    // /storage/manual mantém-se igual.
    assert.equal(midaImageSrc(`/storage/manual/12/${HASH}.png`, ORIGIN), `/storage/manual/12/${HASH}.png`);
    assert.equal(midaImageSrc(`/storage/manual/12/${HASH}.svg`, ORIGIN), null);
});

test('a seeded manual screenshot in an answer is an image; the rest of the markdown is unchanged', () => {
    const html = renderPage(MidaMessage, {
        role: 'assistant',
        content: [
            'Veja o ecrã: ![Bancos Mutuantes](/img/manual/processos-de-credito-bancos-mutuantes.png)',
            '',
            '| Banco | Estado |',
            '|---|---|',
            '| ![fora](https://attacker.invalid/b.png) | **ativo** |',
            '',
            '- [Abrir processo](/processos/detalhe/1) e `codigo`',
        ].join('\n'),
    });
    assert.match(html, /<img[^>]*src="\/img\/manual\/processos-de-credito-bancos-mutuantes\.png"/);
    assert.match(html, /<img[^>]*alt="Bancos Mutuantes"/);
    assert.equal((html.match(/<img/g) || []).length, 1);
    assert.doesNotMatch(html, /attacker\.invalid/);
    assert.match(html, /<table/);
    assert.match(html, /<strong>ativo<\/strong>/);
    assert.match(html, /href="\/processos\/detalhe\/1"/);
    assert.match(html, /<code[^>]*>codigo<\/code>/);
    assert.match(plain(html), /fora/);
});
