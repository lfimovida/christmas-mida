// collapseMemory.jsx
//
// Memória do estado "recolhido/minimizado" das caixas do detalhe do processo
// (LF-1086). A GC minimiza uma box ou uma secção de documentos, sai do processo
// e ao voltar encontra-a como a deixou.
//
// Porquê localStorage e não uma tabela de preferências:
//   • não existe hoje nenhum mecanismo genérico de preferências de UI no
//     backend — NotificationPreference é só para emails — e criar um (tabela,
//     migração, endpoint, gravação a cada clique) para guardar um booleano por
//     caixa seria caro para o valor;
//   • o padrão já usado no projeto para estado de UI por utilizador é
//     localStorage (ver `policyDisplayMode` em Pages/Proposal/ReviewProposals.jsx);
//   • um clique na seta passa a ser instantâneo e offline-safe, sem round-trip.
// O custo assumido: a memória é por browser. Noutro computador as caixas voltam
// ao estado por omissão. Se um dia isto passar a incomodar, o sítio para mudar é
// só este ficheiro — a API dos hooks fica igual.
//
// Âmbito: POR UTILIZADOR e POR PROCESSO. É a leitura literal do pedido ("se ela
// sair do processo e voltar a entrar") e é a escolha conservadora: a GC nunca
// encontra uma caixa fechada num processo onde nunca lhe tocou.
//
// Tecnicamente daria para ser global — as chaves são posicionais ("1º Titular",
// "2º Titular", "Documentos Comuns" e o título da categoria), nunca o nome de
// ninguém, por isso não vai PII nenhuma para o localStorage e as chaves até
// seriam portáveis entre processos. O que não é portável é o SIGNIFICADO: as
// categorias dependem do tipo de financiamento e o "2º Titular" só existe em
// alguns processos, portanto a mesma chave não quer dizer a mesma coisa em todo
// o lado. Se a L&F preferir global ("minimiza uma vez, fica assim em todos"), é
// passar `scopeId` a null no provider — o resto fica igual.
import { createContext, useCallback, useContext, useEffect, useMemo, useState } from 'react';

const STORAGE_PREFIX = 'lf:ui:collapse:v1';

const CollapseMemoryContext = createContext(null);

function storageKeyFor(userId, scopeId) {
    return `${STORAGE_PREFIX}:u${userId ?? 'anon'}:p${scopeId ?? 'none'}`;
}

// Toda a leitura/escrita é defensiva: localStorage falha em modo privado, com a
// quota cheia, ou com JSON corrompido por uma versão anterior. Em qualquer
// desses casos a página tem de continuar a funcionar — só perde a memória.
function readState(key) {
    if (typeof window === 'undefined') return {};
    try {
        const raw = window.localStorage.getItem(key);
        const parsed = raw ? JSON.parse(raw) : null;
        return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : {};
    } catch {
        return {};
    }
}

function writeState(key, value) {
    if (typeof window === 'undefined') return;
    try {
        window.localStorage.setItem(key, JSON.stringify(value));
    } catch {
        // Sem persistência (quota/modo privado): o estado vive só em memória.
    }
}

/**
 * Fornece a memória a toda a árvore do detalhe. Sem provider os hooks abaixo
 * degradam para useState normal, para que os mesmos componentes continuem a
 * funcionar noutras páginas.
 */
export function CollapseMemoryProvider({ userId = null, scopeId = null, children }) {
    const key = storageKeyFor(userId, scopeId);
    const [store, setStore] = useState(() => ({ key, values: readState(key) }));

    // Numa navegação Inertia entre dois processos o componente é reutilizado, por
    // isso a memória tem de ser relida quando a chave muda — e já nesta
    // renderização, para as caixas nunca chegarem a aparecer com o estado do
    // processo anterior.
    const state = store.key === key ? store.values : readState(key);
    useEffect(() => {
        setStore((prev) => (prev.key === key ? prev : { key, values: readState(key) }));
    }, [key]);

    const setEntry = useCallback((name, value) => {
        setStore((prev) => {
            const base = prev.key === key ? prev.values : readState(key);
            const values = { ...base, [name]: value };
            writeState(key, values);
            return { key, values };
        });
    }, [key]);

    const value = useMemo(() => ({ state, setEntry }), [state, setEntry]);

    return <CollapseMemoryContext.Provider value={value}>{children}</CollapseMemoryContext.Provider>;
}

/**
 * Substitui `useState(false)` de uma caixa recolhível.
 *
 * @param {string} name chave estável da caixa (ex.: 'notes', 'holder:42')
 * @param {boolean} defaultCollapsed estado quando ainda não há memória
 * @returns {[boolean, function]} igual a useState, incluindo updater funcional
 */
export function useCollapseMemory(name, defaultCollapsed = false) {
    const ctx = useContext(CollapseMemoryContext);
    // Chamado sempre (regra dos hooks); só é usado fora do provider.
    const [localCollapsed, setLocalCollapsed] = useState(defaultCollapsed);

    const stored = ctx?.state?.[name];
    const collapsed = typeof stored === 'boolean' ? stored : defaultCollapsed;

    const setCollapsed = useCallback((valueOrUpdater) => {
        const next = typeof valueOrUpdater === 'function' ? valueOrUpdater(collapsed) : valueOrUpdater;
        ctx?.setEntry(name, !!next);
    }, [ctx, name, collapsed]);

    return ctx ? [collapsed, setCollapsed] : [localCollapsed, setLocalCollapsed];
}

const EMPTY_SET = new Set();

/**
 * Variante para os painéis que guardam um conjunto de secções recolhidas (o
 * painel de documentos guarda as chaves de titular/categoria recolhidas).
 * Persistido como array; devolvido como Set, para o código chamador não mudar.
 *
 * @param {string} name chave estável do painel (ex.: 'docs:sections')
 * @returns {[Set<string>, function]} igual a useState(new Set()), com updater funcional
 */
export function useCollapsedSectionsMemory(name) {
    const ctx = useContext(CollapseMemoryContext);
    const [localSet, setLocalSet] = useState(() => new Set());

    const stored = ctx?.state?.[name];
    const persistedSet = useMemo(
        () => (Array.isArray(stored) ? new Set(stored) : EMPTY_SET),
        [stored],
    );

    const setPersistedSet = useCallback((valueOrUpdater) => {
        const next = typeof valueOrUpdater === 'function' ? valueOrUpdater(persistedSet) : valueOrUpdater;
        ctx?.setEntry(name, Array.from(next ?? []));
    }, [ctx, name, persistedSet]);

    return ctx ? [persistedSet, setPersistedSet] : [localSet, setLocalSet];
}
