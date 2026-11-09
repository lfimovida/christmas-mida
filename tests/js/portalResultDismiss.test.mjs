// LF-1560 — on the client documents page, the robot's result cards
// («⚠️ … não foi obtido — carrega-o à mão abaixo») can be closed, one by one,
// until the page is reloaded. A session still open has no close button, and
// nothing is kept in the browser (the component stays storage-free).
//
//   node --test tests/js/portalResultDismiss.test.mjs
import assert from 'node:assert/strict';
import test from 'node:test';
import React from 'react';
import { render, act } from './reactHarness.mjs';
import { loadModule } from './renderPage.mjs';

globalThis.route = () => '/r';
globalThis.window = globalThis.window || globalThis;

const { default: PortalAutoFetch } = await loadModule('Components/PortalRobot/PortalAutoFetch.jsx', { stubModal: true });

const text = (n) => (n.text !== undefined ? String(n.text) : (n.children ?? []).map(text).join(''));
const all = (n, pred, acc = []) => {
    for (const c of n.children ?? []) {
        if (pred(c)) acc.push(c);
        all(c, pred, acc);
    }
    return acc;
};
const closeButtons = (tree) => all(tree, (n) => n.type === 'button' && String(n.props?.['aria-label'] ?? '').startsWith('Fechar'));

const session = (portal, label, active = false) => ({
    holder_id: 1,
    portal,
    portal_label: label,
    status: active ? 'streaming' : 'done',
    active,
    reason_label: null,
    documents: [{ doc: `${portal}_doc`, label: `Documento ${portal.toUpperCase()}`, state: active ? 'pending' : 'failed', note: active ? null : 'não foi possível confirmar que a conta do portal é do titular' }],
});
const props = (sessions) => ({ token: 't', portalRobot: { offers: [], sessions, consent: { version: 'v', text: 'x' } } });

test('each finished result card can be closed; closing hides only that card', async () => {
    const tree = render(React.createElement(PortalAutoFetch, props([session('ss', 'Segurança Social Direta'), session('at', 'Portal das Finanças')])));
    const closes = closeButtons(tree);
    assert.equal(closes.length, 2, 'one close button per finished card');
    assert.match(String(closes[0].props['aria-label']), /Segurança Social Direta/);

    await act(async () => { closes[0].props.onClick(); });

    const page = text(tree);
    assert.doesNotMatch(page, /Documento SS/, 'the closed card is gone');
    assert.match(page, /Documento AT/, 'the other card stays');
    assert.equal(closeButtons(tree).length, 1);
});

test('a session still open has no close button', (t) => {
    const tree = render(React.createElement(PortalAutoFetch, props([session('at', 'Portal das Finanças', true)])));
    // LF-1629: an open session re-reads itself on a timer, which only stops on unmount
    t.after(() => tree.unmount());
    assert.equal(closeButtons(tree).length, 0);
    assert.match(text(tree), /sessão aberta/);
});

// LF-100687: obtained, then removed — the line says so instead of «obtido e enviado», and points
// to the offer above only when the page really offers that document again
const removedProps = (offers) => {
    const s = session('at', 'Portal das Finanças');
    s.documents = [
        { doc: 'at_irs', label: 'Comprovativo de entrega do IRS', state: 'filed', note: null },
        { doc: 'at_domicilio', label: 'Certidão de domicílio fiscal', state: 'removed', note: null },
    ];
    const p = props([s]);
    p.portalRobot.offers = offers;
    return p;
};
const offer = (holderId, portal, docs) => ({ holder_id: holderId, holder_label: null, holder_name: null, portal, portal_label: 'Portal das Finanças', docs: docs.map((doc) => ({ doc, label: doc })) });

test('a removed document reads as removed, never as sent, and as on offer again when it is', () => {
    const page = text(render(React.createElement(PortalAutoFetch, removedProps([offer(1, 'at', ['at_domicilio'])]))));
    assert.match(page, /Comprovativo de entrega do IRS: obtido e enviado à nossa equipa/);
    assert.match(page, /Certidão de domicílio fiscal: foi removido — podes obtê-lo outra vez abaixo/);
    assert.doesNotMatch(page, /Certidão de domicílio fiscal: obtido e enviado/);
});

test('a removed document that is not on offer again (uploaded by hand, other holder) points nowhere', () => {
    for (const offers of [[], [offer(2, 'at', ['at_domicilio'])], [offer(1, 'ss', ['at_domicilio'])]]) {
        const page = text(render(React.createElement(PortalAutoFetch, removedProps(offers))));
        assert.match(page, /Certidão de domicílio fiscal: foi removido/);
        assert.doesNotMatch(page, /podes obtê-lo outra vez/);
    }
});

// LF-100687 (Ricardo, 09/11/2026): carregar em «Obter automaticamente» já não desmarca a autorização
test('the consent tick stays after «Obter automaticamente»', async () => {
    const posted = [];
    globalThis.window.axios = { post: (url, body) => { posted.push(body); return new Promise(() => {}); }, get: () => new Promise(() => {}) };
    const p = props([]);
    p.portalRobot.offers = [{ holder_id: 1, holder_label: null, holder_name: null, portal: 'at', portal_label: 'Portal das Finanças', docs: [{ doc: 'at_caderneta', label: 'Caderneta predial' }] }];
    const tree = render(React.createElement(PortalAutoFetch, p));
    // the card's last checkbox is the consent («Autorizo a obtenção…»)
    const consentBox = () => all(tree, (n) => n.type === 'input' && n.props?.type === 'checkbox').at(-1);
    await act(async () => { consentBox().props.onChange({ target: { checked: true } }); });
    assert.equal(consentBox().props.checked, true);
    const start = all(tree, (n) => n.type === 'button' && text(n).includes('Obter automaticamente'))[0];
    await act(async () => { start.props.onClick(); });
    assert.equal(posted.length, 1, 'the start went out');
    assert.equal(posted[0].consent, true);
    assert.equal(consentBox().props.checked, true, 'still ticked');
    tree.unmount();
});

// LF-100687 (review of #954): the offered list changes after a partial result and the card is
// rebuilt (its key is the list); the consent tick must not go with it.
test('the consent tick survives the offered list changing', async () => {
    let setDocs;
    const offerOf = (docs) => ({ holder_id: 1, holder_label: null, holder_name: null, portal: 'at', portal_label: 'Portal das Finanças', docs: docs.map((doc) => ({ doc, label: doc })) });
    function Page() {
        const [docs, set] = React.useState(['at_irs', 'at_domicilio']);
        setDocs = set;
        return React.createElement(PortalAutoFetch, { token: 't', portalRobot: { offers: [offerOf(docs)], sessions: [], consent: { version: 'v', text: 'x' } } });
    }
    const tree = render(React.createElement(Page));
    const consentBox = () => all(tree, (n) => n.type === 'input' && n.props?.type === 'checkbox').at(-1);
    await act(async () => { consentBox().props.onChange({ target: { checked: true } }); });
    await act(async () => { setDocs(['at_domicilio']); });
    assert.equal(consentBox().props.checked, true, 'still ticked after the list changed');
    tree.unmount();
});
