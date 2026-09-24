// LF-100328 — o prémio do cabeçalho dos cartões de saúde escreve-se como os
// capitais da mesma página: ponto nos milhares, vírgula e sempre cêntimos.
//
// O `Intl.NumberFormat('pt-PT')` que lá estava tem `minimumGroupingDigits: 2`:
// «1205,34» (quatro casas não agrupam) e, a partir de cinco, agrupa com espaço
// («1 028 806,58»). Por isso os valores de teste têm 4 E 7 dígitos: um valor
// de 5-6 dígitos não distinguia o defeito do agrupamento a espaço.
//
//   node --test tests/js/healthPremiumFormat.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { formatHealthPremium, formatHealthCapital } from '../../resources/js/lib/healthCoverageCatalog.js';

test('4 dígitos: agrupa com ponto (o Total anual de um tomador de 31 anos)', () => {
    assert.equal(formatHealthPremium(1205.34), '1.205,34 €');
});

test('7 dígitos: pontos, não espaços', () => {
    assert.equal(formatHealthPremium(1028806.58), '1.028.806,58 €');
});

test('meio cêntimo arredonda para cima, como o Intl que lá estava (38,105 → 38,11)', () => {
    // (403,90 + 29,11 + 24,25) / 12: em binário é 38,10499…, e o toFixed(2) dava 38,10.
    const mensal = (403.9 + 29.11 + 24.25) / 12;
    assert.equal(mensal.toFixed(2), '38.10', 'premissa: o valor é mesmo o caso do binário abaixo de meio');
    assert.equal(formatHealthPremium(mensal), '38,11 €');
});

test('cêntimos sempre, mesmo redondos e abaixo de mil', () => {
    assert.equal(formatHealthPremium(12.5), '12,50 €');
    assert.equal(formatHealthPremium(100), '100,00 €');
});

test('sem valor: 0,00 € (o que o cabeçalho mostrava antes)', () => {
    assert.equal(formatHealthPremium(undefined), '0,00 €');
    assert.equal(formatHealthPremium(0), '0,00 €');
});

test('o capital das coberturas continua sem ,00 (controlo: a partilha não o mudou)', () => {
    assert.equal(formatHealthCapital(2000), '2.000 €');
    assert.equal(formatHealthCapital(1500.5), '1.500,50 €');
});

// ── revisão do PR #391: um só formato na página, e o mesmo cêntimo que o PHP ──

test('6 dígitos: pontos (o Intl pt-PT dava «123 456,78», a espaço)', () => {
    assert.equal(formatHealthPremium(123456.78), '123.456,78 €');
    assert.equal(formatHealthCapital(123456), '123.456 €');
});

test('uma só forma de escrever euros na página: cada quantia fixa do catálogo é a que formatHealthCapital escreve', async () => {
    const { HEALTH_COVERAGE_CATALOG } = await import('../../resources/js/lib/healthCoverageCatalog.js');
    const quantias = [];
    const recolhe = (v) => {
        if (typeof v === 'string' && /€/.test(v)) quantias.push(v);
        else if (v && typeof v === 'object') Object.values(v).forEach(recolhe);
    };
    recolhe(HEALTH_COVERAGE_CATALOG);
    // Âncora: as quantias de 4 e de 6 dígitos que o ecrã mostra por baixo do prémio.
    assert.ok(quantias.includes('1.000 €') && quantias.includes('100.000 €'), `vi ${[...new Set(quantias)].join(' | ')}`);
    for (const q of quantias) {
        const n = Number(q.replace(' €', '').replace(/\./g, '').replace(',', '.'));
        assert.equal(formatHealthCapital(n), q, `«${q}» não é escrito como formatHealthCapital(${n})`);
        // O prémio usa o mesmo agrupamento: tirando os cêntimos, é a mesma quantia.
        assert.equal(formatHealthPremium(n).replace(',00 €', ' €'), q);
    }
});

test('o cêntimo é o do PHP round($x, 2), que grava o prémio (HealthPlanPremium::summary)', () => {
    // Valores em que o binário fica logo abaixo do meio cêntimo e o PHP, que
    // arredonda primeiro a 15 algarismos, sobe. Medido com o PHP 8.3 desta
    // máquina: round(223.67499999999998, 2) = 223.68.
    assert.equal(String(223.67 + 0.005), '223.67499999999998', 'premissa: o valor tem mesmo o binário abaixo de meio');
    assert.equal(formatHealthPremium(223.67 + 0.005), '223,68 €');
    assert.equal(formatHealthPremium(1028806.575), '1.028.806,58 €');
    // Controlo: abaixo do meio cêntimo não sobe.
    assert.equal(formatHealthPremium(223.674), '223,67 €');
});

test('as três respostas reais da Real Vida: o ecrã mostra o arredondamento exato, plano a plano e com opcionais', async () => {
    const { readFileSync, readdirSync } = await import('node:fs');
    const dir = new URL('../../docs/evidencia-LF-100173/', import.meta.url);
    const ficheiros = readdirSync(dir).filter((f) => f.endsWith('.json'));
    assert.equal(ficheiros.length, 3, `vi ${ficheiros.join(', ')}`);
    // Aritmética decimal exata (BigInt) sobre os valores tal como a API os escreve.
    const ESCALA = 10n ** 16n;
    const exato = (x) => {
        const [i, d = ''] = String(x).split('.');
        return BigInt(i) * ESCALA + BigInt((d + '0'.repeat(16)).slice(0, 16));
    };
    const centimos = (v, div) => {
        const num = v * 100n;
        const den = ESCALA * div;
        return (2n * (num % den) >= den) ? num / den + 1n : num / den;
    };
    const escreve = (c) => `${(c / 100n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.')},${(c % 100n).toString().padStart(2, '0')} €`;
    let vistos = 0;
    let comMilhares = 0;
    for (const f of ficheiros) {
        const { data } = JSON.parse(readFileSync(new URL(f, dir), 'utf8'));
        for (const plano of data.opcoesPlano) {
            const opc = plano.coberturasOpcionais ?? [];
            for (let m = 0; m < (1 << opc.length); m++) {
                let dbl = plano.premioTotal;
                let big = exato(plano.premioTotal);
                opc.forEach((o, i) => {
                    if (m & (1 << i)) { dbl += o.premioTotal || 0; big += exato(o.premioTotal || 0); }
                });
                // O ecrã: mensal = soma / 12; anual = mensal × 12 (SimulatorHealthResult).
                const mensal = dbl / 12;
                assert.equal(formatHealthPremium(mensal), escreve(centimos(big, 12n)), `${f} plano ${plano.tipo} opções ${m} mensal`);
                assert.equal(formatHealthPremium(mensal * 12), escreve(centimos(big, 1n)), `${f} plano ${plano.tipo} opções ${m} anual`);
                vistos += 2;
                if (mensal * 12 >= 1000) comMilhares++;
            }
        }
    }
    // Âncora: as 13 056 combinações medidas na revisão, e há anuais de 4 dígitos entre elas.
    assert.equal(vistos, 13056);
    assert.ok(comMilhares > 0);
});
