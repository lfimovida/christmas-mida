// O que as páginas públicas de imobiliário escrevem quando um imóvel não tem
// preço ou não tem área — LF-100295.
//
// PORQUE EXISTE ESTE FICHEIRO, e não três cópias da decisão:
// `App\Models\House` devolve `null` nos três acessores formatados quando o
// valor está por preencher (nessa tabela isso é um 0, ver o comentário no
// modelo). O null tem de morrer aqui: a cadeia antiga era
// `property.formatted_price || property.price` e, com o acessor a devolver
// null, caía para a coluna crua — que é `0`, também falsy em JavaScript — e a
// página passava a mostrar um **`0` a seco**, pior do que o `0€` que se estava
// a corrigir. É por isso que a correcção do modelo sozinha não chega, e é por
// isso que estas funções nunca lêem `property.price` / `property.area`.
//
// AS PALAVRAS, e porque estas:
//
// • Preço → «Sob consulta». As páginas públicas não tinham convenção nenhuma
//   para ausência (o «Não definido» do resto da aplicação só aparece em ecrãs
//   internos), por isso houve que escolher uma. «Sob consulta» é a fórmula
//   corrente do mercado imobiliário português para este facto exacto: é o que
//   o comprador que chega de um portal já sabe ler, e é um convite a
//   contactar — que é precisamente o que a ficha do imóvel lhe pede a seguir.
//   «Não definido» descreveria o estado da base de dados da L&F, não o imóvel,
//   e num título de 6xl lê-se como avaria. (O flyer impresso da LF-100243 diz
//   o mesmo; a coerência confirma a escolha, não foi ela que a causou.)
//
// • Área → NADA: a estatística desaparece da linha. Uma linha de ícones é uma
//   lista de factos sobre o imóvel, e um facto que não se tem está ausente,
//   não é um espaço com legenda. «Sob consulta» numa área sugeriria que a área
//   é negociável ou reservada, o que é falso; e, ao contrário do preço, a
//   ausência de área não tem fórmula feita em português. As outras
//   estatísticas da linha continuam a mostrar-se.

/** A frase, num sítio só, para as três páginas públicas não divergirem. */
export const PRICE_ON_REQUEST = "Sob consulta";

/**
 * O que mostrar no lugar do preço. Nunca vazio: um `<h1>` de preço em branco
 * lê-se como página partida.
 *
 * @param {{formatted_price?: string|null}} property
 * @returns {string}
 */
export function priceLabel(property) {
    return property?.formatted_price || PRICE_ON_REQUEST;
}

/**
 * A área, ou `null` quando não há — e `null` quer dizer **não renderizar a
 * estatística**, não «renderizar vazio».
 *
 * @param {{formatted_area?: string|null}} property
 * @returns {string|null}
 */
export function areaLabel(property) {
    return property?.formatted_area || null;
}

/**
 * O lote, com a mesma regra da área. Existe para a ficha do imóvel, o único
 * sítio que o mostra.
 *
 * @param {{formatted_lot_size?: string|null}} property
 * @returns {string|null}
 */
export function lotSizeLabel(property) {
    return property?.formatted_lot_size || null;
}
