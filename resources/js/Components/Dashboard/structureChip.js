/**
 * LF-100336 — o chip ao lado de «Produção · …» e de «Produção por …».
 *
 * Nasceu como espelho do interruptor «Individual / Com equipa» do separador
 * Equipa. O #367 tirou o interruptor e o chip ficou: num separador de ramo de
 * um Coordenador (DDJ's / DE's / C's) dizia «Individual», um modo que já não
 * se escolhe e que o utilizador lia como uma opção desligada.
 *
 * Hoje só há uma coisa que merece aviso: no separador Equipa cada pessoa do
 * carrossel vale por ela MAIS a estrutura abaixo dela (`subtreeByRoot`), e os
 * números saltam uma ordem de grandeza em relação à produção própria. É isso
 * que o chip diz, e só quando é verdade:
 *
 *  - `scope === "team"` — o servidor contou as subárvores (só o `team()` sem
 *    `$networkRole`; os separadores de ramo e de rede contam cada pessoa só
 *    por ela);
 *  - `scope_available` — alguém no carrossel tem de facto pessoas abaixo; sem
 *    isso as duas contas dão o mesmo número e o chip não acrescenta nada.
 *
 * Nos separadores de ramo e de rede não há chip: cada linha é a produção da
 * própria pessoa, que é o que qualquer lista «por pessoa» faz por omissão. Num
 * separador de ramo com gente abaixo de alguém o ⓘ da lista diz-o por
 * extenso; nos de rede `scope_available` é sempre falso e o cabeçalho do
 * carrossel já diz «Rede L&F».
 *
 * Devolve o texto do chip, ou `null` para não desenhar nada.
 */
export const STRUCTURE_CHIP_LABEL = "Inclui a estrutura";

export function structureChip(scope, scopeAvailable) {
    return scope === "team" && scopeAvailable === true ? STRUCTURE_CHIP_LABEL : null;
}
