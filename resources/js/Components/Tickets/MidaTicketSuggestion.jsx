import InputError from "@/Components/InputError";
import PrimaryButton from "@/Components/PrimaryButton";
import { toastFlash } from "@/Components/toast";
import { router } from "@inertiajs/react";
import { useRef, useState } from "react";
import ReactMarkdown from "react-markdown";
import remarkGfm from "remark-gfm";

export default function MidaTicketSuggestion({ ticket, suggestion }) {
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState({});
    const submitting = useRef(false);
    const sources = suggestion?.sources || [];
    const allowedUrls = new Set(
        sources
            .map((source) => source.url)
            .filter(
                (url) =>
                    typeof url === "string" &&
                    /^\/manual\/[A-Za-z0-9][A-Za-z0-9_-]*$/.test(url),
            ),
    );
    const markdownComponents = {
        a: ({ node, href, children, ...props }) =>
            allowedUrls.has(href) ? (
                <a
                    {...props}
                    href={href}
                    className="text-accent underline underline-offset-2"
                >
                    {children}
                </a>
            ) : (
                <span>{children}</span>
            ),
        img: () => null,
        p: ({ node, ...props }) => (
            <p {...props} className="my-2 leading-relaxed" />
        ),
        ul: ({ node, ...props }) => (
            <ul {...props} className="list-disc pl-5 my-2 space-y-1" />
        ),
        ol: ({ node, ...props }) => (
            <ol {...props} className="list-decimal pl-5 my-2 space-y-1" />
        ),
        h1: ({ node, ...props }) => (
            <h1 {...props} className="text-lg font-bold my-3" />
        ),
        h2: ({ node, ...props }) => (
            <h2 {...props} className="text-base font-bold my-3" />
        ),
        h3: ({ node, ...props }) => (
            <h3 {...props} className="text-sm font-bold my-2" />
        ),
    };
    const analyse = (event) => {
        event.preventDefault();
        if (submitting.current || processing) return;
        submitting.current = true;
        // LF-100581 — explicit payload, as #789 did for the ticket feedback.
        // With @inertiajs/react 1.2.0, useForm's submit is a useCallback that
        // keeps the transform of an earlier render, so `transform(...)` then
        // `post(...)` sent the generation of an earlier click (null on the
        // first one), and the server answered «Pedir nova análise» with the
        // draft it already had.
        setErrors({});
        setProcessing(true);
        router.post(
            route("admin.tickets.suggest", ticket.id),
            { expected_generation: suggestion?.generation_id ?? null },
            {
                preserveScroll: true,
                onSuccess: (page) =>
                    toastFlash(page, "Análise preparada para revisão."),
                onError: (errors) => setErrors(errors),
                onFinish: () => {
                    submitting.current = false;
                    setProcessing(false);
                },
            },
        );
    };
    return (
        <section
            className="bg-white rounded-lg shadow-sm border border-blue-100 p-5 space-y-4"
            aria-label="Análise complementar MIDA"
        >
            <h2 className="text-sm font-bold uppercase text-neutral-600">
                Análise complementar MIDA
            </h2>
            <p className="text-sm text-neutral-700">
                Rascunho interno para revisão humana. Nenhuma resposta é enviada
                automaticamente.
            </p>
            {suggestion && (
                <div className="space-y-3" role="status">
                    <p className="font-semibold text-sm">
                        {suggestion.status !== "suggested"
                            ? "Intervenção humana necessária"
                            : suggestion.manual_coverage === "none" || sources.length === 0
                                ? "Orientação de conhecimento geral (não vem do manual)"
                                : suggestion.manual_coverage === "partial"
                                    ? "Orientação em parte encontrada no manual"
                                    : "Orientação encontrada no manual"}
                    </p>
                    {suggestion.explanation && (
                        <p className="text-sm text-neutral-800">
                            {suggestion.explanation}
                        </p>
                    )}
                    {suggestion.body && (
                        <div className="rounded-lg bg-blue-50 border border-blue-100 p-4 text-neutral-900 max-w-none break-words">
                            <ReactMarkdown
                                remarkPlugins={[remarkGfm]}
                                skipHtml
                                components={markdownComponents}
                            >
                                {suggestion.body}
                            </ReactMarkdown>
                        </div>
                    )}
                    {sources.length > 0 && (
                        <div className="text-sm">
                            <p className="font-semibold text-neutral-800">
                                Fontes
                            </p>
                            <ul className="list-disc pl-5">
                                {sources.map((source) => (
                                    <li key={source.id ?? source.url}>
                                        {allowedUrls.has(source.url) ? (
                                            <a
                                                href={source.url}
                                                className="text-accent underline"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                            >
                                                {source.title}
                                            </a>
                                        ) : (
                                            source.title
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}
                    {suggestion.evidence_quote && (
                        <details className="text-sm">
                            <summary className="cursor-pointer font-semibold text-neutral-800">
                                Ver excerto da fonte
                            </summary>
                            <div className="mt-2 rounded-lg bg-neutral-50 p-3 text-neutral-800 max-w-none break-words">
                                <ReactMarkdown
                                    remarkPlugins={[remarkGfm]}
                                    skipHtml
                                    components={markdownComponents}
                                >
                                    {suggestion.evidence_quote}
                                </ReactMarkdown>
                            </div>
                        </details>
                    )}
                    {suggestion.body && (
                        <p className="text-xs text-neutral-700">
                            Confirme a relevância e atualidade da fonte. Se
                            decidir responder, use o formulário de resposta do
                            ticket.
                        </p>
                    )}
                </div>
            )}
            {!ticket.is_closed &&
                !["resolvido", "fechado"].includes(ticket.status) && (
                    <form onSubmit={analyse}>
                        <PrimaryButton
                            type="submit"
                            disabled={processing || submitting.current}
                        >
                            {processing
                                ? "A preparar sugestão…"
                                : suggestion
                                  ? suggestion.reason === "service_failure"
                                      ? "Tentar novamente"
                                      : "Pedir nova análise"
                                  : "Preparar sugestão para revisão humana"}
                        </PrimaryButton>
                        <InputError message={errors.suggestion} />
                    </form>
                )}
        </section>
    );
}
