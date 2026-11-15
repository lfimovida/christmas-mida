/**
 * LF-1728 — título do separador do navegador: o nome da página primeiro e a
 * marca no fim («Consultor(a) Luís Bicho - Grupo L&F»), o mesmo formato que o
 * servidor já põe no <title> (app/Support/PageMeta.php). Com a marca à frente,
 * um separador estreito cortava o nome («Grupo L&F - Consultor(a)…»).
 */
export const DEFAULT_APP_NAME = 'Grupo L&F';

export function formatDocumentTitle(title, appName = DEFAULT_APP_NAME) {
    const t = String(title ?? '').trim();
    return t ? `${t} - ${appName}` : appName;
}

/**
 * O nome da página a partir do document.title (inverso de formatDocumentTitle).
 * Aceita também o formato antigo «<app> - <página>». Só o nome da app → ''.
 */
export function pageTitleFrom(documentTitle, appName = DEFAULT_APP_NAME) {
    const t = String(documentTitle ?? '').trim();
    if (!t || t === appName) return '';
    const suffix = ` - ${appName}`;
    const prefix = `${appName} - `;
    if (t.endsWith(suffix)) return t.slice(0, -suffix.length).trim();
    if (t.startsWith(prefix)) return t.slice(prefix.length).trim();
    return t;
}
