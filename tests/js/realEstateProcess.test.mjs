// Helpers puros dos Processos de Imobiliário (LF-1166).
// Correr: `node --test tests/js/realEstateProcess.test.mjs`.
import { test } from 'node:test';
import assert from 'node:assert';
import {
    groupByMonth, monthLabel, formatPrice, formatArea, formatRoomCount, formatEuros, matchesProcessQuery, stageOptionState, processCountLabel, hasReachedStage, formatPercent,
} from '../../resources/js/lib/realEstateProcess.js';

test('groupByMonth agrupa por mês, mais recente primeiro, e nunca perde processos sem data', () => {
    const groups = groupByMonth([
        { id: 1, createdAt: '2026-08-14T10:00:00Z' },
        { id: 2, createdAt: '2026-09-02T10:00:00Z' },
        { id: 3, createdAt: '2026-08-20T10:00:00Z' },
        { id: 4, createdAt: null },
    ]);
    assert.deepStrictEqual(groups.map((g) => g.label), ['Setembro 2026', 'Agosto 2026', 'Sem data']);
    assert.deepStrictEqual(groups[1].items.map((p) => p.id), [1, 3]);
    assert.strictEqual(groups[2].items.length, 1);
});

test('groupByMonth aceita outra data (escritura nos Escriturados)', () => {
    const groups = groupByMonth(
        [{ id: 1, createdAt: '2026-01-01T00:00:00Z', escrituradoAt: '2026-09-05T00:00:00Z' }],
        (p) => p.escrituradoAt,
    );
    assert.strictEqual(groups[0].label, 'Setembro 2026');
});

test('monthLabel e processCountLabel em pt-PT', () => {
    assert.strictEqual(monthLabel('2026-03'), 'Março 2026');
    assert.strictEqual(monthLabel('lixo'), 'Sem data');
    assert.strictEqual(processCountLabel(1), '1 Processo');
    assert.strictEqual(processCountLabel(8), '8 Processos');
});

test('formatPrice e formatArea seguem o formato do imóvel', () => {
    assert.strictEqual(formatPrice(240000), '240.000€');
    assert.strictEqual(formatPrice('1234567.89'), '1.234.568€');
    assert.strictEqual(formatArea(108), '108 m²');
    assert.strictEqual(formatArea('107.6'), '108 m²');
    assert.strictEqual(formatRoomCount(3), '3');
});

// O controlo positivo acima é metade deste teste: sem ele, funções que
// devolvessem sempre «—» passavam nas asserções de baixo.
test('zero é ausência, não um facto sobre o imóvel', () => {
    // O caso que o browser apanhou: um imóvel por orçamentar mostrava «0€»
    // como preço em destaque no cartão do processo. `price`, `area`,
    // `bedrooms` e `bathrooms` são NOT NULL e a validação aceita `min:0`, por
    // isso 0 é a única forma que a ausência tem de ser guardada aqui.
    assert.strictEqual(formatPrice(0), '—');
    assert.strictEqual(formatPrice('0'), '—');
    assert.strictEqual(formatArea(0), '—');
    assert.strictEqual(formatArea('0'), '—');
    assert.strictEqual(formatRoomCount(0), '—');

    // Estes ramos são inalcançáveis vindos da base de dados — ficam porque os
    // mesmos helpers também recebem `form.price` do ecrã de edição, onde um
    // campo vazio chega como '' antes de o utilizador escrever.
    assert.strictEqual(formatPrice(null), '—');
    assert.strictEqual(formatPrice(''), '—');
    assert.strictEqual(formatPrice(undefined), '—');
    assert.strictEqual(formatArea(''), '—');
    assert.strictEqual(formatRoomCount(null), '—');
});

test('formatEuros agrupa SEMPRE os milhares, como o servidor (LF-100244)', () => {
    const NB = '\u00a0'; // espaço inquebrável, onde o PHP usa um espaço normal

    // O caso que estava errado: o Intl em pt-PT tem minimumGroupingDigits = 2 e
    // devolvia '8000,00 €' — que aparecia por baixo de '232 000,00 €', na mesma
    // lista, e ao lado do mesmo valor formatado pelo servidor como '8 000,00 €'.
    assert.strictEqual(formatEuros(8000), `8${NB}000,00${NB}€`);
    assert.strictEqual(formatEuros(1500), `1${NB}500,00${NB}€`);

    // E o outro sentido: um formatador que nunca agrupasse também falha aqui.
    assert.strictEqual(formatEuros(232000), `232${NB}000,00${NB}€`);
    assert.strictEqual(formatEuros(1234567.891), `1${NB}234${NB}567,89${NB}€`);

    // Cêntimos, negativos e os vazios.
    assert.strictEqual(formatEuros(0.5), `0,50${NB}€`);
    assert.strictEqual(formatEuros(-8000), `−8${NB}000,00${NB}€`);
    assert.strictEqual(formatEuros(null), '—');
    assert.strictEqual(formatEuros(''), '—');
    assert.strictEqual(formatEuros('não é número'), '—');
    // A página pública do comprador precisa de null para esconder a linha.
    assert.strictEqual(formatEuros(null, null), null);
});

test('formatEuros arredonda como o number_format do PHP (LF-100430)', () => {
    const NB = '\u00a0';
    assert.strictEqual(formatEuros(1.25), `1,25${NB}€`);
    // toFixed(2) sozinho: 1,00 / 2,67 — o binário exato de 1.005 é 1.00499…
    assert.strictEqual(formatEuros(1.005), `1,01${NB}€`);
    assert.strictEqual(formatEuros(2.675), `2,68${NB}€`);
    assert.strictEqual(formatEuros(-0.004), `0,00${NB}€`);
    assert.strictEqual(formatEuros(-8000.005), `−8${NB}000,01${NB}€`);
});

test('formatEuros diz o mesmo que o number_format do servidor', () => {
    // Saídas medidas do PHP `number_format($v, 2, ',', ' ') . ' €'` — a diferença
    // é só o tipo de espaço (o servidor usa o normal), que se vê igual no ecrã.
    const doServidor = {
        8000: '8 000,00 €',
        13000: '13 000,00 €',
        232000: '232 000,00 €',
        238500: '238 500,00 €',
        245000: '245 000,00 €',
        0.5: '0,50 €',
    };

    for (const [valor, esperado] of Object.entries(doServidor)) {
        assert.strictEqual(
            formatEuros(Number(valor)).replace(/\u00a0/g, ' '),
            esperado,
            `o cliente e o servidor discordam sobre ${valor}`,
        );
    }
});

test('matchesProcessQuery pesquisa nome, número, email e morada (ignorando espaços no número)', () => {
    const p = { ownerName: 'Maria Silva', ownerEmail: 'maria@x.pt', number: 'LFI.09.001', house: { location: 'Rua das Flores', city: 'Vila Real' } };
    assert.ok(matchesProcessQuery(p, 'silva'));
    assert.ok(matchesProcessQuery(p, 'lfi.09.001'));
    assert.ok(matchesProcessQuery(p, 'das flores'));
    assert.ok(matchesProcessQuery(p, 'dasflores'), 'espaços não contam');
    assert.ok(matchesProcessQuery(p, 'flores'));
    assert.ok(matchesProcessQuery(p, ''));
    assert.ok(!matchesProcessQuery(p, 'porto'));
});

test('stageOptionState bloqueia o que está atrás do portão e os terminais para quem não fecha', () => {
    const constants = {
        completedStages: ['Escriturado', 'Não Qualificado', 'Recusado', 'Expirado'],
        stagesBehindGate: ['Requisição de Documentos do Imóvel', 'Marketing do Imóvel', 'Escriturado'],
    };
    const base = { constants, canEdit: true, canClose: false, gateBlockReason: 'Falta o RGPD.' };

    assert.strictEqual(stageOptionState('Angariação do Imóvel', base).enabled, true);
    assert.deepStrictEqual(stageOptionState('Marketing do Imóvel', base), { enabled: false, reason: 'Falta o RGPD.' });
    assert.ok(stageOptionState('Recusado', base).reason.includes('Gestor(a) de Imobiliário'));
    assert.strictEqual(stageOptionState('Marketing do Imóvel', { ...base, gateBlockReason: null }).enabled, true);
    assert.strictEqual(stageOptionState('Recusado', { ...base, canClose: true }).enabled, true);
    assert.strictEqual(stageOptionState('Novo', { ...base, canEdit: false }).enabled, false);
});

// Drives the detail page's progressive disclosure: a block starts collapsed
// until the process reaches its stage. The order comes from the server, so a
// stage added there (as «Consentimento RGPD» was) moves everything with it.
test('hasReachedStage follows the server order, and says no for anything it cannot place', () => {
    const stages = ['Novo', 'Consentimento RGPD', 'Angariação do Imóvel', 'Requisição de Documentos do Imóvel', 'Marketing do Imóvel'];

    assert.strictEqual(hasReachedStage('Novo', 'Angariação do Imóvel', stages), false);
    assert.strictEqual(hasReachedStage('Consentimento RGPD', 'Angariação do Imóvel', stages), false);
    assert.strictEqual(hasReachedStage('Angariação do Imóvel', 'Angariação do Imóvel', stages), true);
    assert.strictEqual(hasReachedStage('Marketing do Imóvel', 'Requisição de Documentos do Imóvel', stages), true);

    // A terminal stage is not in the funnel: the process is closed, nothing to
    // open early. An unknown target, or no list at all, must never say yes.
    assert.strictEqual(hasReachedStage('Recusado', 'Marketing do Imóvel', stages), false);
    assert.strictEqual(hasReachedStage('Novo', 'Inexistente', stages), false);
    assert.strictEqual(hasReachedStage('Novo', 'Novo'), false);
});

test('formatPercent writes the commission the way pt-PT reads it', () => {
    // The decimal column arrives as a string: printed raw it gave «5.00%».
    assert.strictEqual(formatPercent('5.00'), '5%');
    assert.strictEqual(formatPercent(5.5), '5,5%');
    assert.strictEqual(formatPercent('4.25'), '4,25%');
    assert.strictEqual(formatPercent(0), '0%');
    assert.strictEqual(formatPercent(null), '—');
});
