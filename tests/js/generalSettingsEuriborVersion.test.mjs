import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { build } from 'esbuild';
import { writeFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { pathToFileURL, fileURLToPath } from 'node:url';
import { bundleDir } from './bundleDir.mjs';
import { render, find, act } from './reactHarness.mjs';

const root = fileURLToPath(new URL('../../', import.meta.url));
const dir = bundleDir('general-settings-');
const inertia = join(dir, 'inertia.mjs');
const layout = join(dir, 'layout.mjs');
const toast = join(dir, 'toast.mjs');
writeFileSync(inertia, `
import React, { useState } from 'react';
export const Head = () => null;
export const Link = ({ children, ...props }) => React.createElement('a', props, children);
export const usePage = () => ({ props: { flash: {} } });
export function useForm(initial) {
    const [data, setData] = useState(initial);
    globalThis.__vhForm = { data, setData };
    return { data, setData, errors: {}, processing: false,
        post: (_url, options) => { globalThis.__vhPost = options; } };
}
`);
writeFileSync(layout, 'export default function Layout({ children }) { return children; }');
writeFileSync(toast, 'export const handleToast = payload => { globalThis.__vhToast = payload; };');
const outfile = join(dir, 'page.mjs');
await build({
    entryPoints: [resolve(root, 'resources/js/Pages/Admin/GeneralSettings.jsx')],
    outfile, bundle: true, format: 'esm', platform: 'node', jsx: 'automatic',
    external: ['react', 'react/jsx-runtime'],
    alias: {
        '@': resolve(root, 'resources/js'),
        '@inertiajs/react': inertia,
        '@/Layouts/AuthenticatedLayout': layout,
        '@/Components/toast': toast,
    },
});
const GeneralSettings = (await import(pathToFileURL(outfile).href)).default;
globalThis.route = name => `/test/${name}`;

test('successful saves rearm the Euribor value/version from the response for the next submission', () => {
    const tree = render(React.createElement(GeneralSettings, {
        auth: { user: { id: 1, roles: ['CEO'] } },
        settings: { vh_default_euribor: { value: '2.217' } },
        vhEuriborVersion: 'version-before',
    }));
    assert.equal(globalThis.__vhForm.data.vh_euribor_version, 'version-before');
    act(() => find(tree, 'form').props.onSubmit({ preventDefault() {} }));
    act(() => globalThis.__vhPost.onSuccess({ props: {
        vhEuriborVersion: 'version-after',
        settings: { vh_default_euribor: { value: '3.100' } },
    } }));
    assert.equal(globalThis.__vhForm.data.vh_euribor_version, 'version-after');
    assert.equal(globalThis.__vhForm.data.vh_default_euribor, '3.100');
    act(() => find(tree, 'form').props.onSubmit({ preventDefault() {} }));
    act(() => globalThis.__vhPost.onError({ vh_default_euribor: 'Recarregue a página.' }));
    assert.equal(globalThis.__vhToast.message, 'Recarregue a página.');
    assert.equal(globalThis.__vhForm.data.vh_euribor_version, 'version-after');
    assert.equal(globalThis.__vhForm.data.vh_default_euribor, '3.100');
});
