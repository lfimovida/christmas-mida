import { useRef } from "react";
import { useForm } from "@inertiajs/react";
import SeoHead from "@/Components/SeoHead";
import GuestFooter from "@/Components/Guest/GuestFooter";
import { attachmentProblems, sizeLabel } from "@/lib/clientEmail";

/**
 * LF-1459 — «Responder com o documento assinado»: a página do botão do email
 * que a gestora enviou a partir do processo. Sem login (o token é o acesso,
 * como na página de documentos). Mesma moldura das outras páginas públicas.
 *
 * Estados (decididos pelo servidor): open, received, expired, closed,
 * awaiting_rgpd.
 */
export default function ClientEmailReply({ token, state, message, processNumber, subject, recipientName, senderName, expiresAt, lastReplyAt, received = [], remaining = 0, limits = {} }) {
    const { data, setData, post, processing, errors, progress, reset } = useForm({ files: [] });
    const inputRef = useRef(null);
    const perReply = Math.min(Number(limits.max_files) || 5, Number(remaining) || 0);
    const problems = attachmentProblems(data.files, [], { ...limits, max_files: perReply });

    const submit = (e) => {
        e.preventDefault();
        if (problems.length || data.files.length === 0) return;
        post(route("public.client-email-reply.upload", { token }), { forceFormData: true, onSuccess: () => reset("files") });
    };

    const serverError = errors.files || Object.entries(errors).find(([k]) => k.startsWith("files."))?.[1];

    return (
        <>
        <div className="relative flex min-h-screen w-full items-center justify-center overflow-hidden bg-neutral-100 px-4 py-10 font-sans">
            <SeoHead title="Responder com o documento assinado — Grupo L&F" />
            <img src="/img/rgpd-flame.webp" alt="" aria-hidden="true" className="pointer-events-none absolute bottom-0 right-[2%] z-0 w-[42%] max-w-[560px] translate-y-[16%] select-none" />

            <div className="relative z-10 mx-auto w-full max-w-3xl rounded-2xl bg-white px-5 py-10 text-left shadow-[0_12px_40px_rgba(0,0,0,0.08)] sm:px-16 sm:py-16">
                {state === "open" && (
                    <>
                        <h1 className="text-2xl font-black text-black sm:text-4xl">Envia-nos o documento assinado</h1>
                        {recipientName && <h2 className="mt-5 text-lg font-bold text-black sm:text-2xl">Olá, {recipientName}!</h2>}
                        {received.length > 0 && (
                            <p className="mt-4 rounded-2xl bg-green-50 px-4 py-3 text-sm text-green-900" role="status">
                                Já recebemos {received.length} {received.length === 1 ? "ficheiro" : "ficheiros"}{lastReplyAt ? ` (último em ${lastReplyAt})` : ""}: {received.join(", ")}. Podes enviar mais, se faltar algum.
                            </p>
                        )}
                        <p className="mt-4 leading-relaxed text-neutral-700">
                            Processo de crédito <span className="font-bold text-black">{processNumber}</span>
                            {subject ? <> — resposta ao email «<span className="font-bold text-black">{subject}</span>»</> : null}
                            {senderName ? <> de {senderName}</> : null}.
                        </p>

                        <form onSubmit={submit} noValidate>
                            <p className="mt-8 font-bold text-black">Os documentos assinados:</p>
                            <p className="mt-1 text-sm text-neutral-500">
                                {limits.label}. Até {perReply} {perReply === 1 ? "ficheiro" : "ficheiros"} de cada vez. Podes enviar o PDF ou uma fotografia legível de cada página assinada.
                            </p>
                            <input
                                ref={inputRef}
                                id="files"
                                type="file"
                                multiple
                                accept={limits.accept}
                                className="hidden"
                                onChange={(e) => {
                                    const picked = Array.from(e.target.files || []);
                                    setData("files", [...data.files, ...picked]);
                                    e.target.value = "";
                                }}
                            />
                            <button
                                type="button"
                                onClick={() => inputRef.current?.click()}
                                className="mt-3 rounded-full bg-neutral-100 px-6 py-2.5 text-sm font-bold text-black hover:bg-neutral-200"
                            >
                                Escolher ficheiros
                            </button>

                            {data.files.length > 0 && (
                                <ul className="mt-3 space-y-1 text-sm text-neutral-700">
                                    {data.files.map((f, i) => (
                                        <li key={`${f.name}-${i}`} className="flex items-center gap-3">
                                            <span className="truncate">{f.name}</span>
                                            <span className="shrink-0 text-neutral-400">{sizeLabel(f.size)}</span>
                                            <button type="button" onClick={() => setData("files", data.files.filter((_, j) => j !== i))} className="shrink-0 text-xs font-bold text-red-600 hover:underline">
                                                Tirar
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {problems.length > 0 && (
                                <ul className="mt-2 text-xs text-red-600">{problems.map((p) => <li key={p}>{p}</li>)}</ul>
                            )}
                            {serverError && <p className="mt-2 text-xs text-red-600" role="alert">{serverError}</p>}

                            {progress && (
                                <div className="mt-3 h-1.5 w-full overflow-hidden rounded-full bg-neutral-100">
                                    <div className="h-full bg-accent transition-all" style={{ width: `${progress.percentage}%` }} />
                                </div>
                            )}

                            <div className="mt-8">
                                <button
                                    type="submit"
                                    disabled={processing || data.files.length === 0 || problems.length > 0}
                                    className="w-full rounded-full bg-accent px-8 py-3 text-sm font-bold text-black hover:bg-accent-hover disabled:opacity-50 sm:w-auto"
                                >
                                    {processing ? "A enviar…" : "Enviar documentos assinados"}
                                </button>
                            </div>
                            {expiresAt && <p className="mt-4 text-xs text-neutral-500">Este link está disponível até {expiresAt}.</p>}
                        </form>
                    </>
                )}

                {["expired", "closed", "awaiting_rgpd", "full"].includes(state) && (
                    <>
                        <h1 className="text-2xl font-black text-black sm:text-4xl">
                            {state === "awaiting_rgpd" ? "Ainda não é possível enviar" : state === "full" ? "Já recebemos os teus documentos" : "Este link já não está ativo"}
                        </h1>
                        {received.length > 0 && (
                            <p className="mt-5 leading-relaxed text-neutral-700">
                                Recebemos {received.length} {received.length === 1 ? "ficheiro" : "ficheiros"}{lastReplyAt ? ` (último em ${lastReplyAt})` : ""}. A tua gestora vai validá-{received.length === 1 ? "lo" : "los"}.
                            </p>
                        )}
                        <p className="mt-5 leading-relaxed text-neutral-700">{message}</p>
                    </>
                )}
            </div>
        </div>
        {/* LF-100484: rodapé único das páginas públicas do crédito (entidade de crédito, config/credit_intermediary.php). */}
        <GuestFooter variant="credit" />
        </>
    );
}
