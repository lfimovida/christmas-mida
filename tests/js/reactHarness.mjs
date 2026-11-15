// Um renderizador React mínimo, sem browser e sem jsdom — para os testes que
// precisam de ver o que acontece ENTRE dois renders.
//
// Porque existe: `renderPage.mjs` produz HTML estático (react-dom/server), o que
// chega para "o que é que o cliente vê com estes props" mas não consegue
// responder à pergunta do LF-100276 — «os props mudaram E o componente NÃO foi
// remontado?». Essa pergunta só se responde com um ciclo de render real: estado,
// efeitos e reconciliação.
//
// O host é deliberadamente burro: cada elemento vira `{type, props, children}`.
// Não há DOM, não há eventos, não há layout — e é por isso que cabe aqui.
//
// Nota de dependência: o `react-reconciler` vem instalado com o
// `@react-three/fiber` (dependência directa, fixada), e o `package-lock.json`
// fixa-o em 0.27.0, a versão que fala com o React 18. Se um dia desaparecer,
// instale-o como devDependency na mesma versão — este ficheiro é a única coisa
// no repositório que o usa.
import React from 'react';
import Reconciler from 'react-reconciler';

// O `act` do React só não avisa quando lhe dizem que está num ambiente de teste.
globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const noop = () => {};

const reconciler = Reconciler({
    supportsMutation: true,
    isPrimaryRenderer: true,
    now: Date.now,
    scheduleTimeout: setTimeout,
    cancelTimeout: clearTimeout,
    noTimeout: -1,
    getRootHostContext: () => ({}),
    getChildHostContext: (parent) => parent,
    getPublicInstance: (instance) => instance,
    prepareForCommit: () => null,
    resetAfterCommit: noop,
    createInstance: (type, props) => ({ type, props, children: [] }),
    appendInitialChild: (parent, child) => parent.children.push(child),
    finalizeInitialChildren: () => false,
    prepareUpdate: () => true,
    shouldSetTextContent: () => false,
    createTextInstance: (text) => ({ text }),
    clearContainer: (container) => {
        container.children = [];
    },
    appendChild: (parent, child) => parent.children.push(child),
    appendChildToContainer: (container, child) => container.children.push(child),
    insertBefore: (parent, child, before) => parent.children.splice(parent.children.indexOf(before), 0, child),
    insertInContainerBefore: (container, child, before) =>
        container.children.splice(container.children.indexOf(before), 0, child),
    removeChild: (parent, child) => parent.children.splice(parent.children.indexOf(child), 1),
    removeChildFromContainer: (container, child) => container.children.splice(container.children.indexOf(child), 1),
    commitUpdate: (instance, _payload, _type, _oldProps, newProps) => {
        instance.props = newProps;
    },
    commitTextUpdate: (instance, _old, next) => {
        instance.text = next;
    },
    detachDeletedInstance: noop,
    preparePortalMount: noop,
    getCurrentEventPriority: () => 16,
});

/** Executa `fn` e deixa o React acabar os renders e os efeitos pendentes. */
export const act = React.unstable_act;

/**
 * Monta `element` e devolve a raiz: `{ children: [...] }`, onde cada filho é
 * `{type, props, children}`.
 */
export function render(element) {
    const container = { children: [] };
    const root = reconciler.createContainer(container, 0, null, false, null, '', noop, null);
    act(() => {
        reconciler.updateContainer(element, root, null, null);
    });
    // Runs the effects' cleanups, as leaving the page does: a test that mounts
    // something with a timer has to unmount it or the process never exits.
    container.unmount = () => act(() => {
        reconciler.updateContainer(null, root, null, null);
    });

    return container;
}

/** O primeiro elemento do tipo `type` em toda a árvore, ou `null`. */
export function find(node, type) {
    for (const child of node.children ?? []) {
        if (child.type === type) return child;
        const deeper = find(child, type);
        if (deeper) return deeper;
    }

    return null;
}
