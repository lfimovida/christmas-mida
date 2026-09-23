import { useState } from "react";
import { router, usePage } from "@inertiajs/react";
import SeoHead from "@/Components/SeoHead";

const STATE_META = {
    missing: { label: "Em falta", className: "bg-[#E6E6E6] text-black" },
    waiting: { label: "Enviado — a aguardar validação", className: "bg-amber-100 text-amber-900" },
    rejected: { label: "Rejeitado — envia outro", className: "bg-red-100 text-red-800" },
    accepted: { label: "Aceite", className: "bg-green-100 text-green-800" },
};

/**
 * The public page where the owner sends the property documents asked of him
 * (LF-100242, 23/09/2026) — same frame and tone as
 * Public/RealEstateListingContract.jsx.
 *
 * One line per document, each with its own upload: the owner rarely has them
 * all at once (a certidão takes days), and every file he sends is kept. What
 * he sends waits for the consultant; only an accepted file is closed here.
 */
export default function RealEstatePropertyDocuments({ state, token, clientName, propertyLabel, consultantName, documents = [], acceptedFormats }) {
    const { errors = {}, flash = {} } = usePage().props;
    const [busyId, setBusyId] = useState(null);
    const [progress, setProgress] = useState(null);

    const accepted = (acceptedFormats || "pdf,jpg,jpeg,png").split(",").map((f) => `.${f.trim()}`).join(",");
    const done = documents.filter((d) => d.state === "accepted").length;

    const upload = (doc, file) => {
        if (!file) return;
        setBusyId(doc.id);
        router.post(
            route("public.real-estate-property-docs.upload", { token }),
            { property_required_document_id: doc.id, file },
            {
                forceFormData: true,
                preserveScroll: true,
                onProgress: (p) => setProgress(p?.percentage ?? null),
                onFinish: () => { setBusyId(null); setProgress(null); },
            }
        );
    };

    return (
        <div className="relative flex min-h-screen w-full items-center justify-center overflow-hidden bg-[#E6E6E6] px-4 py-10 font-sans">
            <SeoHead title="Documentos do Imóvel — Imobiliário" />
            <img src="/img/rgpd-flame.webp" alt="" aria-hidden="true" className="pointer-events-none absolute bottom-0 right-[2%] z-0 w-[42%] max-w-[560px] translate-y-[16%] select-none" />

            <div className="relative z-10 mx-auto w-full max-w-5xl rounded-[20px] bg-white px-5 py-10 text-left shadow-[0_12px_40px_rgba(0,0,0,0.08)] sm:px-16 sm:py-16">
                {state === "open" && (
                    <>
                        <h1 className="text-2xl font-black text-black sm:text-4xl">Documentos do teu imóvel</h1>
                        <h2 className="mt-5 text-xl font-bold text-black sm:text-2xl">Olá{clientName ? `, ${clientName}` : ""}!</h2>
                        <p className="mt-4 leading-relaxed text-neutral-700">
                            Para podermos promover o teu imóvel{propertyLabel ? <> (<span className="font-bold text-black">{propertyLabel}</span>)</> : ""} precisamos dos documentos abaixo.
                            Envia-os um a um, em PDF ou numa fotografia legível — não precisas de ter tudo de uma vez.
                            {consultantName ? <> O teu consultor, <span className="font-bold text-black">{consultantName}</span>, confirma cada um.</> : " O teu consultor confirma cada um."}
                        </p>

                        <p className="mt-6 text-sm font-bold text-black">{done} de {documents.length} {documents.length === 1 ? "documento aceite" : "documentos aceites"}</p>

                        {flash?.success && <p className="mt-3 rounded-xl bg-green-50 px-4 py-2.5 text-sm text-green-800">{flash.success}</p>}
                        {errors.file && <p className="mt-3 rounded-xl bg-red-50 px-4 py-2.5 text-sm text-red-700">{errors.file}</p>}

                        <ul className="mt-4 space-y-3">
                            {documents.map((doc) => {
                                const meta = STATE_META[doc.state] || STATE_META.missing;
                                const canUpload = doc.state !== "accepted";
                                return (
                                    <li key={doc.id} className="rounded-xl border border-[#E6E6E6] p-4">
                                        <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                            <div className="min-w-0">
                                                <p className="font-bold text-black">
                                                    {doc.title}
                                                    {!doc.isRequired && <span className="ml-2 text-xs font-normal text-neutral-500">(opcional)</span>}
                                                </p>
                                                {doc.subtitle && <p className="mt-0.5 text-sm text-neutral-500">{doc.subtitle}</p>}
                                                <span className={`mt-2 inline-block rounded-full px-3 py-1 text-xs font-bold ${meta.className}`}>{meta.label}</span>
                                                {doc.fileName && doc.state !== "missing" && <p className="mt-1 break-all text-xs text-neutral-500">{doc.fileName}</p>}
                                                {doc.state === "rejected" && doc.rejectionNote && (
                                                    <p className="mt-2 text-sm text-red-700"><span className="font-bold">Motivo:</span> {doc.rejectionNote}</p>
                                                )}
                                            </div>
                                            {canUpload && (
                                                <div className="flex-shrink-0">
                                                    <input id={`doc-${doc.id}`} type="file" accept={accepted} className="hidden" onChange={(e) => upload(doc, e.target.files?.[0] || null)} />
                                                    <label
                                                        htmlFor={`doc-${doc.id}`}
                                                        className={`inline-flex cursor-pointer items-center rounded-full px-5 py-2.5 text-sm font-bold text-black ${doc.state === "missing" || doc.state === "rejected" ? "bg-[#E2A90C] hover:bg-[#c9970b]" : "bg-[#E6E6E6] hover:bg-[#d9d9d9]"} ${busyId !== null ? "pointer-events-none opacity-50" : ""}`}
                                                    >
                                                        {busyId === doc.id
                                                            ? (progress !== null ? `A enviar… ${Math.round(progress)}%` : "A enviar…")
                                                            : doc.state === "waiting" ? "Substituir" : doc.state === "rejected" ? "Enviar outro" : "Enviar"}
                                                    </label>
                                                </div>
                                            )}
                                        </div>
                                    </li>
                                );
                            })}
                        </ul>

                        <p className="mt-6 text-sm text-neutral-500">Enviaste o ficheiro errado? Podes substituí-lo enquanto o teu consultor não o aceitar.</p>
                    </>
                )}

                {state === "closed" && (
                    <>
                        <h1 className="text-2xl font-black text-black sm:text-4xl">Este link já não está ativo</h1>
                        <p className="mt-5 leading-relaxed text-neutral-700">
                            Os documentos do imóvel já ficaram tratados, ou o processo avançou. Se precisares de enviar mais alguma coisa, fala com o teu consultor.
                        </p>
                    </>
                )}
            </div>
        </div>
    );
}
