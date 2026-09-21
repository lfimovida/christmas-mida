// LF-1376 — o separador «Cobranças» nunca aparece a uma conta só de crédito.
//
// `DashboardController::charges()` abre com
// `abort_unless($user->can_access_insurance, 404)`. Um botão que leva a um 404
// lê-se como a página estar avariada, por isso tem de desaparecer.
//
// **Este teste vai por PAINEL, não por nome de papel**, e a razão é o defeito
// que o encontrou: a guarda tinha sido posta só no painel da Financeira, que é
// precisamente o único onde nunca faz falta — as contas sem
// `can_access_insurance` que existem são `CreditTeamManager`, papel que o
// `Pages/Dashboard/Index.jsx` não enumera e que por isso **cai no painel de
// Consultor**. Quem precisa da guarda não é um papel: é o painel que calha a
// essa pessoa.
//
// A lista de painéis também não é escrita à mão: descobre-se por quem importa
// o `ChargesNavButton`, mais uma verificação de que ninguém voltou a desenhar
// o botão à mão. Um painel novo entra na cobertura sozinho.
//
// Correr: `node tests/js/chargesTabCreditOnly.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { mkdtempSync, mkdirSync, writeFileSync, readdirSync, readFileSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');
const dashboardDir = join(root, 'resources/js/Components/Dashboard');

const INERTIA_STUB = `
import React from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {}, page: { url: '/painel' } };
export const usePage = () => ({ props: { features: {}, auth: { user: globalThis.__user } } });
export const Link = ({ href, children }) => React.createElement('a', { href }, children);
export const Head = () => null;
export const useForm = (data) => ({ data, setData() {}, post() {}, get() {}, processing: false, errors: {} });
`;

const INFOTIP_STUB = `
import React from 'react';
export default function InfoTip({ label = 'Mais informação', children }) {
    return React.createElement('span', { 'data-infotip': label }, children);
}
`;

globalThis.route = (name) => '/__route__/' + name;
globalThis.window = { location: { search: '', pathname: '/painel', origin: 'http://localhost' }, history: { state: {}, replaceState() {} } };

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'charges-tab-'));
const inertiaStub = join(dir, 'inertia-stub.js');
const infoTipStub = join(dir, 'infotip-stub.js');
writeFileSync(inertiaStub, INERTIA_STUB);
writeFileSync(infoTipStub, INFOTIP_STUB);

// --- Quem desenha o botão --------------------------------------------------

const panels = readdirSync(dashboardDir)
    .filter((f) => f.endsWith('.jsx') && f !== 'ChargesNavButton.jsx')
    .filter((f) => readFileSync(join(dashboardDir, f), 'utf8').includes('ChargesNavButton'))
    .sort();

// Chão: se um destes deixar de usar o componente partilhado, é porque voltou a
// desenhar o botão à mão — e a guarda deixou de o cobrir.
for (const expected of [
    'AdministrativeCoordinator.jsx',
    'CEODashboard.jsx',
    'Consultant.jsx',
    'FinancialDirectorDashboard.jsx',
    'JuniorDistrictDirectorDashboard.jsx',
    'TeamDirectorDashboard.jsx',
]) {
    assert.ok(panels.includes(expected), `${expected} deixou de usar o ChargesNavButton`);
}

// Ninguém pode desenhar o botão fora do componente partilhado.
for (const f of readdirSync(dashboardDir).filter((f) => f.endsWith('.jsx'))) {
    if (f === 'ChargesNavButton.jsx') continue;
    const src = readFileSync(join(dashboardDir, f), 'utf8');
    assert.ok(
        !/NavButton[^>]*dashboard\.charges/s.test(src),
        `${f} desenha o botão de Cobranças à mão — tem de usar o ChargesNavButton`,
    );
}

// --- Cada painel, com e sem seguros ----------------------------------------

let checked = 0;

for (const file of panels) {
    const out = join(dir, file.replace('.jsx', '.mjs'));
    await build({
        entryPoints: [join(dashboardDir, file)],
        outfile: out,
        bundle: true, format: 'esm', platform: 'node', jsx: 'automatic', logLevel: 'silent',
        define: { 'import.meta.env': '{}' },
        external: ['react', 'react-dom', 'react/jsx-runtime'],
        alias: { '@': join(root, 'resources/js'), '@inertiajs/react': inertiaStub },
        plugins: [{
            name: 'infotip-stub',
            setup(b) { b.onResolve({ filter: /(^|\/)InfoTip(\.jsx)?$/ }, () => ({ path: infoTipStub })); },
        }],
        banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
        loader: { '.jsx': 'jsx', '.js': 'jsx', '.css': 'empty', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl', '.webp': 'dataurl' },
    });

    const { default: Panel } = await import(pathToFileURL(out).href);

    // Uma referência que nenhum painel conhece: desenha-se só a barra de
    // separadores, que é o que este teste mede.
    const render = (user) => {
        globalThis.__user = user;
        return renderToStaticMarkup(
            React.createElement(Panel, { role: 'QualquerPapel', reference: '__barra__', resultados: {} }),
        );
    };

    const creditOnly = render({ can_access_insurance: false });
    assert.ok(
        !creditOnly.includes('>Cobranças</div>'),
        `${file}: conta só de crédito não pode ver o botão de Cobranças (charges() devolve-lhe 404)`,
    );

    const withInsurance = render({ can_access_insurance: true });
    assert.ok(
        withInsurance.includes('>Cobranças</div>'),
        `${file}: uma conta com seguros tem de continuar a ver o botão`,
    );

    // A coluna tem `true` por defeito; uma página sem o utilizador partilhado
    // dá `undefined`. Nesses casos mostra-se o botão, como sempre se mostrou —
    // só um `false` explícito o esconde.
    for (const user of [undefined, {}, { can_access_insurance: null }]) {
        assert.ok(
            render(user).includes('>Cobranças</div>'),
            `${file}: só um can_access_insurance === false esconde o botão (recebido: ${JSON.stringify(user)})`,
        );
    }

    checked += 1;
}

assert.strictEqual(checked, panels.length);
assert.ok(checked >= 6, `esperavam-se pelo menos 6 painéis com o botão, verificados ${checked}`);

console.log(`chargesTabCreditOnly: ok (${checked} painéis: ${panels.map((f) => f.replace('.jsx', '')).join(', ')})`);
