// LF-100495 (auditoria #39) — um link externo da academia só vira href se for
// http(s). O servidor já recusa outros esquemas ao gravar (url:http,https),
// mas linhas antigas podem ter javascript:, data:… e o React 18 não os bloqueia.
export function isWebUrl(url) {
    return typeof url === 'string' && /^https?:\/\//i.test(url);
}
