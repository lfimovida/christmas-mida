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

// ---------------------------------------------------------------------------
// Quartos e casas de banho — LF-100301.
//
// A LF-100295 corrigiu o preço e a área e deixou estes dois de fora de
// propósito, com o argumento de que «0 quartos» é VERDADE num terreno. O
// argumento não se sustenta, por duas medições:
//
// • `bedrooms` e `bathrooms` são `int NOT NULL` validados com
//   `required|integer|min:0` — **exactamente a forma do `price`**. Logo o `0`
//   que lá está quer dizer «ninguém preencheu», tal como no preço, e a base de
//   dados não consegue distinguir isso de um imóvel que genuinamente não tem
//   nenhum. O `?? 0` que ficou na ficha era ramo morto: só apanha `null`, e
//   esta coluna nunca o pode conter.
//
// • O terreno é uma coincidência de um tipo de imóvel, não uma propriedade do
//   desenho. Um APARTAMENTO com os quartos por preencher anuncia «0 quartos» a
//   um comprador — e o estado a zero e o estado preenchido são desenhados pelo
//   mesmo elemento, com o mesmo estilo, na mesma posição: nada na apresentação
//   os distingue. É uma afirmação de facto, não um espaço por preencher.
//
// PORQUE NÃO POR TIPO DE IMÓVEL: esconder só nos terrenos resolveria o caso
// onde a afirmação é verdadeira e deixaria em pé aquele onde é falsa; e
// `property_type` é texto livre nesta base (o filtro do backoffice constrói as
// opções a partir dos dados), por isso a regra seria comparação de strings
// contra uma coluna sem restrição.
//
// O CUSTO, dito em vez de escondido: um imóvel com genuinamente 0 casas de
// banho deixa de o poder anunciar. Mas a base de dados nunca soube exprimir
// esse facto — não se perde nada que fosse exprimível. Distingui-lo a sério é
// uma coluna anulável, mudança de esquema, não de apresentação.
//
// (`formatRoomCount` em `lib/realEstateProcess.js` faz a mesma leitura do 0 e
// devolve «—»: ali é uma ficha de processo, onde a lacuna tem uma célula para
// ocupar. Aqui é uma linha de ícones, onde um facto que não se tem está
// ausente — a mesma escolha que a área, pela mesma razão.)

/**
 * O número de divisões, ou `null` quando não há — e `null` quer dizer **não
 * renderizar a estatística**, não «renderizar vazio»: um ícone de cama ao lado
 * de nada é tão afirmativo como um «0».
 *
 * @param {number|string|null|undefined} value
 * @returns {string|null}
 */
export function roomCountLabel(value) {
    const n = Math.round(Number(value));
    if (!Number.isFinite(n) || n <= 0) return null;
    return String(n);
}
