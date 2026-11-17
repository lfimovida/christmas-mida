import ReactMarkdown from "react-markdown";
import remarkGfm from "remark-gfm";
import { router } from "@inertiajs/react";
import { midaImageSrc, midaLinkHref, opensInNewTab } from "@/lib/midaLinks";
import { tourLink } from "@/lib/guidedTour";
import { getLivePageProps } from "@/lib/livePageProps";

/** LF-1553 — o evento com que um link de visita guiada fecha a Mida (MidaWidget). */
export const MIDA_CLOSE_EVENT = "mida:close";

/**
 * A single Mida chat bubble. User turns render as plain text; assistant turns
 * render markdown (tables, links, lists) since the system prompt asks Mida to
 * answer in markdown.
 */
const markdownComponents = {
    // LF-100651 — a resposta leva texto de terceiros (um nome de lead do
    // formulário público, notas de processos) e do modelo: um
    // `![x](https://fora/…?dados)` fazia o browser de quem lê pedir esse URL
    // sem clique nenhum (IP, user agent, e o que o URL levasse). Só passam as
    // capturas do Manual (midaImageSrc, lista fechada); o resto fica o texto
    // alternativo. O avatar não passa por aqui.
    img: ({ src, alt }) => {
        const safe = midaImageSrc(src, typeof window !== "undefined" ? window.location.origin : null);
        if (safe) {
            return <img src={safe} alt={alt ?? ""} loading="lazy" className="max-w-full rounded-lg my-1" />;
        }

        return alt ? <span>{alt}</span> : null;
    },
    a: ({ node, href, ...rest }) => {
        // LF-100882 — a resposta leva texto de terceiros (documentos, notas, emails,
        // páginas web): um link plantado para fora da lista (midaLinkHref) ficava a um
        // clique de levar dados. Fica o texto, sem link.
        const safe = midaLinkHref(href, typeof window !== "undefined" ? window.location.origin : null);
        if (!safe) {
            return <span>{rest.children}</span>;
        }
        const props = { ...rest, href: safe };
        // Only links that leave the app open isolated. Mida also emits internal links
        // (e.g. /processos/detalhe/123); sending those to a new tab would drop the user
        // out of Inertia into a full page load.
        const external = opensInNewTab(props.href);
        // LF-1553 — «Quer que lhe mostre?»: o link da visita guiada fecha a Mida
        // (a visita não abre por cima de um diálogo) e vai à página da visita
        // pelo Inertia, sem recarregar; o `?visita=` abre-a lá.
        // Só os URLs das visitas desta pessoa (prop `guidedTours`), nada mais.
        const tour = !external && typeof window !== "undefined"
            ? tourLink(props.href, window.location.origin, getLivePageProps()?.guidedTours?.tours)
            : null;
        if (tour) {
            return (
                <a
                    {...props}
                    onClick={(e) => {
                        e.preventDefault();
                        window.dispatchEvent(new CustomEvent(MIDA_CLOSE_EVENT));
                        router.visit(tour.path);
                    }}
                    className="text-accent-ink underline underline-offset-2 font-semibold"
                />
            );
        }

        return (
            <a
                {...props}
                {...(external ? { target: "_blank", rel: "noopener noreferrer" } : {})}
                className="text-accent-ink underline underline-offset-2"
            />
        );
    },
    table: ({ node, ...props }) => (
        <div className="overflow-x-auto my-2">
            <table {...props} className="w-full text-xs border-collapse" />
        </div>
    ),
    th: ({ node, ...props }) => (
        <th {...props} className="border border-neutral-300 bg-neutral-100 px-2 py-1 text-left font-semibold" />
    ),
    td: ({ node, ...props }) => (
        <td {...props} className="border border-neutral-200 px-2 py-1 align-top" />
    ),
    ul: ({ node, ...props }) => <ul {...props} className="list-disc pl-4 space-y-0.5" />,
    ol: ({ node, ...props }) => <ol {...props} className="list-decimal pl-4 space-y-0.5" />,
    code: ({ node, ...props }) => (
        <code {...props} className="bg-neutral-100 rounded-lg px-1 py-0.5 text-[0.8em]" />
    ),
};

export default function MidaMessage({ role, content }) {
    const isUser = role === "user";

    return (
        <div className={`flex ${isUser ? "justify-end" : "justify-start"}`}>
            <div
                className={`max-w-[85%] rounded-2xl px-3 py-2 text-sm leading-relaxed shadow-sm ${
                    isUser
                        ? "bg-neutral-900 text-white rounded-br-lg"
                        : "bg-white text-primary border border-neutral-200 rounded-bl-lg"
                }`}
            >
                {isUser ? (
                    <p className="whitespace-pre-wrap break-words">{content}</p>
                ) : (
                    <div className="space-y-2 break-words [&_p]:m-0">
                        <ReactMarkdown remarkPlugins={[remarkGfm]} components={markdownComponents}>
                            {content || ""}
                        </ReactMarkdown>
                    </div>
                )}
            </div>
        </div>
    );
}
