import { useEffect, useRef, useState } from "react";
import axios from "axios";
import { router } from "@inertiajs/react";
import { FaArrowDown, FaArrowUp, FaCheckCircle, FaChevronDown, FaCopy, FaPrint, FaExclamationTriangle, FaFilePdf, FaMagic, FaPlus, FaSpinner, FaTimes } from "react-icons/fa";
import { handleToast, toastFlash } from "@/Components/toast";
import { useAskDialog } from "@/Components/AskDialog";
import FileInput from "@/Components/FileInput";
import { formatEuros, hasReachedStage } from "@/lib/realEstateProcess";

/**
 * «Personaliza o CPCV» — LF-100244 (ecrã 54 do XD).
 *
 * **Generated from the process data, plus the consultant's clauses** (meeting
 * of 24/09). The parties, the property and the price come from the process
 * (`cpcv.generated`); what the process cannot know — addresses, identity
 * documents, land registry, place and date — is completed here (LF-100386),
 * and the gaps left print as «[a preencher]»; below
 * them, the clauses the consultant writes, with a button that turns **the
 * consultant's own instruction** into clause language. No instruction, no
 * draft. «Ver CPCV / Imprimir» opens the whole contract ready to print.
 *
 * O CPCV assinado é um **documento**: vai para o disco privado, atrás de uma
 * rota autenticada, como os documentos do imóvel — nunca com as fotografias.
 *
 * E o snapshot: as cláusulas foram escritas sobre um negócio concreto. Se o
 * valor da proposta ou o preço pedido mudarem depois disso, o cartão compara e
 * **diz o que mudou**, em vez de mostrar um rascunho que descreve outro
 * negócio.
 */
const toastErrors = (errors, fallback) => handleToast({ message: Object.values(errors || {})[0] || fallback, type: "error" });

/** Where the consultant settles the lines that come from a clause. */
const CLAUSE_HINTS = {
    "Sinal e forma de pagamento": "Fica definido quando uma cláusula tiver «Sinal» no título.",
    "Prazo para a escritura": "Fica definido quando uma cláusula tiver «Escritura» no título.",
};

/** The elements that run long (addresses, documents, registry): a growing text box, not one line. */
const LONG_PARTICULARS = /_address$|_id_document$|^land_registry$|^use_licence$|^tax_registration$/;
const PARTICULAR_INPUT = "w-full rounded-2xl border-0 bg-white px-3 py-2 text-sm font-bold text-neutral-900 placeholder:font-normal placeholder:text-neutral-600 focus:ring-2 focus:ring-accent";

/** {field: saved value} for every line the card can complete. */
const particularsOf = (generated) => Object.fromEntries(
    (generated || []).flatMap((s) => s.lines).filter((l) => l.field).map((l) => [l.field, l.input ?? ""]),
);

const fmt = (v) => {
    if (v === null || v === undefined || v === "") return "—";
    // O snapshot guarda valores E nomes: o que não for número mostra-se tal e qual.
    return Number.isFinite(Number(v)) ? formatEuros(v) : String(v);
};

export default function CpcvCard({ process, constants = {}, canManage }) {
    const [ask, askDialog] = useAskDialog();
    const cpcv = process.cpcv || {};
    // Collapsed until the process reaches «CPCV», like the F2–F4 cards; a deal,
    // saved clauses or a signed CPCV open it earlier so no work is hidden.
    const reached = hasReachedStage(process.stage, "CPCV", constants.stages || [])
        || !!cpcv.deal || (cpcv.clauses || []).length > 0 || !!cpcv.signed;
    const [collapsed, setCollapsed] = useState(!reached);
    useEffect(() => { if (reached) setCollapsed(false); }, [reached]);
    const [clauses, setClauses] = useState(cpcv.clauses || []);
    const [saving, setSaving] = useState(false);
    const [brief, setBrief] = useState("");
    const [drafting, setDrafting] = useState(false);
    const [uploading, setUploading] = useState(false);
    const [showRequest, setShowRequest] = useState(false);

    // Keyed on the content, not the array: saving the elements reloads the
    // props with an equal but new `clauses` array, which must not wipe the
    // clause edits still unsaved (LF-100386).
    const savedClausesKey = JSON.stringify(cpcv.clauses || []);
    useEffect(() => setClauses(JSON.parse(savedClausesKey)), [savedClausesKey]);

    const missingCount = (cpcv.generated || []).flatMap((s) => s.lines).filter((l) => l.missing).length;

    // LF-100386 — the lines with a `field` are completed here, all saved at once.
    const savedParticulars = particularsOf(cpcv.generated);
    const [particulars, setParticulars] = useState(savedParticulars);
    const [savingParticulars, setSavingParticulars] = useState(false);
    const savedParticularsKey = JSON.stringify(savedParticulars);
    useEffect(() => setParticulars(JSON.parse(savedParticularsKey)), [savedParticularsKey]);
    const particularsDirty = JSON.stringify(particulars) !== savedParticularsKey;
    const setParticular = (field) => (e) => setParticulars((p) => ({ ...p, [field]: e.target.value }));

    const saveParticulars = () => {
        setSavingParticulars(true);
        router.post(route("real-estate.process.save-cpcv-particulars", { id: process.id }), particulars, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Elementos guardados."),
            onError: (e) => toastErrors(e, "Não foi possível guardar os elementos."),
            onFinish: () => setSavingParticulars(false),
        });
    };
    const dirty = JSON.stringify(clauses) !== JSON.stringify(cpcv.clauses || []);

    const setClause = (i, key, value) => setClauses((c) => c.map((cl, idx) => (idx === i ? { ...cl, [key]: value } : cl)));
    const addClause = (body = "") => setClauses((c) => [...c, { title: "", body }]);
    const removeClause = (i) => setClauses((c) => c.filter((_, idx) => idx !== i));
    const move = (i, dir) => setClauses((c) => {
        const j = i + dir;
        if (j < 0 || j >= c.length) return c;
        const copy = [...c];
        [copy[i], copy[j]] = [copy[j], copy[i]];
        return copy;
    });

    const save = () => {
        setSaving(true);
        router.post(route("real-estate.process.save-cpcv-clauses", { id: process.id }), { clauses }, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Cláusulas guardadas."),
            onError: (e) => toastErrors(e, "Não foi possível guardar as cláusulas."),
            onFinish: () => setSaving(false),
        });
    };

    /** A Mida devolve, não guarda: o rascunho cai numa cláusula nova para o consultor rever. */
    const draft = async () => {
        setDrafting(true);
        try {
            const { data } = await axios.post(route("real-estate.process.draft-cpcv-clause", { id: process.id }), { brief });
            addClause(data.draft || "");
            setBrief("");
            handleToast({ message: "Rascunho da Mida acrescentado. Revê-o e guarda.", type: "success" });
        } catch (error) {
            const errors = error?.response?.data?.errors;
            toastErrors(errors, "A Mida não conseguiu redigir a cláusula agora.");
        } finally {
            setDrafting(false);
        }
    };

    // The file's name shows only while it is being sent: after a failed upload
    // the input is empty again, so nothing looks attached that was not saved.
    const [sendingFile, setSendingFile] = useState(null);
    const fileRef = useRef(null);
    const upload = (file) => {
        if (!file) return;
        setSendingFile(file);
        setUploading(true);
        router.post(route("real-estate.process.upload-signed-cpcv", { id: process.id }), { file }, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "CPCV assinado registado."),
            onError: (e) => toastErrors(e, "Não foi possível carregar o CPCV."),
            onFinish: () => {
                setUploading(false);
                setSendingFile(null);
                if (fileRef.current) fileRef.current.value = "";
            },
        });
    };

    const validate = async () => {
        if (!(await ask({ title: "Validar o CPCV que chegou pelo link?", message: "Passa a ser o CPCV assinado deste processo.", confirmLabel: "Validar CPCV" }))) return;
        router.post(route("real-estate.process.validate-cpcv", { id: process.id }), {}, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "CPCV validado."),
            onError: (e) => toastErrors(e, "Não foi possível validar o CPCV."),
        });
    };

    const copy = (text) => navigator.clipboard?.writeText(text).then(
        () => handleToast({ message: "Link copiado.", type: "success" }),
        () => handleToast({ message: "Não foi possível copiar.", type: "error" }),
    );

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            {askDialog}
            <div className="flex items-center justify-between gap-3 mb-4">
                <h3 className="text-primary font-extrabold text-lg sm:text-xl">CPCV</h3>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent p-1" title={collapsed ? "Expandir" : "Recolher"}>
                    <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                </button>
            </div>

            {!collapsed && (
                <div className="space-y-5">
                    {/* --------------------------------- o negócio de base */}
                    {cpcv.deal ? (
                        <div className="rounded-2xl bg-neutral-50 px-4 py-3">
                            <p className="text-sm text-neutral-900">
                                CPCV sobre a proposta de <span className="font-bold">{cpcv.deal.buyer_name}</span> por <span className="font-bold">{cpcv.deal.amount_formatted}</span>
                                {/* O `accepted` não se limpa ao recusar, por isso não pode ser
                                    ele a escolher a palavra: uma proposta presa e recusada lia
                                    «(aceite)» um parágrafo acima da linha vermelha que diz
                                    «recusada». O estado manda. */}
                                {cpcv.deal.is_live === false
                                    ? ` (${(cpcv.deal.status_label || "").toLowerCase()}).`
                                    : cpcv.deal.accepted ? " (aceite)." : " (escolhida pelo proprietário, ainda não aceite)."}
                            </p>
                            {/* O negócio preso ao crédito não muda por aqui — e
                                se a proposta deixou de estar em vigor, é isso
                                que se diz, em vez de mostrar «sem negócio». */}
                            {cpcv.deal.pinned_by_credit && !cpcv.deal.is_live && (
                                <p className="mt-2 text-sm text-red-700 flex items-start gap-2">
                                    <FaExclamationTriangle className="w-3 h-3 mt-1 flex-shrink-0" />
                                    {/* One span: bare text + <strong> as direct flex children became three columns. */}
                                    <span>Esta proposta está <strong>{(cpcv.deal.status_label || "").toLowerCase()}</strong>, mas continua a ser o negócio deste processo porque foi sobre ela que a análise de crédito foi aberta. Fala com a Gestora de Crédito antes de mudar o CPCV.</span>
                                </p>
                            )}
                            {cpcv.deal.pinned_by_credit && cpcv.deal.is_live && (
                                <p className="mt-2 text-xs text-neutral-600">
                                    O negócio está preso a esta proposta desde que a análise de crédito foi aberta.
                                </p>
                            )}
                        </div>
                    ) : (
                        <p className="text-sm text-amber-700 bg-amber-50 rounded-lg px-3 py-2 flex items-start gap-2">
                            <FaExclamationTriangle className="w-3 h-3 mt-1 flex-shrink-0" />
                            Ainda não há proposta aceite nem escolhida pelo proprietário. Podes escrever cláusulas na mesma, mas o CPCV não fica ligado a nenhum negócio — e a Mida escreve sem saber o valor.
                        </p>
                    )}

                    {/* ------------- snapshot vs presente: derivar ou comparar */}
                    {cpcv.changes_since_snapshot?.length > 0 && (
                        <div className="rounded-2xl border-l-8 border-accent bg-amber-50 px-4 py-4">
                            <p className="font-extrabold text-black flex items-start gap-2">
                                <FaExclamationTriangle className="w-4 h-4 mt-1 flex-shrink-0 text-accent" />
                                O negócio mudou desde que estas cláusulas foram escritas
                            </p>
                            <ul className="mt-2 ml-6 space-y-1 text-sm text-neutral-900">
                                {cpcv.changes_since_snapshot.map((c) => (
                                    <li key={c.field}>
                                        <span className="font-bold">{c.label}:</span>{" "}
                                        {c.field === "offer_amount" || c.field === "asking_price" ? <>{fmt(c.before)} → {fmt(c.after)}</> : <>{c.before || "—"} → {c.after || "—"}</>}
                                    </li>
                                ))}
                            </ul>
                            <p className="mt-2 ml-6 text-sm text-neutral-800">Relê as cláusulas antes de as usar: podem estar a descrever números que já não são estes.</p>
                        </div>
                    )}

                    {/* ------------------------- parte gerada a partir dos dados */}
                    <div>
                        <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                            <p className="font-extrabold text-primary text-sm sm:text-base">Gerado a partir dos dados do processo</p>
                            {cpcv.print_url && (
                                <a href={cpcv.print_url} target="_blank" rel="noopener noreferrer" className="w-full sm:w-auto inline-flex items-center justify-center gap-2 bg-primary text-white px-5 py-2.5 rounded-full text-sm font-bold hover:opacity-90">
                                    <FaPrint className="w-3 h-3" />Ver CPCV / Imprimir
                                </a>
                            )}
                        </div>
                        <p className="text-xs text-neutral-600 mt-1">
                            Nomes, NIF do proprietário, imóvel e preço vêm do processo e da proposta — para mudar, corrige-os lá. O resto do contrato completa-se aqui; o que ficar vazio sai <span className="font-bold text-amber-800">[a preencher]</span>.
                        </p>
                        {cpcv.previous_buyer && (
                            <p className="mt-2 text-sm text-amber-900 bg-amber-50 rounded-lg px-3 py-2 flex items-start gap-2">
                                <FaExclamationTriangle className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />
                                <span>O estado civil, o documento e a morada do comprador eram de <strong>{cpcv.previous_buyer}</strong>{cpcv.deal?.buyer_name
                                    ? <> — preenche-os para <strong>{cpcv.deal.buyer_name}</strong>.</>
                                    : ". Preenche-os quando houver uma proposta aceite."}</span>
                            </p>
                        )}
                        {missingCount > 0 ? (
                            <p className="mt-2 text-xs text-amber-800">{missingCount === 1 ? "Falta 1 elemento" : `Faltam ${missingCount} elementos`} para a minuta ficar completa.</p>
                        ) : (particularsDirty || dirty) ? (
                            // The saved draft is complete, but not what is on screen: printing now prints the saved one.
                            <p className="mt-2 text-sm text-amber-900 bg-amber-50 rounded-lg px-3 py-2">Há alterações por guardar — guarda antes de imprimir.</p>
                        ) : (
                            <p className="mt-2 text-sm text-green-800 bg-green-50 rounded-lg px-3 py-2 flex items-start gap-2">
                                <FaCheckCircle className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />
                                <span><strong>Minuta completa.</strong> {cpcv.viewer_is_validator ? "Revê o texto antes da assinatura." : "Está pronta para o Francisco Barbosa validar antes da assinatura."}</span>
                            </p>
                        )}
                        <div className="mt-3 grid grid-cols-1 lg:grid-cols-2 gap-3">
                            {(cpcv.generated || []).map((section) => (
                                <div key={section.key} className="rounded-2xl bg-neutral-50 px-4 py-3 min-w-0">
                                    <p className="text-xs font-black uppercase tracking-wide text-accent">{section.title}</p>
                                    <dl className="mt-2 space-y-1.5">
                                        {section.lines.map((line) => (canManage && line.field ? (
                                            <div key={line.label} className="text-sm min-w-0 pt-1">
                                                <dt><label htmlFor={`cpcv-${line.field}`} className="block text-neutral-600 mb-1">{line.label}</label></dt>
                                                <dd>
                                                    {LONG_PARTICULARS.test(line.field) ? (
                                                        // Long values wrap instead of hiding their end, so the
                                                        // consultant reads the whole line before printing.
                                                        <textarea
                                                            id={`cpcv-${line.field}`}
                                                            rows={2}
                                                            value={particulars[line.field] ?? ""}
                                                            onChange={setParticular(line.field)}
                                                            maxLength={cpcv.particular_max || 500}
                                                            placeholder={(cpcv.particular_placeholders || {})[line.field] || ""}
                                                            className={`${PARTICULAR_INPUT} resize-y [field-sizing:content] min-h-[2.5rem]`}
                                                        />
                                                    ) : (
                                                        <input
                                                            id={`cpcv-${line.field}`}
                                                            type={line.field === "signing_date" ? "date" : "text"}
                                                            value={particulars[line.field] ?? ""}
                                                            onChange={setParticular(line.field)}
                                                            maxLength={line.field === "buyer_nif" ? 20 : (cpcv.particular_max || 500)}
                                                            placeholder={line.field === "buyer_nif" ? "NIF do comprador" : (cpcv.particular_placeholders || {})[line.field] || ""}
                                                            className={PARTICULAR_INPUT}
                                                        />
                                                    )}
                                                </dd>
                                            </div>
                                        ) : (
                                            <div key={line.label} className="text-sm min-w-0">
                                                <div className="flex flex-col sm:flex-row sm:gap-2 min-w-0">
                                                    <dt className="text-neutral-600 sm:w-40 flex-shrink-0">{line.label}</dt>
                                                    <dd className={`min-w-0 break-words ${line.missing ? "text-amber-800 italic" : "font-bold text-neutral-900"}`}>{line.value}</dd>
                                                </div>
                                                {line.missing && CLAUSE_HINTS[line.label] && (
                                                    <p className="text-xs text-neutral-600 sm:pl-[10.5rem]">{CLAUSE_HINTS[line.label]}</p>
                                                )}
                                            </div>
                                        )))}
                                    </dl>
                                </div>
                            ))}
                        </div>
                        {canManage && Object.keys(savedParticulars).length > 0 && (
                            <div className="mt-3 flex flex-col sm:flex-row sm:flex-wrap gap-2">
                                <button type="button" onClick={saveParticulars} disabled={savingParticulars || !particularsDirty} className="w-full sm:w-auto bg-accent text-accent-foreground px-6 py-2.5 rounded-full text-sm font-bold hover:bg-accent-hover disabled:opacity-40">
                                    {savingParticulars ? "A guardar…" : "Guardar elementos"}
                                </button>
                                {particularsDirty && <span className="self-center text-xs text-amber-700">Há alterações por guardar.</span>}
                            </div>
                        )}
                    </div>

                    {/* ---------------------------------------- as cláusulas */}
                    <div>
                        <p className="font-extrabold text-primary text-sm sm:text-base">Cláusulas acrescentadas por ti</p>
                        <p className="text-xs text-neutral-600 mt-1">
                            Sinal, prazos, condições — o que o negócio precisar. A Mida ajuda-te a passá-las a texto de contrato, mas não inventa cláusulas nem dá parecer jurídico. O texto final tem de ser validado pelo Francisco Barbosa antes da assinatura.
                        </p>

                        {clauses.length === 0 && <p className="text-sm text-neutral-600 mt-4">Ainda não há cláusulas. Acrescenta a primeira.</p>}

                        <div className="mt-4 space-y-4">
                            {clauses.map((clause, i) => (
                                <div key={i} className="rounded-2xl border border-neutral-100 p-4">
                                    <div className="flex flex-col sm:flex-row sm:items-center gap-2 mb-2">
                                        <span className="text-xs font-black text-accent uppercase tracking-wide">Cláusula {i + 1}</span>
                                        {canManage && (
                                            <div className="flex gap-2 sm:ml-auto">
                                                <button type="button" onClick={() => move(i, -1)} disabled={i === 0} aria-label={`Subir a cláusula ${i + 1}`} title="Subir" className="inline-flex items-center justify-center w-9 h-9 rounded-full bg-neutral-100 text-primary hover:bg-neutral-200 disabled:opacity-40"><FaArrowUp className="w-3.5 h-3.5" /></button>
                                                <button type="button" onClick={() => move(i, 1)} disabled={i === clauses.length - 1} aria-label={`Descer a cláusula ${i + 1}`} title="Descer" className="inline-flex items-center justify-center w-9 h-9 rounded-full bg-neutral-100 text-primary hover:bg-neutral-200 disabled:opacity-40"><FaArrowDown className="w-3.5 h-3.5" /></button>
                                                <button type="button" onClick={() => removeClause(i)} className="h-9 text-xs font-bold text-white px-4 rounded-full bg-black inline-flex items-center gap-1"><FaTimes className="w-2.5 h-2.5" />Remover</button>
                                            </div>
                                        )}
                                    </div>
                                    <input
                                        type="text"
                                        value={clause.title || ""}
                                        onChange={(e) => setClause(i, "title", e.target.value)}
                                        disabled={!canManage}
                                        placeholder="Título da cláusula (ex.: Preço e forma de pagamento)"
                                        className="w-full rounded-2xl border-0 bg-neutral-50 px-4 py-2.5 text-sm font-bold text-black focus:ring-2 focus:ring-accent disabled:opacity-60"
                                    />
                                    <textarea
                                        rows={5}
                                        value={clause.body || ""}
                                        onChange={(e) => setClause(i, "body", e.target.value)}
                                        disabled={!canManage}
                                        placeholder="Texto da cláusula."
                                        className="mt-2 w-full resize-y rounded-2xl border-0 bg-neutral-50 px-4 py-3 text-sm text-neutral-900 focus:ring-2 focus:ring-accent disabled:opacity-60"
                                    />
                                </div>
                            ))}
                        </div>

                        {canManage && (
                            <div className="mt-4 flex flex-col sm:flex-row sm:flex-wrap gap-2">
                                <button type="button" onClick={() => addClause()} disabled={clauses.length >= (cpcv.max_clauses || 40)} className="w-full sm:w-auto inline-flex items-center justify-center gap-2 bg-neutral-50 text-primary px-5 py-2.5 rounded-full text-sm font-bold hover:bg-neutral-100 disabled:opacity-40">
                                    <FaPlus className="w-3 h-3" />Adicionar cláusula
                                </button>
                                <button type="button" onClick={save} disabled={saving || !dirty} className="w-full sm:w-auto bg-accent text-accent-foreground px-6 py-2.5 rounded-full text-sm font-bold hover:bg-accent-hover disabled:opacity-40">
                                    {saving ? "A guardar…" : "Guardar cláusulas"}
                                </button>
                                {dirty && <span className="self-center text-xs text-amber-700">Há alterações por guardar.</span>}
                            </div>
                        )}

                        {cpcv.clauses_updated_at_formatted && (
                            <p className="text-xs text-neutral-600 mt-3">
                                Última gravação: {cpcv.clauses_updated_at_formatted}{cpcv.clauses_updated_by ? ` por ${cpcv.clauses_updated_by}` : ""}.
                            </p>
                        )}
                    </div>

                    {/* ------------------------------------ a ajuda da Mida */}
                    {canManage && (
                        <div className="rounded-2xl bg-neutral-50 p-4">
                            <p className="font-extrabold text-primary text-sm sm:text-base">A Mida ajuda-te a redigir</p>
                            <p className="text-xs text-neutral-600 mt-1">
                                Escreve <strong>por palavras tuas</strong> o que a cláusula tem de dizer. Ela devolve um rascunho — que tu lês, corriges e guardas. O que ela não souber fica marcado entre [parêntesis retos] para preencheres.
                            </p>
                            <textarea
                                rows={3}
                                value={brief}
                                onChange={(e) => setBrief(e.target.value)}
                                maxLength={cpcv.brief_max || 1500}
                                placeholder="Ex.: o sinal é de 10% pago na assinatura e o restante na escritura, que tem de ser marcada até 90 dias."
                                className="mt-3 w-full resize-none rounded-2xl border-0 bg-white px-4 py-3 text-sm text-neutral-900 focus:ring-2 focus:ring-accent"
                            />
                            <button type="button" onClick={draft} disabled={drafting || brief.trim().length < (cpcv.brief_min || 10)} className="mt-3 w-full sm:w-auto inline-flex items-center justify-center gap-2 bg-primary text-white px-6 py-2.5 rounded-full text-sm font-bold hover:opacity-90 disabled:opacity-40">
                                {drafting ? <FaSpinner className="w-3 h-3 animate-spin" /> : <FaMagic className="w-3 h-3" />}
                                {drafting ? "A redigir…" : "Pedir rascunho à Mida"}
                            </button>
                        </div>
                    )}

                    {/* --------------------------------------- CPCV assinado */}
                    <div className="rounded-2xl bg-neutral-50 p-4">
                        <p className="font-extrabold text-primary text-sm sm:text-base">CPCV assinado</p>

                        {cpcv.awaiting_validation && (
                            <div className="mt-3 rounded-2xl border-l-8 border-accent bg-amber-50 px-4 py-3">
                                <p className="font-bold text-black text-sm">Chegou um CPCV pelo link — por validar</p>
                                <p className="text-sm text-neutral-900 mt-1">
                                    {cpcv.awaiting_validation.document_name}{cpcv.awaiting_validation.uploaded_at_formatted ? ` · ${cpcv.awaiting_validation.uploaded_at_formatted}` : ""}.
                                    Enquanto não o validares, <strong>não é o CPCV assinado deste processo</strong>.
                                </p>
                                <div className="mt-3 flex flex-col sm:flex-row gap-2">
                                    {cpcv.awaiting_validation.document_url && (
                                        <a href={cpcv.awaiting_validation.document_url} target="_blank" rel="noopener noreferrer" className="w-full sm:w-auto text-center bg-neutral-100 text-primary px-5 py-2 rounded-full text-xs font-bold hover:bg-neutral-200">Ver documento</a>
                                    )}
                                    {canManage && <button type="button" onClick={validate} className="w-full sm:w-auto bg-accent text-accent-foreground px-5 py-2 rounded-full text-xs font-bold hover:bg-accent-hover">Validar</button>}
                                </div>
                            </div>
                        )}

                        {cpcv.signed ? (
                            <div className="mt-3 flex flex-col sm:flex-row sm:items-center gap-3">
                                <FaFilePdf className="w-6 h-6 text-accent flex-shrink-0" />
                                <div className="min-w-0 flex-1">
                                    <a href={cpcv.signed.url} target="_blank" rel="noopener noreferrer" className="text-sm font-bold text-primary hover:underline break-all">{cpcv.signed.name}</a>
                                    <p className="text-xs text-neutral-600">Registado em {cpcv.signed.registered_at_formatted}{cpcv.signed.registered_by ? ` por ${cpcv.signed.registered_by}` : ""}.</p>
                                </div>
                            </div>
                        ) : (
                            <p className="text-sm text-neutral-700 mt-2">Ainda não há CPCV assinado registado.</p>
                        )}

                        {canManage && (
                            <div className="mt-4 space-y-3">
                                <div>
                                    <label className="block text-xs font-bold text-neutral-800 mb-1">Carregar o CPCV assinado</label>
                                    <FileInput
                                        ref={fileRef}
                                        file={sendingFile}
                                        accept={(cpcv.accepted_formats || "pdf,jpg,jpeg,png").split(",").map((f) => `.${f.trim()}`).join(",")}
                                        onChange={(e) => upload(e.target.files?.[0])}
                                        disabled={uploading}
                                    />
                                    <p className="text-xs text-neutral-600 mt-1">PDF ou fotografia. Fica no disco privado, como os documentos do imóvel.</p>
                                </div>

                                <button type="button" onClick={() => setShowRequest((v) => !v)} className="w-full sm:w-auto bg-neutral-100 text-primary px-5 py-2.5 rounded-full text-sm font-bold hover:bg-neutral-200">
                                    {showRequest ? "Cancelar" : "Pedir por link a quem assina"}
                                </button>

                                {showRequest && <CpcvRequestForm processId={process.id} deal={cpcv.deal} onDone={() => setShowRequest(false)} />}
                            </div>
                        )}

                        {cpcv.signature_request && (
                            <div className="mt-4 rounded-2xl bg-white px-4 py-3">
                                <p className="text-sm text-neutral-900">
                                    Pedido enviado a <span className="font-bold">{cpcv.signature_request.recipient_name}</span> ({cpcv.signature_request.recipient_email})
                                    {cpcv.signature_request.sent_at_formatted ? ` em ${cpcv.signature_request.sent_at_formatted}` : ""}.
                                </p>
                                {!cpcv.signature_request.email_sent && <p className="text-sm text-red-700 mt-1">O pedido existe mas <strong>o email não saiu</strong>. Confirma o email e envia de novo.</p>}
                                <div className="mt-2 flex flex-col sm:flex-row gap-2 sm:items-center">
                                    <code className="flex-1 min-w-0 break-all bg-neutral-50 rounded-lg px-3 py-2 text-xs text-neutral-700">{cpcv.signature_request.url}</code>
                                    <button type="button" onClick={() => copy(cpcv.signature_request.url)} className="inline-flex items-center justify-center gap-2 bg-neutral-100 text-primary px-4 py-2 rounded-full text-xs font-bold hover:bg-neutral-200"><FaCopy className="w-3 h-3" />Copiar</button>
                                </div>
                            </div>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}

function CpcvRequestForm({ processId, deal, onDone }) {
    const [name, setName] = useState(deal?.buyer_name || "");
    const [email, setEmail] = useState(deal?.buyer_email || "");
    const [sending, setSending] = useState(false);

    const send = () => {
        setSending(true);
        router.post(route("real-estate.process.request-cpcv", { id: processId }), { recipient_name: name, recipient_email: email }, {
            preserveScroll: true,
            onSuccess: (page) => { toastFlash(page, "Pedido enviado."); onDone(); },
            onError: (e) => toastErrors(e, "Não foi possível enviar o pedido."),
            onFinish: () => setSending(false),
        });
    };

    return (
        <div className="rounded-2xl bg-white p-4 space-y-3">
            <p className="text-xs text-neutral-600">Pode ser o comprador ou o proprietário — quem ficar com o exemplar assinado. O que chegar por este link fica <strong>recebido</strong> até o validares.</p>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label className="mb-1 block text-xs font-bold text-neutral-800">Nome</label>
                    <input type="text" value={name} onChange={(e) => setName(e.target.value)} className="w-full rounded-2xl border-0 bg-neutral-50 px-4 py-2.5 text-sm focus:ring-2 focus:ring-accent" />
                </div>
                <div>
                    <label className="mb-1 block text-xs font-bold text-neutral-800">Email</label>
                    <input type="email" value={email} onChange={(e) => setEmail(e.target.value)} className="w-full rounded-2xl border-0 bg-neutral-50 px-4 py-2.5 text-sm focus:ring-2 focus:ring-accent" />
                </div>
            </div>
            <button type="button" onClick={send} disabled={sending || !name.trim() || !email.trim()} className="w-full sm:w-auto bg-accent text-accent-foreground px-6 py-2.5 rounded-full text-sm font-bold hover:bg-accent-hover disabled:opacity-40">
                {sending ? "A enviar…" : "Enviar pedido"}
            </button>
        </div>
    );
}
