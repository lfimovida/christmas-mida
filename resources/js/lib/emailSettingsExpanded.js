// LF-1406 — estado de expansão das caixas (categorias) das Definições de Email.
// Por defeito TODAS as caixas estão colapsadas; expandir uma não toca nas outras.

/** Estado inicial: nenhuma categoria expandida. */
export const initialExpanded = () => ({});

/** Inverte só a categoria indicada; as restantes ficam como estavam. */
export const toggleExpanded = (prev, category) => ({
    ...prev,
    [category]: !prev[category],
});
