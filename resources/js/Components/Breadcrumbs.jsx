import { Link, router, usePage } from "@inertiajs/react";
import { ChevronLeft, ChevronRight } from "lucide-react";
import { useEffect, useState } from "react";
import { backFallback, buildBreadcrumbs, hasInAppHistory, pageTitleFrom } from "@/lib/breadcrumbs";

// LF-1413 — breadcrumbs + «Voltar», desenhados pelo AuthenticatedLayout em
// todas as páginas com sessão exceto a inicial. As regras (que passos, quando
// a secção aparece, para onde vai o Voltar) estão em lib/breadcrumbs.js.

const appName = import.meta.env?.VITE_APP_NAME || "Grupo L&F";

function currentRouteName() {
    try {
        const r = typeof route === "function" ? route() : null;
        return typeof r?.current === "function" ? r.current() ?? null : null;
    } catch {
        return null;
    }
}

function hrefFor(name) {
    try {
        const r = typeof route === "function" ? route() : null;
        if (typeof r?.has === "function" && !r.has(name)) return null;
        return route(name);
    } catch {
        return null;
    }
}

/** O nome da página: o <Head title> (document.title) ou, sem ele, o 1.º <h1>. */
function readPageTitle() {
    if (typeof document === "undefined") return "";
    const fromHead = pageTitleFrom(document.title, appName);
    if (fromHead) return fromHead;
    const h1 = document.querySelector("main h1");
    return (h1?.textContent ?? "").replace(/\s+/g, " ").trim();
}

/** O título acompanha a página: o <Head> do Inertia escreve-o depois do render. */
function usePageTitle(url) {
    const [title, setTitle] = useState("");
    useEffect(() => {
        if (typeof document === "undefined") return undefined;
        const update = () => setTitle(readPageTitle());
        update();
        if (typeof MutationObserver === "undefined") return undefined;
        const observer = new MutationObserver(update);
        observer.observe(document.head, { childList: true, subtree: true, characterData: true });
        return () => observer.disconnect();
    }, [url]);
    return title;
}

// LF-1683 — `variant="band"`: as mesmas migalhas dentro da banda escura da
// Plataforma 2.0 (texto claro, sem a folga lateral da página). Por omissão,
// exatamente o desenho de hoje.
const VARIANTS = {
    page: {
        nav: "px-4 sm:px-6 md:px-8 lg:px-12 xl:px-20 2xl:px-32 pt-4 flex flex-wrap items-center gap-x-4 gap-y-2 text-sm",
        back: "inline-flex items-center gap-1 font-semibold text-primary hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-accent rounded-lg",
        list: "flex flex-wrap items-center gap-1 text-neutral-600",
        link: "hover:underline hover:text-primary",
        current: "font-medium text-neutral-900 truncate max-w-[60vw]",
    },
    band: {
        nav: "flex flex-wrap items-center gap-x-4 gap-y-1 text-sm",
        back: "inline-flex items-center gap-1 font-semibold text-fg-on-band hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-surface-accent rounded-lg",
        list: "flex flex-wrap items-center gap-1 text-fg-on-band-secondary",
        link: "hover:underline hover:text-fg-on-band",
        current: "font-medium text-fg-on-band truncate max-w-[60vw]",
    },
};

export default function Breadcrumbs({ variant = "page" }) {
    const v = VARIANTS[variant] ?? VARIANTS.page;
    const page = usePage();
    const routeAccess = page?.props?.routeAccess ?? {};
    const title = usePageTitle(page?.url);

    const crumbs = buildBreadcrumbs({
        routeName: currentRouteName(),
        pageTitle: title,
        routeAccess,
        href: hrefFor,
    });
    const fallback = backFallback(crumbs);

    const goBack = (event) => {
        event.preventDefault();
        if (hasInAppHistory()) {
            window.history.back();
        } else if (fallback) {
            router.visit(fallback);
        }
    };

    return (
        <nav
            aria-label="Breadcrumbs"
            data-testid="breadcrumbs"
            className={v.nav}
        >
            <a
                href={fallback ?? "#"}
                onClick={goBack}
                className={v.back}
            >
                <ChevronLeft className="w-4 h-4" aria-hidden="true" />
                Voltar
            </a>
            <ol className={v.list}>
                {crumbs.map((crumb, i) => (
                    <li key={`${i}-${crumb.label}`} className="inline-flex items-center gap-1 min-w-0">
                        {i > 0 && <ChevronRight className="w-3.5 h-3.5 shrink-0" aria-hidden="true" />}
                        {crumb.href ? (
                            <Link href={crumb.href} className={v.link}>
                                {crumb.label}
                            </Link>
                        ) : (
                            <span aria-current="page" className={v.current}>
                                {crumb.label}
                            </span>
                        )}
                    </li>
                ))}
            </ol>
        </nav>
    );
}
