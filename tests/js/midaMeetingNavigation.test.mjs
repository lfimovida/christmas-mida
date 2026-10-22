import { test } from 'node:test';
import assert from 'node:assert/strict';
import { loadComponent, loadPage, renderPage } from './renderPage.mjs';

globalThis.window = { Laravel: {}, location: { origin: 'http://localhost' } };
globalThis.__meetingNavProps = {};
const inertiaStub = `
import { createElement } from 'react';
export const usePage = () => ({ props: globalThis.__meetingNavProps });
export const Link = ({ href, children, ...props }) => createElement('a', { href, ...props }, children);
export const router = { post() {}, get() {}, visit() {}, reload() {} };
export const Head = () => null;
export const useForm = (data = {}) => ({ data, errors: {}, processing: false, setData() {}, post() {} });
`;
const Navigation = await loadComponent('Components/Mida/MeetingNavigation.jsx', { inertiaStub });
const Meetings = await loadPage('Mida/Reunioes/Index.jsx', { inertiaStub });
const Finance = await loadPage('Mida/Financeiro/Index.jsx', { inertiaStub });
globalThis.document = { querySelector: () => null };
const auth = { user: { id: 1, name: 'Perfil sintético', roles: ['CEO'] } };

test('CEO switches between existing direct routes with exactly one current view', () => {
    globalThis.__meetingNavProps = { routeAccess: { midaMeetings: true, midaMeetingFinance: true } };
    for (const [active, route, label] of [['meetings', 'index', 'Reuniões'], ['finance', 'finance', 'Custos']]) {
        const html = renderPage(Navigation, { active });
        assert.match(html, /href="\/__route__\/mida-meetings.index"/);
        assert.match(html, /href="\/__route__\/mida-meetings.finance"/);
        assert.equal((html.match(/aria-current="page"/g) || []).length, 1);
        assert.match(html, new RegExp(`href="/__route__/mida-meetings.${route}" aria-current="page"[^>]*>${label}</a>`));
        assert.match(html, /!border-accent/);
    }
});

test('SuperAdmin finance page has only Costs and no operational controls or meeting destination', () => {
    globalThis.__meetingNavProps = { routeAccess: { midaMeetings: false, midaMeetingFinance: true } };
    const html = renderPage(Finance, { auth: { user: { ...auth.user, roles: ['SuperAdmin'] } }, finance: { from: '2026-10-01' } });
    assert.match(html, /aria-current="page"[^>]*>Custos<\/a>/);
    assert.doesNotMatch(html, /mida-meetings.index|Enviar a Mida|Silenciar|Descarregar/);
});

test('meeting page marks Meetings active and preserves existing management', () => {
    globalThis.__meetingNavProps = { routeAccess: { midaMeetings: true, midaMeetingFinance: true } };
    const html = renderPage(Meetings, { auth });
    assert.match(html, /aria-current="page"[^>]*>Reuniões<\/a>/);
    assert.match(html, /Enviar a Mida a uma reunião/);
    assert.match(html, />Custos<\/a>/);
});

test('other roles and absent or malformed flags never gain a destination', () => {
    globalThis.__meetingNavProps = { routeAccess: { midaMeetings: true, midaMeetingFinance: false } };
    assert.doesNotMatch(renderPage(Navigation, { active: 'meetings' }), /mida-meetings.finance|Custos/);
    for (const routeAccess of [undefined, {}, { midaMeetings: 'true', midaMeetingFinance: 1 }]) {
        globalThis.__meetingNavProps = { routeAccess };
        assert.equal(renderPage(Navigation, { active: 'finance' }), '');
    }
});
