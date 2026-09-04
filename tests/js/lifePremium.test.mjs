// LF-1145 — prémio fracionado do simulador Vida Habitação, com os números REAIS
// devolvidos pelo SOAP da Real Vida em cotações de leitura (03/09/2026):
//   • 200 000 €, 28 anos, 1 pessoa (31 a.), Morte + IAD:      PremioTotalAnual 68,768  → Mensal 5,73
//   • idem + ITP 60% + Doenças Graves:                          PremioTotalAnual 127,10  → Mensal 10,59
//   • 254 588,58 €, 35 anos, 2 pessoas, ITP 60% (sem DG):       PremioTotalAnual 341,852 → Trimestral 85,46 / Semestral 170,92
// O simulador da própria Real Vida, para o 1.º caso, mostra «TRIMESTRALMENTE
// 17,19 €» porque o recibo mensal (5,73) fica abaixo do mínimo de 10 €.
import test from "node:test";
import assert from "node:assert/strict";
import {
    lifeFractionedPremium,
    lifeAdjustFractionation,
    lifePeriodLabel,
    LIFE_MIN_FRACTIONED_PREMIUM,
} from "../../resources/js/lib/lifePremium.js";

const SPLITTINGS = [
    { name: "Mensal", rv_code: 77 },
    { name: "Trimestral", rv_code: 84 },
    { name: "Semestral", rv_code: 83 },
    { name: "Anual", rv_code: 65 },
];

const round2 = (n) => Math.round(n * 100) / 100;

test("o fracionamento é uma divisão simples do prémio anual, como a API devolve", () => {
    assert.equal(round2(lifeFractionedPremium("68.768", "77")), 5.73);
    assert.equal(round2(lifeFractionedPremium(127.10, "77")), 10.59);
    assert.equal(round2(lifeFractionedPremium(341.852, "84")), 85.46);
    // 341,852 ÷ 2 = 170,926: a Real Vida TRUNCA ao cêntimo (170,92), nós
    // arredondamos (170,93) — diferença máxima de 1 cêntimo por recibo.
    assert.ok(Math.abs(lifeFractionedPremium(341.852, "83") - 170.92) < 0.01);
    assert.equal(round2(lifeFractionedPremium(341.852, "65")), 341.85);
    assert.equal(lifeFractionedPremium("", "77"), 0);
    assert.equal(lifeFractionedPremium("n/a", "77"), 0);
    // Código desconhecido = mensal (o mesmo defeito-safe do componente).
    assert.equal(round2(lifeFractionedPremium(68.768, "")), 5.73);
});

test("abaixo de 10 € por recibo passa ao fracionamento seguinte, como o simulador da Real Vida", () => {
    const r = lifeAdjustFractionation(68.768, "77", SPLITTINGS);
    assert.equal(r.isValid, false);
    assert.equal(r.adjustedPaymentCode, "84");
    assert.equal(round2(r.adjustedPremium), 17.19); // «TRIMESTRALMENTE 17,19 €»
    assert.match(r.warning, /Trimestral/);
    assert.match(r.warning, /10,00 €/);
});

test("um recibo mensal de 10,59 € cumpre o mínimo e fica mensal", () => {
    const r = lifeAdjustFractionation(127.10, "77", SPLITTINGS);
    assert.equal(r.isValid, true);
    assert.equal(r.adjustedPaymentCode, "77");
    assert.equal(round2(r.adjustedPremium), 10.59);
    assert.equal(r.warning, null);
    assert.ok(r.adjustedPremium >= LIFE_MIN_FRACTIONED_PREMIUM);
});

test("um prémio anual abaixo de 10 € cai para Anual com aviso", () => {
    const r = lifeAdjustFractionation(9.5, "77", SPLITTINGS);
    assert.equal(r.isValid, false);
    assert.equal(r.adjustedPaymentCode, "65");
    assert.equal(round2(r.adjustedPremium), 9.5);
    assert.match(r.warning, /Anual/);
});

test("um código fora da ordem conhecida não é ajustado", () => {
    const r = lifeAdjustFractionation(68.768, "99", SPLITTINGS);
    assert.equal(r.isValid, true);
    assert.equal(r.adjustedPaymentCode, "99");
    assert.equal(r.warning, null);
});

test("rótulos de periodicidade", () => {
    assert.equal(lifePeriodLabel("77"), "/mensal");
    assert.equal(lifePeriodLabel(84), "/trimestral");
    assert.equal(lifePeriodLabel("83"), "/semestral");
    assert.equal(lifePeriodLabel("65"), "/anual");
    assert.equal(lifePeriodLabel(""), "");
});
