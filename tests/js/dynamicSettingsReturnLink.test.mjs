import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { build } from 'esbuild';
import { writeFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { bundleDir } from './bundleDir.mjs';

const root = fileURLToPath(new URL('../../', import.meta.url));
const dir = bundleDir('dynamic-settings-');
const inertia = join(dir, 'inertia.mjs');
const layout = join(dir, 'layout.mjs');
writeFileSync(inertia, `
import React from 'react';
export const Head = () => null;
export const Link = ({ children, ...props }) => React.createElement('a', props, children);
export const router = { post() {} };
export const usePage = () => ({ props: { flash: { success: 'Decisão registada.' } } });
export const useForm = data => ({ data, errors: {}, clearErrors() {}, setError() {}, setData() {} });
`);
writeFileSync(layout, 'export default function Layout({ children }) { return children; }');
// The decision confirmation (#578) is a Radix dialog; nothing is asked in a static render.
const ask = join(dir, 'ask.mjs');
writeFileSync(ask, 'export function useAskDialog() { return [async () => false, null]; }');
const outfile = join(dir, 'page.mjs');
await build({
    entryPoints: [resolve(root, 'resources/js/Pages/Admin/DynamicSettings.jsx')],
    outfile, bundle: true, format: 'esm', platform: 'node', jsx: 'automatic',
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    alias: {
        '@': resolve(root, 'resources/js'),
        '@inertiajs/react': inertia,
        '@/Layouts/AuthenticatedLayout': layout,
        '@/Components/AskDialog': ask,
    },
});
const DynamicSettings = (await import(pathToFileURL(outfile).href)).default;
globalThis.route = name => name === 'admin.dynamic-settings.index' ? '/admin/variaveis-dinamicas' : `/test/${name}`;

const proposal = {
    id: 7, current_value: { aquisicao_pct: 0.123 }, proposed_value: null,
    status: 'reviewed', applied_value: null, decision_note: 'Validação sintética',
    decider: 'CEO sintético', decided_at: '2026-10-07T15:00:00Z',
    observation: { provider: 'dre', variable_key: 'selo', value: null, unit: 'review_required',
        reference_date: '2026-09-28', metadata: {} },
};
const render = (selectedProposal, proposals = [proposal]) => renderToStaticMarkup(React.createElement(DynamicSettings, {
    auth: { user: { id: 1 } }, selectedProposal,
    proposals: { data: proposals, links: [] }, canDecide: true, euriborFrequency: 'monthly_average',
}));

for (const status of ['pending', 'reviewed', 'approved', 'rejected', 'stale']) {
    test(`focused ${status} proposal has a clear link to the complete listing`, () => {
        const html = render(7, [{ ...proposal, status }]);
        assert.match(html, /<a[^>]*href="\/admin\/variaveis-dinamicas"[^>]*>Voltar às propostas<\/a>/);
        assert.match(html, /Decisão registada\./);
        assert.match(html, /Validação sintética/);
        assert.match(html, /CEO sintético/);
        // #691 F7: the decision time in Lisbon, dd/mm/aaaa hh:mm, not raw ISO.
        assert.match(html, /07\/10\/2026 16:00/);
        assert.doesNotMatch(html, /2026-10-07T15:00:00Z/);
    });
}
test('complete listing does not display a redundant return link', () => {
    assert.doesNotMatch(render(null), /Voltar às propostas/);
});
test('empty focused result still offers a way back to all proposals', () => {
    assert.match(render(999, []), /href="\/admin\/variaveis-dinamicas"[^>]*>Voltar às propostas<\/a>/);
});
