// Business Partner picker search (LF-1105) — pure logic, run under node:
//
//   node tests/js/businessPartnerSearch.test.mjs
//
// Covers what the first version got wrong on a real credit process:
// - with a partner selected, a search with no matches still showed that partner
//   and never the "no results" message (the kept selection counted as a match);
// - phones are stored as typed, so "912345678" did not find "912 345 678" and
//   the +351 prefix broke the match both ways;
// - the option did not show the phone, so a phone match could not be confirmed.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import {
    normalizePartnerSearch,
    partnerMatchesSearch,
    filterPartnerOptions,
    partnerOptionLabel,
} from "../../resources/js/lib/businessPartnerSearch.js";

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log("  ok -", name);
}

const ana = { id: 1, name: "Ana Conceição", email: "ana.conceicao@exemplo.pt", phone: "912 345 678" };
const bruno = { id: 2, name: "Bruno Matos", email: "bruno.matos@exemplo.pt", phone: "961234567" };
const carla = { id: 3, name: "Carla Sá", email: "carla.sa@exemplo.pt", phone: "+351 933 000 111" };
const semTelefone = { id: 4, name: "Duarte Lima", email: "duarte@exemplo.pt", phone: null };
const partners = [ana, bruno, carla, semTelefone];

const names = (result) => result.options.map((p) => p.name);

test("normalises accents, case and surrounding spaces", () => {
    assert.equal(normalizePartnerSearch("  Conceição SÁ "), "conceicao sa");
    assert.equal(normalizePartnerSearch(null), "");
});

test("no search: every option, every option counts", () => {
    const r = filterPartnerOptions(partners, "   ", "2");
    assert.deepEqual(names(r), ["Ana Conceição", "Bruno Matos", "Carla Sá", "Duarte Lima"]);
    assert.equal(r.matchCount, 4);
    assert.equal(r.query, "");
});

test("matches name and email without accents or case", () => {
    assert.deepEqual(names(filterPartnerOptions(partners, "conceicao")), ["Ana Conceição"]);
    assert.deepEqual(names(filterPartnerOptions(partners, "SA")), ["Carla Sá"]);
    assert.deepEqual(names(filterPartnerOptions(partners, "BRUNO.MATOS@")), ["Bruno Matos"]);
});

test("the selected partner is kept in the list but is not a match", () => {
    const r = filterPartnerOptions(partners, "zzz", "2");
    assert.deepEqual(names(r), ["Bruno Matos"]);
    assert.equal(r.matchCount, 0, "a search with no matches must report 0 even with a partner selected");
});

test("a numeric selectedId behaves like the select's string value", () => {
    const r = filterPartnerOptions(partners, "zzz", 3);
    assert.deepEqual(names(r), ["Carla Sá"]);
    assert.equal(r.matchCount, 0);
});

test("the selected partner that does match counts once", () => {
    const r = filterPartnerOptions(partners, "matos", "2");
    assert.deepEqual(names(r), ["Bruno Matos"]);
    assert.equal(r.matchCount, 1);
});

test("phone search ignores spaces in the stored number", () => {
    assert.deepEqual(names(filterPartnerOptions(partners, "912345678")), ["Ana Conceição"]);
    assert.deepEqual(names(filterPartnerOptions(partners, "912 345 678")), ["Ana Conceição"]);
});

test("phone search ignores the +351 / 00351 prefix on either side", () => {
    assert.deepEqual(names(filterPartnerOptions(partners, "933000111")), ["Carla Sá"]);
    assert.deepEqual(names(filterPartnerOptions(partners, "+351961234567")), ["Bruno Matos"]);
    assert.deepEqual(names(filterPartnerOptions(partners, "00351 961 234 567")), ["Bruno Matos"]);
    assert.deepEqual(names(filterPartnerOptions(partners, "351961234567")), ["Bruno Matos"]);
    assert.deepEqual(names(filterPartnerOptions(partners, "+351 961")), ["Bruno Matos"]);
});

test("a partial phone with dashes or dots still matches", () => {
    assert.deepEqual(names(filterPartnerOptions(partners, "961-234")), ["Bruno Matos"]);
    assert.deepEqual(names(filterPartnerOptions(partners, "000.111")), ["Carla Sá"]);
});

test("digits inside a text search do not trigger a phone match", () => {
    assert.equal(partnerMatchesSearch(bruno, "matos 961"), false);
    assert.equal(partnerMatchesSearch(semTelefone, "912"), false);
});

test("a partner without phone or email never breaks the filter", () => {
    const partial = { id: 9, name: "Sem dados" };
    assert.deepEqual(names(filterPartnerOptions([partial, bruno], "961")), ["Bruno Matos"]);
    assert.deepEqual(names(filterPartnerOptions([partial], "sem")), ["Sem dados"]);
});

test("the option label shows the phone when there is one", () => {
    assert.equal(partnerOptionLabel(bruno), "Bruno Matos — bruno.matos@exemplo.pt · 961234567");
    assert.equal(partnerOptionLabel(semTelefone), "Duarte Lima — duarte@exemplo.pt");
    assert.equal(partnerOptionLabel({ name: "Só nome" }), "Só nome");
});

test("the +351 of the stored phone is not part of the number (no match across the prefix)", () => {
    // Âncora: o número nacional encontra-se.
    assert.equal(partnerMatchesSearch(carla, "933"), true);
    // "1933" só existiria colando o 1 do 351 ao 933.
    assert.equal(partnerMatchesSearch(carla, "1933"), false);
});

test("the partner card lists the filtered options and says when nothing matches", () => {
    const root = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
    const detail = readFileSync(join(root, "resources/js/Pages/ProcessManagement/Detail.jsx"), "utf8");
    assert.match(detail, /\{filteredPartnerOptions\.map\(\(p\) => \(/);
    assert.match(detail, /Nenhum parceiro corresponde à pesquisa\./);
});

console.log(`\n${passed} passed`);
