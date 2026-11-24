// LF-100260 — useFeatures() lê `features.experimental` das props partilhadas
// e só responde «ligado» a um `true` verdadeiro: uma página sem a prop, ou com
// lixo ("true" em string, 1, um objecto), conta como desligado. É o que impede
// uma proposta experimental de aparecer em produção por engano.
//
//   node --test tests/js/useFeatures.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { loadModule } from './renderPage.mjs';

// usePage() devolve o que o teste puser em globalThis.__lfProps.
const { useFeatures } = await loadModule('Components/Hooks/useFeatures.jsx', {
    inertiaStub: 'export const usePage = () => ({ props: globalThis.__lfProps });',
});
const withProps = (props) => {
    globalThis.__lfProps = props;
    return useFeatures();
};

// LF-100828: o hook devolve TODAS as flags (LF-1683 juntou platformV2Shell e o
// teste, que comparava o objeto inteiro com { experimental }, ficou vermelho em
// main desde 0c8abe807). Cada flag tem a mesma regra: só um `true` verdadeiro liga.
// LF-101103: LF-1681 (main 186cfac3d) juntou platformV2Type ao hook sem o pôr aqui, e este teste ficou
// vermelho em main (0/5). A lista acompanha o hook; o teste continua a exigir as flags exatas.
// LF-1710 junta needsYou (NEEDS_YOU_ENABLED); LF-1687 junta homeV2Ceo.
const FLAGS = ['experimental', 'platformV2Shell', 'needsYou', 'homeV2Ceo', 'platformV2Type', 'insuranceProposal2'];
const allOff = Object.fromEntries(FLAGS.map((f) => [f, false]));

test('o hook devolve exatamente as flags conhecidas', () => {
    // Uma flag nova no hook obriga a pô-la aqui (e a testar a regra dela).
    assert.deepEqual(Object.keys(withProps({})).sort(), [...FLAGS].sort());
});

for (const flag of FLAGS) {
    test(`features.${flag} === true liga só essa flag`, () => {
        // Âncora positiva: o caminho «ligado» existe e lê a prop certa.
        assert.deepEqual(withProps({ features: { [flag]: true } }), { ...allOff, [flag]: true });
    });

    test(`${flag}: ausente, false ou lixo desliga`, () => {
        for (const props of [{}, { features: null }, { features: {} }, { features: { [flag]: false } },
            { features: { [flag]: 'true' } }, { features: { [flag]: 1 } }, { features: { [flag]: {} } }]) {
            assert.deepEqual(withProps(props), allOff, JSON.stringify(props));
        }
    });
}
