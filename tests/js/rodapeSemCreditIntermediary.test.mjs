// LF-1432 — GlitchTip (produção, 25/09 e 29/09, /inicio, Chrome Mobile):
// «Cannot read properties of undefined (reading 'entity')». O rodapé lia
// `creditIntermediary` sem guarda; uma página restaurada sem a prop
// partilhada derrubava a página pública toda. Sem a prop, a declaração legal
// tem de ficar VISIVELMENTE ausente (sem cópia de recurso), nunca rebentar.
//
// Correr: `node tests/js/rodapeSemCreditIntermediary.test.mjs`.
import assert from 'node:assert';
import { loadComponent, renderPage, plain } from './renderPage.mjs';

let passed = 0;
async function test(name, fn) { await fn(); passed++; console.log('  ok -', name); }

const stub = (ci) => `
export const usePage = () => ({ props: { errors: {}, auth: { user: null }, ${ci === undefined ? '' : `creditIntermediary: ${JSON.stringify(ci)},`} } });
export const Link = ({ children }) => children ?? null;
export const router = {};
`;
const CI = {
    entity: 'LIBERDADE FINANCEIRA, LDA', nif: '517750201', group: 'GRUPO X',
    bdpRegistrationNumber: '0007611', address: 'Portimão', lendersSentence: 'Banco A.',
};

for (const variant of ['default', 'credit']) {
    await test(`GuestFooter (${variant}) não rebenta sem a prop e omite a declaração`, async () => {
        const Footer = await loadComponent('Components/Guest/GuestFooter.jsx', { inertiaStub: stub(undefined) });
        const text = plain(renderPage(Footer, { variant }));
        assert.doesNotMatch(text, /Intermediação de Crédito:/);
        assert.doesNotMatch(text, /undefined/);
    });
    await test(`GuestFooter (${variant}) com a prop mantém a declaração`, async () => {
        const Footer = await loadComponent('Components/Guest/GuestFooter.jsx', { inertiaStub: stub(CI) });
        const text = plain(renderPage(Footer, { variant }));
        assert.match(text, /Intermediação de Crédito: Serviços prestados por LIBERDADE FINANCEIRA, LDA/);
    });
}

await test('CreditIntermediationDisclosure não rebenta sem a prop e não desenha nada', async () => {
    const C = await loadComponent('Components/Guest/CreditIntermediationDisclosure.jsx', { inertiaStub: stub(undefined) });
    assert.strictEqual(renderPage(C, {}), '');
});

console.log(`${passed} passed`);
