import { useReducer, useState } from "react";
import { FaExternalLinkAlt, FaPlay } from "react-icons/fa";
import PanoramaViewer from "@/Components/VirtualTours/PanoramaViewer";
import { EXTERNAL_TOUR_HOSTS, initialTourViewerState, isAllowedTourUrl, tourHost, tourViewerReducer } from "@/lib/virtualTours";

/**
 * «Visitas Virtuais» na página pública do imóvel (LF-1554).
 *
 * O servidor já só manda as visitas publicadas, pela ordem, com conteúdo.
 * Um link externo (Kuula, Matterport, CloudPano) só é embebido depois de o
 * visitante carregar em «Abrir visita»: o iframe é de um terceiro e põe
 * cookies dele, por isso não entra na página sem um clique.
 *
 * LF-101088: depois de o visitante arrancar um 360° (botão de iniciar ou uma
 * divisão), cada outra visita panorâmica escolhida abre logo na primeira
 * divisão, sem segundo clique. Antes disso, mudar de visita mantém a miniatura
 * e o botão. A memória é só desta página (estado do componente).
 */
export default function PropertyVirtualTours({ tours = [] }) {
    const [viewer, dispatch] = useReducer(tourViewerReducer, tours[0]?.id ?? null, initialTourViewerState);
    const activeId = viewer.activeId;
    const [openedExternal, setOpenedExternal] = useState({});

    if (!tours.length) return null;

    const active = tours.find((t) => t.id === activeId) || tours[0];
    const external = active.type === "external" && isAllowedTourUrl(active.external_url, EXTERNAL_TOUR_HOSTS);

    return (
        <section className="bg-white py-8 sm:py-12 px-4 sm:px-6 lg:px-8 xl:px-12" aria-labelledby="visitas-virtuais">
            <div className="max-w-7xl mx-auto">
                <h3 id="visitas-virtuais" className="text-2xl sm:text-3xl font-bold text-neutral-900 mb-6">
                    Visitas Virtuais
                </h3>

                {tours.length > 1 && (
                    <div className="flex flex-wrap gap-2 mb-4" role="tablist" aria-label="Visitas virtuais">
                        {tours.map((tour) => {
                            const selected = tour.id === active.id;
                            return (
                                <button
                                    key={tour.id}
                                    type="button"
                                    role="tab"
                                    aria-selected={selected}
                                    onClick={() => dispatch({ type: "select", id: tour.id })}
                                    className={`flex items-center gap-2 rounded-2xl pl-1.5 pr-4 py-1.5 text-sm font-bold border transition-colors ${selected ? "border-primary bg-primary text-white" : "border-neutral-200 bg-white text-neutral-700 hover:border-primary"}`}
                                >
                                    {tour.cover_url && <img src={tour.cover_url} alt="" className="h-9 w-16 object-cover rounded-lg" loading="lazy" />}
                                    {tour.name}
                                </button>
                            );
                        })}
                    </div>
                )}

                {active.type === "panorama" && (
                    <PanoramaViewer
                        key={active.id}
                        scenes={active.scenes || []}
                        autoLoad={viewer.autoLoad}
                        onStart={() => dispatch({ type: "start" })}
                        largeControls
                    />
                )}

                {external && (
                    <div>
                        <div className="relative w-full aspect-[16/9] rounded-2xl overflow-hidden bg-neutral-900">
                            {openedExternal[active.id] ? (
                                <iframe
                                    src={active.external_url}
                                    title={active.name}
                                    className="absolute inset-0 w-full h-full border-0"
                                    // Revisão do PR #791: o conteúdo é de um terceiro. Sem
                                    // allow-top-navigation, não pode levar a página.
                                    // (`allow-fullscreen` não existe como token do sandbox;
                                    // o ecrã inteiro vem do `allow`/`allowFullScreen`.)
                                    sandbox="allow-scripts allow-same-origin allow-popups allow-presentation"
                                    allow="fullscreen; xr-spatial-tracking; accelerometer; gyroscope"
                                    allowFullScreen
                                    loading="lazy"
                                    referrerPolicy="strict-origin-when-cross-origin"
                                />
                            ) : (
                                <button
                                    type="button"
                                    onClick={() => setOpenedExternal((o) => ({ ...o, [active.id]: true }))}
                                    className="absolute inset-0 w-full h-full flex flex-col items-center justify-center gap-3 text-white"
                                    style={active.cover_url ? { backgroundImage: `url(${active.cover_url})`, backgroundSize: "cover", backgroundPosition: "center" } : undefined}
                                >
                                    <span className="flex items-center gap-2 rounded-full bg-black/60 px-5 py-2.5 font-bold">
                                        <FaPlay className="w-3 h-3" /> Abrir visita
                                    </span>
                                    <span className="rounded-full bg-black/50 px-3 py-1 text-xs">
                                        Conteúdo fornecido por {tourHost(active.external_url)}
                                    </span>
                                </button>
                            )}
                        </div>
                        <a
                            href={active.external_url}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex items-center gap-1.5 mt-3 text-sm font-bold text-accent-ink hover:underline"
                        >
                            <FaExternalLinkAlt className="w-3 h-3" /> Abrir numa nova janela
                        </a>
                    </div>
                )}
            </div>
        </section>
    );
}
