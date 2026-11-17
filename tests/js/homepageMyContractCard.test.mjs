// LF-1161 — o cartão «O Meu Contrato» na homepage de quem foi convertido.
//
// Validar o contrato converte o formando a Consultor / Diretor de Equipa /
// Diretor Distrital Júnior, e a página do contrato (onde lê que a cópia do
// BI/CC foi eliminada) deixava de ter caminho. O cartão só aparece quando
// `routeAccess.myContract` é true — a mesma regra que a página aplica
// (App\Support\ConsultantContractAccess); o lado do servidor está em
// AcademyConvertedContractReadOnlyTest e HomepageCardRouteCoherenceTest.
//
// Ronda 4: o cartão segue a flag, não o cargo (quem foi convertido e depois
// promovido continua a tê-lo). Vive no HomepageLayout, que todas as homepages
// usam; a do formando desliga-o porque já o tem na grelha da Academia.
//
// Run: `node tests/js/homepageMyContractCard.test.mjs`.
import test from 'node:test';
import assert from 'node:assert';
import { readFileSync, readdirSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadComponent, loadModule, renderPage } from './renderPage.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');
const read = (rel) => readFileSync(resolve(root, 'resources/js', rel), 'utf8');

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
const baseProps = { errors: {}, auth: { user: { id: 1, roles: ['Coordinator'], can_access_insurance: true } } };

const { default: Card, MyContractSection } = await loadModule('Components/Homepage/ResponsibilityCards/MyContract.jsx', {
    inertiaStub: INERTIA_STUB,
});

test('o cartão aparece com routeAccess.myContract=true, qualquer cargo', () => {
    globalThis.__lfPageProps = { ...baseProps, routeAccess: { myContract: true } };
    assert.ok(renderPage(Card, {}).includes(CARD_HREF));
});

test('o cartão não aparece com a flag false ou sem a prop', () => {
    globalThis.__lfPageProps = { ...baseProps, routeAccess: { myContract: false } };
    assert.ok(!renderPage(Card, {}).includes(CARD_HREF));
    globalThis.__lfPageProps = { ...baseProps };
    assert.ok(!renderPage(Card, {}).includes(CARD_HREF));
});

test('a secção do layout segue só a flag (sem lista de cargos)', () => {
    for (const roles of [['Coordinator'], ['CEO'], ['Consultant'], []]) {
        const auth = { user: { id: 1, roles, can_access_insurance: true } };
        globalThis.__lfPageProps = { errors: {}, auth, routeAccess: { myContract: true } };
        assert.ok(renderPage(MyContractSection, {}).includes(CARD_HREF), `com a flag: ${roles}`);
        globalThis.__lfPageProps = { errors: {}, auth, routeAccess: { myContract: false } };
        assert.strictEqual(renderPage(MyContractSection, {}), '', `sem a flag: ${roles}`);
    }
});

test('o HomepageLayout desenha a secção, e só o formando a desliga', () => {
    const layout = read('Layouts/HomepageLayout.jsx');
    assert.ok(layout.includes('import { MyContractSection } from "@/Components/Homepage/ResponsibilityCards/MyContract"'));
    assert.ok(/showMyContract = true/.test(layout), 'ligada por omissão');
    assert.ok(layout.includes('{showMyContract && <MyContractSection />}'));

    const pagesDir = resolve(root, 'resources/js/Pages/Homepage');
    for (const file of readdirSync(pagesDir).filter((f) => f.endsWith('.jsx'))) {
        const src = readFileSync(resolve(pagesDir, file), 'utf8');
        // Cada homepage usa o layout (ou reutiliza outra homepage que o usa).
        assert.ok(
            src.includes('@/Layouts/HomepageLayout') || /from "\.\/[A-Za-z]+"/.test(src),
            `${file} não passa pelo HomepageLayout`,
        );
        const optsOut = src.includes('showMyContract={false}');
        assert.strictEqual(optsOut, file === 'Trainee.jsx', `${file}: showMyContract={false} só no formando`);
    }

    // O formando tem o seu «O Meu Contrato» na grelha da Academia.
    assert.ok(read('Components/Homepage/Responsibilities/TraineeResponsibilities.jsx').includes('route("academy.trainee.contract")'));
});

test('as grelhas por cargo já não desenham o cartão (não aparece duas vezes)', async () => {
    for (const file of [
        'Components/Homepage/Responsibilities/ConsultantResponsibilities.jsx',
        'Components/Homepage/Responsibilities/TeamDirectorResponsibilities.jsx',
        'Components/Homepage/Responsibilities/JuniorDistrictDirectorResponsibilities.jsx',
    ]) {
        const Component = await loadComponent(file, { inertiaStub: INERTIA_STUB });
        globalThis.__lfPageProps = { ...baseProps, routeAccess: { myContract: true } };
        const html = renderPage(Component, { isOpen: true, user: { roles: ['Consultant'] } });
        assert.ok(html.includes('href="/__route__/'), `${file}: não renderizou cartão nenhum — a verificação seria vazia`);
        assert.ok(!html.includes(CARD_HREF), `${file}: cartão duplicado com o do layout`);
    }
});

