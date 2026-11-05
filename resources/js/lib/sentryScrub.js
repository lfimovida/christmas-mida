// LF-100645 (auditoria #1) — o browser mandava ao GlitchTip os caminhos
// /publico/docs/<código>, /publico/rgpd/<código>, … tal e qual: o código do link
// é a prova de acesso do cliente (ver routes/web.php, grupo `publico`). Aqui o
// segmento do código passa a `:token` em tudo o que o SDK envia: URL do pedido,
// tags, nome da transação, spans e breadcrumbs (navegação, xhr, fetch).

// Prefixos de rotas públicas cujo SEGUNDO segmento é o código do link.
const TOKEN_PREFIXES = [
    'simulacoes',
    'rgpd',
    'rgpd-imobiliario',
    'contrato-angariacao',
    'documentos-imovel',
    'proposta-imovel',
    'propostas-imovel',
    'cpcv-imobiliario',
    'docs',
    'resposta',
    'escolha',
];

const alternatives = TOKEN_PREFIXES.map((p) => p.replace(/[-]/g, '\\-')).join('|');
// /publico/<prefixo>/<código>  (e o antigo /public/…, que ainda redireciona)
// `consulta` é um sub-caminho literal de /simulacoes, não um código.
const PUBLIC_RE = new RegExp(`(/public(?:o)?/(?:${alternatives})/)(?!consulta(?:[/?#\\s"']|$))[^/?#\\s"']+`, 'g');
// /marketing/confirmar/<código> e /marketing/anular-subscricao/<código>
const MARKETING_RE = /(\/marketing\/(?:confirmar|anular-subscricao)\/)[^/?#\s"']+/g;
// /redefinir-password/<código> e /verificar-email/<id>/<hash>
const RESET_RE = /(\/redefinir-password\/)[^/?#\s"']+/g;
const VERIFY_RE = /(\/verificar-email\/)[^/?#\s"']+\/[^/?#\s"']+/g;
// Parâmetros de query que identificam ou autorizam alguém (espelha PublicTokenScrubber.php).
const QUERY_RE = /((?:^|[?&])(?:email|signature|token)=)[^&#\s"']*/gi;

export function scrubTokens(value) {
    if (typeof value !== 'string' || value === '') return value;
    return value
        .replace(PUBLIC_RE, '$1:token')
        .replace(MARKETING_RE, '$1:token')
        .replace(RESET_RE, '$1:token')
        .replace(VERIFY_RE, '$1:id/:hash')
        .replace(QUERY_RE, '$1[Filtered]');
}

function scrubObject(obj) {
    if (!obj || typeof obj !== 'object') return obj;
    for (const key of Object.keys(obj)) {
        const v = obj[key];
        if (typeof v === 'string') obj[key] = scrubTokens(v);
        else if (v && typeof v === 'object') scrubObject(v);
    }
    return obj;
}

export function scrubBreadcrumb(breadcrumb) {
    if (!breadcrumb) return breadcrumb;
    if (typeof breadcrumb.message === 'string') breadcrumb.message = scrubTokens(breadcrumb.message);
    scrubObject(breadcrumb.data);
    return breadcrumb;
}

export function scrubEvent(event) {
    if (!event) return event;
    if (typeof event.transaction === 'string') event.transaction = scrubTokens(event.transaction);
    if (event.request) scrubObject(event.request);
    scrubObject(event.tags);
    scrubObject(event.extra);
    scrubObject(event.contexts);
    if (typeof event.message === 'string') event.message = scrubTokens(event.message);
    for (const ex of event.exception?.values ?? []) {
        if (typeof ex.value === 'string') ex.value = scrubTokens(ex.value);
        for (const frame of ex.stacktrace?.frames ?? []) {
            if (typeof frame.filename === 'string') frame.filename = scrubTokens(frame.filename);
            if (typeof frame.abs_path === 'string') frame.abs_path = scrubTokens(frame.abs_path);
        }
    }
    const crumbs = Array.isArray(event.breadcrumbs) ? event.breadcrumbs : event.breadcrumbs?.values;
    for (const crumb of crumbs ?? []) scrubBreadcrumb(crumb);
    for (const span of event.spans ?? []) {
        if (typeof span.description === 'string') span.description = scrubTokens(span.description);
        scrubObject(span.data);
    }
    return event;
}
