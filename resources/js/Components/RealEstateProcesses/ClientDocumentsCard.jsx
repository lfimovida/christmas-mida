import { useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { FaCheck, FaChevronDown, FaDownload, FaFilePdf, FaLock, FaPlus, FaRegCircle, FaSpinner, FaTrash } from "react-icons/fa";
import { handleToast, toastFlash } from "@/Components/toast";
import { useAskDialog } from "@/Components/AskDialog";

const toastErrors = (errors, fallback) =>
    handleToast({ message: Object.values(errors || {})[0] || fallback, type: "error" });

/**
 * «Documentos» — LF-1482, 1.º incremento da LF-1471.
 *
 * O documento de identificação e a Ficha de Identificação de Interveniente
 * (BCFT, Lei 83/2017, modelo do IMPIC) de cada interveniente, e «Outro».
 * O checklist («CC carregado» / «Ficha BCFT carregada») só informa: neste
 * incremento não bloqueia o avanço de etapa (decisão da reunião).
 * O modelo da Ficha descarrega-se em branco e preenche-se à mão; o
 * preenchimento automático e a assinatura são o incremento 2.
 */
export default function ClientDocumentsCard({ process, canManage }) {
    const [ask, askDialog] = useAskDialog();
    const data = process.client_documents || {};
    const items = data.items || [];
    const kinds = data.kinds || [];
    const parties = data.parties || [];
    const checklist = data.checklist || [];
    const [collapsed, setCollapsed] = useState(false);
    const [kind, setKind] = useState(kinds[0]?.value || "identity");
    const [party, setParty] = useState("");
    const [uploading, setUploading] = useState(false);
    const fileRef = useRef(null);
    const canWrite = !!canManage;
    const needsParty = !!kinds.find((k) => k.value === kind)?.needs_party;

    const upload = (file) => {
        if (!file) return;
        if (needsParty && !party) {
            handleToast({ message: "Escolhe de que interveniente é o documento.", type: "error" });
            if (fileRef.current) fileRef.current.value = "";
            return;
        }
        setUploading(true);
        router.post(
            route("real-estate.process.upload-client-document", { id: process.id }),
            { kind, party: needsParty || party ? party : "", file },
            {
                preserveScroll: true,
                forceFormData: true,
                onSuccess: (page) => toastFlash(page, "Documento carregado."),
                onError: (e) => toastErrors(e, "Não foi possível carregar o documento."),
                onFinish: () => {
                    setUploading(false);
                    if (fileRef.current) fileRef.current.value = "";
                },
            }
        );
    };

    const remove = async (doc) => {
        const what = doc.kind_label + (doc.party_label ? ` (${doc.party_label})` : "");
        if (!(await ask({ title: `Remover «${what}»?`, message: "Fica uma nota no processo a dizer que foi removido.", confirmLabel: "Remover", tone: "danger" }))) return;
        router.delete(route("real-estate.process.delete-client-document", { id: process.id, documentId: doc.id }), {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Documento removido."),
            onError: (e) => toastErrors(e, "Não foi possível remover o documento."),
        });
    };

    return (
        <div id="documentos-intervenientes" className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            {askDialog}
            <div className="flex items-center justify-between gap-3 mb-4">
                <h3 className="text-primary font-extrabold text-lg sm:text-xl">Documentos</h3>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent-ink p-1" title={collapsed ? "Expandir" : "Recolher"} aria-expanded={!collapsed}>
                    <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                </button>
            </div>

            {!collapsed && (
                <div className="space-y-4">
                    <p className="text-xs font-bold text-green-700 flex items-center gap-1.5">
                        <FaLock className="w-3 h-3" />
                        Privado e cifrado — só quem tem acesso a este processo o consegue abrir.
                    </p>

                    {/* O checklist da etapa Novo: informa, não bloqueia. */}
                    <ul className="flex flex-wrap gap-2" aria-label="Checklist de documentos">
                        {checklist.map((c) => (
                            <li key={c.key} data-done={c.done ? "1" : "0"} className={`inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-bold ${c.done ? "bg-green-100 text-green-800" : "bg-neutral-100 text-neutral-700"}`}>
                                {c.done ? <FaCheck className="w-3 h-3" aria-hidden="true" /> : <FaRegCircle className="w-3 h-3" aria-hidden="true" />}
                                {c.label}
                                <span className="sr-only">{c.done ? " — feito" : " — em falta"}</span>
                            </li>
                        ))}
                    </ul>
                    {process.stage === "Novo" && checklist.some((c) => !c.done) && (
                        <p className="text-xs text-neutral-600">Na etapa Novo junta o documento de identificação e a Ficha BCFT de cada interveniente. Não bloqueia o avanço.</p>
                    )}

                    {data.template_url && (
                        <a href={data.template_url} target="_blank" rel="noopener noreferrer" className="text-xs font-bold text-accent-ink hover:underline inline-flex items-center gap-1.5">
                            <FaFilePdf className="w-3 h-3" />
                            Descarregar o modelo da Ficha de Identificação de Interveniente (IMPIC), para preencher à mão
                        </a>
                    )}

                    {canWrite && (
                        <div className="flex flex-wrap items-end gap-2 rounded-2xl border border-neutral-100 bg-neutral-50 p-3">
                            <label className="max-w-full text-xs font-bold text-neutral-700">
                                Tipo
                                <select value={kind} onChange={(e) => setKind(e.target.value)} className="mt-1 block max-w-full rounded-lg border-neutral-300 text-sm">
                                    {kinds.map((k) => <option key={k.value} value={k.value}>{k.label}</option>)}
                                </select>
                            </label>
                            <label className="max-w-full text-xs font-bold text-neutral-700">
                                Interveniente{needsParty ? "" : " (opcional)"}
                                <select value={party} onChange={(e) => setParty(e.target.value)} className="mt-1 block max-w-full rounded-lg border-neutral-300 text-sm">
                                    <option value="">Escolher…</option>
                                    {parties.map((p) => <option key={p.value} value={p.value}>{p.label}</option>)}
                                </select>
                            </label>
                            <input ref={fileRef} id="client-document-file" type="file" accept=".pdf,.jpg,.jpeg,.png" className="hidden" onChange={(e) => upload(e.target.files?.[0] || null)} />
                            <label htmlFor="client-document-file" className="cursor-pointer text-xs font-bold text-accent-foreground px-4 py-1.5 rounded-full bg-accent hover:bg-accent-hover inline-flex items-center gap-2">
                                {uploading ? <FaSpinner className="animate-spin w-3 h-3" /> : <FaPlus className="w-3 h-3" />}
                                Carregar documento
                            </label>
                            <span className="text-xs text-neutral-600">PDF ou imagem (JPG/PNG), até 16MB.</span>
                        </div>
                    )}

                    {items.length === 0 ? (
                        <p className="text-sm text-neutral-600">Ainda não há documentos dos intervenientes.</p>
                    ) : (
                        <ul className="space-y-2">
                            {items.map((doc) => (
                                <li key={doc.id} className="flex flex-wrap items-center justify-between gap-3 border border-neutral-50 rounded-2xl px-4 py-2.5">
                                    <div className="min-w-0">
                                        <p className="text-sm font-bold text-black">
                                            {doc.kind_label}
                                            {doc.party_label && <span className="font-normal text-neutral-600"> · {doc.party_label}</span>}
                                        </p>
                                        <p className="text-xs text-neutral-600 break-all">{doc.name}</p>
                                        <p className="text-xs text-neutral-600">Carregado por {doc.uploaded_by || "—"} em {doc.uploaded_at_formatted}</p>
                                    </div>
                                    <div className="flex items-center gap-3 flex-shrink-0">
                                        <a href={doc.url} target="_blank" rel="noopener noreferrer" className="text-xs font-bold text-accent-ink hover:underline inline-flex items-center gap-1"><FaDownload className="w-3 h-3" />Abrir</a>
                                        {canWrite && (
                                            <button type="button" onClick={() => remove(doc)} className="text-neutral-600 hover:text-red-600 p-1" title="Remover documento">
                                                <FaTrash className="w-3.5 h-3.5" />
                                            </button>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </div>
    );
}
