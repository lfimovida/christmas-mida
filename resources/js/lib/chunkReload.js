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

/** URL do chunk que falhou, quando a mensagem a traz; senão uma chave genérica. */
export function chunkUrlFromError(error) {
    const message = typeof error === 'string' ? error : error?.message ?? '';
    const match = /https?:\/\/[^\s'")]+/.exec(message);
    return match ? match[0] : 'desconhecido';
}

/**
 * Decide e executa. Devolve 'reload' | 'banner' | 'skip'.
 * `skip` = este chunk já provocou um recarregamento nesta sessão: deixa o erro
 * seguir o caminho normal (GlitchTip) porque é um chunk que falta mesmo.
 */
export function handleChunkError(url, { storage, reload, hasUnsavedInput, showBanner }) {
    const key = CHUNK_RELOAD_KEY_PREFIX + url;
    try {
        if (storage?.getItem(key)) return 'skip';
        storage?.setItem(key, String(Date.now()));
    } catch {
        // sessionStorage indisponível: sem memória não há garantia de uma só
        // vez, por isso não recarregamos às cegas.
        return 'skip';
    }
    if (hasUnsavedInput()) {
        showBanner(reload);
        return 'banner';
    }
    reload();
    return 'reload';
}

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
    const button = doc.createElement('button');
    button.type = 'button';
    button.textContent = 'Recarregar';
    button.style.cssText = 'padding:6px 12px;border-radius:6px;border:0;background:#fff;color:#111827;font-weight:600;cursor:pointer';
    button.addEventListener('click', () => reload());
    bar.append(text, button);
    doc.body.appendChild(bar);
}

/**
 * Regista os ouvintes. `onInfo(result, error)` é chamado quando a guarda tratou
 * o erro (reload/banner) — usado para o registar como breadcrumb e não como erro.
 */
export function installChunkReload({ win = window, onInfo = () => {} } = {}) {
    let dirty = false;
    const markDirty = (event) => {
        const el = event.target;
        if (!el || !el.tagName) return;
        const tag = el.tagName;
        if (tag !== 'INPUT' && tag !== 'TEXTAREA' && tag !== 'SELECT') return;
        if (el.type === 'search' || el.type === 'password') return;
        dirty = true;
    };
    win.document.addEventListener('input', markDirty, true);
    // Uma navegação Inertia bem-sucedida troca a página: o estado por guardar já não é o mesmo.
    win.document.addEventListener('inertia:success', () => { dirty = false; });

    const reload = () => win.location.reload();
    const run = (error) => {
        const result = handleChunkError(chunkUrlFromError(error), {
            storage: win.sessionStorage,
            reload,
            hasUnsavedInput: () => dirty,
            showBanner: (r) => showUpdateBanner(r, win.document),
        });
        if (result !== 'skip') onInfo(result, error);
        return result;
    };

    win.addEventListener('vite:preloadError', (event) => {
        const result = run(event.payload ?? event);
        if (result !== 'skip') event.preventDefault();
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
