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
    'rgpd-seguro',
    'contrato-angariacao',
    'documentos-imovel',
    'proposta-imovel',
    'propostas-imovel',
    'cpcv-imobiliario',
    'docs',
    'resposta',
    'escolha',
    // LF-1773 — preferências de contacto do cliente de seguros.
    'contacto',
];

const alternatives = TOKEN_PREFIXES.map((p) => p.replace(/[-]/g, '\\-')).join('|');
// /publico/<prefixo>/<código>  (e o antigo /public/…, que ainda redireciona)
// `consulta` é um sub-caminho literal de /simulacoes, não um código.
// /simulacoes/acesso/<código>: o código é o segmento a seguir a `acesso`.
const ACCESS_RE = /(\/public(?:o)?\/simulacoes\/acesso\/)[^/?#\s"']+/g;
const PUBLIC_RE = new RegExp(`(/public(?:o)?/(?:${alternatives})/)(?!(?:consulta|acesso)(?:[/?#\\s"']|$)|\\{)[^/?#\\s"']+`, 'g');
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
        .replace(ACCESS_RE, '$1:token')
        .replace(PUBLIC_RE, '$1:token')
        .replace(MARKETING_RE, '$1:token')
        .replace(RESET_RE, '$1:token')
        .replace(VERIFY_RE, '$1:id/:hash')
        .replace(QUERY_RE, '$1[Filtered]');
}

const MAX_DEPTH = 12;

// Devolve uma CÓPIA limpa: não muda o objeto do SDK (pode estar congelado) e
// aguenta dados cíclicos e fundos (WeakSet + limite de profundidade).
function scrubValue(value, depth = 0, seen = new WeakSet()) {
    if (typeof value === 'string') return scrubTokens(value);
    if (!value || typeof value !== 'object') return value;
    const proto = Object.getPrototypeOf(value);
    const plain = Array.isArray(value) || proto === Object.prototype || proto === null;
    if (!plain) return value;
    if (seen.has(value)) return '[Circular]';
    if (depth >= MAX_DEPTH) return '[Truncated]';
    seen.add(value);
    const out = Array.isArray(value) ? [] : {};
    for (const key of Object.keys(value)) out[key] = scrubValue(value[key], depth + 1, seen);
    seen.delete(value);
    return out;
}

export function scrubBreadcrumb(breadcrumb) {
    return scrubValue(breadcrumb);
}

// Eventos de erro e de transação: pedido, tags, transação, mensagem, exceções
// (valor e frames), breadcrumbs e spans — tudo o que tenha um URL.
export function scrubEvent(event) {
    return scrubValue(event);
}
