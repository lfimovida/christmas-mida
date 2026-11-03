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
