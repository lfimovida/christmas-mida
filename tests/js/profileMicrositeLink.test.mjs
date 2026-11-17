// LF-100331 (revisão do #403) — o Perfil desenhava o link do microsite a partir
// de auth.user.microsite_slug, sem passar por User::micrositeUrl: quem passou
// para o back-office com um slug antigo via um link que dava 404. Agora a
// página usa a prop micrositeUrl (null quando o microsite não está vivo) e
// ignora o slug cru.
//
// Testa-se a página real, renderizada, com o cartão real do microsite.
//
// Correr: `node tests/js/profileMicrositeLink.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

const stubSrc = `
import React from 'react';
export const Head = () => null;
export const router = { post() {}, delete() {} };
export const usePage = () => ({ props: {} });
// LF-100369 — os botões base importam Link (modo href, B9).
export const Link = ({ children }) => React.createElement('a', null, children);
export default function Stub({ children }) { return React.createElement('div', null, children); }
`;

globalThis.route = (name, slug) => '/__route__/' + name + '/' + slug;

const dir = bundleDir('profile-');
const stub = join(dir, 'stub.js');
writeFileSync(stub, stubSrc);

const out = join(dir, 'edit.mjs');
await build({
    entryPoints: [join(root, 'resources/js/Pages/Profile/Edit.jsx')],
    outfile: out,
    bundle: true,
    format: 'esm',
    platform: 'node',
    jsx: 'automatic',
    logLevel: 'silent',
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    alias: { '@': join(root, 'resources/js') },
    plugins: [{
        name: 'stubs',
        setup(b) {
            // O layout, o Inertia e os formulários do Perfil não interessam aqui;
            // o MicrositeLinkCard (e os seus componentes) é o real.
            b.onResolve({ filter: /^@inertiajs\/react$|Layouts\/AuthenticatedLayout$|Partials\/(DeleteUserForm|UpdatePasswordForm|UpdateProfileInformationForm)$/ }, () => ({ path: stub }));
        },
    }],
    loader: { '.jsx': 'jsx', '.js': 'jsx' },
});

const { default: Edit } = await import(pathToFileURL(out).href);
const render = (user, props) => renderToStaticMarkup(
    React.createElement(Edit, { auth: { user }, mustVerifyEmail: false, status: null, ...props }),
);

// Âncora: com a URL do servidor, o cartão aparece com ESSA URL.
const live = render({ microsite_slug: 'sara-pinto' }, { micrositeUrl: 'https://lf.test/consultor/sara-pinto' });
assert.match(live, /O meu microsite/, 'âncora: o cartão desenha-se');
assert.match(live, /https:\/\/lf\.test\/consultor\/sara-pinto/, 'a URL do servidor');
assert.doesNotMatch(live, /__route__/, 'não constrói a URL a partir do slug');
console.log('  ok - microsite vivo: o cartão mostra a URL do servidor');

// Slug antigo, mas o servidor diz que não há microsite vivo: sem cartão.
for (const props of [{ micrositeUrl: null }, {}]) {
    const html = render({ microsite_slug: 'sara-pinto' }, props);
    assert.doesNotMatch(html, /O meu microsite/, 'sem micrositeUrl, sem cartão');
    assert.doesNotMatch(html, /sara-pinto/, 'o slug cru não aparece');
}
console.log('  ok - slug antigo sem microsite vivo: nenhum cartão');

// LF-1493 — cartão de visita: o Perfil mostra o campo ao próprio, com a
// pré-visualização pela rota autenticada (nunca um URL de ficheiro).
const withCard = render({}, { businessCard: { userId: 7, has: true } });
assert.match(withCard, /Cartão de visita/, 'o campo desenha-se');
assert.match(withCard, /\/__route__\/business-card\.show\/7/, 'a pré-visualização vai pela rota autenticada');
assert.match(withCard, /Substituir/, 'o próprio pode substituir');
const noCard = render({}, { businessCard: { userId: 7, has: false } });
assert.match(noCard, /Ainda não foi carregado/, 'sem cartão, diz-o');
assert.match(noCard, /Carregar/, 'e oferece o carregamento');
console.log('  ok - cartão de visita no perfil');
