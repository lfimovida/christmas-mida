/**
 * Seguro de saúde (Real Vida / RVS): catálogo `código da API → linha comercial`.
 *
 * PORQUE EXISTE (LF-100302). O ecrã com caixas de seleção mostrava o campo
 * `descricao` da resposta da API tal e qual, e esse campo é a etiqueta INTERNA
 * da seguradora: «Cmp Saude 1», «Cmp Saude 2», «Internacional», «Consultas».
 * Quem está a comprar lê «Cmp Saude 2 — 4,85 €» e não tem como saber o que está
 * a comprar. O André decidiu que este ecrã passa a ser a página pública, em vez
 * da `/publico/simular/saude-rvs`, que é estática e tem os nomes comerciais
 * escritos à mão — trocar uma pela outra sem isto MELHORAVA o que o cliente pode
 * fazer e PIORAVA o que ele consegue ler.
 *
 * DE ONDE VÊM OS NOMES — e de onde NÃO vêm. Duas fontes, as duas reais:
 *   1. `ProjectsTasks/lf-seguros/LF-100173.md` §2.1 — inventário levantado das
 *      respostas reais da API, com a coluna «linha comercial correspondente»
 *      lida do simulador da própria Real Vida (`simulador.realvidaseguros.pt`);
 *   2. `resources/js/Components/Simulator/SimulatorHealthResultRVS.jsx` — a
 *      página estática que se vai retirar, que traz os nomes comerciais e os
 *      capitais por plano escritos à mão a partir do site da RVS.
 * Nenhum nome aqui foi inventado: cada um está numa das duas (e quase sempre nas
 * duas). Onde as fontes não dizem, este ficheiro NÃO diz — ver `detalhes: ['']`.
 *
 * O QUE FALTA. A confirmação é a pergunta 5 da lista do LF-100173 §8 («há um
 * catálogo código → nome comercial → capital que possamos usar? o que é
 * `CMP SAUDE 1/2/3`?»). Quando a Real Vida responder, corrige-se AQUI, num sítio
 * só — é para isso que isto é uma tabela e não uma série de `if` espalhados
 * pelo componente.
 *
 * FORMA DE CADA ENTRADA
 *   linhas   — os nomes comerciais que esta cobertura cobre, por ordem. A API
 *              devolve UMA cobertura onde o site da RVS mostra várias linhas: o
 *              código 23 são quatro, o código 4 são duas. Continua a ser uma só
 *              cobertura (uma caixa de seleção, um prémio) — é também por isso
 *              que no simulador deles marcar uma marca as quatro (LF-100173 §4).
 *   detalhes — o que aparece à direita de cada linha, na mesma ordem. `''`
 *              significa «não sabemos» e o ecrã não escreve nada; NUNCA se põe
 *              aqui um valor plausível.
 *   porPlano — substitui `detalhes` nos planos em que o capital MUDA com o plano
 *              (a Hospitalização são 20.000 / 50.000 / 100.000 €, os reforços
 *              mudam do Completo para o Total).
 *
 * OBRIGATÓRIA OU OPCIONAL não se decide aqui, de propósito. A validação em
 * browser de 23/09 viu a API devolver os códigos 4, 17, 36 e 42 na lista de
 * OBRIGATÓRIAS do Total — a própria seguradora a dizer que já estão incluídos
 * no prémio do Total, deixando só Estomatologia e Dentinet mesmo opcionais.
 * Este catálogo dá o NOME e o CAPITAL de um código NUM PLANO, seja qual for a
 * lista em que a API o mande: os capitais do Total aqui escritos são os da
 * coluna «incluídas» da tabela comercial, que é a mesma posição. Se um dia for
 * preciso distinguir «opcional aqui» de «já incluído aqui», a entrada já está
 * dividida por plano e chega acrescentar-lhe um campo — mas isso é a pergunta 4
 * do LF-100173 §8 e NÃO se decide neste cartão.
 */

/** 40 Simples · 41 Completo · 42 Total — os `tipo` que a API devolve. */
export const HEALTH_PLAN_TYPES = { SIMPLES: 40, COMPLETO: 41, TOTAL: 42 };

const SEM_LIMITE = 'Sem limite';

export const HEALTH_COVERAGE_CATALOG = {
    // ---- obrigatórias -----------------------------------------------------
    0: {
        api: 'COBERTURA PRINCIPAL',
        linhas: ['Hospitalização', 'Acesso à Rede'],
        detalhes: ['', SEM_LIMITE],
        porPlano: {
            40: ['20.000 €', SEM_LIMITE],
            41: ['50.000 €', SEM_LIMITE],
            42: ['100.000 €', SEM_LIMITE],
        },
    },
    19: {
        api: 'CMP SAUDE 3',
        // A ÚNICA entrada que o LF-100173 §2.1 marca «(a confirmar)», e por isso
        // a única que aqui vai assinalada. Não é um palpite: nos três planos as
        // obrigatórias que a API devolve são {0, 19} (+22 no Completo/Total), o
        // 0 é Hospitalização + Acesso à Rede e o 22 é o Parto; a lista estática
        // da página que se vai retirar traz, além dessas, exatamente estas cinco
        // linhas. Sobra o 19 para elas. É uma dedução entre duas fontes reais,
        // não um nome inventado — mas continua a ser uma dedução, e é a pergunta
        // 5 do LF-100173 §8.
        porConfirmar: true,
        linhas: ['Médico Online', 'Médico ao Domicílio', 'MindCare', 'Nutrição Online', 'Criopreservação'],
        detalhes: [SEM_LIMITE, SEM_LIMITE, SEM_LIMITE, SEM_LIMITE, SEM_LIMITE],
    },
    22: {
        api: 'PARTO',
        linhas: ['Parto'],
        detalhes: ['Incluído na Hospitalização'],
    },

    // ---- opcionais --------------------------------------------------------
    4: {
        api: 'MORTE POR ACIDENTE',
        // Duas linhas comerciais, uma só cobertura: «A cobertura de Morte por
        // Acidente e a cobertura de Ambulatório em Caso de Acidente são de
        // subscrição cumulativa» (nota de rodapé do simulador da RVS).
        linhas: ['Morte por Acidente', 'Ambulatório em Caso de Acidente'],
        detalhes: ['25.000 €', '2.500 €'],
        // No Total a tabela comercial só traz a Morte por Acidente (25.000 €);
        // não diz nada do Ambulatório em Caso de Acidente. Fica em branco.
        porPlano: { 42: ['25.000 €', ''] },
    },
    23: {
        api: 'INTERNACIONAL',
        linhas: [
            'Segunda Opinião Médica Internacional',
            'Acesso à Rede Ibérica',
            'Acesso à Rede Bem-Estar',
            'Programa de Acompanhamento de Doentes',
        ],
        detalhes: [SEM_LIMITE, SEM_LIMITE, SEM_LIMITE, SEM_LIMITE],
    },
    42: {
        api: 'AMBULATÓRIO',
        linhas: ['Ambulatório Capital'],
        // Quando a API manda o capital (1.000 / 2.000 €) é esse que se mostra —
        // ver `usaCapitalDaApi` lá em baixo; a tabela só entra quando vem 0.
        // No Simples vem 0 e o capital real, que a página estática traz, é
        // 1.000 € — era um dos dois «Sem limite» errados do cartão. No Total a
        // página estática traz 3.000 €, na lista de coberturas INCLUÍDAS, que é
        // onde a validação em browser de 23/09 encontrou o código 42 na
        // resposta da API.
        detalhes: [''],
        porPlano: { 40: ['1.000 €'], 42: ['3.000 €'] },
    },
    46: {
        api: 'CONSULTAS',
        linhas: ['Ambulatório Consultas'],
        detalhes: ['8 consultas, 2 exames e 2 análises por ano'],
    },
    36: {
        api: 'CMP SAUDE 2',
        linhas: ['Reforço de capital de Ambulatório por Doenças Graves'],
        detalhes: [''],
        porPlano: { 41: ['1.000 €'], 42: ['1.500 €'] },
    },
    17: {
        api: 'CMP SAUDE 1',
        linhas: ['Reforço de capital de Hospitalização por Doenças Graves'],
        detalhes: [''],
        porPlano: { 41: ['25.000 €'], 42: ['50.000 €'] },
    },
    43: {
        api: 'ESTOMATOLOGIA',
        linhas: ['Capital Estomatologia'],
        // A API manda sempre 250 ou 500; o capital vem de lá.
        detalhes: [''],
    },
    45: {
        api: 'DENTINET',
        linhas: ['Acesso à Rede Dentinet'],
        detalhes: [SEM_LIMITE],
    },
};

/**
 * «1000» → «1.000 €», «2000» → «2.000 €» — os capitais que vêm na resposta da
 * API, escritos como os da tabela acima.
 *
 * À mão, e não com `Intl.NumberFormat('pt-PT')`, por uma razão concreta: o CLDR
 * do português tem `minimumGroupingDigits: 2`, por isso o Intl escreve «2000» e
 * só agrupa a partir das cinco casas. Ficavam dois estilos no mesmo ecrã —
 * «1.000 €» na linha que vem da tabela e «2000 €» na que vem da API — na mesma
 * cobertura, uma por cima da outra.
 */
export function formatHealthCapital(capital) {
    const n = Number(capital);
    if (!Number.isFinite(n)) return '';
    const [inteiro, decimal] = Math.abs(n).toFixed(2).split('.');
    const agrupado = inteiro.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    const sinal = n < 0 ? '-' : '';
    return `${sinal}${agrupado}${decimal === '00' ? '' : ',' + decimal} €`;
}

/** «CMP SAUDE 4» → «Cmp Saude 4» (só para o que não conhecemos). */
function normalizeApiDescription(descricao) {
    return String(descricao || '')
        .split(/\s+/)
        .filter(Boolean)
        .map((w) => w.charAt(0).toUpperCase() + w.slice(1).toLowerCase())
        .join(' ');
}

/**
 * As linhas a mostrar para UMA cobertura devolvida pela API.
 *
 * @param {number} planType  40 | 41 | 42 (o `tipo` do plano)
 * @param {{codigo: number, descricao?: string, capital?: number}} coverage
 * @returns {{linhas: Array<{nome: string, detalhe: string}>, desconhecida: boolean, porConfirmar: boolean}}
 *
 * CÓDIGO SEM CORRESPONDÊNCIA: devolve o código cru («Cobertura 99») e a
 * descrição da API por baixo, com `desconhecida: true`. NÃO inventa um nome, e
 * também não esconde a linha: uma opcional escondida continuaria a existir na
 * lista de opcionais do outro plano e, pior, desaparecer não é neutro num ecrã
 * onde o cliente escolhe — vale mais ele ver que há ali uma cobertura que nós
 * não sabemos nomear (e que nos pode perguntar) do que ver uma lista que parece
 * completa e não é. É a regra do LF-100295 pelo mesmo lado: dado inventado é
 * pior do que dado ausente, mas a ausência tem de ser VISÍVEL.
 */
export function healthCoverageLines(planType, coverage) {
    const codigo = coverage?.codigo;
    const entry = HEALTH_COVERAGE_CATALOG[codigo];

    if (!entry) {
        return {
            linhas: [{ nome: `Cobertura ${codigo}`, detalhe: normalizeApiDescription(coverage?.descricao) }],
            desconhecida: true,
            porConfirmar: false,
        };
    }

    const detalhes = entry.porPlano?.[planType] ?? entry.detalhes;
    const capital = Number(coverage?.capital) || 0;

    // O capital que a API manda ganha ao da tabela — é o dado real desta
    // cotação (Ambulatório 1.000/2.000 €, Estomatologia 250/500 €). Só se aplica
    // quando a cobertura é UMA linha: nas de várias linhas não se sabe a qual
    // pertenceria.
    const usaCapitalDaApi = capital > 0 && entry.linhas.length === 1;

    return {
        linhas: entry.linhas.map((nome, i) => ({
            nome,
            detalhe: usaCapitalDaApi ? formatHealthCapital(capital) : (detalhes?.[i] ?? ''),
        })),
        desconhecida: false,
        porConfirmar: Boolean(entry.porConfirmar),
    };
}
