/**
 * Regras puras das visitas virtuais (LF-1554), fora dos componentes para o
 * teste (tests/js/virtualTours.test.mjs) exercitar estas e não uma cópia.
 */

/**
 * Os domínios aceites para links externos — os MESMOS de
 * HouseVirtualTour::EXTERNAL_HOSTS (o teste de JS compara as duas listas).
 */
export const EXTERNAL_TOUR_HOSTS = ["kuula.co", "matterport.com", "cloudpano.com"];

export const sceneKey = (scene) => `s${scene.id}`;

/** Textos do Pannellum em pt-PT (os de origem são em inglês). */
export const PANNELLUM_STRINGS = {
    loadButtonLabel: "Clique para iniciar<br>a visita 360°",
    loadingLabel: "A carregar…",
    bylineLabel: "",
    noPanoramaError: "Não foi indicada nenhuma imagem 360°.",
    fileAccessError: "Não foi possível abrir a imagem %s.",
    malformedURLError: "O endereço da imagem 360° não é válido.",
    iOS8WebGLError: "O browser deste dispositivo não consegue mostrar a visita 360°.",
    genericWebGLError: "O browser deste dispositivo não suporta o WebGL necessário para a visita 360°.",
    textureSizeError: "Esta imagem 360° é demasiado grande para este dispositivo (%s px; máximo %s px).",
    unknownError: "Ocorreu um erro ao abrir a visita 360°.",
};

/**
 * A configuração de uma visita com várias divisões. A primeira divisão da
 * lista é a de entrada; `preview` mostra a miniatura enquanto o visitante não
 * carrega no botão (com `autoLoad` desligado, nada de 2MB descarregados sem
 * pedir).
 */
export function buildPannellumConfig(scenes, { autoLoad = false } = {}) {
    const list = Array.isArray(scenes) ? scenes : [];
    const config = {
        default: {
            firstScene: list[0] ? sceneKey(list[0]) : undefined,
            autoLoad,
            sceneFadeDuration: 600,
            showControls: true,
            compass: false,
            strings: PANNELLUM_STRINGS,
        },
        scenes: {},
    };

    for (const scene of list) {
        config.scenes[sceneKey(scene)] = {
            type: "equirectangular",
            panorama: scene.url,
            preview: scene.thumb_url || undefined,
            title: scene.name,
            hfov: 100,
        };
    }

    return config;
}

/**
 * O link externo é https e de um dos domínios aceites (ou de um subdomínio)?
 * Espelha HouseVirtualTour::isAllowedExternalUrl: o servidor já filtrou, isto
 * é a segunda guarda antes de pôr um URL num iframe.
 */
export function isAllowedTourUrl(url, hosts = []) {
    if (typeof url !== "string" || url === "") return false;
    // Os mesmos caracteres que o servidor recusa (HouseVirtualTour::normaliseExternalUrl):
    // o parser do browser e o do PHP lêem-nos de maneiras diferentes.
    if (/[\\\s\u0000-\u001f\u007f]/.test(url)) return false;
    let parsed;
    try {
        parsed = new URL(url);
    } catch {
        return false;
    }
    if (parsed.protocol !== "https:" || parsed.username || parsed.password || parsed.port) return false;
    const host = parsed.hostname.toLowerCase();
    if (!/^[a-z0-9.-]+$/.test(host)) return false;
    return hosts.some((allowed) => host === allowed || host.endsWith(`.${allowed}`));
}

/** O domínio a mostrar ao visitante («Conteúdo fornecido por kuula.co»). */
export function tourHost(url) {
    try {
        return new URL(url).hostname.replace(/^www\./, "");
    } catch {
        return "";
    }
}

/** Move um elemento de `from` para `to` sem mexer no array original. */
export function moveItem(list, from, to) {
    const copy = [...list];
    if (from < 0 || from >= copy.length || to < 0 || to >= copy.length) return copy;
    const [item] = copy.splice(from, 1);
    copy.splice(to, 0, item);
    return copy;
}

/**
 * LF-101088 — qual visita está aberta e se o visitante já arrancou um 360°.
 *
 * `started` fica ligado na primeira ação explícita (o clique em «Clique para
 * iniciar a visita 360°», ou uma divisão escolhida que começa a carregar).
 * `autoLoad` é o valor com que o visualizador ATIVO foi criado: só muda quando
 * se escolhe OUTRA visita (que é quando o visualizador é recriado), para o
 * primeiro clique não destruir e recriar o visualizador que está a carregar.
 * Vive só no estado da página do imóvel: nada é guardado no browser.
 */
export const initialTourViewerState = (firstId = null) => ({ activeId: firstId, autoLoad: false, started: false });

export function tourViewerReducer(state, action) {
    switch (action?.type) {
        case "start":
            return state.started ? state : { ...state, started: true };
        case "select":
            if (action.id === state.activeId) return state;
            return { ...state, activeId: action.id, autoLoad: state.started };
        default:
            return state;
    }
}

/** Os três controlos do Pannellum (2.5.x) e o nome que leem em pt-PT. */
export const PANNELLUM_CONTROL_LABELS = [
    { selector: ".pnlm-zoom-in", label: "Aproximar" },
    { selector: ".pnlm-zoom-out", label: "Afastar" },
    { selector: ".pnlm-fullscreen-toggle-button", label: "Ecrã inteiro" },
];

/**
 * Os controlos do Pannellum são `div`s clicáveis: dá-lhes papel de botão,
 * nome, foco de teclado e Enter/Espaço a disparar o clique que já têm.
 * O ecrã inteiro só existe se o Pannellum o pôs no DOM (browser com suporte).
 * Devolve a função que tira os listeners — chamada antes do `destroy()`.
 */
export function enhancePannellumControls(root) {
    if (!root || typeof root.querySelector !== "function") return () => {};
    const cleanups = [];
    for (const { selector, label } of PANNELLUM_CONTROL_LABELS) {
        const el = root.querySelector(selector);
        if (!el) continue;
        el.setAttribute("role", "button");
        el.setAttribute("tabindex", "0");
        el.setAttribute("aria-label", label);
        el.setAttribute("title", label);
        const onKeyDown = (event) => {
            if (event.key !== "Enter" && event.key !== " " && event.key !== "Spacebar") return;
            event.preventDefault();
            event.stopPropagation();
            el.click();
        };
        el.addEventListener("keydown", onKeyDown);
        cleanups.push(() => el.removeEventListener("keydown", onKeyDown));
    }
    return () => cleanups.splice(0).forEach((fn) => fn());
}
