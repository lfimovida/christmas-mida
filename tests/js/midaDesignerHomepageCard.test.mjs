import test from 'node:test';
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { loadComponent, renderPage } from './renderPage.mjs';

globalThis.window = { location: { origin: 'http://localhost' } };
globalThis.__designerProps = {};

const inertiaStub = `
import { createElement } from 'react';
export const usePage = () => ({ props: globalThis.__designerProps });
export const Link = ({ href, children }) => createElement('a', { href }, children);
`;

const Responsibilities = await loadComponent(
    'Components/Homepage/Responsibilities/3DDesignerResponsibilities.jsx',
    { inertiaStub },
);
globalThis.route = (name) => name === 'admin.mida-assets.index'
    ? '/admin/mida-assets'
    : `/__route__/${name}`;

test('a página própria usa os cartões de responsabilidades do 3D Designer', () => {
    const page = readFileSync('resources/js/Pages/Homepage/3DDesigner.jsx', 'utf8');
    assert.match(page, /Responsibilities\/3DDesignerResponsibilities/);
});

test('o único card do 3D Designer abre os assets visuais da MIDA', () => {
    globalThis.__designerProps = { canManageMidaVisualAssets: true };
    const html = renderPage(Responsibilities, {});
    assert.deepStrictEqual([...html.matchAll(/<a href="([^"]+)"/g)].map((match) => match[1]), ['/admin/mida-assets']);
    assert.match(html, /Assets visuais da MIDA/);
});

test('sem a permissão não há atalho administrativo', () => {
    globalThis.__designerProps = { canManageMidaVisualAssets: false };
    assert.doesNotMatch(renderPage(Responsibilities, {}), /<a href=/);
});
