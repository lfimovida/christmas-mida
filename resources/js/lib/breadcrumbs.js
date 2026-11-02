/**
 * LF-1413 — breadcrumbs com «Voltar» em todas as páginas autenticadas, exceto
 * a página inicial. Um só componente (Components/Breadcrumbs), desenhado pelo
 * AuthenticatedLayout; esta lib é a parte pura, testável sem browser.
 *
 * O trilho é: Página inicial › [secção] › página actual.
 *
 *  - «Página inicial» abre a toda a gente com sessão (até à Designer 3D:
 *    VisualDesignerAccess::ALLOWED_ROUTES tem `homepage`).
 *  - A secção só aparece quando `routeAccess[chave]` é true — a MESMA guarda
 *    que a rota da secção aplica (HandleInertiaRequests). Nada de listas de
 *    papéis aqui: um breadcrumb nunca liga a uma página que o papel não abre.
 *    Sem a prop (ou sem a entrada), a secção não se desenha.
 *  - A página actual não é ligação; o nome vem do <Head title> da página
 *    (document.title sem o nome da aplicação) ou, sem título, do 1.º <h1>.
 *
 * As chaves e as rotas são as do mapa do HomepageCardRouteCoherenceTest
 * (chave de routeAccess → rota que essa chave guarda).
 */

export const HOME_ROUTE = 'homepage';

/**
 * Secções: as rotas «filhas» (padrões com `*`) mostram a secção como
 * antepenúltimo passo. `key` é a entrada de routeAccess que guarda `route`.
 */
export const SECTIONS = [
    { key: 'housingManagement', route: 'admin.houses.index', label: 'Casas', match: ['admin.houses.*'] },
    { key: 'realEstateProcesses', route: 'real-estate.processes', label: 'Processos de Imobiliário', match: ['real-estate.process.*'] },
    { key: 'midaMeetings', route: 'mida-meetings.index', label: 'Reuniões da Mida', match: ['mida-meetings.*'] },
    { key: 'processEmail', route: 'process-email.inbox', label: 'Email dos processos', match: ['process-email.*'] },
    { key: 'documents', route: 'documents', label: 'Documentos', match: ['documents.*'] },
    { key: 'reviewProposals', route: 'proposal.review', label: 'Rever Propostas', match: ['proposal.review-*'] },
    { key: 'financialEscriturados', route: 'financial.escriturados', label: 'Escriturados', match: ['financial.escriturados.*'] },
    { key: 'rvsSync', route: 'rvs.sync', label: 'Sincronização RVS', match: ['rvs.sync.*'] },
];

/** `Str::is` mínimo: `*` casa com qualquer sequência. */
export function routeMatches(pattern, name) {
    if (typeof name !== 'string' || name === '') return false;
    const re = new RegExp('^' + pattern.split('*').map((p) => p.replace(/[.+?^${}()|[\]\\-]/g, '\\$&')).join('.*') + '$');
    return re.test(name);
}

/** A secção de uma rota, ou null. A própria rota da secção não tem secção. */
export function sectionFor(routeName) {
    if (!routeName) return null;
    return SECTIONS.find((s) => s.route !== routeName && s.match.some((p) => routeMatches(p, routeName))) ?? null;
}

/**
 * O nome da página a partir do document.title: tira o «<app> - » que o
 * createInertiaApp acrescenta (app.jsx). Só o nome da aplicação → ''.
 */
export function pageTitleFrom(documentTitle, appName = 'Grupo L&F') {
    const t = String(documentTitle ?? '').trim();
    if (!t || t === appName) return '';
    const prefix = `${appName} - `;
    return (t.startsWith(prefix) ? t.slice(prefix.length) : t).trim();
}

/** A página inicial não leva breadcrumbs (mesma regra do carrossel no layout). */
export function isHomepageComponent(component) {
    return component === 'Homepage' || String(component ?? '').startsWith('Homepage/');
}

/**
 * Os passos do trilho.
 * @param {object} p
 * @param {string|null} p.routeName  route().current()
 * @param {string} p.pageTitle       nome da página actual ('' = sem nome)
 * @param {object} p.routeAccess     o prop partilhado
 * @param {(name: string) => string|null} p.href  URL de uma rota, ou null se não existe
 * @returns {{label: string, href: string|null}[]}
 */
export function buildBreadcrumbs({ routeName, pageTitle, routeAccess, href }) {
    const crumbs = [];
    const home = href(HOME_ROUTE);
    if (home) crumbs.push({ label: 'Página inicial', href: home });

    const section = sectionFor(routeName);
    if (section && routeAccess?.[section.key] === true) {
        const url = href(section.route);
        if (url) crumbs.push({ label: section.label, href: url });
    }

    const title = String(pageTitle ?? '').trim();
    // Um título igual ao passo anterior (ex.: «Documentos › Documentos») não se repete.
    if (title && crumbs.at(-1)?.label !== title) crumbs.push({ label: title, href: null });
    return crumbs;
}

/**
 * Para onde vai o «Voltar» quando não há página anterior DENTRO da aplicação
 * neste separador (aberto num separador novo, depois de um recarregamento):
 * o último passo com ligação (a secção, ou a página inicial).
 */
export function backFallback(crumbs) {
    for (let i = crumbs.length - 1; i >= 0; i--) {
        if (crumbs[i].href) return crumbs[i].href;
    }
    return null;
}

/**
 * As páginas por onde se passou NESTE documento (Inertia). Só com uma página
 * anterior no mesmo documento o «Voltar» usa history.back(); sem ela sairia
 * da aplicação (separador novo) ou voltaria a uma entrada de antes do login
 * (o logout faz location.replace, lib/logout.js); uma página de visitante
 * ou de autenticação recomeça a contagem. Uma visita ao URL de
 * antepenúltimo lugar é lida como o Voltar/Retroceder do browser e desempilha.
 */
let visited = [];

/**
 * Página de visitante (sem `authUserId`) ou de autenticação (Auth/*: login,
 * confirmar password, verificar email…): o «Voltar» nunca regressa a ela.
 * Depois de entrar a partir de uma sessão expirada, voltar levava ao login.
 */
export function isGuestOrAuthPage(page) {
    const id = page?.props?.authUserId;
    return id === undefined || id === null || String(page?.component ?? '').startsWith('Auth/');
}

/** @param {{url: string, component?: string, props?: object}} page a página do evento `navigate` */
export function recordVisit(page) {
    if (!page || isGuestOrAuthPage(page)) {
        // O histórico «da aplicação» recomeça na próxima página com sessão.
        visited = [];
        return;
    }
    const u = String(page.url ?? '');
    if (visited.length >= 2 && visited[visited.length - 2] === u) visited.pop();
    else if (visited.at(-1) !== u) visited.push(u);
}
export function hasInAppHistory() {
    return visited.length > 1;
}
export function resetVisitsForTests() {
    visited = [];
}
