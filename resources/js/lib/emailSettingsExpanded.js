// LF-1406 — estado de expansão das Definições de Email, em dois níveis:
// as categorias e, dentro delas, cada tipo de email (o formulário de
// destinatários). Por defeito TUDO está colapsado; cada caixa abre por si.
// Enquanto se pesquisa ou se filtra por categoria, o que corresponde aparece
// expandido (como antes); ao limpar volta ao estado colapsado.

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
