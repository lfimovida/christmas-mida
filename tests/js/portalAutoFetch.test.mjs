// LF-1560 (fatia 2) — «Obter automaticamente» na página do pedido de
// documentos: a secção só aparece quando o servidor a manda, oferece por
// documento (o cliente escolhe o que obter e o que carregar à mão), mostra o
// resultado documento a documento, e o que a página manda pelo WebSocket é só
// o formato que o serviço aceita.
//
// Correr: `node tests/js/portalAutoFetch.test.mjs`.
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { loadPage, renderPage, plain } from './renderPage.mjs';
import { keyMessage, mouseMessage, normalisePoint, textMessages, wheelMessage, MAX_TEXT } from '../../resources/js/lib/portalStreamInput.js';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

const DocumentsRequest = await loadPage('Public/DocumentsRequest.jsx');
const slot = { holder_id: 1, holder_label: '1.º Titular', holder_name: 'Ana Sousa', uploaded: [] };
const base = {
    token: 'tok',
    financingType: 'Financiamento a 100%',
    isSubmitted: false,
    isApproved: false,
    canSubmit: false,
    hasPending: false,
    firstHolder: { name: 'Ana Sousa' },
    hasSecondHolder: false,
    requiredDocuments: [{ id: 7, order: 1, title: 'Certidão de Domicílio Fiscal – AT', subtitle: '', is_required: true, is_per_holder: true, slots: [slot] }],
};

// the same text as PortalRobotSessionService::CONSENT_TEXT (the page renders what the platform sends)
const CONSENT_TEXT = 'Autorizo a obtenção destes documentos no :portal em meu nome. Vou entrar eu no portal real, mostrado aqui a partir de um browser seguro: a minha palavra-passe e os códigos de confirmação não são vistos nem guardados. Alguns documentos (como a certidão de não dívida) são emitidos no momento. No fim, a sessão no portal é terminada.';

test('sem portalRobot a página é a de sempre', () => {
    const html = plain(renderPage(DocumentsRequest, base));
    assert.ok(!html.includes('Obter automaticamente'));
});

test('com portalRobot: por portal e titular, cada documento com a sua escolha, consentimento e aviso da AT', () => {
    const html = plain(renderPage(DocumentsRequest, {
        ...base,
        portalRobot: {
            offers: [
                { holder_id: 1, holder_label: '1.º Titular', holder_name: 'Ana Sousa', portal: 'at', portal_label: 'Portal das Finanças', docs: [{ doc: 'at_irs', label: 'Comprovativo de entrega do IRS' }, { doc: 'at_domicilio', label: 'Certidão de domicílio fiscal' }] },
                { holder_id: 1, holder_label: '1.º Titular', holder_name: 'Ana Sousa', portal: 'ss', portal_label: 'Segurança Social Direta', docs: [{ doc: 'ss_nao_divida', label: 'Declaração de não dívida (Segurança Social)' }] },
            ],
            sessions: [],
            consent: { version: 'lf1560-portal-2026-10-30', text: CONSENT_TEXT },
        },
    }));
    assert.ok(html.includes('Obter automaticamente das Finanças e da Segurança Social'));
    assert.ok(html.includes('Autorizo a obtenção destes documentos no Portal das Finanças em meu nome'), 'o texto da plataforma, com o portal');
    assert.ok(html.includes('Comprovativo de entrega do IRS') && html.includes('Certidão de domicílio fiscal'));
    assert.ok(html.includes('Segurança Social Direta'));
    assert.ok(html.includes('O que não escolheres, carregas à mão'), 'escolha por documento');
    assert.ok(html.includes('palavra-passe e os códigos de confirmação não são vistos nem guardados'), 'o consentimento diz o que não guardamos');
    assert.ok(html.includes('a AT bloqueia o acesso'), 'o aviso das tentativas da AT');
    // a lista de upload continua lá para o que falhar
    assert.ok(html.includes('Certidão de Domicílio Fiscal – AT'));
});

test('o resultado de uma sessão: obtido / carrega à mão, documento a documento', () => {
    const html = plain(renderPage(DocumentsRequest, {
        ...base,
        portalRobot: {
            offers: [],
            sessions: [{
                holder_id: 1, portal: 'at', portal_label: 'Portal das Finanças', status: 'done', active: false, reason_label: null,
                documents: [
                    { doc: 'at_irs', label: 'Comprovativo de entrega do IRS', state: 'filed', note: null },
                    { doc: 'at_domicilio', label: 'Certidão de domicílio fiscal', state: 'failed', note: 'não está disponível no portal' },
                ],
            }],
        },
    }));
    assert.ok(html.includes('Comprovativo de entrega do IRS : obtido e enviado à nossa equipa'));
    assert.ok(html.includes('Certidão de domicílio fiscal : não foi obtido — carrega-o à mão abaixo'));
    assert.ok(html.includes('não está disponível no portal'));
});

test('um ficheiro obtido do portal leva a origem na lista', () => {
    const html = plain(renderPage(DocumentsRequest, {
        ...base,
        requiredDocuments: [{ ...base.requiredDocuments[0], slots: [{ ...slot, uploaded: [{ id: 3, name: 'Certidão de domicílio fiscal.pdf', submitted: true, view_url: '/x', review_status: 'pending', origin_label: 'Obtido automaticamente do portal' }] }] }],
    }));
    assert.ok(html.includes('Obtido automaticamente do portal'));
});

test('em telemóvel a origem não se perde nem alarga a página: linha própria, fora do nome que encolhe', () => {
    const raw = renderPage(DocumentsRequest, {
        ...base,
        requiredDocuments: [{ ...base.requiredDocuments[0], slots: [{ ...slot, uploaded: [{ id: 3, name: 'Certidão de domicílio fiscal.pdf', submitted: true, view_url: '/x', review_status: 'pending', origin_label: 'Obtido automaticamente do portal' }] }] }],
    });
    // the file name span truncates; the origin is NOT inside it (it would be cut off or widen the row)
    const truncated = raw.match(/<span class="text-sm truncate[^"]*"[^>]*>([\s\S]*?)<\/span><\/div>/);
    assert.ok(truncated, 'the truncating file name span');
    assert.ok(!truncated[1].includes('Obtido automaticamente do portal'), 'origin outside the truncating span');
    assert.ok(/<p class="text-xs text-green-700[^"]*">Obtido automaticamente do portal<\/p>/.test(raw), 'origin on its own line');
    // grid tracks that can shrink below their content (the property section's pattern)
    assert.ok(/class="grid grid-cols-\[minmax\(0,1fr\)\] gap-4 sm:gap-6 mb-10"/.test(raw), 'the list of slots');
    assert.ok(/class="grid grid-cols-\[minmax\(0,1fr\)\] gap-3 mt-4/.test(raw), 'the holders of a slot');
});

test('mensagens: rato normalizado, teclas especiais só da lista, texto partido e sem controlo', () => {
    const p = normalisePoint(150, 60, { left: 100, top: 50, width: 200, height: 100 });
    assert.deepEqual(p, { x: 0.25, y: 0.1 });
    assert.deepEqual(normalisePoint(-10, 9999, { left: 0, top: 0, width: 10, height: 10 }), { x: 0, y: 1 });
    assert.deepEqual(mouseMessage('down', p, 0, 2), { t: 'm', a: 'down', x: 0.25, y: 0.1, b: 'left', c: 2 });
    assert.deepEqual(mouseMessage('move', p), { t: 'm', a: 'move', x: 0.25, y: 0.1 });
    assert.deepEqual(wheelMessage(p, 0, 120.4), { t: 'w', x: 0.25, y: 0.1, dx: 0, dy: 120 });
    assert.deepEqual(keyMessage('down', 'Tab', true), { t: 'k', a: 'down', k: 'Tab', s: true });
    assert.equal(keyMessage('down', 'a'), null, 'letras vão como texto');
    assert.deepEqual(textMessages('ab\ncd'), [{ t: 'x', s: 'abcd' }]);
    const long = textMessages('x'.repeat(MAX_TEXT + 3));
    assert.deepEqual(long.map((m) => m.s.length), [MAX_TEXT, 3]);
});

test('o componente não regista nem guarda o que se escreve (sem console, sem storage, sem pedidos à plataforma com teclas)', () => {
    const src = readFileSync(new URL('../../resources/js/Components/PortalRobot/PortalAutoFetch.jsx', import.meta.url), 'utf8')
        + readFileSync(new URL('../../resources/js/lib/portalStreamInput.js', import.meta.url), 'utf8');
    for (const banned of ['console.', 'localStorage', 'sessionStorage', 'indexedDB', 'toDataURL', 'toBlob', 'gtag', 'dataLayer']) {
        assert.ok(!src.includes(banned), `${banned} não pode aparecer`);
    }
    // os pedidos à plataforma levam só ids: holder_id, portal, docs
    const posts = [...src.matchAll(/axios\.post\(([^;]+)\);/g)].map((m) => m[1]);
    assert.ok(posts.length >= 1);
    for (const p of posts) assert.ok(!/value|text|key|ticket/i.test(p.replace(/route\([^)]*\)/, '')), `pedido suspeito: ${p}`);
});

test('MED-1 / LOW-8: o segredo do separador só em memória; o campo que apanha as teclas é de palavra-passe', () => {
    const src = readFileSync(new URL('../../resources/js/Components/PortalRobot/PortalAutoFetch.jsx', import.meta.url), 'utf8');
    assert.ok(/<input\s+ref=\{inputRef\}\s+type="password"/.test(src), 'hidden input type=password');
    for (const attr of ['autoComplete="off"', 'autoCorrect="off"', 'autoCapitalize="off"', 'spellCheck={false}']) assert.ok(src.includes(attr), attr);
    assert.ok(!src.includes('<textarea'));
    // cada pedido sobre a sessão leva o cabeçalho; nenhum pede um bilhete sem ele
    const calls = [...src.matchAll(/axios\.(?:get|post)\(route\("public\.docs\.portal\.(show|ticket|cancel)"[^;]+;/g)].map((m) => m[0]);
    assert.equal(calls.length, 3);
    for (const c of calls) assert.ok(c.includes('withTab(tab)'), c);
    assert.ok(!src.includes('Voltar ao portal'), 'sem retomar a partir das props da página');
});

// LF-100687 (Ricardo, 09/11/2026): na fase do imóvel o cartão do robô ficava no fim da
// página, por baixo da secção «Imóvel»; fica sempre em cima, como na fase da análise.
test('na fase do imóvel, «Obter automaticamente» aparece antes da secção «Imóvel»', () => {
    const html = plain(renderPage(DocumentsRequest, {
        ...base,
        isApproved: true,
        approvedAtFormatted: '09-11-2026',
        propertyRequest: { canUpload: true, bankName: 'BPI', slots: [{ id: 47, title: 'Caderneta Predial', is_required: true, uploaded: [] }] },
        portalRobot: {
            offers: [{ holder_id: 1, holder_label: '1.º Titular', holder_name: 'Ana Sousa', portal: 'at', portal_label: 'Portal das Finanças', docs: [{ doc: 'at_caderneta', label: 'Caderneta predial' }] }],
            sessions: [],
            consent: { version: 'v', text: CONSENT_TEXT },
        },
    }));
    const robot = html.indexOf('Obter automaticamente das Finanças e da Segurança Social');
    const property = html.indexOf('Caderneta Predial');
    assert.ok(robot >= 0 && property >= 0, 'as duas secções aparecem');
    assert.ok(robot < property, 'o cartão do robô vem primeiro');
});

console.log(`\n${passed} testes OK`);
