// LF-1406 — estado de expansão das Definições de Email, em dois níveis:
// as categorias e, dentro delas, cada tipo de email (o formulário de
// destinatários). Por defeito TUDO está colapsado; cada caixa abre por si.
// Enquanto se pesquisa ou se filtra por categoria, o que corresponde aparece
// expandido (como antes); ao limpar volta ao estado colapsado.

// Hotfix 12.1 — uma migração antiga (2026_02_24) gravou «policy» num tipo,
// as outras usam «policies»: a página mostrava duas caixas de Apólices.
// Junta-as aqui, sem mexer nos dados.
const CATEGORY_ALIASES = { policy: "policies" };

/** A categoria com que o tipo é agrupado e filtrado na página. */
export const categoryOf = (category) => CATEGORY_ALIASES[category] ?? category;

/** Estado inicial: nenhuma categoria nem tipo expandidos. */
export const initialExpanded = () => ({ categories: {}, types: {} });

const flip = (map, key) => ({ ...map, [key]: !map[key] });

/** Inverte só a categoria indicada. */
export const toggleCategory = (state, category) => ({
    ...state,
    categories: flip(state.categories, category),
});

/** Inverte só o tipo indicado. */
export const toggleType = (state, typeId) => ({
    ...state,
    types: flip(state.types, typeId),
});

/** Há pesquisa ou filtro de categoria ativos? */
export const isFiltering = (searchTerm, selectedCategory) =>
    String(searchTerm ?? "").trim() !== "" || (selectedCategory ?? "all") !== "all";

export const isCategoryOpen = (state, category, filtering) =>
    filtering || Boolean(state.categories[category]);

export const isTypeOpen = (state, typeId, filtering) =>
    filtering || Boolean(state.types[typeId]);

/**
 * Estado inicial com abertura automática: os tipos que mostram o aviso
 * LF-100152 («a configuração gravada não incluía o cliente») abrem, e as suas
 * categorias também — senão a barra de alterações por gravar acenderia sem
 * motivo visível. `needsAttention(type)` decide quais.
 */
export const initialExpandedFor = (types, needsAttention) =>
    types.filter(needsAttention).reduce(
        (state, t) => ({
            categories: { ...state.categories, [categoryOf(t.category)]: true },
            types: { ...state.types, [t.id]: true },
        }),
        initialExpanded()
    );

/** Ligar um tipo abre o seu formulário (para não se gravar sem o ver). */
export const openType = (state, typeId) => ({
    ...state,
    types: { ...state.types, [typeId]: true },
});
