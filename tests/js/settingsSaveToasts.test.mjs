// Uma gravação deve apresentar um aviso, contando o flash global, o efeito da
// página e o callback onSuccess. Renderiza as cinco páginas reais e usa o
// handleToast real; apenas a apresentação do Sonner e os pedidos são simulados.
// Correr: node --test tests/js/settingsSaveToasts.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { build } from 'esbuild';
import { writeFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { bundleDir } from './bundleDir.mjs';
import { render, find, act } from './reactHarness.mjs';

const root = fileURLToPath(new URL('../../', import.meta.url));
const dir = bundleDir('settings-toasts-');
const inertia = join(dir, 'inertia.mjs');
const sonner = join(dir, 'sonner.mjs');
const layout = join(dir, 'layout.mjs');
const modal = join(dir, 'modal.mjs');
const toastModule = join(dir, 'toast.mjs');
const serverFlashModule = join(dir, 'serverFlash.mjs');
const compressStub = join(dir, 'compress.mjs');

writeFileSync(inertia, `
import React, { useState } from 'react';
export const Head = () => null;
export const Link = ({ children }) => children;
export const usePage = () => globalThis.__settingsToasts.page;
const request = (url, data, options) => {
    globalThis.__settingsToasts.request = { url, data, options };
};
export const router = { post: request, put: request, on: () => () => {} };
export function useForm(initial) {
    const [data, update] = useState(initial);
    const setData = (key, value) => update(previous =>
        typeof key === 'function' ? key(previous) : typeof key === 'string' ? { ...previous, [key]: value } : key);
    globalThis.__settingsToasts.forms.push({ data, setData });
    return { data, setData, processing: false, errors: {}, reset() {},
        post: (url, options) => request(url, data, options) };
}
`);
writeFileSync(sonner, `
const show = type => (message, options) => globalThis.__settingsToasts.show(type, message, options);
export const toast = { success: show('success'), error: show('error'),
    warning: show('warning'), info: show('info'), dismiss() {} };
`);
writeFileSync(layout, 'export default function Layout({ children }) { return children; }');
writeFileSync(modal, 'export default function Modal() { return null; }');
// HomepageContent compresses images asynchronously; the test holds that promise.
writeFileSync(compressStub, `export * from ${JSON.stringify(resolve(root, 'resources/js/lib/compressImage.js'))};
export const maybeCompressImage = (file) => globalThis.__settingsToasts.compress(file);\n`);

const bundleOptions = {
    bundle: true, format: 'esm', platform: 'node', jsx: 'automatic', logLevel: 'silent',
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
    define: { 'import.meta.env': '{}' }, loader: { '.js': 'jsx' },
};
await build({
    ...bundleOptions,
    entryPoints: [resolve(root, 'resources/js/lib/serverFlash.js')], outfile: serverFlashModule,
});
const sharedServerFlash = { name: 'shared-server-flash', setup(b) {
    b.onResolve({ filter: /lib[\\/]serverFlash(?:\.js)?$/ }, () => ({
        path: pathToFileURL(serverFlashModule).href, external: true,
    }));
} };
await build({
    ...bundleOptions,
    entryPoints: [resolve(root, 'resources/js/Components/toast.jsx')], outfile: toastModule,
    alias: { '@': resolve(root, 'resources/js'), sonner },
    plugins: [sharedServerFlash],
});
await import(pathToFileURL(toastModule).href);
const { serverFlash } = await import(pathToFileURL(serverFlashModule).href);

const cases = [
    ['Admin/GeneralSettings', 'Configurações atualizadas com sucesso.'],
    ['Admin/HomepageContent', 'Conteúdo da página inicial atualizado com sucesso.'],
    ['Admin/EmailSettings', 'Configurações atualizadas com sucesso.'],
    ['Admin/Houses/Edit', 'Casa atualizada com sucesso.'],
    ['Vouchers/Edit', 'Voucher atualizado com sucesso.'],
];
const pages = {};
for (const [path] of cases) {
    const out = join(dir, path.replaceAll('/', '-') + '.mjs');
    await build({
        ...bundleOptions,
        entryPoints: [resolve(root, `resources/js/Pages/${path}.jsx`)], outfile: out,
        alias: {
            '@': resolve(root, 'resources/js'), '@inertiajs/react': inertia,
            '@/Layouts/AuthenticatedLayout': layout, '@/Components/Modal': modal,
            '@/lib/compressImage': compressStub,
        },
        plugins: [sharedServerFlash, { name: 'shared-toast', setup(b) {
            b.onResolve({ filter: /Components[\\/]toast(?:\.jsx)?$/ }, () => ({
                path: pathToFileURL(toastModule).href, external: true,
            }));
        } }],
    });
    pages[path] = (await import(pathToFileURL(out).href)).default;
}

globalThis.route = name => `/test/${name}`;
const all = (node, predicate) => [
    ...(predicate(node) ? [node] : []),
    ...(node.children ?? []).flatMap(child => all(child, predicate)),
];
const text = node => node.text ?? (node.children ?? []).map(text).join('');
const button = (tree, label) => all(tree, node => node.type === 'button' && text(node).includes(label))[0];

function mount(path) {
    const toasts = new Map();
    const state = {
        page: { component: path, props: { flash: {}, errors: {} } }, forms: [],
        // O Sonner substitui o aviso com o mesmo ID; não junta textos diferentes.
        show(type, message, options) {
            assert.ok(options.id, 'o handleToast real fornece o ID ao Sonner');
            toasts.set(options.id, { type, message, ...options });
            return options.id;
        },
    };
    globalThis.__settingsToasts = state;
    const props = {
        auth: { user: {} }, settings: {}, roles: [], users: [], agents: [],
        house: { id: 1, title: 'Casa QA', images: [], documents: [] },
        voucher: { id: 1, name: 'Voucher QA', user_id: 1 },
        categories: ['leads'], userRelatedFields: {}, whatsapp: {},
        notificationTypes: [{ id: 1, key: 'synthetic', name: 'Tipo QA', category: 'leads', setting: { is_enabled: false } }],
    };
    let refresh;
    function Wrapper() {
        const [, update] = React.useState(0);
        refresh = () => update(value => value + 1);
        return React.createElement(pages[path], props);
    }
    const tree = render(React.createElement(Wrapper));
    const submit = () => {
        if (path === 'Admin/EmailSettings') {
            if (!button(tree, 'Guardar Todas')) {
                if (!all(tree, node => node.type === 'input' && node.props.type === 'checkbox').length) {
                    act(() => button(tree, 'Leads e Simulações').props.onClick());
                }
                const toggle = all(tree, node => node.type === 'input' && node.props.type === 'checkbox')[0];
                act(() => toggle.props.onChange({ target: { checked: !toggle.props.checked } }));
            }
            act(() => button(tree, 'Guardar Todas').props.onClick());
        } else {
            act(() => find(tree, 'form').props.onSubmit({ preventDefault() {} }));
        }
        assert.ok(state.request, 'a ação real da página tem de enviar o pedido');
        return state.request;
    };
    // A real Inertia 1.2 response: navigate (only when the URL changes), the
    // router `success` event, the visit's onSuccess, `finish`, onFinish, and
    // the microtask where lib/serverFlash decides which toast is shown.
    const respond = async (flash, { urlChanged = REDIRECTS_ELSEWHERE.has(path) } = {}) => {
        const response = { component: path, props: { flash, errors: {}, settings: {}, vhEuriborVersion: 'saved' } };
        if (urlChanged) serverFlash.navigate(response);
        serverFlash.success(response);
        state.page = response;
        const realTimeout = globalThis.setTimeout;
        try {
            // Regista a navegação adiada do voucher sem criar um temporizador.
            globalThis.setTimeout = callback => { state.redirect = callback; return 0; };
            act(() => { state.request.options.onSuccess?.(response); refresh(); });
        } finally {
            globalThis.setTimeout = realTimeout;
        }
        serverFlash.finish();
        act(() => state.request.options.onFinish?.());
        await new Promise(r => setImmediate(r));
    };
    return { state, toasts, tree, submit, respond };
}

// Houses and Vouchers redirect to their list (URL changes); the three settings
// pages redirect back() to the same URL, where Inertia fires no `navigate`.
const REDIRECTS_ELSEWHERE = new Set(['Admin/Houses/Edit', 'Vouchers/Edit']);

for (const [path, message] of cases) {
    test(`${path}: uma gravação apresenta um único sucesso com a mensagem do servidor`, async () => {
        const app = mount(path);
        app.submit();
        await app.respond({ success: message });
        assert.equal(app.toasts.size, 1);
        const [toast] = app.toasts.values();
        assert.equal(toast.type, 'success');
        // LF-1622 — the server sentence is the title on every page (Email
        // Settings used to say only «Sucesso»).
        assert.equal(toast.message, message);
        if (path === 'Admin/EmailSettings') assert.equal(button(app.tree, 'Guardar Todas'), undefined);
        if (path === 'Vouchers/Edit') assert.equal(typeof app.state.redirect, 'function');
    });

    test(`${path}: uma falha de validação continua a apresentar erro, sem sucesso`, () => {
        const app = mount(path);
        app.submit();
        act(() => app.state.request.options.onError({ vh_default_euribor: 'Valor inválido.' }));
        assert.equal(app.toasts.size, 1);
        assert.equal([...app.toasts.values()][0].type, 'error');
    });
}

test('HomepageContent: gravar com ficheiro apresenta um sucesso e limpa os uploads pendentes', async () => {
    const app = mount('Admin/HomepageContent');
    act(() => app.state.forms.at(-1).setData('homepage_welcome_image', new Blob(['QA'], { type: 'image/png' })));
    assert.equal(app.submit().options.forceFormData, true);
    await app.respond({ success: 'Conteúdo da página inicial atualizado com sucesso.' });
    assert.equal(app.toasts.size, 1);
    for (const key of ['homepage_welcome_image', 'homepage_news_image', 'homepage_news_button_pdf']) {
        assert.equal(app.state.forms.at(-1).data[key], null);
    }
});

test('HomepageContent: guardar enquanto a imagem é preparada não envia nada', async () => {
    const app = mount('Admin/HomepageContent');
    let finishCompress;
    const compressed = new Blob(['QA'], { type: 'image/jpeg' });
    app.state.compress = () => new Promise(r => { finishCompress = () => r(compressed); });
    const fileInput = all(app.tree, node => node.type === 'input' && node.props.type === 'file')[0];
    act(() => { fileInput.props.onChange({ target: { files: [new Blob(['raw'], { type: 'image/png' })], value: 'x' } }); });
    const save = button(app.tree, 'A preparar a imagem');
    assert.ok(save, 'o botão diz que a imagem está a ser preparada');
    assert.equal(save.props.disabled, true);
    act(() => find(app.tree, 'form').props.onSubmit({ preventDefault() {} }));
    assert.equal(app.state.request, undefined, 'nada é enviado sem a imagem');
    // A compressão acaba: o botão volta e a gravação leva a imagem.
    await act(async () => { finishCompress(); await new Promise(r => setImmediate(r)); });
    assert.ok(button(app.tree, 'Guardar Alterações'));
    assert.equal(app.state.forms.at(-1).data.homepage_welcome_image, compressed);
});

test('Houses/Edit: falta de certificado mantém um único aviso, sem falso sucesso', async () => {
    const app = mount('Admin/Houses/Edit');
    app.submit();
    await app.respond({ warning: 'Casa atualizada, mas não publicada: falta o Certificado Energético.' });
    assert.equal(app.toasts.size, 1);
    assert.equal([...app.toasts.values()][0].type, 'warning');
});

test('EmailSettings: uma recusa do servidor mantém o erro visível uma única vez', async () => {
    const app = mount('Admin/EmailSettings');
    app.submit();
    await app.respond({ error: 'Esta notificação não está ativada.' });
    assert.equal(app.toasts.size, 1);
    const [toast] = app.toasts.values();
    assert.equal(toast.type, 'error');
    assert.equal(toast.message, 'Esta notificação não está ativada.');
});

for (const [path, message] of cases) {
    test(`${path}: uma segunda gravação volta a mostrar um único sucesso`, async () => {
        const app = mount(path);
        app.submit();
        await app.respond({ success: message });
        app.toasts.clear(); // o utilizador fechou o primeiro aviso
        app.state.request = undefined;
        app.submit();
        await app.respond({ success: message });
        assert.equal(app.toasts.size, 1);
        assert.equal([...app.toasts.values()][0].type, 'success');
    });
}
