// LF-100281 — «a resposta ao gravar traz os valores antigos».
//
// A causa não era a que o card supunha. O servidor lê sempre de volta o que
// acabou de escrever (`tests/Feature/CreditSimulatorSettingsTest.php` prende-o).
// O que estava velho era o que a PÁGINA guardava: o `useForm` fixa a `version`
// do bloqueio otimista (H-B) no primeiro render e nunca mais a relê, por isso a
// SEGUNDA gravação seguida ia com a versão de antes da primeira, era recusada,
// e a resposta trazia os valores anteriores — quem confirmasse pela resposta
// concluía exactamente o contrário do que tinha acabado de fazer.
//
// Dois outros testemunhos do estado do servidor viviam no mesmo sítio e tinham
// o mesmo defeito: a tabela fiscal em vigor à chegada e a confirmação da L&F
// dessa altura, que é contra o que se calcula o aviso «isto vai remover a
// confirmação».
//
//   node --test tests/js/creditSimulatorSettingsServerState.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadPageModule } from './renderPage.mjs';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const src = readFileSync(join(root, 'resources/js/Pages/Admin/CreditSimulatorSettings.jsx'), 'utf8');

const { serverStateFromResponse } = await loadPageModule('Admin/CreditSimulatorSettings.jsx');

/** Uma resposta Inertia a uma gravação, como o `onSuccess` a recebe. */
const response = (overrides = {}) => ({
    props: {
        version: 'v-depois-de-gravar',
        settings: {
            imt_hpp_continente: [
                { limit: 106346, rate: 0, abate: null },
                { limit: null, rate: 6, abate: 6382 },
            ],
            selo: { aquisicao_pct: 0.8, credito_pct_ate_5_anos: 0.5, credito_pct_5_ou_mais_anos: 0.6 },
            imt_confirmed: false,
            ...(overrides.settings ?? {}),
        },
        ...overrides.props,
    },
});

test('o estado do servidor é lido da RESPOSTA, não dos props do primeiro carregamento', () => {
    const state = serverStateFromResponse(response());

    assert.equal(state.version, 'v-depois-de-gravar');
    assert.equal(state.confirmed, false);
    assert.ok(state.fiscal.includes('106346'), 'a fotografia fiscal tem de ser a dos valores gravados');
});

test('a confirmação da L&F re-arma com o que o servidor GRAVOU, não com o que foi submetido', () => {
    // H-A: alterar a tabela remove a confirmação. Depois disso, a página tem de
    // passar a saber que já NÃO havia confirmação — senão continuava a avisar
    // «isto vai remover a confirmação» sobre uma confirmação que já caiu.
    assert.equal(serverStateFromResponse(response({ settings: { imt_confirmed: true } })).confirmed, true);
    assert.equal(serverStateFromResponse(response({ settings: { imt_confirmed: false } })).confirmed, false);
});

test('uma tabela diferente dá uma fotografia fiscal diferente', () => {
    const antes = serverStateFromResponse(response()).fiscal;
    const depois = serverStateFromResponse(
        response({ settings: { selo: { aquisicao_pct: 1.2, credito_pct_ate_5_anos: 0.5, credito_pct_5_ou_mais_anos: 0.6 } } })
    ).fiscal;

    assert.notEqual(antes, depois, 'sem isto, o aviso do H-A não distinguia tabelas');
});

test('uma resposta sem props não rebenta a página', () => {
    const state = serverStateFromResponse(undefined);

    assert.equal(state.version, '');
    assert.equal(state.confirmed, false);
});

// ------------------------------------------------------------------ ligação
// A função pode estar certa e não ser chamada. Estas asserções são a única
// coisa que prende o `onSuccess` ao formulário.

test('gravar com sucesso re-arma os três testemunhos a partir da resposta', () => {
    const submit = src.slice(src.indexOf('const submit = (e) =>'), src.indexOf('const bracketError ='));
    assert.ok(submit.length > 0, 'o submit não foi encontrado');

    assert.match(submit, /onSuccess: \(page\) => \{/, 'sem onSuccess a página nunca sabe o que ficou gravado');
    assert.match(submit, /const server = serverStateFromResponse\(page\);/);
    // A versão do bloqueio otimista, na forma funcional: entre a submissão e a
    // resposta o utilizador pode ter escrito, e a forma não-funcional do
    // `setData` deitaria isso fora.
    assert.match(submit, /setData\(\(current\) => \(\{ \.\.\.current, version: server\.version \}\)\);/);
    assert.match(submit, /loadedFiscal\.current = server\.fiscal;/);
    assert.match(submit, /wasConfirmed\.current = server\.confirmed;/);
});

test('a recusa por desactualização diz o que aconteceu em vez de mandar procurar campos', () => {
    const submit = src.slice(src.indexOf('const submit = (e) =>'), src.indexOf('const bracketError ='));

    // «Verifique os valores assinalados» manda procurar um campo a vermelho que
    // não existe: nesta recusa os valores estão bons, o que está velho é a página.
    assert.match(submit, /message: formErrors\?\.version \|\| "Verifique os valores assinalados\."/);
});

// ------------------------------------------------------ a classe, não a instância
// Este defeito foi encontrado por acaso, não por procura. A guarda abaixo é a
// procura: QUALQUER página que carregue um testemunho do estado do servidor no
// seu `useForm` tem o mesmo problema à espera, porque o `useForm` fixa os dados
// no primeiro render e nunca mais os relê. Hoje só há uma página assim.

const pagesWithAServerToken = () => {
    const found = [];
    const walk = (dir) => {
        for (const entry of readdirSync(dir, { withFileTypes: true })) {
            const full = join(dir, entry.name);
            if (entry.isDirectory()) {
                walk(full);
            } else if (entry.name.endsWith('.jsx')) {
                const body = readFileSync(full, 'utf8');
                // `version,` como campo do useForm: o testemunho do bloqueio otimista.
                if (/useForm\(\{[\s\S]{0,400}?\n\s*version,/.test(body)) found.push(full);
            }
        }
    };
    walk(join(root, 'resources/js/Pages'));

    return found;
};

test('nenhuma página manda um testemunho do servidor sem o re-armar na resposta', () => {
    const pages = pagesWithAServerToken();
    assert.ok(pages.length > 0, 'a procura tem de encontrar pelo menos a página que originou o card');

    for (const page of pages) {
        const body = readFileSync(page, 'utf8');
        assert.match(
            body,
            /onSuccess: \(page\) => \{/,
            `${page}: carrega uma \`version\` do servidor e nunca a volta a ler da resposta — `
                + 'a segunda gravação seguida vai ser recusada e a resposta vai trazer os valores anteriores'
        );
    }
});

test('a `version` continua a ser submetida — o bloqueio otimista não foi desligado', () => {
    // A forma preguiçosa de fazer a segunda gravação passar seria deixar de
    // mandar a versão (o servidor não bloqueia quando ela vem vazia). Isso
    // resolvia o sintoma e deitava fora a guarda que impede duas pessoas de se
    // reverterem em silêncio.
    assert.match(src, /const \{ data, setData, post, transform, processing, errors \} = useForm\(\{\s*\n(?:[^\n]*\n)*?\s*version,/);
});
