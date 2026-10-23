// LF-100271 — «Leads (CRM)» no «Navegar por objetivo» do /painel segue a
// audiência do cartão «Centro de Leads» (decisão de 17/09/2026): some quando o
// servidor diz homepageNavigation.leadCentre === false, fica nos outros casos.
import test from 'node:test';
import assert from 'node:assert';
import { loadComponent, renderPage } from './renderPage.mjs';

globalThis.window = { Laravel: {}, location: { origin: 'http://localhost' } };
globalThis.__lfPageProps = {};

const inertiaStub = `
import { createElement } from 'react';
export const usePage = () => ({ props: globalThis.__lfPageProps });
export const router = { visit() {} };
export const Link = ({ href, children }) => createElement('a', { href }, children);
`;

const Navigate = await loadComponent('Components/Dashboard/NavigatePerObjective.jsx', { inertiaStub });
// As listas do separador Pessoal (Personal.jsx).
const personal = { fixed: ['simulate', 'proposal-review', 'processes'], defaults: ['leads-crm', 'leads', 'at-risk', 'calendar'] };
const leadsCrm = 'href="/__route__/leads.index"';

test('the Lead Centre audience keeps «Leads (CRM)» on the dashboard', () => {
    globalThis.__lfPageProps = { routeAccess: {}, homepageNavigation: { leadCentre: true } };
    assert.ok(renderPage(Navigate, personal).includes(leadsCrm));
});

test('a profile outside the Lead Centre audience does not get «Leads (CRM)», and the slot goes to the next default', () => {
    globalThis.__lfPageProps = { routeAccess: {}, homepageNavigation: { leadCentre: false } };
    const html = renderPage(Navigate, personal);
    assert.ok(!html.includes(leadsCrm));
    assert.ok(html.includes('href="/__route__/reminders.at-risk"'));
    // LF-100369 G7 — «Calendário» saiu do catálogo (a página só diz «em breve»):
    // o lugar livre não vai para ele.
    assert.ok(!html.includes('href="/__route__/calendar"'));
});

test('an earned «Leads (CRM)» shortcut is hidden too', () => {
    globalThis.__lfPageProps = { routeAccess: {}, objectiveShortcuts: ['leads-crm'], homepageNavigation: { leadCentre: false } };
    assert.ok(!renderPage(Navigate, personal).includes(leadsCrm));
});

// Revisão do #501: a aba «Leads» do /painel (dashboard.leads), que fica no
// lugar do atalho, tinha um botão «Abrir Centro de Leads» sem condição.
const LeadsDashboard = await loadComponent('Components/Dashboard/Leads.jsx', { inertiaStub });
const resultados = { funnel: [], kpis: {}, proposal_funnel: [], filters: {} };

test('the /painel Leads tab links to the Lead Centre only for its audience', () => {
    globalThis.__lfPageProps = { homepageNavigation: { leadCentre: true } };
    assert.ok(renderPage(LeadsDashboard, { resultados }).includes(leadsCrm));

    globalThis.__lfPageProps = { homepageNavigation: { leadCentre: false } };
    assert.ok(!renderPage(LeadsDashboard, { resultados }).includes(leadsCrm));
});
