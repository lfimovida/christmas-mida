// LF-100327 — @inertiajs/react para páginas montadas num browser de teste
// (Playwright), sem servidor Inertia. Só o que as páginas medidas usam:
// `usePage` devolve as props partilhadas que a fixture pôs em
// `window.__PAGE_PROPS__`; `Link` é um <a>; `Head` não pinta nada; `router`
// regista as visitas em `window.__VISITS__`, para o teste saber se um clique
// chegou ao onClick da página.
const registar = (tipo) => (url) => {
    window.__VISITS__ = [...(window.__VISITS__ || []), { tipo, url }];
};
export const router = {
    visit: registar('visit'),
    get: registar('get'),
    post: registar('post'),
    reload() {},
    on() {
        return () => {};
    },
};
export const usePage = () => ({ props: window.__PAGE_PROPS__ || {}, url: location.pathname });
export const Head = () => null;
export function Link({ href, children, method: _m, as: _as, preserveScroll: _p, ...rest }) {
    return (
        <a href={href} {...rest}>
            {children}
        </a>
    );
}
