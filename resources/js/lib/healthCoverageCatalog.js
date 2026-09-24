/**
 * Seguro de saúde (Real Vida / RVS): catálogo `código da API → linha comercial`.
 *
 * PORQUE EXISTE (LF-100302). O ecrã com caixas de seleção mostrava o campo
 * `descricao` da resposta da API tal e qual, e esse campo é a etiqueta INTERNA
 * da seguradora: «Cmp Saude 1», «Cmp Saude 2», «Internacional», «Consultas».
 * Quem está a comprar lê «Cmp Saude 2 — 4,85 €» e não tem como saber o que está
 * a comprar. O André decidiu que este ecrã passa a ser a página pública, em vez
 * da `/publico/simular/saude-rvs`, que era estática e tinha os nomes comerciais
 * escritos à mão — trocar uma pela outra sem isto MELHORAVA o que o cliente pode
 * fazer e PIORAVA o que ele consegue ler. Essa troca está feita: o LF-100175
 * retirou a página estática e a morada antiga redirecciona para aqui.
 *
 * DE ONDE VÊM OS NOMES — e de onde NÃO vêm. Duas fontes, as duas reais:
 *   1. `ProjectsTasks/lf-seguros/LF-100173.md` §2.1 — inventário levantado das
 *      respostas reais da API, com a coluna «linha comercial correspondente»
 *      lida do simulador da própria Real Vida (`simulador.realvidaseguros.pt`);
 *   2. `SimulatorHealthResultRVS.jsx` — a página estática, que trazia os nomes
 *      comerciais e os capitais por plano escritos à mão a partir do site da
 *      RVS. Foi APAGADA pelo LF-100175; o ficheiro está no histórico do git
 *      (`git show <commit>^:resources/js/Components/Simulator/SimulatorHealthResultRVS.jsx`),
 *      e foi de lá que estes nomes vieram.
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
 * OBRIGATÓRIA OU OPCIONAL não se decide aqui, de propósito — e vale a pena ser
 * exato sobre o que se observou, porque é fácil ler de mais na observação.
 *
 * A validação em browser de 23/09 viu os códigos 4, 17, 36 e 42 na lista de
 * OBRIGATÓRIAS do Total em `opcoesPlanoAgregado[0].opcoesPlano[tipo=42]` — o
 * ramo do AGREGADO — e como OPCIONAIS no `opcoesPlano` de topo, que é o único
 * que este ecrã lê. A mesma resposta, a dizer as duas coisas.
 *
 * ISSO JÁ NÃO PRECISA DE SER DECIDIDO AQUI, e é o que fechou a pergunta 4 do
 * LF-100173 §8: em qualquer das duas leituras o cliente do Total NÃO compra
 * essas coberturas, porque já as tem. Quem decide se um código é vendável num
 * plano é o `healthIncludedCoverages` em `healthOptionSelection.js` — uma
 * regra de SELEÇÃO, que é onde vivem as outras. Este catálogo continua a fazer
 * só o que sempre fez: dar o NOME e o CAPITAL de um código NUM PLANO, venha ele
 * na lista que vier. Os capitais do Total aqui escritos são os da coluna
 * «incluídas» da tabela comercial — e é agora essa a posição em que o ecrã os
 * mostra.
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
        //
        // `porConfirmar` NÃO É RENDERIZADO, E ISSO É DE PROPÓSITO. O
        // `healthCoverageLines` devolve-o e o `SimulatorHealthResult.jsx` lê só
        // as `linhas` — quem vier a seguir merece saber que esse silêncio foi
        // decidido e não esquecido.
        //
        //   PORQUE não se mostra: estas cinco linhas ESTIVERAM PUBLICADAS,
        //   com estes nomes, na `/publico/simular/saude-rvs` — a página estática
        //   que este ecrã substituiu. Mostrá-las aqui é levar connosco uma
        //   afirmação que a L&F já faz há meses, não uma nova. Um «(a confirmar)»
        //   ao lado do nome de uma cobertura assustava quem está a comprar por
        //   causa de uma coisa que está no site desde sempre — o aviso seria
        //   mais falso do que a dedução que ele denuncia.
        //
        //   O QUE ELE É: um registo de o que é DEDUZIDO e o que é FONTE, para
        //   quem reabrir este ficheiro. É a diferença entre «ninguém confirmou
        //   isto» e «ninguém reparou nisto».
        //
        //   O QUE O RESOLVE: a resposta da Real Vida à pergunta 5 do LF-100173
        //   §8 («há um catálogo código → nome comercial → capital que possamos
        //   usar? o que é `CMP SAUDE 1/2/3`?»). Quando chegar: se confirmar,
        //   apaga-se esta bandeira; se desmentir, corrigem-se as `linhas` aqui e
        //   o ecrã inteiro acompanha.
        //
        //   SE UM DIA FOR PARA MOSTRAR, é numa superfície INTERNA (a simulação
        //   em `Pages/Simulate/Index.jsx`, onde quem lê é da casa), nunca na
        //   pública. O `healthCoverageLines` já o devolve, por isso isso é um
        //   `if` e mais nada.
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
        // 1.000 € — era um dos dois «Sem limite» errados do cartão.
        //
        // Os 3.000 € do Total DEIXARAM DE SER LATENTES a 23/09/2026. Escreveram-se
        // aqui à espera de uma forma de resposta que o ecrã nunca recebia (o
        // Total com o 42 entre as obrigatórias e capital 0); o que fechou o
        // LF-100173 §8 pergunta 4 foi perceber que a forma da resposta é
        // indiferente — o Total inclui o Ambulatório, venha ele em que lista
        // vier. O `splitHealthOptionals` passa as incluídas com `capital: 0`
        // exatamente para que o `usaCapitalDaApi` não ganhe com os 1.000/2.000 €
        // da COMPRA e esta linha diga o que o cliente tem de facto. É o valor da
        // coluna «incluídas» da tabela comercial, que é essa posição.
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
    return formatarEuros(capital, false);
}

/**
 * O prémio no cabeçalho de cada cartão: sempre com cêntimos, e agrupado como
 * os capitais da mesma página — «1.205,34 €», «1.028.806,58 €» (LF-100328).
 * Com o `Intl.NumberFormat('pt-PT')` que lá estava, o Total anual aparecia
 * «1205,34 €» (quatro casas não agrupam) e um prémio de 7 dígitos
 * «1 028 806,58 €» (agrupado a espaços) — por baixo de «1.000 €».
 */
export function formatHealthPremium(value) {
    const n = Number(value);
    return formatarEuros(Number.isFinite(n) ? n : 0, true);
}

function formatarEuros(valor, sempreComCentimos) {
    const n = Number(valor);
    if (!Number.isFinite(n)) return '';
    // Arredonda como o `round($x, 2)` do PHP (HealthPlanPremium::summary, que
    // grava o prémio da simulação): primeiro a 15 algarismos significativos,
    // depois a meio cêntimo para cima. 38,105 € (o Completo com duas opcionais,
    // a dividir por 12) é «38,11»; o `toFixed(2)` arredonda o binário
    // (38,10499…) e dava «38,10». Sem os 15 algarismos, 223,67499999999998
    // (a soma de valores com meio cêntimo) dava «223,67» e o PHP «223,68».
    const curto = Number(Math.abs(n).toPrecision(15));
    let emCentimos = Math.round(Number(`${curto}e2`));
    if (!Number.isFinite(emCentimos)) emCentimos = Math.round(Math.abs(n) * 100);
    const inteiro = String(Math.floor(emCentimos / 100));
    const decimal = String(emCentimos % 100).padStart(2, '0');
    const agrupado = inteiro.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    const sinal = n < 0 ? '-' : '';
    const centimos = sempreComCentimos || decimal !== '00' ? ',' + decimal : '';
    return `${sinal}${agrupado}${centimos} €`;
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
