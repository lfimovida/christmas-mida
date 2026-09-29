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

test('features.experimental === true liga', () => {
    // Âncora positiva: o caminho «ligado» existe e lê a prop certa.
    assert.deepEqual(withProps({ features: { experimental: true } }), { experimental: true });
});

test('ausente, false ou lixo desliga', () => {
    for (const props of [{}, { features: null }, { features: {} }, { features: { experimental: false } },
        { features: { experimental: 'true' } }, { features: { experimental: 1 } }, { features: { experimental: {} } }]) {
        assert.deepEqual(withProps(props), { experimental: false }, JSON.stringify(props));
    }
});
