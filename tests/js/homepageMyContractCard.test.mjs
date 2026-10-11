// LF-1161 — o cartão «O Meu Contrato» na homepage de quem foi convertido.
//
// Validar o contrato converte o formando a Consultor / Diretor de Equipa /
// Diretor Distrital Júnior, e a página do contrato (onde lê que a cópia do
// BI/CC foi eliminada) deixava de ter caminho. O cartão só aparece quando
// `routeAccess.myContract` é true — a mesma regra que a página aplica
// (App\Support\ConsultantContractAccess); o lado do servidor está em
// AcademyConvertedContractReadOnlyTest e HomepageCardRouteCoherenceTest.
//
// Run: `node tests/js/homepageMyContractCard.test.mjs`.
import test from 'node:test';
import assert from 'node:assert';
import { loadComponent, renderPage } from './renderPage.mjs';

globalThis.window = { Laravel: {}, location: { origin: 'http://localhost' } };
globalThis.__lfPageProps = {};
const INERTIA_STUB = `
import { createElement } from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {} };
export const usePage = () => ({ props: globalThis.__lfPageProps });
export const Link = ({ href, children }) => createElement('a', { href }, children);
export const Head = () => null;
`;

const CARD_HREF = 'href="/__route__/academy.trainee.contract"';
const HOMEPAGES = [
    'Components/Homepage/Responsibilities/ConsultantResponsibilities.jsx',
    'Components/Homepage/Responsibilities/TeamDirectorResponsibilities.jsx',
    'Components/Homepage/Responsibilities/JuniorDistrictDirectorResponsibilities.jsx',
];

const baseProps = { errors: {}, auth: { user: { id: 1, roles: ['Consultant'], can_access_insurance: true } } };
const componentProps = { isOpen: true, user: { roles: ['Consultant'] } };

for (const file of HOMEPAGES) {
    const Component = await loadComponent(file, { inertiaStub: INERTIA_STUB });

    test(`${file}: com routeAccess.myContract=true o cartão aparece`, () => {
        globalThis.__lfPageProps = { ...baseProps, routeAccess: { myContract: true } };
        assert.ok(renderPage(Component, componentProps).includes(CARD_HREF));
    });

    test(`${file}: com routeAccess.myContract=false o cartão não aparece`, () => {
        globalThis.__lfPageProps = { ...baseProps, routeAccess: { myContract: false } };
        const html = renderPage(Component, componentProps);
        assert.ok(html.includes('href="/__route__/'), 'não renderizou cartão nenhum — a verificação seria vazia');
        assert.ok(!html.includes(CARD_HREF));
    });

    test(`${file}: sem a prop o cartão não aparece`, () => {
        globalThis.__lfPageProps = { ...baseProps };
        assert.ok(!renderPage(Component, componentProps).includes(CARD_HREF));
    });
}
