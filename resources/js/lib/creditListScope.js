/**
 * LF-1374 — o estreitamento de uma lista de crédito sobrevive ao clique
 * seguinte.
 *
 * O PROBLEMA. Chegar ao quadro a partir de um contador do dashboard estreita-o
 * às pessoas que o contador usou, e a página diz isso num chip. Mas cada
 * navegação interna — coluna de etapa, cartão de prioridade, concluídos,
 * emissor, gestora, voltar ao quadro — era um `route(...)` NU, que reconstrói o
 * URL a partir do nome da rota e deita fora a query string atual. Resultado
 * medido: coluna a 4, clique, lista de 6 — com o chip ainda no ecrã a afirmar
 * que há um filtro ativo.
 *
 * É o mesmo defeito que o cartão «Pendentes» tinha uma camada acima (um número
 * que abre outro conjunto), uma interação mais tarde. E é pior do que o
 * original: ali o número estava só desacompanhado; aqui o ecrã AFIRMA um filtro
 * que o clique seguinte descarta em silêncio.
 *
 * PORQUÊ UM HELPER E NÃO N `route()` CORRIGIDOS. São treze pontos de navegação
 * em dois ficheiros (o quadro e o menu lateral, este último assim desde o
 * #357), e a lista de chaves cresceu uma vez já (o marcador de rede). Uma
 * correção feita à mão em cada sítio volta a divergir no próximo destino que
 * alguém acrescentar; aqui, um destino novo herda o comportamento por escrever
 * `creditRoute` em vez de `route`.
 *
 * NÃO É UMA PERMISSÃO. Estas chaves só sabem estreitar: o servidor aplica-as
 * sempre por cima do âmbito do papel (ver
 * ProcessManagementController::applyConsultantNarrowing), por isso transportá-las
 * nunca pode mostrar um processo que a pessoa já não alcançasse. E são levadas
 * tal como vieram, sem serem interpretadas aqui.
 */

/**
 * As chaves que dizem DE QUEM é uma lista de crédito.
 *
 * Tem de acompanhar as que o `ActiveListFilters` limpa e as que o
 * `ProcessManagementController` lê — as três listas respondem à mesma pergunta,
 * e uma chave em duas delas seria um filtro sem ✕ ou um ✕ sem filtro.
 */
export const CREDIT_SCOPE_KEYS = [
    "consultant_id",
    "consultant_ids",
    "team_roots",
    "scope",
    "network_role",
];

/** O estreitamento que o URL atual transporta, pronto a juntar a uma rota. */
export function creditScopeParams(search) {
    const raw = search ?? (typeof window !== "undefined" ? window.location.search : "");
    const params = new URLSearchParams(raw);
    const carried = {};

    CREDIT_SCOPE_KEYS.forEach((key) => {
        const value = params.get(key);

        if (value !== null && value !== "") {
            carried[key] = value;
        }
    });

    return carried;
}

/**
 * `route()` para destinos da área de crédito: reaplica o estreitamento atual.
 *
 * Os parâmetros explícitos vêm primeiro para que o estreitamento não possa ser
 * escrito por cima por engano — uma rota que precise mesmo de outro âmbito tem
 * de o dizer alto, chamando `route()`.
 */
export function creditRoute(name, params = {}, search) {
    return route(name, { ...params, ...creditScopeParams(search) });
}
