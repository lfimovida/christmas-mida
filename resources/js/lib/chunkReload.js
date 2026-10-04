// LF-1433 (+1436, 1438, 1439, 1442, 1455, 1456, 1457) — «TypeError: Failed to
// fetch dynamically imported module: https://lfimovida.pt/build/assets/X-<hash>.js».
//
// CAUSA: não é um erro de código. O Vite parte a app em chunks com hash no nome
// e a imagem Docker reconstrói `public/build` de raiz em cada deploy (os hashes
// antigos não ficam). Uma aba aberta ANTES do deploy ainda tem o manifesto
// antigo em memória: ao navegar para uma página que ainda não carregou, pede um
// chunk que já não existe (404) e o `import()` rejeita. Recarregar apanha o
// manifesto novo.
//
// A guarda recarrega UMA vez por chunk falhado (chave em sessionStorage por
// URL): um chunk que falta mesmo, depois de recarregar, não pode dar um ciclo.
// Se o utilizador tem campos preenchidos que perderia, mostra-se um aviso com
// botão em vez de recarregar à força.

export const CHUNK_RELOAD_KEY_PREFIX = 'lf-chunk-reload:';
export const BANNER_ID = 'lf-nova-versao';

const CHUNK_ERROR_RE =
    /Failed to fetch dynamically imported module|error loading dynamically imported module|Importing a module script failed|Unable to preload CSS/i;

export function isChunkLoadError(error) {
    const message = typeof error === 'string' ? error : error?.message;
    return typeof message === 'string' && CHUNK_ERROR_RE.test(message);
}

/**
 * URL/caminho do chunk que falhou, quando a mensagem o traz (absoluto ou
 * relativo — o CSS vem como «Unable to preload CSS for /build/assets/x.css»);
 * senão 'desconhecido'.
 */
export function chunkUrlFromError(error) {
    const message = typeof error === 'string' ? error : error?.message ?? '';
    const match = /https?:\/\/[^\s'")]+/.exec(message) ?? /(?:^|[\s'"(])(\.{0,2}\/[^\s'")]+)/.exec(message);
    if (!match) return 'desconhecido';
    return match[1] ?? match[0];
}

export const NO_URL_BUCKET_MS = 5 * 60 * 1000;

/**
 * Chave de «já recarreguei por isto». Com URL/caminho, é o chunk. Sem nenhum
 * (o Safari só diz «Importing a module script failed.») uma chave fixa
 * bloqueava a recuperação para o resto da sessão, incluindo o deploy seguinte:
 * usa-se a página atual + uma janela de 5 minutos (no máximo um recarregamento
 * por página e janela, logo sem ciclo).
 */
export function chunkKeyFromError(error, { component = '', now = Date.now() } = {}) {
    const url = chunkUrlFromError(error);
    if (url !== 'desconhecido') return url;
    return `sem-url:${component || '?'}:${Math.floor(now / NO_URL_BUCKET_MS)}`;
}

/**
 * Decide e executa. Devolve 'reload' | 'banner' | 'skip'.
 * `skip` = este chunk já provocou um recarregamento nesta sessão: deixa o erro
 * seguir o caminho normal (GlitchTip) porque é um chunk que falta mesmo.
 * Só um recarregamento REAL gasta a chave: o aviso não recarrega nada, por isso
 * um clique posterior no mesmo link volta a mostrar o aviso (e o botão do
 * aviso, esse sim, grava a chave antes de recarregar).
 */
export function handleChunkError(url, { storage, reload, hasUnsavedInput, showBanner }) {
    const key = CHUNK_RELOAD_KEY_PREFIX + url;
    try {
        if (storage?.getItem(key)) return 'skip';
    } catch {
        // sessionStorage indisponível: sem memória não há garantia de uma só
        // vez, por isso não recarregamos às cegas.
        return 'skip';
    }
    const mark = () => {
        try {
            storage?.setItem(key, String(Date.now()));
            return true;
        } catch {
            return false; // ex.: QuotaExceededError
        }
    };
    // No botão do aviso é o utilizador que pede: recarrega mesmo sem chave
    // gravada (não há ciclo automático possível).
    const userReload = () => {
        mark();
        reload();
    };
    // Sem chave gravada não há garantia contra o ciclo, por isso não se
    // recarrega sozinho: mostra-se o aviso (como com o sessionStorage bloqueado),
    // nunca uma visita pendente sem recarregar nem aviso.
    if (hasUnsavedInput() || !mark()) {
        showBanner(userReload);
        return 'banner';
    }
    reload();
    return 'reload';
}

const BUTTON_CSS = 'min-height:44px;min-width:44px;padding:8px 14px;border-radius:6px;border:0;font-weight:600;cursor:pointer';

/** Aviso não destrutivo, em DOM puro (o erro pode ocorrer antes de o React montar). */
export function showUpdateBanner(reload, doc = document) {
    if (doc.getElementById(BANNER_ID)) return;
    const bar = doc.createElement('div');
    bar.id = BANNER_ID;
    bar.setAttribute('role', 'alert');
    bar.style.cssText =
        'position:fixed;left:16px;right:16px;bottom:16px;z-index:2147483000;display:flex;gap:12px;' +
        'align-items:center;justify-content:space-between;padding:12px 16px;border-radius:8px;' +
        'background:#111827;color:#fff;font:14px/1.4 sans-serif;box-shadow:0 4px 16px rgba(0,0,0,.3)';
    const text = doc.createElement('span');
    text.textContent = 'Nova versão disponível — recarregar. As alterações por guardar perdem-se.';
    const actions = doc.createElement('div');
    actions.style.cssText = 'display:flex;gap:8px;align-items:center;flex-shrink:0';
    const button = doc.createElement('button');
    button.type = 'button';
    button.textContent = 'Recarregar';
    button.style.cssText = BUTTON_CSS + ';background:#fff;color:#111827';
    button.addEventListener('click', () => reload());
    const close = doc.createElement('button');
    close.type = 'button';
    close.textContent = '×';
    close.setAttribute('aria-label', 'Fechar aviso');
    close.style.cssText = BUTTON_CSS + ';background:transparent;color:#fff;font-size:20px;line-height:1';
    close.addEventListener('click', () => bar.remove());
    actions.append(button, close);
    bar.append(text, actions);
    doc.body.appendChild(bar);
}

/** Marca de um rascunho que sobrevive à navegação (layout persistente, ex.: o compositor da Mida). */
export const DRAFT_ATTR = 'data-lf-draft';

/** Evento que um editor que não dispara `input` nativo (ex.: Quill) emite quando o utilizador escreve. */
export const UNSAVED_INPUT_EVENT = 'lf:unsaved-input';

/** Avisa a guarda de que há texto por guardar (para editores sem `input` nativo fiável). */
export function markUnsavedInput(doc = typeof document === 'undefined' ? null : document) {
    doc?.dispatchEvent(new Event(UNSAVED_INPUT_EVENT));
}

/**
 * Regista os ouvintes. `onInfo(result, error)` é chamado quando a guarda tratou
 * o erro (reload/banner) — usado para o registar como breadcrumb e não como erro.
 */
export function installChunkReload({ win = window, onInfo = () => {} } = {}) {
    let dirty = false;
    const isEditable = (el) => {
        if (!el) return false;
        if (el.isContentEditable) return true;
        const tag = el.tagName;
        if (tag !== 'INPUT' && tag !== 'TEXTAREA' && tag !== 'SELECT') return false;
        return el.type !== 'search' && el.type !== 'password';
    };
    const markDirty = (event) => {
        if (isEditable(event.target)) dirty = true;
    };
    // `input` cobre campos nativos e contenteditable; colar/largar/cortar num
    // contenteditable (o Quill intercepta o colar e não há `input`) também conta.
    for (const type of ['input', 'paste', 'drop', 'cut']) {
        win.document.addEventListener(type, (event) => {
            if (type === 'input' || event.target?.isContentEditable) markDirty(event);
        }, true);
    }
    win.document.addEventListener(UNSAVED_INPUT_EVENT, () => { dirty = true; });

    // Só uma visita que TROCA a página limpa o estado: router.reload, recargas
    // parciais e visitas com preserveState mantêm o formulário montado com o
    // texto lá dentro. Sem preserveState o Inertia remonta o componente (chave nova).
    let preserveState = false;
    let current = null;
    win.document.addEventListener('inertia:start', (event) => {
        const visit = event.detail?.visit;
        preserveState = Boolean(visit?.preserveState);
    });
    // `inertia:navigate` dispara também na página inicial e no «voltar», por
    // isso serve para saber qual era a página anterior.
    win.document.addEventListener('inertia:navigate', (event) => {
        const page = event.detail?.page;
        const next = page ? { component: page.component, url: page.url } : null;
        if (current && next) {
            const replaced = next.component !== current.component
                || (!preserveState && next.url !== current.url);
            if (replaced) dirty = false;
        }
        current = next;
        preserveState = false;
    });

    // sessionStorage pode rebentar no próprio getter (SecurityError com dados do
    // site bloqueados). Nesse caso a memória é só desta página: depois de
    // recarregar perdia-se e um chunk que falta mesmo dava um ciclo — por isso
    // nesse modo nunca se recarrega sozinho, mostra-se o aviso.
    let memoryOnly = false;
    const memory = new Map();
    const memoryStorage = { getItem: (k) => memory.get(k) ?? null, setItem: (k, v) => { memory.set(k, v); } };
    const getStorage = () => {
        try {
            const storage = win.sessionStorage;
            if (storage) return storage;
        } catch {
            // cai para a memória abaixo
        }
        memoryOnly = true;
        return memoryStorage;
    };

    // Um rascunho num layout persistente não é limpo pela navegação: a
    // `inertia:navigate` repõe `dirty`, mas o texto continua no campo.
    const hasDraft = () => {
        try {
            const nodes = win.document.querySelectorAll?.(`[${DRAFT_ATTR}]`) ?? [];
            return Array.from(nodes).some((el) => String(el.value ?? el.textContent ?? '').trim() !== '');
        } catch {
            return false;
        }
    };

    const reload = () => win.location.reload();
    // O mesmo erro passa duas vezes pela guarda: no `vite:preloadError` e depois
    // no `resolve` do Inertia (o Vite volta a lançá-lo). A decisão fica guardada
    // por objeto de erro para os dois caminhos concordarem — sem isto a segunda
    // passagem via a chave já gravada e dava 'skip'.
    const decisions = new WeakMap();
    const run = (error) => {
        const memo = error && typeof error === 'object';
        if (memo && decisions.has(error)) return decisions.get(error);
        const storage = getStorage();
        const result = handleChunkError(chunkKeyFromError(error, { component: current?.component }), {
            storage,
            reload,
            hasUnsavedInput: () => dirty || memoryOnly || hasDraft(),
            showBanner: (r) => showUpdateBanner(r, win.document),
        });
        if (memo) decisions.set(error, result);
        if (result !== 'skip') onInfo(result, error);
        return result;
    };

    // Sem preventDefault: com o evento cancelado o helper do Vite RESOLVE o
    // import com `undefined` e o Inertia rebentava em `undefined.default` (um
    // erro novo, sem explicação, no GlitchTip). Deixamos o Vite relançar o erro
    // para o `guardPageResolve` o apanhar e deixar a visita pendente.
    win.addEventListener('vite:preloadError', (event) => {
        run(event.payload ?? event);
    });
    return { run, isDirty: () => dirty };
}

/** `resolve` do Inertia com a mesma guarda: o import() da página rejeita fora do preload do Vite. */
export function guardPageResolve(resolve, run) {
    return async (name) => {
        try {
            return await resolve(name);
        } catch (error) {
            if (isChunkLoadError(error) && run(error) !== 'skip') {
                // A página vai ser recarregada (ou o aviso fica no ecrã): não
                // há componente para devolver, e rejeitar acenderia o GlitchTip.
                return new Promise(() => {});
            }
            throw error;
        }
    };
}
