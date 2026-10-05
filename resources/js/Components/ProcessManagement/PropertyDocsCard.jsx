import { useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { FaCheck, FaSpinner } from "react-icons/fa";
import { handleToast } from "@/Components/toast";

/**
 * LF-1460 — «Documentos do Imóvel» (avaliação bancária), no detalhe do processo.
 *
 * Herdado do PropertyDocsCard do PR #220 (LF-275), adaptado: o pedido sai
 * sozinho quando o cliente escolhe o banco (ou pela gestora, com Administração
 * em manual), os ficheiros chegam logo à equipa (sem validação) e o cartão
 * mostra o estado «Avaliação pedida em <data>», marcado pela gestora dentro de
 * «Banco Selecionado» — sem etapa nova.
 *
 * Todas as flags can_* vêm do servidor, das MESMAS funções que as rotas usam:
 * um botão que o servidor recusaria nunca aparece.
 */
export default function PropertyDocsCard({ proposalId, request = {} }) {
    const [busy, setBusy] = useState(null);
    const [confirm, setConfirm] = useState(null);
    // «Avaliação pedida em <data>»: hoje por omissão, editável, nunca no futuro.
    const [valuationOn, setValuationOn] = useState(request.today || "");
    const fileRef = useRef(null);
    const [uploadSlot, setUploadSlot] = useState(null);

    // Revisão B do #535: a gestora arquiva o documento que o cliente lhe
    // mandou por outra via — conta como recebido.
    const pickFile = (slotId) => {
        if (busy) return;
        setUploadSlot(slotId);
        fileRef.current?.click();
    };
    const uploadFile = (file) => {
        if (!file || !uploadSlot) return;
        setBusy(`upload-${uploadSlot}`);
        router.post(route("process.property-docs.upload", { proposalId }), { required_document_id: uploadSlot, file }, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: (page) => handleToast({ message: page?.props?.flash?.success || "Documento carregado.", type: "success" }),
            onError: (errors) => handleToast({ message: errors?.property_docs || errors?.file || "Não foi possível carregar o documento.", type: "error" }),
            onFinish: () => { setBusy(null); setUploadSlot(null); if (fileRef.current) fileRef.current.value = ""; },
        });
    };

    const slots = Array.isArray(request.slots) ? request.slots : [];
    const missing = Array.isArray(request.missing_documents) ? request.missing_documents : [];
    const requestedAt = request.requested_at_formatted || null;
    const valuationAt = request.valuation_requested_at_formatted || null;

    const post = (key, routeName, data, okFallback) => {
        if (busy) return;
        setBusy(key);
        setConfirm(null);
        router.post(route(routeName, { proposalId }), data, {
            preserveScroll: true,
            onSuccess: (page) => {
                const flash = page?.props?.flash || {};
                if (flash.warning) handleToast({ message: flash.warning, type: "warning" });
                else handleToast({ message: flash.success || okFallback, type: "success" });
            },
            onError: (errors) => handleToast({
                message: errors?.property_docs || errors?.property_valuation || errors?.requested_on || errors?.requested || "Não foi possível concluir a ação.",
                type: "error",
            }),
            onFinish: () => setBusy(null),
        });
    };

    const actions = [
        request.can_request && {
            key: "request",
            label: requestedAt ? "Reenviar pedido" : "Pedir documentos do imóvel",
            question: requestedAt
                ? "Reenviar o pedido dos documentos do imóvel ao cliente (email e, se aceitou, WhatsApp)?"
                : "Enviar ao cliente o pedido dos documentos do imóvel (email e, se aceitou, WhatsApp)?",
            run: () => post("request", "process.property-docs.request", {}, "Pedido enviado."),
        },
        request.can_remind && {
            key: "remind",
            label: `Lembrar cliente (${missing.length} em falta)`,
            question: `Enviar ao cliente um lembrete só com ${missing.length === 1 ? "o documento" : `os ${missing.length} documentos`} em falta?`,
            run: () => post("remind", "process.property-docs.reminder", {}, "Lembrete enviado."),
        },
        request.can_mark_valuation && {
            key: "valuation",
            label: valuationAt ? "Retirar «Avaliação pedida»" : "Marcar avaliação pedida",
            question: valuationAt
                ? "Retirar a marcação «Avaliação pedida»? A etapa não muda."
                : "Marcar que a avaliação do imóvel já foi pedida ao banco? A etapa não muda.",
            withDate: !valuationAt,
            run: () => post("valuation", "process.property-docs.valuation", valuationAt ? { requested: false } : { requested: true, requested_on: valuationOn || null }, "Guardado."),
        },
    ].filter(Boolean);

    let status;
    if (!request.applies) {
        status = <p className="text-neutral-600">Este tipo de financiamento não tem imóvel a avaliar.</p>;
    } else if (request.send_failed) {
        status = <p className="text-red-600">O email do pedido não saiu{requestedAt ? ` (${requestedAt})` : ""}. Verifica o email do 1.º titular e reenvia.</p>;
    } else if (request.submitted_at_formatted) {
        status = <p className="text-emerald-700">O cliente enviou os documentos em <strong>{request.submitted_at_formatted}</strong>{missing.length ? ` — ainda ${missing.length === 1 ? 'falta' : 'faltam'} ${missing.length}.` : "."}</p>;
    } else if (requestedAt) {
        // Ronda 3: «A aguardar o cliente» só quando ainda se espera por ele —
        // com a avaliação pedida ou para lá de Banco Selecionado, diz porquê não.
        status = (
            <p className="text-neutral-700">
                Pedido enviado em <strong>{requestedAt}</strong>.{" "}
                {request.can_remind || (!request.remind_refusal && missing.length === 0)
                    ? (missing.length ? `A aguardar o cliente (${missing.length} em falta).` : "")
                    : (missing.length ? `${missing.length} em falta. ${request.remind_refusal || ""}` : "")}
            </p>
        );
    } else {
        status = (
            <p className="text-neutral-600">
                Ainda não foi pedido.{" "}
                {request.auto_enabled
                    ? "Sai sozinho quando o cliente escolhe o banco."
                    : "O pedido automático está desligado em Administração — pede-o aqui."}
                {request.request_refusal && !request.can_request ? ` ${request.request_refusal}` : ""}
            </p>
        );
    }

    return (
        <div className="bg-white rounded-2xl shadow-sm p-4 sm:p-6">
            <div className="flex items-start justify-between gap-4 flex-wrap">
                <div>
                    <h3 className="text-lg font-bold text-neutral-900">Documentos do Imóvel</h3>
                    <p className="text-sm text-neutral-600 mt-1">Os documentos que o banco precisa para pedir a avaliação.</p>
                </div>
                {valuationAt && (
                    <span className="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 text-emerald-800 text-xs font-bold px-3 py-1.5">
                        <FaCheck /> Avaliação pedida em {valuationAt}{request.valuation_requested_by_name ? ` (${request.valuation_requested_by_name})` : ""}
                    </span>
                )}
            </div>

            <div className="mt-3 text-sm">{status}</div>

            {actions.length > 0 && (
                <div className="mt-4 flex flex-wrap gap-2">
                    {actions.map((a) => (
                        <button
                            key={a.key}
                            type="button"
                            onClick={() => setConfirm(a.key)}
                            disabled={!!busy}
                            className="inline-flex items-center gap-2 px-4 py-2 rounded-full bg-accent text-accent-foreground text-sm font-bold hover:bg-accent-hover disabled:opacity-50"
                        >
                            {busy === a.key ? <><FaSpinner className="animate-spin" /> A enviar…</> : a.label}
                        </button>
                    ))}
                </div>
            )}

            {confirm && (() => {
                const a = actions.find((x) => x.key === confirm);
                if (!a) return null;
                return (
                    <div role="dialog" className="mt-3 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 flex flex-wrap items-center gap-3">
                        <span className="flex-1 min-w-[200px]">{a.question}</span>
                        {a.withDate && (
                            <label className="flex items-center gap-2 text-xs">
                                Pedida em
                                <input
                                    type="date"
                                    value={valuationOn}
                                    max={request.today || undefined}
                                    onChange={(e) => setValuationOn(e.target.value)}
                                    className="rounded-lg border-neutral-200 text-sm py-1"
                                />
                            </label>
                        )}
                        <button type="button" onClick={a.run} className="font-bold text-amber-900 hover:underline">Confirmar</button>
                        <button type="button" onClick={() => setConfirm(null)} className="text-amber-800 hover:underline">Cancelar</button>
                    </div>
                );
            })()}

            {slots.length > 0 && (requestedAt || request.can_upload || slots.some((s) => (s.files || []).length)) && (
                <div className="mt-5 border-t border-neutral-50 pt-4 flex flex-col gap-3">
                    {slots.map((slot) => (
                        <div key={slot.required_document_id} className="rounded-2xl border border-neutral-50 p-3">
                            <div className="flex items-baseline justify-between gap-2">
                                <p className="font-semibold text-neutral-900 text-sm">
                                    {slot.title}
                                    {!slot.is_required && <span className="ml-2 text-xs font-normal text-neutral-600">opcional</span>}
                                </p>
                                <span className="flex items-center gap-3 flex-shrink-0">
                                    {(slot.files || []).length === 0 && (
                                        <span className={`text-xs ${slot.is_required ? "text-red-500" : "text-neutral-600"}`}>Em falta</span>
                                    )}
                                    {request.can_upload && (
                                        <button
                                            type="button"
                                            onClick={() => pickFile(slot.required_document_id)}
                                            disabled={!!busy}
                                            className="text-xs font-bold text-accent hover:underline disabled:opacity-50"
                                            title="Carregar um ficheiro que o cliente enviou por outra via (conta como recebido)"
                                        >
                                            {busy === `upload-${slot.required_document_id}` ? "A carregar…" : "+ Carregar"}
                                        </button>
                                    )}
                                </span>
                            </div>
                            {(slot.files || []).length > 0 && (
                                <ul className="mt-1.5 flex flex-col gap-1">
                                    {slot.files.map((f) => (
                                        <li key={f.id} className="text-sm flex items-center gap-2 min-w-0">
                                            <FaCheck className="text-emerald-600 flex-shrink-0" />
                                            {f.purged || !f.url ? (
                                                <span className="truncate text-neutral-600">{f.name}</span>
                                            ) : (
                                                <a href={f.url} target="_blank" rel="noopener noreferrer" className="truncate text-brand-linkedin hover:underline">{f.name}</a>
                                            )}
                                            {f.uploaded_at_formatted && <span className="text-xs text-neutral-600 flex-shrink-0">{f.uploaded_at_formatted}</span>}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    ))}
                    <input
                        ref={fileRef}
                        type="file"
                        accept=".pdf,.jpg,.jpeg,.png"
                        className="hidden"
                        onChange={(e) => uploadFile(e.target.files?.[0])}
                    />
                    <p className="text-xs text-neutral-600">
                        Para os enviar ao banco, anexa-os em «Comunicação com os Bancos» (categoria «Imóvel»).
                    </p>
                </div>
            )}
        </div>
    );
}
