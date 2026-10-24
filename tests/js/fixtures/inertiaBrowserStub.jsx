// LF-100327 — @inertiajs/react para páginas montadas num browser de teste
// (Playwright), sem servidor Inertia. Só o que as páginas medidas usam:
// `usePage` devolve as props partilhadas que a fixture pôs em
// `window.__PAGE_PROPS__`; `Link` é um <a>; `Head` não pinta nada; `router`
// regista as visitas em `window.__VISITS__`, para o teste saber se um clique
// chegou ao onClick da página.
import * as React from "react";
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
    // LF-100354 — a página que o «Inertia» tem pintada (o aviso de cookies
    // lê o componente). Quem não a define fica com undefined, como antes.
    get page() {
        return window.__INERTIA_PAGE__;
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

// LF-100354 — a página de início de sessão monta um formulário. Só o formato
// que o Login.jsx usa; nada é enviado.
export function useForm(inicial) {
    const [data, setDataEstado] = React.useState(inicial);
    return {
        data,
        setData: (chave, valor) => setDataEstado((d) => ({ ...d, [chave]: valor })),
        post() {},
        processing: false,
        errors: {},
        reset() {},
    };
}
