// LOW-1 (revisão #337) — os erros POR CAMPO que o servidor devolve num 422
// (capital abaixo do mínimo do produto, idade fora dos limites) têm de sair
// debaixo do campo, como os erros do lado do browser. Antes ninguém lia
// `result.errors`: a mensagem aparecia só no painel e no toast, ao contrário
// do que o cartão e o PR diziam.
//
// Este ficheiro cobre as três coisas que o revisor pediu, porque a terceira
// (o estado partilhado) é a arriscada:
//   1. o mapeamento é pelas chaves do servidor e sobrevive às formas que o
//      Laravel usa (lista de mensagens, string solta, lixo);
//   2. o erro do servidor é limpo quando o visitante mexe no campo — a mesma
//      função que limpa os do browser, porque o estado é um só;
//   3. a submissão seguinte não deixa um erro do servidor «colado» por cima
//      da validação do browser.
//
//   node --test tests/js/vpServerFieldErrors.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { serverFieldErrors, validateVpForm } from '../../resources/js/lib/vpFormRules.js';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const vpSource = readFileSync(join(root, 'resources/js/Components/Simulator/SimulatorVP.jsx'), 'utf8');

// ---------------------------------------------------------------- 1. mapping

test('as chaves são as do servidor e fica a primeira mensagem de cada campo', () => {
    assert.deepEqual(
        serverFieldErrors({
            capital: ['O capital mínimo deste produto é 120 000 €.'],
            birthDay1Insurance: ['Limite de idade entre os 18 e os 70 anos', 'outra'],
        }),
        {
            capital: 'O capital mínimo deste produto é 120 000 €.',
            birthDay1Insurance: 'Limite de idade entre os 18 e os 70 anos',
        }
    );
});

test('uma mensagem solta (sem lista) também serve', () => {
    assert.deepEqual(serverFieldErrors({ capital: 'Introduza o capital seguro' }), {
        capital: 'Introduza o capital seguro',
    });
});

test('respostas sem `errors` dão um objecto vazio, nunca rebentam', () => {
    for (const input of [undefined, null, {}, [], 'erro', 42]) {
        assert.deepEqual(serverFieldErrors(input), {}, `entrada: ${JSON.stringify(input)}`);
    }
});

test('entradas vazias ou não-texto são descartadas em vez de desenharem uma caixa vazia', () => {
    assert.deepEqual(serverFieldErrors({ capital: [], parcel: [''], date: [null], risks: {} }), {});
});

test('as chaves do servidor são as que o formulário desenha', () => {
    // Se o servidor mudar de nomes, isto falha — e é o que garante que a
    // mensagem sai DEBAIXO do campo e não apenas no painel.
    const mapped = serverFieldErrors({
        capital: ['x'],
        birthDay1Insurance: ['y'],
        birthDay2Insurance: ['z'],
    });

    for (const field of Object.keys(mapped)) {
        assert.match(
            vpSource,
            new RegExp(`fieldErrors\\.${field}|errors=\\{fieldErrors\\}`),
            `o campo ${field} não é desenhado a partir de fieldErrors`
        );
    }
});

// ------------------------------------------- 2. e 3. o estado é partilhado

test('a resposta de erro do servidor é escrita no MESMO estado dos erros do browser', () => {
    assert.match(vpSource, /setFieldErrors\(serverFieldErrors\(result\.errors\)\)/);
});

test('mexer num campo limpa o erro desse campo, venha ele do servidor ou do browser', () => {
    // clearFieldErrors apaga por chave, sem olhar à origem — é o que faz com
    // que um 422 do servidor desapareça assim que o visitante corrige o campo.
    const clear = vpSource.match(/const clearFieldErrors = \(\.\.\.names\) => \{[\s\S]*?\n    \};/);
    assert.ok(clear, 'clearFieldErrors deixou de existir');
    assert.match(clear[0], /delete next\[name\]/);
    assert.doesNotMatch(clear[0], /server|origem|source/i, 'a limpeza não pode distinguir a origem do erro');

    // e é chamada a partir dos dois handlers de edição
    assert.match(vpSource, /const handleChange = \([\s\S]{0,200}clearFieldErrors\(name\)/);
    assert.match(vpSource, /const handleInputChange = \([\s\S]{0,300}clearFieldErrors\(name\)/);
});

test('a submissão seguinte substitui tudo pela validação do browser (nada fica colado)', () => {
    // setFieldErrors(validation.errors) corre no início do handleSubmit, antes
    // do fetch: um erro do servidor da tentativa anterior não sobrevive.
    const submit = vpSource.slice(vpSource.indexOf('const handleSubmit'));
    const setFromValidation = submit.indexOf('setFieldErrors(validation.errors)');
    const setFromServer = submit.indexOf('setFieldErrors(serverFieldErrors(result.errors))');

    assert.ok(setFromValidation > -1 && setFromServer > -1, 'as duas escritas têm de existir');
    assert.ok(
        setFromValidation < setFromServer,
        'a validação do browser tem de correr primeiro, senão o erro do servidor fica por cima'
    );
    assert.ok(
        submit.indexOf('fetchWithCsrfRetry') > setFromValidation,
        'a validação do browser corre antes do pedido'
    );
});

test('a validação do browser continua a produzir as chaves que o servidor também usa', () => {
    const { errors } = validateVpForm(
        {
            birthDay1Insurance: '',
            numberOfInsurances: 1,
            capital: '',
            parcel: '',
            date: '',
            risks: [],
            policyHolderNIF: '',
        },
        { validRisk52Codes: [] }
    );

    assert.equal(errors.capital, 'Campo obrigatório');
    assert.equal(errors.birthDay1Insurance, 'Campo obrigatório');
});
