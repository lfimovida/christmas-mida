// LF-1622 — one toast per response: the server flash is shown once, from the
// router `success` event, and wins over a page's hard-coded success toast.
// Exercises the REAL resources/js/lib/serverFlash.js with the event order of
// @inertiajs/core 1.2.0 (navigate → success → onSuccess → finish → onFinish).
// Run: node --test tests/js/serverFlashWindow.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';

import { createServerFlash, decideResponseToasts } from '../../resources/js/lib/serverFlash.js';

function harness({ backForwardLoad = false } = {}) {
    const shown = [];
    const pending = [];
    const sf = createServerFlash({
        render: (t) => shown.push(t),
        schedule: (fn) => pending.push(fn),
        isBackForwardLoad: () => backForwardLoad,
    });
    const flush = () => { while (pending.length) pending.shift()(); };
    // handleToast as Components/toast.jsx does it: held inside a window, else shown.
    const handleToast = (t) => { if (!sf.hold(t)) shown.push(t); };
    // One Inertia visit, in core 1.2.0's order.
    const visit = (page, { urlChanged = false, onSuccess = () => {}, onFinish = () => {} } = {}) => {
        if (urlChanged) sf.navigate(page);
        sf.success(page);
        onSuccess(page);
        sf.finish();
        onFinish();
        flush();
    };
    return { sf, shown, handleToast, visit, flush };
}

const page = (component, flash) => ({ component, props: { flash } });
const texts = (shown) => shown.map((t) => `${t.type}: ${t.message}`);

test('first page load shows its flash once', () => {
    const h = harness();
    h.sf.navigate(page('Homepage', { success: 'Bem-vindo.' }));
    assert.deepEqual(texts(h.shown), ['success: Bem-vindo.']);
});

test('a back() save (same URL: success only) shows the server text, not the hard-coded one', () => {
    const h = harness();
    h.sf.navigate(page('Admin/GeneralSettings', {}));
    h.visit(page('Admin/GeneralSettings', { success: 'Configurações atualizadas com sucesso.' }), {
        onSuccess: () => h.handleToast({ type: 'success', message: 'Configurações atualizadas com sucesso!' }),
    });
    assert.deepEqual(texts(h.shown), ['success: Configurações atualizadas com sucesso.']);
});

test('a redirect to another URL (navigate fires BEFORE success) still shows one toast', () => {
    const h = harness();
    h.sf.navigate(page('Admin/Manual/Edit', {}));
    h.visit(page('Admin/Manual/Index', { success: 'Artigo atualizado com sucesso.' }), {
        urlChanged: true,
        onSuccess: () => h.handleToast({ type: 'success', message: 'Artigo atualizado com sucesso!' }),
    });
    assert.deepEqual(texts(h.shown), ['success: Artigo atualizado com sucesso.']);
});

test('a partial reload keeps the old flash object in the merged props: nothing repeats', () => {
    const h = harness();
    h.sf.navigate(page('ProcessEmail/Inbox', {}));
    const saved = page('ProcessEmail/Inbox', { success: 'Email enviado.' });
    h.visit(saved);
    // Inertia 1.2 merges `{...this.page.props, ...a.props}`: same flash object.
    for (let i = 0; i < 3; i++) h.visit({ component: saved.component, props: { ...saved.props } });
    assert.deepEqual(texts(h.shown), ['success: Email enviado.']);
});

test('a second save with the same text is a new flash object: shown again', () => {
    const h = harness();
    h.sf.navigate(page('Admin/GeneralSettings', {}));
    h.visit(page('Admin/GeneralSettings', { success: 'Guardado.' }));
    h.visit(page('Admin/GeneralSettings', { success: 'Guardado.' }));
    assert.equal(h.shown.length, 2);
});

test('back/forward replays history state: no stale toast', () => {
    const h = harness();
    h.sf.navigate(page('Admin/Houses/Index', {}));
    h.visit(page('Admin/Houses/Index', { success: 'Casa atualizada com sucesso.' }), { urlChanged: true });
    // popstate: navigate only, with a deserialized copy of the old page.
    h.sf.navigate(page('Admin/Houses/Index', { success: 'Casa atualizada com sucesso.' }));
    assert.equal(h.shown.length, 1);
});

test('a full back/forward load (bfcache miss) does not replay the old flash', () => {
    const h = harness({ backForwardLoad: true });
    h.sf.navigate(page('Admin/Houses/Index', { success: 'Casa atualizada com sucesso.' }));
    assert.equal(h.shown.length, 0);
});

test('a server error beats the client green toast', () => {
    const h = harness();
    h.sf.navigate(page('Admin/EmailSettings', {}));
    h.visit(page('Admin/EmailSettings', { error: 'Esta notificação não está ativada.' }), {
        onSuccess: () => h.handleToast({ type: 'success', message: 'Email de teste enviado.' }),
    });
    assert.deepEqual(texts(h.shown), ['error: Esta notificação não está ativada.']);
});

test('overridesFlash: the client toast replaces the server one', () => {
    const h = harness();
    h.sf.navigate(page('ProcessManagement/Detail', {}));
    h.visit(page('ProcessManagement/Detail', { success: 'Documento de identidade carregado com sucesso' }), {
        onSuccess: () => h.handleToast({ type: 'success', message: 'Cartão de Cidadão frente carregado com sucesso!', overridesFlash: true }),
    });
    assert.deepEqual(texts(h.shown), ['success: Cartão de Cidadão frente carregado com sucesso!']);
    assert.equal(h.shown[0].overridesFlash, undefined, 'the flag never reaches sonner');
});

test('a client error with the same text as the server success replaces the green one (ATENÇÃO case)', () => {
    const h = harness();
    h.sf.navigate(page('ProcessManagement/Detail', {}));
    const msg = 'Documento invalidado. ATENÇÃO: o email ao cliente não saiu.';
    h.visit(page('ProcessManagement/Detail', { success: msg }), {
        onSuccess: (p) => h.handleToast({ type: 'error', message: p.props.flash.success }),
    });
    assert.deepEqual(texts(h.shown), [`error: ${msg}`]);
});

test('a client warning carrying the server text as description replaces the server toast', () => {
    const h = harness();
    h.sf.navigate(page('ProcessManagement/Detail', {}));
    const warning = 'O email ao cliente não saiu: endereço inválido.';
    h.visit(page('ProcessManagement/Detail', { warning }), {
        onSuccess: () => h.handleToast({ type: 'warning', message: 'Processo guardado, mas o email ao cliente não saiu', description: warning }),
    });
    assert.deepEqual(texts(h.shown), ['warning: Processo guardado, mas o email ao cliente não saiu']);
});

test('no server message: every client toast shows as it was', () => {
    const h = harness();
    h.sf.navigate(page('ProcessManagement/Stage', {}));
    h.visit(page('ProcessManagement/Stage', {}), {
        onSuccess: () => h.handleToast({ type: 'success', message: 'Prioridade atualizada.' }),
    });
    assert.deepEqual(texts(h.shown), ['success: Prioridade atualizada.']);
});

test('a page that draws the flash in a box (INLINE_FLASH) keeps its client toasts', () => {
    const h = harness();
    h.sf.navigate(page('Leads/Index', {}));
    h.visit(page('Leads/Index', { success: 'Lead criada.' }), {
        onSuccess: () => h.handleToast({ type: 'success', message: 'Lead guardada.' }),
    });
    assert.deepEqual(texts(h.shown), ['success: Lead guardada.']);
});

test('client toasts raised in onFinish are part of the same response', () => {
    const h = harness();
    h.sf.navigate(page('Admin/Whatever', {}));
    h.visit(page('Admin/Whatever', { success: 'Guardado.' }), {
        onFinish: () => h.handleToast({ type: 'success', message: 'Guardado!' }),
    });
    assert.deepEqual(texts(h.shown), ['success: Guardado.']);
});

test('a toast outside any response (axios, clipboard) shows at once', () => {
    const h = harness();
    h.sf.navigate(page('Admin/Whatever', {}));
    h.handleToast({ type: 'success', message: 'Link copiado.' });
    assert.deepEqual(texts(h.shown), ['success: Link copiado.']);
});

test('decideResponseToasts keeps unrelated client errors next to the server message', () => {
    const out = decideResponseToasts(
        [{ type: 'success', message: 'Guardado.' }],
        [{ type: 'success', message: 'Guardado!' }, { type: 'error', message: 'Falhou o envio do SMS.' }],
    );
    assert.deepEqual(texts(out), ['success: Guardado.', 'error: Falhou o envio do SMS.']);
});

test('pages that draw the flash in a box get the box only, never a toast too', () => {
    for (const [component, keys] of Object.entries({
        Recrutamento: ['success'], Financiamento: ['success'], 'Academy/Trainee/Contract': ['success'],
        'Academy/Trainee/Quizzes': ['success', 'error'], 'Admin/DynamicSettings': ['success', 'warning'],
        'Admin/Mida/Sources/Show': ['success', 'error'], 'Admin/Mida/Sources/Index': ['success'],
    })) {
        const h = harness();
        h.sf.navigate(page(component, {}));
        h.visit(page(component, Object.fromEntries(keys.map((k) => [k, `${k} da caixa`]))));
        assert.deepEqual(h.shown, [], component);
    }
});
