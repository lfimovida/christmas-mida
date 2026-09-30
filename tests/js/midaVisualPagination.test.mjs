import test from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { mkdirSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import React from 'react';
import { act, find, render } from './reactHarness.mjs';

const root = fileURLToPath(new URL('../..', import.meta.url));

async function loadPage() {
    const dir = join(root, 'node_modules', '.cache', 'lf-js-tests'); mkdirSync(dir, { recursive: true });
    const outfile = join(dir, `mida-pagination-${Date.now()}.mjs`);
    const stubs = new Map([
        ['@inertiajs/react', `import React from 'react'; export const Head=()=>null; export const Link=(p)=>React.createElement('a',p,p.children); export const router={on:()=>()=>{},post(){},delete(){}}; export function useForm(initial){const [data,set]=React.useState(initial);return {data,setData:(k,v)=>set(typeof k==='object'?k:{...data,[k]:v}),post(){},processing:false,errors:{}}}`],
        ['lucide-react', `import React from 'react'; export const Trash2=(p)=>React.createElement('trash',p);`],
        ['@/Layouts/AuthenticatedLayout', `import React from 'react'; export default ({children})=>React.createElement('layout',null,children);`],
    ]);
    const plugin = { name: 'mida-page-stubs', setup(b) {
        b.onResolve({ filter: /.*/ }, ({ path }) => stubs.has(path) ? ({ path, namespace: 'mida-page-stub' }) : undefined);
        b.onLoad({ filter: /.*/, namespace: 'mida-page-stub' }, ({ path }) => ({ contents: stubs.get(path), loader: 'js' }));
    } };
    await build({ entryPoints: [join(root, 'resources/js/Pages/Admin/MidaVisualAssets.jsx')], outfile, bundle: true, format: 'esm', platform: 'node', jsx: 'automatic', external: ['react', 'react/jsx-runtime'], logLevel: 'silent', plugins: [plugin] });
    return import(pathToFileURL(outfile).href);
}

function all(node, type, result = []) {
    for (const child of node.children ?? []) { if (child.type === type) result.push(child); all(child, type, result); }
    return result;
}

test('release search is available for every source slot and stale responses cannot replace newer results', async () => {
    const { default: Page } = await loadPage();
    globalThis.route = (name, id) => `/test/${name}${id ? `/${id}` : ''}`;
    globalThis.window = { setTimeout, clearTimeout, location: { href: 'http://localhost/' }, prompt: () => '', confirm: () => false };
    const pending = [];
    globalThis.fetch = (_url, options) => new Promise((resolve, reject) => {
        pending.push({ resolve, reject, signal: options.signal });
        options.signal.addEventListener('abort', () => reject(new Error('aborted')));
    });
    const initial = [{ id: 1, note: 'Recent', environment: { original_name: 'office.glb' }, bust: { original_name: 'bust.glb' }, full: { original_name: 'full.glb' }, scene: {} }];
    const tree = render(React.createElement(Page, { auth: { user: {} }, releases: initial, releasesPagination: {}, events: [], eventsPagination: {} }));
    await act(async () => {});
    const inputs = all(tree, 'input');
    const search = inputs.find((input) => input.props.placeholder === 'ID ou nota da release');
    assert.ok(search, 'global release search input exists');
    assert.equal(all(tree, 'select').length, 4, 'all source selectors remain available');
    act(() => search.props.onChange({ target: { value: 'old' } }));
    await new Promise((resolve) => setTimeout(resolve, 280));
    act(() => search.props.onChange({ target: { value: 'new' } }));
    await new Promise((resolve) => setTimeout(resolve, 280));
    const latest = pending.at(-1);
    pending.slice(0, -1).forEach((request) => request.resolve({ ok: true, json: async () => ({ options: [{ id: 1, note: 'Old', environment: true }] }) }));
    act(() => latest.resolve({ ok: true, json: async () => ({ options: [{ id: 99, note: 'Newest', environment: true }] }) }));
    await new Promise((resolve) => setTimeout(resolve, 10));
    assert.equal(latest.signal.aborted, false);
    assert.ok(pending.some((request) => request.signal.aborted), 'previous request is cancelled');
    assert.ok(all(tree, 'option').some((option) => option.props.value === 99), 'latest response populates the selectors');
    assert.ok(!all(tree, 'option').some((option) => option.children.includes('Old')), 'stale response is ignored');
});

test('release and history pagination links preserve independent query parameters', async () => {
    const { default: Page } = await loadPage();
    globalThis.route = (name) => `/test/${name}`;
    globalThis.window = { setTimeout, clearTimeout, location: { href: 'http://localhost/' }, prompt: () => '', confirm: () => false };
    globalThis.fetch = async () => ({ ok: true, json: async () => ({ options: [] }) });
    const tree = render(React.createElement(Page, { auth: { user: {} }, releases: [], releasesPagination: { last_page: 2, current_page: 1, next_page_url: '/admin/mida-assets?releases_page=2&events_page=1' }, events: [], eventsPagination: { last_page: 2, current_page: 1, next_page_url: '/admin/mida-assets?releases_page=1&events_page=2' } }));
    const links = all(tree, 'a');
    assert.ok(links.some((link) => link.props.href.includes('releases_page=2')));
    assert.ok(links.some((link) => link.props.href.includes('events_page=2')));
    assert.ok(links.every((link) => link.props.preserveState && link.props.preserveScroll), 'paging preserves the upload/reuse form');
});
