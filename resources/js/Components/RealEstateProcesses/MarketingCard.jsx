import { useEffect, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import axios from "axios";
import { FaChevronDown, FaDownload, FaExclamationTriangle, FaGlobe, FaLock, FaMagic, FaPlus, FaSpinner, FaTrash } from "react-icons/fa";
import { handleToast, toastFlash } from "@/Components/toast";
import { useAskDialog } from "@/Components/AskDialog";
import { hasReachedStage } from "@/lib/realEstateProcess";
import { Button } from "@/Components/ui/button";
import VirtualToursSection from "@/Components/RealEstateProcesses/VirtualToursSection";

const toastErrors = (errors, fallback) =>
    handleToast({ message: Object.values(errors || {})[0] || fallback, type: "error" });

/**
 * «Marketing do Imóvel» — ecrã 51 do XD (LF-100242).
 *
 * Três blocos, pela ordem do protótipo:
 *  - Fotografias do imóvel («Detalhes do Imóvel — Manual»). Na LF-1166 eram só
 *    de leitura a partir do processo; aqui carregam-se e removem-se.
 *  - Texto do anúncio («Detalhes do Imóvel — Automática»), com «A Mida
 *    ajuda-te a escrever»: ela escreve um RASCUNHO a partir dos dados do imóvel
 *    e dos documentos já entregues, o consultor corrige e guarda.
 *  - Material de marketing (flyers, plantas comerciais, vídeos).
 *
 * E o painel «Pilotar o Drone», que entra apenas como **Brevemente** (decisão
 * de 06/09): visível, desativado, sem backend.
 */
export default function MarketingCard({ process, canManage, stages = [] }) {
    const [ask, askDialog] = useAskDialog();
    const marketing = process.marketing || {};
    // M3 — sem RGPD assinado e contrato registado não se trabalha o anúncio
    // deste imóvel. (Desde a LF-1421 carregar já NÃO é publicar: as
    // fotografias só são visíveis fora da plataforma quando o imóvel estiver
    // anunciado. O portão fica, pelo motivo certo.)
    const locked = !!marketing.locked_reason;
    const canWrite = canManage && !locked;
    // Starts collapsed until the process reaches «Marketing do Imóvel» — the stage this
    // block belongs to — and opens by itself when it does. Collapsed, not
    // hidden: the title stays, so the whole route is visible, and one click
    // opens it early for anyone who wants to get ahead.
    const reached = hasReachedStage(process.stage, "Marketing do Imóvel", stages);
    const [collapsed, setCollapsed] = useState(!reached);
    // Actions on this page do not remount it, so the initial state above is
    // not recomputed when the process moves on — measured: after validating
    // the contract the checklist stayed collapsed until a reload. This opens
    // the block at the moment the stage is reached. It only ever opens, never
    // closes, so it does not undo what the consultant chose by hand.
    useEffect(() => { if (reached) setCollapsed(false); }, [reached]);
    const [text, setText] = useState(marketing.listing_text || "");
    const [source, setSource] = useState(marketing.listing_text_source || "consultor");
    const [savingText, setSavingText] = useState(false);
    const [generating, setGenerating] = useState(false);
    const [uploadingPhotos, setUploadingPhotos] = useState(false);
    const [uploadingMaterial, setUploadingMaterial] = useState(false);
    const photosRef = useRef(null);
    const materialRef = useRef(null);

    useEffect(() => {
        setText(marketing.listing_text || "");
        setSource(marketing.listing_text_source || "consultor");
    }, [marketing.listing_text, marketing.listing_text_source]);

    const images = marketing.images || [];
    const materials = marketing.materials || [];
    const dirty = (marketing.listing_text || "") !== text;

    const generate = async () => {
        setGenerating(true);
        try {
            const { data } = await axios.post(route("real-estate.process.generate-marketing-text", { id: process.id }));
            setText(data.draft || "");
            setSource("mida");
            handleToast({ message: "Rascunho escrito pela Mida. Revê o texto antes de guardar.", type: "success" });
        } catch (error) {
            const errors = error?.response?.data?.errors;
            toastErrors(errors, "A Mida não conseguiu escrever o texto agora.");
        } finally {
            setGenerating(false);
        }
    };

    const saveText = () => {
        setSavingText(true);
        router.post(
            route("real-estate.process.save-marketing-text", { id: process.id }),
            { listing_text: text, listing_text_source: source },
            {
                preserveScroll: true,
                onSuccess: (page) => toastFlash(page, "Texto do anúncio guardado."),
                onError: (e) => toastErrors(e, "Não foi possível guardar o texto."),
                onFinish: () => setSavingText(false),
            }
        );
    };

    const uploadPhotos = (files) => {
        if (!files || files.length === 0) return;
        setUploadingPhotos(true);
        router.post(
            route("real-estate.process.upload-house-images", { id: process.id }),
            { images: Array.from(files) },
            {
                preserveScroll: true,
                forceFormData: true,
                onSuccess: (page) => toastFlash(page, "Fotografias adicionadas."),
                onError: (e) => toastErrors(e, "Não foi possível carregar as fotografias."),
                onFinish: () => {
                    setUploadingPhotos(false);
                    if (photosRef.current) photosRef.current.value = "";
                },
            }
        );
    };

    const removePhoto = async (image) => {
        if (!(await ask({ title: "Remover esta fotografia do imóvel?", confirmLabel: "Remover", tone: "danger" }))) return;
        router.delete(route("real-estate.process.delete-house-image", { id: process.id, imageId: image.id }), {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Fotografia removida."),
            onError: (e) => toastErrors(e, "Não foi possível remover a fotografia."),
        });
    };

    const uploadMaterial = (file) => {
        if (!file) return;
        setUploadingMaterial(true);
        router.post(
            route("real-estate.process.upload-marketing-material", { id: process.id }),
            { file },
            {
                preserveScroll: true,
                forceFormData: true,
                onSuccess: (page) => toastFlash(page, "Material carregado."),
                onError: (e) => toastErrors(e, "Não foi possível carregar o material."),
                onFinish: () => {
                    setUploadingMaterial(false);
                    if (materialRef.current) materialRef.current.value = "";
                },
            }
        );
    };

    const removeMaterial = async (doc) => {
        if (!(await ask({ title: `Remover «${doc.name}»?`, confirmLabel: "Remover", tone: "danger" }))) return;
        router.delete(route("real-estate.process.delete-marketing-material", { id: process.id, documentId: doc.id }), {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Material removido."),
            onError: (e) => toastErrors(e, "Não foi possível remover o material."),
        });
    };

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            {askDialog}
            <div className="flex items-center justify-between gap-3 mb-4">
                <h3 className="text-primary font-extrabold text-lg sm:text-xl">Marketing do Imóvel</h3>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent-ink p-1" title={collapsed ? "Expandir" : "Recolher"}>
                    <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                </button>
            </div>

            {!collapsed && (
                <div className="space-y-7">
                    {locked && (
                        <p className="text-sm text-amber-800 bg-amber-50 border-l-8 border-accent rounded-2xl px-4 py-3 flex items-start gap-2">
                            <FaExclamationTriangle className="w-4 h-4 mt-0.5 flex-shrink-0" />
                            <span>
                                <strong className="block">Marketing fechado</strong>
                                {marketing.locked_reason} Podes continuar a remover o que já cá esteja.
                            </span>
                        </p>
                    )}

                    {/* ------------------------------------------------ fotografias */}
                    <section>
                        <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
                            <div className="min-w-0">
                                <h4 className="font-bold text-black text-sm">Fotografias do Anúncio <span className="text-neutral-600 font-normal">({images.length})</span></h4>
                                {/* LF-1421 — as fotografias já não estão no
                                    disco público. Ficam visíveis fora da
                                    plataforma exactamente enquanto o imóvel
                                    estiver anunciado, e a frase segue esse
                                    estado em vez de o afirmar por defeito. */}
                                {marketing.publicly_visible ? (
                                    <p className="text-xs font-bold text-amber-700 mt-1 flex items-start gap-1.5">
                                        <FaGlobe className="w-3 h-3 mt-0.5 flex-shrink-0" />
                                        Visíveis ao público — o imóvel está anunciado no site.
                                    </p>
                                ) : (
                                    <p className="text-xs font-bold text-green-700 mt-1 flex items-start gap-1.5">
                                        <FaLock className="w-3 h-3 mt-0.5 flex-shrink-0" />
                                        Só visíveis aqui — o imóvel não está anunciado no site público.
                                    </p>
                                )}
                            </div>
                            {canWrite && (
                                <>
                                    <input ref={photosRef} id="marketing-fotos" type="file" accept=".jpg,.jpeg,.png,.webp" multiple className="hidden" onChange={(e) => uploadPhotos(e.target.files)} />
                                    <label htmlFor="marketing-fotos" className="cursor-pointer text-xs font-bold text-accent-foreground px-4 py-1.5 rounded-full bg-accent hover:bg-accent-hover inline-flex items-center gap-2">
                                        {uploadingPhotos ? <FaSpinner className="animate-spin w-3 h-3" /> : <FaPlus className="w-3 h-3" />}
                                        Adicionar fotografias
                                    </label>
                                </>
                            )}
                        </div>
                        {canWrite && (
                            <p className="text-xs text-amber-800 bg-amber-50 rounded-2xl px-4 py-2.5 mb-3 flex items-start gap-2">
                                <FaExclamationTriangle className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />
                                <span>
                                    Carrega aqui <strong>só fotografias do imóvel</strong>. Documentos —
                                    caderneta predial, certidão, certificado energético, cartão de cidadão —
                                    vão no cartão <strong>Documentos do Imóvel</strong>, acima. Estas fotografias
                                    passam a estar à vista de toda a gente assim que o processo chegar a
                                    «Anúncio do Imóvel».
                                </span>
                            </p>
                        )}
                        {images.length === 0 ? (
                            <p className="text-sm text-neutral-600">Ainda não há fotografias do imóvel.</p>
                        ) : (
                            <div className="flex gap-3 overflow-x-auto pb-1">
                                {images.map((image, index) => (
                                    <div key={image.id} className="relative flex-shrink-0 group">
                                        <img src={image.src} alt={`Fotografia ${index + 1} do imóvel`} className="h-28 w-40 object-cover rounded-2xl" />
                                        {canManage && (
                                            <button
                                                type="button"
                                                onClick={() => removePhoto(image)}
                                                className="absolute top-1.5 right-1.5 bg-black/60 text-white rounded-full p-1.5 hover:bg-red-600"
                                                title="Remover fotografia"
                                                aria-label={`Remover fotografia ${index + 1}`}
                                            >
                                                <FaTrash className="w-3 h-3" />
                                            </button>
                                        )}
                                    </div>
                                ))}
                            </div>
                        )}
                    </section>

                    {/* ------------------------------------ visitas virtuais (LF-1554) */}
                    {/* null = flag REAL_ESTATE_VIRTUAL_TOURS_ENABLED desligada. */}
                    {Array.isArray(marketing.virtual_tours) && (
                        <VirtualToursSection
                            process={process}
                            tours={marketing.virtual_tours}
                            hosts={marketing.virtual_tour_hosts || []}
                            canManage={canManage}
                            canWrite={canWrite}
                            ask={ask}
                        />
                    )}

                    {/* ------------------------------------------- texto do anúncio */}
                    <section>
                        <div className="flex flex-wrap items-center justify-between gap-2 mb-2">
                            <h4 className="font-bold text-black text-sm">Texto do Anúncio</h4>
                            {canWrite && (
                                <button
                                    type="button"
                                    onClick={generate}
                                    disabled={generating}
                                    className="text-xs font-bold text-primary border border-primary px-4 py-1.5 rounded-full hover:bg-primary hover:text-white disabled:opacity-50 inline-flex items-center gap-2"
                                >
                                    {generating ? <FaSpinner className="animate-spin w-3 h-3" /> : <FaMagic className="w-3 h-3" />}
                                    A Mida ajuda-te a escrever
                                </button>
                            )}
                        </div>
                        <textarea
                            value={text}
                            onChange={(e) => { setText(e.target.value); setSource("consultor"); }}
                            disabled={!canWrite}
                            rows={8}
                            placeholder="Escreve aqui o texto do anúncio, ou pede à Mida para o escrever a partir dos dados e dos documentos do imóvel."
                            className="w-full px-4 py-3 bg-neutral-50 rounded-2xl text-sm text-neutral-800 placeholder-neutral-400 resize-y border-0 focus:ring-2 focus:ring-accent"
                        />
                        <div className="flex flex-wrap items-center justify-between gap-3 mt-2">
                            <p className="text-xs text-neutral-600">
                                {marketing.listing_text_updated_at_formatted
                                    ? `${marketing.listing_text_source_label || "Guardado"} · ${marketing.listing_text_updated_by || "—"} · ${marketing.listing_text_updated_at_formatted}`
                                    : "Ainda não há texto guardado."}
                                {source === "mida" && dirty ? " · rascunho da Mida por rever" : ""}
                            </p>
                            {canWrite && (
                                <div className="flex gap-3">
                                    <Button variant="dark" type="button" onClick={() => setText(marketing.listing_text || "")} disabled={!dirty}>Anular</Button>
                                    <Button variant="primary" type="button" onClick={saveText} disabled={savingText || !dirty}>{savingText ? "A guardar…" : "Guardar"}</Button>
                                </div>
                            )}
                        </div>
                    </section>

                    {/* --------------------------------------------------- material */}
                    <section>
                        <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
                            <div className="min-w-0">
                                <h4 className="font-bold text-black text-sm">Material de Marketing <span className="text-neutral-600 font-normal">({materials.length})</span></h4>
                                <p className="text-xs font-bold text-green-700 mt-1 flex items-center gap-1.5">
                                    <FaLock className="w-3 h-3" />
                                    Privado — só quem tem acesso a este processo o consegue abrir.
                                </p>
                            </div>
                            {canWrite && (
                                <>
                                    <input ref={materialRef} id="marketing-material" type="file" className="hidden" onChange={(e) => uploadMaterial(e.target.files?.[0] || null)} />
                                    <label htmlFor="marketing-material" className="cursor-pointer text-xs font-bold text-accent-foreground px-4 py-1.5 rounded-full bg-accent hover:bg-accent-hover inline-flex items-center gap-2">
                                        {uploadingMaterial ? <FaSpinner className="animate-spin w-3 h-3" /> : <FaPlus className="w-3 h-3" />}
                                        Carregar material
                                    </label>
                                </>
                            )}
                        </div>
                        {materials.length === 0 ? (
                            <p className="text-sm text-neutral-600">Ainda não há material de marketing carregado.</p>
                        ) : (
                            <ul className="space-y-2">
                                {materials.map((doc) => (
                                    <li key={doc.id} className="flex flex-wrap items-center justify-between gap-3 border border-neutral-50 rounded-2xl px-4 py-2.5">
                                        <div className="min-w-0">
                                            <p className="text-sm font-bold text-black break-all">{doc.name}</p>
                                            <p className="text-xs text-neutral-600">Carregado por {doc.uploaded_by || "—"} em {doc.uploaded_at_formatted}</p>
                                        </div>
                                        <div className="flex items-center gap-3 flex-shrink-0">
                                            <a href={doc.url} target="_blank" rel="noopener noreferrer" className="text-xs font-bold text-accent-ink hover:underline inline-flex items-center gap-1"><FaDownload className="w-3 h-3" />Abrir</a>
                                            {canManage && (
                                                <button type="button" onClick={() => removeMaterial(doc)} className="text-neutral-600 hover:text-red-600 p-1" title="Remover material">
                                                    <FaTrash className="w-3.5 h-3.5" />
                                                </button>
                                            )}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>

                    {/* ---------------------------------------------- pilotar o drone */}
                    <section className="rounded-2xl border border-dashed border-neutral-200 bg-neutral-50 px-4 py-5">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <p className="font-bold text-neutral-700 text-sm flex items-center gap-2">
                                    Pilotar o Drone
                                    <span className="text-xs font-bold uppercase tracking-wide px-2 py-0.5 rounded-full bg-neutral-100 text-neutral-700">Brevemente</span>
                                </p>
                                <p className="text-xs text-neutral-600 mt-1">A captação de imagens por drone vai ser integrada aqui.</p>
                            </div>
                            <button type="button" disabled aria-disabled="true" className="text-xs font-bold text-white px-5 py-2 rounded-full bg-neutral-200 cursor-not-allowed">
                                Iniciar comando
                            </button>
                        </div>
                    </section>
                </div>
            )}
        </div>
    );
}
