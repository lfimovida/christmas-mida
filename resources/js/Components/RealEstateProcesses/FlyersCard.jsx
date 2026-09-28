import { useEffect, useState } from "react";
import { router } from "@inertiajs/react";
import { FaChevronDown, FaExclamationTriangle, FaImage, FaPlus, FaPrint, FaTrash } from "react-icons/fa";
import { handleToast, toastFlash } from "@/Components/toast";
import { useAskDialog } from "@/Components/AskDialog";
import { hasReachedStage } from "@/lib/realEstateProcess";
import FlyerPreview from "@/Components/RealEstateProcesses/FlyerPreview";

const toastErrors = (errors, fallback) =>
    handleToast({ message: Object.values(errors || {})[0] || fallback, type: "error" });

const TEXT_ORDER = ["kicker", "headline", "price_label", "location_label", "body", "cta", "contact_name", "contact_phone", "contact_email"];

/**
 * Flyers — LF-100243.
 *
 * Decisão do André (22/09): **modelos que se geram sozinhos** a partir dos
 * dados do imóvel, com o consultor a **editar o criativo por cima** (imagem e
 * texto). Não é um ecrã de desenho livre, e não há ecrã no XD para isto.
 *
 * O que impede a mentira: ao gravar guarda-se o estado dos dados do imóvel, e
 * o cartão **compara** em vez de prometer. Um flyer feito com o preço antigo
 * di-lo, em vez de aparecer ao lado de um «gerado a partir dos dados do
 * imóvel» que já não é verdade.
 */
export default function FlyersCard({ process, constants = {}, canManage }) {
    const [ask, askDialog] = useAskDialog();
    const flyers = process.flyers || [];
    const photos = process.marketing?.images || [];
    const templates = constants.flyerTemplates || ["classico", "moderno", "minimal"];
    const templateLabels = constants.flyerTemplateLabels || {};
    const templateDescriptions = constants.flyerTemplateDescriptions || {};
    const textFields = constants.flyerTextFields || {};
    const fieldMax = constants.flyerFieldMax || {};
    const maxSpecs = constants.flyerMaxSpecs || 6;
    // A razão é a DOS FLYERS, vinda do servidor já escrita — ver a nota
    // equivalente no CampaignsCard.
    const lockedReason = process.flyers_locked_reason;
    const locked = !!lockedReason;
    const canWrite = canManage && !locked;

    // Começa recolhido até o processo chegar a «Anúncio do Imóvel» — a etapa a
    // que este bloco pertence — e abre-se sozinho quando lá chegar. É o padrão
    // que os cartões de documentos e de marketing já seguem; sem isto, estes
    // três seriam os únicos sempre abertos num processo em «Novo».
    // Recolhido, não escondido: o título fica, por isso o caminho todo é
    // visível, e um clique abre-o mais cedo a quem quiser adiantar-se.
    //
    // O nome da etapa vem do servidor (`constants.advertisingStage`), como o
    // resto do vocabulário deste módulo: uma cópia escrita à mão aqui era mais
    // uma lista a poder divergir da do modelo.
    const reached = hasReachedStage(process.stage, constants.advertisingStage, constants.stages || []);
    const [collapsed, setCollapsed] = useState(!reached);
    // As acções desta página não a remontam, por isso o estado inicial acima
    // não é recalculado quando o processo avança. Isto abre o bloco no momento
    // em que a etapa é atingida. Só abre, nunca fecha: não desfaz o que o
    // consultor escolheu à mão.
    useEffect(() => { if (reached) setCollapsed(false); }, [reached]);
    const [editingId, setEditingId] = useState(null);
    const [draft, setDraft] = useState(null);
    const [busy, setBusy] = useState(false);
    // O flyer corta o que não cabe na folha A4, em silêncio. A
    // pré-visualização mede-se e diz-nos; aqui só se mostra o recado.
    const [clipped, setClipped] = useState(false);

    const editing = flyers.find((f) => f.id === editingId) || null;

    useEffect(() => {
        if (!editing) {
            setDraft(null);
            return;
        }
        setDraft({
            template: editing.template,
            hero_house_image_id: editing.hero_house_image_id,
            ...TEXT_ORDER.reduce((acc, k) => ({ ...acc, [k]: editing.fields?.[k] || "" }), {}),
            specs: (editing.fields?.specs || []).map((s) => ({ ...s })),
        });
    }, [editingId, editing?.updated_at_formatted]);

    const create = (template) => {
        setBusy(true);
        router.post(route("real-estate.process.store-flyer", { id: process.id }), { template }, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Flyer criado."),
            onError: (e) => toastErrors(e, "Não foi possível criar o flyer."),
            onFinish: () => setBusy(false),
        });
    };

    const save = () => {
        if (!draft || !editing) return;
        setBusy(true);
        router.patch(route("real-estate.process.update-flyer", { id: process.id, flyerId: editing.id }), draft, {
            preserveScroll: true,
            onSuccess: (page) => {
                toastFlash(page, "Flyer guardado.");
                setEditingId(null);
            },
            onError: (e) => toastErrors(e, "Não foi possível guardar o flyer."),
            onFinish: () => setBusy(false),
        });
    };

    const remove = async (f) => {
        if (!(await ask({ title: `Remover o flyer «${f.template_label}»?`, confirmLabel: "Remover", tone: "danger" }))) return;
        router.delete(route("real-estate.process.delete-flyer", { id: process.id, flyerId: f.id }), {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Flyer removido."),
            onError: (e) => toastErrors(e, "Não foi possível remover o flyer."),
        });
    };

    const setField = (k, v) => setDraft((d) => ({ ...d, [k]: v }));
    const setSpec = (i, key, v) =>
        setDraft((d) => ({ ...d, specs: d.specs.map((s, j) => (j === i ? { ...s, [key]: v } : s)) }));
    const addSpec = () => setDraft((d) => ({ ...d, specs: [...d.specs, { label: "", value: "" }] }));
    const removeSpec = (i) => setDraft((d) => ({ ...d, specs: d.specs.filter((_, j) => j !== i) }));

    // O que o editor está a mostrar, na forma que o FlyerPreview espera — o
    // MESMO componente que a página de impressão usa, para o que se vê aqui e
    // o que sai no papel não poderem divergir.
    const livePreview = draft
        ? {
              template: draft.template,
              fields: { ...TEXT_ORDER.reduce((a, k) => ({ ...a, [k]: draft[k] }), {}), specs: draft.specs },
              hero_src: photos.find((p) => p.id === draft.hero_house_image_id)?.src || null,
          }
        : null;

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            {askDialog}
            <div className="flex items-center justify-between gap-3 mb-4">
                <h3 className="text-primary font-extrabold text-lg sm:text-xl">
                    Flyers <span className="text-neutral-600 font-normal text-base">({flyers.length})</span>
                </h3>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent-ink p-1" title={collapsed ? "Expandir" : "Recolher"}>
                    <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                </button>
            </div>

            {!collapsed && (
                <div className="space-y-5">
                    <p className="text-xs text-neutral-600">
                        Escolhe um modelo: o flyer nasce preenchido com os dados deste imóvel — fotografias, preço,
                        localização, tipologia, áreas — e a partir daí editas o criativo à vontade, imagem e texto.
                        Para guardar em PDF, usa «Imprimir» e escolhe «Guardar como PDF».
                    </p>

                    {locked && (
                        <p className="text-sm text-amber-800 bg-amber-50 border-l-8 border-accent rounded-2xl px-4 py-3 flex items-start gap-2">
                            <FaExclamationTriangle className="w-4 h-4 mt-0.5 flex-shrink-0" />
                            <span>{lockedReason}</span>
                        </p>
                    )}

                    {canWrite && (
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            {templates.map((t) => (
                                <button
                                    key={t}
                                    type="button"
                                    disabled={busy}
                                    onClick={() => create(t)}
                                    className="text-left rounded-2xl border border-neutral-100 hover:border-accent hover:bg-accent/5 p-4 transition disabled:opacity-50"
                                >
                                    <span className="font-bold text-sm text-primary inline-flex items-center gap-2">
                                        <FaPlus className="w-3 h-3" />
                                        {templateLabels[t] || t}
                                    </span>
                                    <span className="block text-xs text-neutral-600 mt-1">{templateDescriptions[t]}</span>
                                </button>
                            ))}
                        </div>
                    )}

                    {flyers.length === 0 ? (
                        <p className="text-sm text-neutral-600">Ainda não há flyers neste processo.</p>
                    ) : (
                        <ul className="space-y-4">
                            {flyers.map((f) => (
                                <li key={f.id} className="rounded-2xl border border-neutral-50 p-4">
                                    <div className="flex flex-col sm:flex-row gap-4">
                                        <div className="w-full sm:w-40 flex-shrink-0">
                                            <FlyerPreview flyer={f} className="rounded-2xl border border-neutral-100" />
                                        </div>
                                        <div className="flex-1 min-w-0 space-y-3">
                                            <div className="flex flex-wrap items-start justify-between gap-2">
                                                <div className="min-w-0">
                                                    <p className="font-bold text-black">{f.template_label}</p>
                                                    <p className="text-xs text-neutral-600">
                                                        {f.updated_by ? `Editado por ${f.updated_by}` : `Criado por ${f.created_by || "—"}`}
                                                        {f.updated_at_formatted ? ` · ${f.updated_at_formatted}` : ""}
                                                    </p>
                                                </div>
                                                {canManage && (
                                                    <button type="button" onClick={() => remove(f)} className="text-neutral-600 hover:text-red-600 p-1" title="Remover flyer" aria-label={`Remover o flyer ${f.template_label}`}>
                                                        <FaTrash className="w-3.5 h-3.5" />
                                                    </button>
                                                )}
                                            </div>

                                            {/* Sem fotografia. A frase diz o que se
                                                sabe — e o que fazer a seguir — em vez de
                                                afirmar que «a escolhida foi removida»,
                                                que é coisa que o flyer não consegue
                                                saber depois de a coluna ficar a null. */}
                                            {f.hero_status !== "ok" && (
                                                <p className="text-sm text-amber-800 bg-amber-50 rounded-2xl px-3 py-2 flex items-start gap-2">
                                                    <FaImage className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />
                                                    {f.hero_status === "none_chosen"
                                                        ? "Este flyer sai sem fotografia. Escolhe uma das fotografias do imóvel em «Editar criativo»."
                                                        : "O imóvel ainda não tem fotografias, por isso o flyer sai sem imagem. Carrega-as no cartão «Marketing do Imóvel»."}
                                                </p>
                                            )}

                                            {/* O imóvel foi apagado. NÃO se listam sete campos
                                                a «—» como se o preço tivesse mudado: o preço não
                                                mudou, o imóvel deixou de existir. */}
                                            {f.property_missing && (
                                                <p className="text-sm text-amber-900 bg-amber-50 border-l-8 border-accent rounded-2xl px-3 py-2.5 flex items-start gap-2">
                                                    <FaExclamationTriangle className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />
                                                    <span>
                                                        O imóvel deste processo foi apagado na Gestão de Imóveis, por
                                                        isso não há com que comparar este flyer. O criativo que está
                                                        gravado continua aqui e continua imprimível.
                                                    </span>
                                                </p>
                                            )}

                                            {/* O imóvel mudou desde que este flyer foi gravado.
                                                Comparação, não promessa. */}
                                            {!f.property_missing && f.changes?.length > 0 && (
                                                <div className="text-sm text-amber-900 bg-amber-50 border-l-8 border-accent rounded-2xl px-3 py-2.5">
                                                    <p className="font-bold flex items-start gap-2">
                                                        <FaExclamationTriangle className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />
                                                        Os dados do imóvel mudaram depois de este flyer ter sido gravado.
                                                    </p>
                                                    <ul className="mt-1.5 ml-5 list-disc space-y-0.5">
                                                        {f.changes.map((c) => (
                                                            <li key={c.field} className="break-words">
                                                                <strong>{c.label}:</strong> {c.before || "—"} → {c.after || "—"}
                                                            </li>
                                                        ))}
                                                    </ul>
                                                    <p className="mt-1.5 ml-5 text-xs">
                                                        O flyer continua como está — muda o que quiseres e Guardar volta a acertar a comparação.
                                                    </p>
                                                </div>
                                            )}

                                            <div className="flex flex-col sm:flex-row sm:flex-wrap gap-2">
                                                <a
                                                    href={f.print_url}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    className="text-xs font-bold text-primary border border-primary px-4 py-2 rounded-full hover:bg-primary hover:text-white inline-flex items-center justify-center gap-2"
                                                >
                                                    <FaPrint className="w-3 h-3" />
                                                    Abrir para imprimir / PDF
                                                </a>
                                                {canWrite && (
                                                    <button
                                                        type="button"
                                                        onClick={() => setEditingId(editingId === f.id ? null : f.id)}
                                                        className="text-xs font-bold text-accent-foreground px-4 py-2 rounded-full bg-accent hover:bg-accent-hover"
                                                    >
                                                        {editingId === f.id ? "Fechar edição" : "Editar criativo"}
                                                    </button>
                                                )}
                                            </div>
                                        </div>
                                    </div>

                                    {/* ------------------------------------ editor */}
                                    {editingId === f.id && draft && (
                                        <div className="mt-4 pt-4 border-t border-neutral-50 grid grid-cols-1 lg:grid-cols-2 gap-5">
                                            <div className="space-y-3 order-2 lg:order-1">
                                                <label className="block">
                                                    <span className="text-xs font-bold text-neutral-700">Modelo</span>
                                                    <select
                                                        value={draft.template}
                                                        onChange={(e) => setField("template", e.target.value)}
                                                        className="mt-1 w-full rounded-full bg-neutral-50 border-none text-sm focus:ring-2 focus:ring-accent"
                                                    >
                                                        {templates.map((t) => (
                                                            <option key={t} value={t}>{templateLabels[t] || t}</option>
                                                        ))}
                                                    </select>
                                                </label>

                                                <div>
                                                    <span className="text-xs font-bold text-neutral-700">Fotografia principal</span>
                                                    {photos.length === 0 ? (
                                                        <p className="text-sm text-neutral-600 mt-1">
                                                            Este imóvel ainda não tem fotografias. Carrega-as no cartão «Marketing do Imóvel».
                                                        </p>
                                                    ) : (
                                                        <div className="mt-1 flex gap-2 overflow-x-auto pb-1">
                                                            {photos.map((p) => (
                                                                <button
                                                                    key={p.id}
                                                                    type="button"
                                                                    onClick={() => setField("hero_house_image_id", p.id)}
                                                                    className={`flex-shrink-0 rounded-full overflow-hidden border-4 ${draft.hero_house_image_id === p.id ? "border-accent" : "border-transparent"}`}
                                                                    aria-label={`Usar esta fotografia no flyer`}
                                                                    aria-pressed={draft.hero_house_image_id === p.id}
                                                                >
                                                                    <img src={p.src} alt="" className="h-16 w-24 object-cover" />
                                                                </button>
                                                            ))}
                                                        </div>
                                                    )}
                                                </div>

                                                {TEXT_ORDER.map((k) => (
                                                    <label key={k} className="block">
                                                        <span className="text-xs font-bold text-neutral-700">{textFields[k] || k}</span>
                                                        {k === "body" ? (
                                                            <textarea
                                                                rows={6}
                                                                maxLength={fieldMax[k]}
                                                                value={draft[k] || ""}
                                                                onChange={(e) => setField(k, e.target.value)}
                                                                className="mt-1 w-full rounded-2xl bg-neutral-50 border-none text-sm resize-y focus:ring-2 focus:ring-accent"
                                                            />
                                                        ) : (
                                                            <input
                                                                maxLength={fieldMax[k]}
                                                                value={draft[k] || ""}
                                                                onChange={(e) => setField(k, e.target.value)}
                                                                className="mt-1 w-full rounded-full bg-neutral-50 border-none text-sm focus:ring-2 focus:ring-accent"
                                                            />
                                                        )}
                                                    </label>
                                                ))}

                                                <div>
                                                    <span className="text-xs font-bold text-neutral-700">Características ({draft.specs.length}/{maxSpecs})</span>
                                                    <ul className="mt-1 space-y-2">
                                                        {draft.specs.map((s, i) => (
                                                            <li key={i} className="flex flex-wrap items-center gap-2">
                                                                <input value={s.label} onChange={(e) => setSpec(i, "label", e.target.value)} maxLength={40} placeholder="Etiqueta" className="flex-1 min-w-[7rem] rounded-full bg-neutral-50 border-none text-sm focus:ring-2 focus:ring-accent" />
                                                                <input value={s.value} onChange={(e) => setSpec(i, "value", e.target.value)} maxLength={40} placeholder="Valor" className="flex-1 min-w-[7rem] rounded-full bg-neutral-50 border-none text-sm focus:ring-2 focus:ring-accent" />
                                                                <button type="button" onClick={() => removeSpec(i)} className="text-neutral-600 hover:text-red-600 p-1" aria-label="Remover característica">
                                                                    <FaTrash className="w-3.5 h-3.5" />
                                                                </button>
                                                            </li>
                                                        ))}
                                                    </ul>
                                                    {draft.specs.length < maxSpecs && (
                                                        <button type="button" onClick={addSpec} className="mt-2 text-xs font-bold text-accent-ink hover:underline">+ Acrescentar característica</button>
                                                    )}
                                                </div>

                                                <div className="flex flex-col sm:flex-row gap-2 sm:justify-end pt-1">
                                                    <button type="button" onClick={() => setEditingId(null)} className="bg-black text-white px-6 py-2 rounded-full text-sm font-bold">Anular</button>
                                                    <button type="button" onClick={save} disabled={busy} className="bg-accent text-accent-foreground px-6 py-2 rounded-full text-sm font-bold hover:bg-accent-hover disabled:opacity-50">
                                                        {busy ? "A guardar…" : "Guardar"}
                                                    </button>
                                                </div>
                                            </div>

                                            <div className="order-1 lg:order-2">
                                                <p className="text-xs font-bold text-neutral-700 mb-2">Pré-visualização</p>
                                                <FlyerPreview
                                                    flyer={livePreview}
                                                    onOverflow={setClipped}
                                                    className="rounded-2xl border border-neutral-100 max-w-[22rem] mx-auto lg:mx-0"
                                                />
                                                {clipped && (
                                                    <p className="mt-2 text-sm text-amber-900 bg-amber-50 border-l-8 border-accent rounded-2xl px-3 py-2.5 flex items-start gap-2">
                                                        <FaExclamationTriangle className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />
                                                        <span>
                                                            <strong className="block">Não cabe na folha.</strong>
                                                            O que está a mais é cortado ao imprimir — normalmente o fim
                                                            do criativo, incluindo a linha de contacto. Encurta o texto,
                                                            tira uma característica ou escolhe outro modelo.
                                                        </span>
                                                    </p>
                                                )}
                                            </div>
                                        </div>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </div>
    );
}
