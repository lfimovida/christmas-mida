// LF-100429 — o Registo interno não pede à Designer 3D (externa, não paga pela
// plataforma) os dados de pagamento nem os da estrutura comercial (RGPD,
// minimização). O servidor é quem decide (StaffController); aqui assere-se o
// HTML REAL das páginas Staff/Create e Staff/Edit com o cargo escolhido, e que
// a recusa «apólices ativas» aparece junto ao cargo. O layout autenticado é
// trocado por um que só desenha os filhos.
//
// Correr: `node tests/js/staffDesignerPayrollFields.test.mjs`.
import assert from 'node:assert';
import { test } from 'node:test';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { mkdtempSync, mkdirSync, writeFileSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

globalThis.route = (name) => `/__route__/${name}`;
globalThis.__form = {};
globalThis.__formErrors = {};
globalThis.__pageErrors = {};

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'staff-designer-'));
const inertiaStub = join(dir, 'inertia-stub.js');
writeFileSync(inertiaStub, `
import React from 'react';
export const router = { get() {}, visit() {}, reload() {}, post() {}, put() {}, patch() {}, delete() {} };
export const usePage = () => ({ props: { errors: globalThis.__pageErrors } });
export const Link = ({ href, children }) => React.createElement('a', { href }, children);
export const Head = () => null;
export const useForm = (initial) => ({
    data: { ...initial, ...globalThis.__form },
    setData() {}, post() {}, patch() {}, reset() {},
    processing: false,
    errors: globalThis.__formErrors,
});
`);
const layoutStub = join(dir, 'layout-stub.jsx');
writeFileSync(layoutStub, `export default function Layout({ children }) { return children; }`);

async function loadPage(page) {
    const out = join(dir, `${page.replace('/', '-')}.mjs`);
    await build({
        entryPoints: [join(root, 'resources/js/Pages', `${page}.jsx`)],
        outfile: out,
        bundle: true,
        format: 'esm',
        platform: 'node',
        jsx: 'automatic',
        logLevel: 'silent',
        banner: { js: "import { createRequire as __createRequire } from 'node:module'; const require = __createRequire(import.meta.url);" },
        define: { 'import.meta.env': '{}' },
        external: ['react', 'react-dom', 'react/jsx-runtime'],
        alias: { '@': join(root, 'resources/js'), '@inertiajs/react': inertiaStub },
        loader: { '.js': 'jsx' },
        plugins: [{
            name: 'layout-stub',
            setup(b) {
                b.onResolve({ filter: /Layouts\/GenericResponsibilityLayout$/ }, () => ({ path: layoutStub }));
            },
        }],
    });

    return (await import(pathToFileURL(out).href)).default;
}

const roles = [
    { id: 4, name: 'Consultant', display_name: 'Consultor(a)', disabled: false },
    { id: 31, name: '3D Designer', display_name: 'Designer 3D', disabled: false },
];

const Create = await loadPage('Staff/Create');
const Edit = await loadPage('Staff/Edit');

function renderCreate(roleId, form = {}, possibleSupervisors = []) {
    globalThis.__form = { role: roleId, ...form };
    globalThis.__formErrors = {};

    return renderToStaticMarkup(React.createElement(Create, {
        auth: { user: { roles: [{ name: 'CEO' }] } },
        roles,
        commissionTypes: [],
        possibleSupervisors,
        possibleResponsiblePersons: [],
        possibleCreditManagers: [],
    }));
}

function renderEdit(roleName, { formErrors = {}, pageErrors = {} } = {}) {
    globalThis.__form = {};
    globalThis.__formErrors = formErrors;
    globalThis.__pageErrors = pageErrors;

    return renderToStaticMarkup(React.createElement(Edit, {
        auth: { user: { roles: [{ name: 'CEO' }] } },
        user: { id: 77, name: 'Pessoa Sete', email: 'pessoa-7@invalid.example', role: roleName, birth_date: '1990-01-19', phone_number: '912345679', taxpayer_number: '123456789', iban: 'PT50000201231234567890154', register_date: '2026-01-01' },
        roles,
        allowedRoleNames: ['Consultant', '3D Designer'],
        possibleSupervisors: [],
        possibleResponsiblePersons: [],
        canEditRole: true,
        canEditAgentCode: true,
    }));
}

const PAYROLL = [/Data de Nascimento/, /name="iban"/, /name="taxpayer_number"/];
const STRUCTURE = [/Código de Agente/, /Interno \(pagamento de salário\)/, /Gestor\(a\) de Crédito predefinida/];

test('Registo interno: um Consultor continua a ver os campos de pagamento e da estrutura', () => {
    const html = renderCreate('4');
    for (const field of [...PAYROLL, ...STRUCTURE]) {
        assert.match(html, field);
    }
});

test('Registo interno: a Designer 3D não vê IBAN, NIF, data de nascimento nem os campos das comissões', () => {
    const html = renderCreate('31');
    // Âncora: o formulário desenhou-se (nome, email, telefone ficam).
    assert.match(html, /Nome Completo/);
    assert.match(html, /name="phone_number"/);
    for (const field of [...PAYROLL, ...STRUCTURE]) {
        assert.doesNotMatch(html, field);
    }
});

test('Editar: a ficha de uma Designer 3D esconde IBAN, NIF e data de nascimento; a de um Consultor não', () => {
    const consultant = renderEdit('Consultant');
    for (const field of PAYROLL) {
        assert.match(consultant, field);
    }

    const designer = renderEdit('3D Designer');
    assert.match(designer, /name="phone_number"/);
    for (const field of PAYROLL) {
        assert.doesNotMatch(designer, field);
    }
});

test('Editar: a recusa «apólices ativas» aparece junto ao cargo, venha do formulário ou do popup/histórico', () => {
    const message = 'Não é possível passar a Designer 3D: tem 2 apólices ativas em seu nome. Reatribua a carteira a outro consultor primeiro.';
    const escaped = message.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

    assert.doesNotMatch(renderEdit('Consultant'), /role="alert"/);
    assert.match(renderEdit('Consultant', { formErrors: { role_change: message } }), new RegExp(escaped));
    assert.match(renderEdit('Consultant', { pageErrors: { role_change: message } }), new RegExp(escaped));
});

test('Registo interno: o Superior mostra o que vai ser gravado (o bloco desmonta-se com o cargo Designer 3D)', () => {
    // Revisão PR-479-d3d-B (B1): o select não era controlado; Consultor → Designer
    // 3D → Consultor voltava a mostrar «Sem Supervisor(a)» com o superior 9 ainda
    // nos dados, e o servidor gravava-o.
    const people = [{ id: 9, name: 'Superior Nove', role: 'TeamDirector' }];
    const html = renderCreate('4', { supervisor: '9' }, people);
    assert.match(html, /<option value="9" selected="">Superior Nove/);
    assert.doesNotMatch(renderCreate('4', { supervisor: '' }, people), /<option value="9" selected/);
});
