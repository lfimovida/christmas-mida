// LF-1560 — the portals' origins, from the Phase A map
// (/root/Shared/lf1560-mapa-portais.md). Tests point every key at a local
// mock; `--hosts <file.json>` can also point SS at its EXT environment
// (https://extwww.seg-social.pt), which authenticates against REAL accounts.

export const DEFAULT_HOSTS = Object.freeze({
    irs: 'https://irs.portaldasfinancas.gov.pt',
    www: 'https://www.portaldasfinancas.gov.pt',
    imoveis: 'https://imoveis.portaldasfinancas.gov.pt',
    sitfiscal: 'https://sitfiscal.portaldasfinancas.gov.pt',
    acesso: 'https://www.acesso.gov.pt',
    ss: 'https://www.seg-social.pt',
    ssSso: 'https://app.seg-social.pt',
});

export function resolveHosts(overrides = {}) {
    const hosts = { ...DEFAULT_HOSTS };
    for (const [k, v] of Object.entries(overrides || {})) {
        if (!(k in DEFAULT_HOSTS)) throw new Error(`unknown host key: ${k}`);
        const u = new URL(String(v));
        hosts[k] = u.origin;
    }
    return Object.freeze(hosts);
}

function sameOrigin(url, origin) {
    try {
        return new URL(url).origin === origin;
    } catch {
        return false;
    }
}

/**
 * AT: the current URL is a login page of acesso.gov.pt. The SSO bounce
 * through /v2/loginForm or /v2/checkStatus comes back on its own while the
 * session is alive, so callers only conclude after a grace period.
 */
export function isAtLoginUrl(url, hosts) {
    if (!sameOrigin(url, hosts.acesso)) return false;
    const path = new URL(url).pathname;
    return /login(Redirect)?Form/i.test(path) || /checkStatus/i.test(path);
}

/** SS: CAS login (app.seg-social.pt/sso/login, or a /cas/login path). */
export function isSsLoginUrl(url, hosts) {
    try {
        const u = new URL(url);
        if (u.origin === hosts.ssSso && /\/sso\/login|\/cas\/login/i.test(u.pathname)) return true;
        return u.origin === hosts.ss && /\/sso\/login|\/cas\/login/i.test(u.pathname);
    } catch {
        return false;
    }
}

/** The «Dados de Contacto» screen the AT sometimes shows after login. */
export function isAtDetourUrl(url, hosts) {
    return sameOrigin(url, hosts.sitfiscal) && /\/pessoal\/contactos\/dadosPessoais/.test(new URL(url).pathname);
}

export function portalOf(doc) {
    return doc.startsWith('ss_') ? 'ss' : 'at';
}
