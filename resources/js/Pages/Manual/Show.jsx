import { Head, Link } from "@inertiajs/react";
import ReactMarkdown from "react-markdown";
import remarkGfm from "remark-gfm";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { ArrowLeft, ChevronLeft, ChevronRight, Compass, Pencil } from "lucide-react";

// Mirror of MidaMessage's markdown component map, adapted for a full article
// body (slightly larger spacing than a chat bubble).
const markdownComponents = {
    a: ({ node, ...props }) => (
        <a {...props} className="text-accent-ink underline underline-offset-2" />
    ),
    table: ({ node, ...props }) => (
        <div className="overflow-x-auto my-3">
            <table {...props} className="w-full text-sm border-collapse" />
        </div>
    ),
    th: ({ node, ...props }) => (
        <th {...props} className="border border-neutral-300 bg-neutral-100 px-2 py-1 text-left font-semibold" />
    ),
    td: ({ node, ...props }) => (
        <td {...props} className="border border-neutral-200 px-2 py-1 align-top" />
    ),
    h1: ({ node, ...props }) => <h1 {...props} className="text-2xl font-bold text-primary mt-6 mb-3" />,
    h2: ({ node, ...props }) => <h2 {...props} className="text-xl font-bold text-primary mt-5 mb-2" />,
    h3: ({ node, ...props }) => <h3 {...props} className="text-lg font-bold text-primary mt-4 mb-2" />,
    p: ({ node, ...props }) => <p {...props} className="my-2 leading-relaxed" />,
    ul: ({ node, ...props }) => <ul {...props} className="list-disc pl-5 space-y-1 my-2" />,
    ol: ({ node, ...props }) => <ol {...props} className="list-decimal pl-5 space-y-1 my-2" />,
    blockquote: ({ node, ...props }) => (
        <blockquote {...props} className="border-l-4 border-neutral-300 pl-4 italic text-neutral-700 my-3" />
    ),
    code: ({ node, ...props }) => (
        <code {...props} className="bg-neutral-100 rounded-lg px-1 py-0.5 text-[0.85em]" />
    ),
    // Fenced blocks (the flow diagram) are wider than a phone. Without this the
    // <pre> pushes the whole article sideways; scrolling it inside its own box
    // keeps the page itself from moving.
    pre: ({ node, ...props }) => (
        <pre {...props} className="overflow-x-auto bg-neutral-100 rounded-lg p-3 my-3 text-[0.85em] leading-snug" />
    ),
    img: ({ node, ...props }) => (
        <img {...props} className="max-w-full h-auto rounded-lg my-3" />
    ),
};

export default function ManualShow({ auth, article, prev = null, next = null, canManage = false, tour = null }) {
    const images = article.images || [];

    return (
        <>
            <Head title={article.title} />
            <AuthenticatedLayout user={auth.user} news={false}>
                <div className="py-12">
                    <div className="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8">
                        <div className="mb-6 flex items-center justify-between gap-4">
                            <Link
                                href={route("manual.index")}
                                className="inline-flex items-center gap-2 text-primary hover:underline text-sm font-semibold"
                            >
                                <ArrowLeft className="w-4 h-4" />
                                Voltar ao manual
                            </Link>
                            {canManage && (
                                <Link
                                    href={route("admin.manual.edit", article.id)}
                                    className="inline-flex items-center gap-2 bg-accent hover:bg-accent-dark text-accent-foreground px-4 py-2 rounded-full font-bold transition-colors text-sm"
                                >
                                    <Pencil className="w-4 h-4" />
                                    Editar
                                </Link>
                            )}
                        </div>

                        <article className="bg-white rounded-lg shadow-sm border border-neutral-100 p-6 sm:p-8">
                            {article.category && (
                                <span className="text-xs font-semibold uppercase tracking-wide text-accent-ink">
                                    {article.category}
                                </span>
                            )}
                            <h1 className="text-3xl font-bold text-primary mt-1 mb-3">{article.title}</h1>

                            {/* LF-1553 — o artigo tem visita guiada, e a pessoa pode recebê-la. */}
                            {tour && (
                                <Link
                                    href={tour.url}
                                    className="mb-6 inline-flex items-center gap-2 bg-accent hover:bg-accent-hover text-accent-foreground px-4 py-2 rounded-full font-bold transition-colors text-sm"
                                >
                                    <Compass className="w-4 h-4" />
                                    Ver visita guiada
                                </Link>
                            )}

                            {/* Role availability */}
                            <div className="flex flex-wrap items-center gap-2 mb-6 text-sm">
                                <span className="text-neutral-600">Disponível para:</span>
                                {article.is_general ? (
                                    <span className="px-2 py-0.5 rounded-full text-xs font-semibold bg-green-100 text-green-800">
                                        Todos
                                    </span>
                                ) : article.roles && article.roles.length > 0 ? (
                                    article.roles.map((roleName) => (
                                        <span
                                            key={roleName}
                                            className="px-2 py-0.5 rounded-full text-xs font-semibold bg-blue-100 text-blue-800"
                                        >
                                            {roleName}
                                        </span>
                                    ))
                                ) : (
                                    <span className="text-neutral-600 text-xs">—</span>
                                )}
                            </div>

                            {/* Body (markdown) */}
                            <div className="text-primary text-[15px] break-words">
                                <ReactMarkdown remarkPlugins={[remarkGfm]} components={markdownComponents}>
                                    {article.body || ""}
                                </ReactMarkdown>
                            </div>

                            {/* Image gallery (images may also be inline in the body) */}
                            {images.length > 0 && (
                                <div className="mt-8 border-t border-neutral-100 pt-6">
                                    <h2 className="text-lg font-bold text-primary mb-4">Imagens</h2>
                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                        {images.map((image, index) => (
                                            <figure key={index} className="m-0">
                                                <img
                                                    src={image.image_path}
                                                    alt={image.alt || article.title}
                                                    className="w-full h-auto rounded-lg border border-neutral-100"
                                                />
                                                {image.caption && (
                                                    <figcaption className="text-xs text-neutral-600 mt-1">
                                                        {image.caption}
                                                    </figcaption>
                                                )}
                                            </figure>
                                        ))}
                                    </div>
                                </div>
                            )}
                        </article>

                        {/* Prev / Next */}
                        {(prev || next) && (
                            <div className="mt-6 flex items-stretch justify-between gap-4">
                                {prev ? (
                                    <Link
                                        href={route("manual.show", prev.slug)}
                                        className="flex-1 inline-flex items-center gap-2 bg-white rounded-lg border border-neutral-100 hover:border-primary transition-colors p-4"
                                    >
                                        <ChevronLeft className="w-5 h-5 text-primary shrink-0" />
                                        <span className="text-left">
                                            <span className="block text-xs text-neutral-600">Anterior</span>
                                            <span className="block font-semibold text-primary text-sm">{prev.title}</span>
                                        </span>
                                    </Link>
                                ) : (
                                    <div className="flex-1" />
                                )}
                                {next ? (
                                    <Link
                                        href={route("manual.show", next.slug)}
                                        className="flex-1 inline-flex items-center justify-end gap-2 bg-white rounded-lg border border-neutral-100 hover:border-primary transition-colors p-4"
                                    >
                                        <span className="text-right">
                                            <span className="block text-xs text-neutral-600">Seguinte</span>
                                            <span className="block font-semibold text-primary text-sm">{next.title}</span>
                                        </span>
                                        <ChevronRight className="w-5 h-5 text-primary shrink-0" />
                                    </Link>
                                ) : (
                                    <div className="flex-1" />
                                )}
                            </div>
                        )}
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}
