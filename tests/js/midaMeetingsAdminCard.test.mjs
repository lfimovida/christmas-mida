import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { loadComponent, renderPage } from './renderPage.mjs';

globalThis.window = { Laravel: {}, location: { origin: 'http://localhost' } };
globalThis.__midaAdminProps = {};
const inertiaStub = `
import { createElement } from 'react';
export const usePage = () => ({ props: globalThis.__midaAdminProps });
export const Link = ({ href, children, ...props }) => createElement('a', { href, ...props }, children);
export const router = { post() {}, get() {}, visit() {}, reload() {} };
export const Head = () => null;
`;
const Admin = await loadComponent('Components/Homepage/Responsibilities/TopLevel/AdministrationResponsibilities.jsx', { inertiaStub });
const Card = await loadComponent('Components/Homepage/ResponsibilityCards/MidaMeetings.jsx', { inertiaStub });
const urls = html => [...html.matchAll(/href="\/__route__\/(mida-meetings\.[^"]+)"/g)].map(match => match[1]);
function render(role, routeAccess) {
    globalThis.__midaAdminProps = { routeAccess };
    return renderPage(Admin, { isOpen: true, user: { roles: [role] }, userRole: role });
}

test('CEO gets one standard dark square administrative card opening meetings', () => {
    const html = render('CEO', { midaMeetings: true, midaMeetingFinance: true });
    assert.equal((html.match(/>Reuniões MIDA<\/span>/g) || []).length, 1);
    assert.deepEqual(urls(html), ['mida-meetings.index']);
    // LF-100369 (merge 19/10): o PR da auditoria visual passou os cartões a rounded-2xl; a forma escura e quadrada é a mesma.
    assert.match(html, /aspect-square rounded-(?:xl|2xl)[^\"]*bg-primary/);
    assert.match(html, /w-12 h-12 sm:w-16 sm:h-16 md:w-20 md:h-20 text-white/);
    assert.doesNotMatch(html, /w-full rounded-(?:xl|2xl) bg-accent/);
});

test('SuperAdmin gets Meetings when enabled by the server and Costs when operational access is revoked', () => {
    assert.deepEqual(urls(render('SuperAdmin', { midaMeetings: true, midaMeetingFinance: true })), ['mida-meetings.index']);
    const html = render('SuperAdmin', { midaMeetings: false, midaMeetingFinance: true });
    assert.deepEqual(urls(html), ['mida-meetings.finance']);
    assert.match(html, /Reuniões MIDA/);
});

test('other authorized roles follow independent server flags, without new role grants', () => {
    assert.deepEqual(urls(render('OperationsDirector', { midaMeetings: true, midaMeetingFinance: false })), ['mida-meetings.index']);
    assert.deepEqual(urls(render('AdministrativeCoordinator', { midaMeetings: false, midaMeetingFinance: true })), ['mida-meetings.finance']);
    assert.deepEqual(urls(render('Consultant', { midaMeetings: false, midaMeetingFinance: false })), []);
});

test('missing, false or malformed access flags never draw an empty card or grant through role names', () => {
    for (const routeAccess of [undefined, {}, { midaMeetings: false, midaMeetingFinance: false }, { midaMeetings: 'true', midaMeetingFinance: 1 }]) {
        globalThis.__midaAdminProps = { routeAccess };
        assert.equal(renderPage(Card, {}), '');
    }
    assert.doesNotMatch(render('CEO', {}), /Reuniões MIDA/);
});

test('existing administrative area owns the single card; global header has no meeting destinations', () => {
    const read = path => readFileSync(new URL('../../resources/js/' + path, import.meta.url), 'utf8');
    const admin = read('Components/Homepage/Responsibilities/TopLevel/AdministrationResponsibilities.jsx');
    assert.equal((admin.match(/<MidaMeetingsCard\s*\/>/g) || []).length, 1);
    assert.doesNotMatch(read('Layouts/AuthenticatedLayout.jsx'), /mida-meetings\.(index|finance)|aria-label="Área Mida"/);
});
