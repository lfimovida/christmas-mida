// LF-1152 — regras do formulário do simulador de saúde + o que os dois
// componentes fazem ao agregado quando o visitante o desmarca ou carrega em «−».
//
// Duas metades, porque não há harness de DOM neste repositório:
//   1. as regras puras de resources/js/lib/healthFormRules.js — em particular
//      a comparação do cônjuge tem de ser NUMÉRICA: um `=== 2` deixava passar
//      um cônjuge de 15 anos sempre que o grau chegava como "2" (string), e só
//      o servidor o apanhava (LF-100177);
//   2. a ligação no componente (SimulatorHealth.jsx),
//      lida do código-fonte como faz simulatorResultsSlotWiring.test.mjs:
//      desmarcar o agregado esvazia `houseHolders`, «−» remove a linha do
//      estado e validateForm() usa as regras partilhadas.
//
//   node --test tests/js/healthFormRules.test.mjs
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

import {
    validateHealthForm,
    householdWithoutRow,
    clearedHousehold,
    isSpouse,
    MESSAGES,
    SPOUSE_RELATIONSHIP_CODE,
    SPOUSE_MIN_AGE,
} from "../../resources/js/lib/healthFormRules.js";

const root = join(dirname(fileURLToPath(import.meta.url)), "..", "..");

const form = (overrides = {}) => ({
    hasPolicyholder: false,
    householdSelected: false,
    policyHolderAge: "",
    houseHolders: [],
    ...overrides,
});

// ---------------------------------------------------------------------------
// 1. Regras puras
// ---------------------------------------------------------------------------

test("sem tomador nem agregado: «Seleccione uma das opções»", () => {
    const { isValid, errors } = validateHealthForm(form());
    assert.equal(isValid, false);
    assert.equal(errors.generic, MESSAGES.pickOne);
    assert.equal(errors.policyHolderAge, "");
    assert.deepEqual(errors.houseHolders, []);
});

test("tomador marcado sem idade: «Indique a idade do tomador»", () => {
    const { isValid, errors } = validateHealthForm(form({ hasPolicyholder: true }));
    assert.equal(isValid, false);
    assert.equal(errors.policyHolderAge, MESSAGES.policyHolderAgeMissing);
    assert.equal(errors.generic, "", "com o tomador marcado não há erro genérico");
});

test("idade do tomador: 18 a 66 inclusive, como string ou número", () => {
    for (const age of ["17", "67", 17, 67, "abc", "0"]) {
        const { isValid, errors } = validateHealthForm(form({ hasPolicyholder: true, policyHolderAge: age }));
        assert.equal(isValid, false, `idade ${JSON.stringify(age)} devia ser recusada`);
        assert.equal(errors.policyHolderAge, MESSAGES.policyHolderAgeRange);
    }
    for (const age of ["18", "66", 18, 66, "40", "31.5"]) {
        const { isValid, errors } = validateHealthForm(form({ hasPolicyholder: true, policyHolderAge: age }));
        assert.equal(isValid, true, `idade ${JSON.stringify(age)} devia ser aceite`);
        assert.equal(errors.policyHolderAge, "");
    }
});

test("linha do agregado em branco: idade e parentesco em falta", () => {
    const { isValid, errors } = validateHealthForm(form({
        householdSelected: true,
        houseHolders: [{ age: "", relationship: "" }],
    }));
    assert.equal(isValid, false);
    assert.equal(errors.houseHolders[0].age, MESSAGES.householdAgeMissing);
    assert.equal(errors.houseHolders[0].relationship, MESSAGES.relationshipMissing);
});

test("cônjuge com menos de 16 anos é recusado quer o grau venha como número quer como string", () => {
    // O selector entrega o rv_code tal como vem do servidor; a regra não pode
    // depender do tipo. Um `=== 2` no código volta a deixar passar o caso "2".
    assert.equal(SPOUSE_RELATIONSHIP_CODE, 2);
    assert.equal(SPOUSE_MIN_AGE, 16);
    for (const relationship of [2, "2"]) {
        const { isValid, errors } = validateHealthForm(form({
            householdSelected: true,
            houseHolders: [{ age: "15", relationship }],
        }));
        assert.equal(isValid, false, `grau ${JSON.stringify(relationship)} com 15 anos devia ser recusado`);
        assert.equal(errors.houseHolders[0].age, MESSAGES.spouseTooYoung);
        assert.equal(errors.houseHolders[0].relationship, undefined);
    }
    assert.equal(isSpouse("2"), true);
    assert.equal(isSpouse(2), true);
    assert.equal(isSpouse("3"), false);
    assert.equal(isSpouse(""), false);
    assert.equal(isSpouse(undefined), false);
});

test("cônjuge com 16 anos passa; filho com 15 não é cônjuge e passa", () => {
    assert.equal(validateHealthForm(form({
        householdSelected: true,
        houseHolders: [{ age: "16", relationship: "2" }],
    })).isValid, true);
    const child = validateHealthForm(form({
        householdSelected: true,
        houseHolders: [{ age: "15", relationship: "3" }, { age: 0, relationship: 3 }],
    }));
    assert.equal(child.isValid, true, "um recém-nascido (idade 0) é uma linha válida, não uma linha vazia");
    assert.deepEqual(child.errors.houseHolders, [{}, {}]);
});

test("os erros do agregado ficam alinhados por índice com as linhas", () => {
    const { errors } = validateHealthForm(form({
        householdSelected: true,
        houseHolders: [
            { age: "40", relationship: "2" },
            { age: "", relationship: "3" },
            { age: "12", relationship: "" },
        ],
    }));
    assert.deepEqual(errors.houseHolders[0], {});
    assert.equal(errors.houseHolders[1].age, MESSAGES.householdAgeMissing);
    assert.equal(errors.houseHolders[2].relationship, MESSAGES.relationshipMissing);
});

test("agregado desmarcado: as linhas não são validadas", () => {
    // (Com o LF-1152 já nem existem — ver clearedHousehold — mas a regra tem de
    // continuar a ignorá-las, por segurança.)
    const { isValid, errors } = validateHealthForm(form({
        hasPolicyholder: true,
        policyHolderAge: "35",
        householdSelected: false,
        houseHolders: [{ age: "15", relationship: "2" }],
    }));
    assert.equal(isValid, true);
    assert.deepEqual(errors.houseHolders, []);
});

test("tomador e agregado válidos ao mesmo tempo", () => {
    const { isValid, errors } = validateHealthForm(form({
        hasPolicyholder: true,
        policyHolderAge: "35",
        householdSelected: true,
        houseHolders: [{ age: "33", relationship: 2 }, { age: "4", relationship: 3 }],
    }));
    assert.equal(isValid, true);
    assert.deepEqual(errors, { generic: "", policyHolderAge: "", houseHolders: [{}, {}] });
});

test("nunca lança com um agregado que não é lista", () => {
    for (const houseHolders of [null, undefined, "x", 3, [null]]) {
        assert.doesNotThrow(() => validateHealthForm(form({ householdSelected: true, houseHolders })));
    }
});

test("«−» remove a linha do estado e devolve uma lista nova", () => {
    const rows = [{ age: "40", relationship: "2" }, { age: "15", relationship: "2" }];
    const out = householdWithoutRow(rows, 1);
    assert.deepEqual(out, [{ age: "40", relationship: "2" }]);
    assert.equal(rows.length, 2, "não muta a lista de entrada");
    assert.notEqual(out, rows);
    assert.deepEqual(householdWithoutRow(rows, 0), [{ age: "15", relationship: "2" }]);
    assert.deepEqual(householdWithoutRow(rows, 7), rows, "índice fora da lista: nada muda");
    assert.deepEqual(householdWithoutRow(undefined, 0), []);
});

test("desmarcar o agregado dá um agregado vazio", () => {
    assert.deepEqual(clearedHousehold(), []);
    assert.notEqual(clearedHousehold(), clearedHousehold(), "uma lista nova de cada vez");
});

test("cenário do card: cônjuge adicionado, agregado desmarcado, simular → só o tomador", () => {
    // 1. marca agregado e mete um cônjuge de 15 anos
    let houseHolders = [{ age: "15", relationship: "2" }];
    let householdSelected = true;
    assert.equal(validateHealthForm(form({ hasPolicyholder: true, policyHolderAge: "40", householdSelected, houseHolders })).isValid, false);
    // 2. desmarca o agregado — as linhas saem do estado
    houseHolders = clearedHousehold();
    householdSelected = false;
    const result = validateHealthForm(form({ hasPolicyholder: true, policyHolderAge: "40", householdSelected, houseHolders }));
    assert.equal(result.isValid, true);
    // 3. o pedido leva um agregado vazio: o servidor não tem nenhum cônjuge para recusar
    assert.deepEqual(houseHolders, []);
});

// ---------------------------------------------------------------------------
// 2. Ligação nos componentes (código-fonte)
// ---------------------------------------------------------------------------

for (const file of ["SimulatorHealth.jsx"]) {
    const src = readFileSync(join(root, "resources/js/Components/Simulator", file), "utf8");

    test(`${file}: validateForm() usa as regras partilhadas, sem cópia local`, () => {
        assert.match(src, /import \{[^}]*validateHealthForm[^}]*\} from "@\/lib\/healthFormRules"/);
        assert.match(src, /validateHealthForm\(\{\s*hasPolicyholder,\s*householdSelected,\s*policyHolderAge: formData\.policyHolderAge,\s*houseHolders: formData\.houseHolders,?\s*\}\)/);
        assert.doesNotMatch(src, /relationship[^\n]*===\s*2\b/, "a comparação do cônjuge voltou a estar no componente");
        assert.doesNotMatch(src, /Idade do cônjuge/, "a mensagem do cônjuge voltou a estar no componente");
        assert.doesNotMatch(src, /Limite de idade entre/, "as regras de idade voltaram a estar no componente");
    });

    test(`${file}: desmarcar o agregado esvazia houseHolders no estado`, () => {
        assert.match(src, /const toggleHousehold = \(\) => \{[\s\S]*?houseHolders: clearedHousehold\(\)[\s\S]*?setHouseholdSelected\(!householdSelected\);[\s\S]*?\};/);
        // LF-100369 C2 — a linha é um <label> à volta do Checkbox: o clique no
        // texto chega à caixa pelo browser, e o onChange é o ÚNICO handler (um
        // onClick na linha voltaria a chamar o toggle duas vezes por clique).
        assert.equal((src.match(/onChange=\{toggleHousehold\}/g) || []).length, 1, "o Checkbox chama toggleHousehold");
        assert.equal((src.match(/onClick=\{toggleHousehold\}/g) || []).length, 0, "a linha não tem handler próprio");
        assert.match(src, /<label className="flex items-center cursor-pointer">\s*<Checkbox[\s\S]*?onChange=\{toggleHousehold\}[\s\S]*?<\/label>/, "o texto do agregado está no <label> da caixa");
        assert.doesNotMatch(src, /setHouseholdSelected\(\s*!householdSelected\s*\);\s*\}\}/, "há um toggle inline antigo que não limpa o agregado");
    });

    test(`${file}: «−» remove a linha de formData.houseHolders (por índice)`, () => {
        assert.match(src, /const handleRemove = \(index\) => \{[\s\S]*?setHouseholdInputs\(\(prev\) => prev\.filter\(\(_, i\) => i !== index\)\);[\s\S]*?houseHolders: householdWithoutRow\(prev\.houseHolders, index\)[\s\S]*?\};/);
        assert.match(src, /onSubClicked=\{\(\) => handleRemove\(index\)\}/);
        assert.doesNotMatch(src, /item\.id !== idToRemove/, "o filtro antigo por id (que nem batia com o índice) voltou");
    });
}
