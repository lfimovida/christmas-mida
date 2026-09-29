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

for (const [file, key, routeName] of [
    ['Components/Homepage/ResponsibilityCards/Credit.jsx', 'personalCommissions', 'comissoes'],
    ['Components/Homepage/ResponsibilityCards/PoliciesAtRisk.jsx', 'atRiskPolicies', 'reminders.at-risk'],
]) {
    const Card = await loadComponent(file, { inertiaStub });

    test(`${key}: card follows the shared homepage audience`, () => {
        globalThis.__lfPageProps = { homepageNavigation: { [key]: true } };
        assert.ok(renderPage(Card).includes(`href="/__route__/${routeName}"`));

        globalThis.__lfPageProps = { homepageNavigation: { [key]: false } };
        assert.ok(!renderPage(Card).includes(`href="/__route__/${routeName}"`));
    });
}
