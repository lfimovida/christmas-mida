import { useEffect, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { FaArrowsAlt, FaCalendarAlt, FaEllipsisV, FaEnvelope, FaStar, FaTimes, FaExclamationTriangle } from "react-icons/fa";
import { PersonIcon } from "@/Components/Icons";
import { BedIcon, HouseIcon, ShowerIcon } from "@/Components/PropertyIcons";
import PriorityIcon from "./PriorityIcon";
import { PRIORITY_META, PRIORITY_ORDER, COMPLETED_TARGETS, PENDING_SIDE_LABELS, formatPrice, formatArea, formatRoomCount, formatShortDate } from "@/lib/realEstateProcess";

/**
 * Cartão de processo (XD ecrã 48): avatar, nome do proprietário, nº do
 * processo, email, data; rodapé preto com preço, localização, tipologia, área,
 * quartos e casas de banho; badge de prioridade no canto e o tipo de contrato
 * de angariação quando registado. Arrasta-se pela seta (desktop) ou move-se
 * pelo menu «⋮» (toque), como o ConsultantCard do crédito.
 */
export default function ProcessCard({ process, from = "stage", filter = "", canDrag = false, canClose = false, onMove }) {
    const [dragging, setDragging] = useState(false);
    const [menuOpen, setMenuOpen] = useState(false);
    const [isTouch, setIsTouch] = useState(false);
    const menuRef = useRef(null);

    useEffect(() => {
        const check = () => setIsTouch(window.innerWidth < 1024 || "ontouchstart" in window);
        check();
        window.addEventListener("resize", check);
        return () => window.removeEventListener("resize", check);
    }, []);

    useEffect(() => {
        if (!menuOpen) return undefined;
        const close = (e) => { if (menuRef.current && !menuRef.current.contains(e.target)) setMenuOpen(false); };
        document.addEventListener("mousedown", close);
        document.addEventListener("touchstart", close);
        return () => { document.removeEventListener("mousedown", close); document.removeEventListener("touchstart", close); };
    }, [menuOpen]);

    const open = (e) => {
        if (dragging || e.target.closest(".re-card-menu")) return;
        const url = route("real-estate.process.detail", { id: process.id });
        router.visit(`${url}?from=${from}&filter=${encodeURIComponent(filter)}`);
    };

    const handleDragStart = (e) => {
        e.stopPropagation();
        setDragging(true);
        e.dataTransfer.setData("text/plain", JSON.stringify({ id: process.id, number: process.number, ownerName: process.ownerName }));
        e.dataTransfer.effectAllowed = "move";
        const card = e.currentTarget.closest(".re-process-card");
        if (card) {
            const rect = card.getBoundingClientRect();
            e.dataTransfer.setDragImage(card, rect.width / 2, 24);
        }
    };

    const house = process.house;
    const meta = PRIORITY_META[process.priority] || PRIORITY_META.media;

    return (
        <div onClick={open} className={`re-process-card h-full flex flex-col rounded-2xl overflow-hidden cursor-pointer shadow-sm transition-all ${dragging ? "opacity-50 scale-95" : "hover:shadow-lg"}`}>
            <div className="bg-white p-4 sm:p-5 flex-1 flex flex-col relative">
                <div className="flex justify-between items-start mb-3">
                    <div className="bg-black rounded-full w-10 h-10 flex items-center justify-center flex-shrink-0">
                        <PersonIcon className="w-6 h-6 text-white" />
                    </div>
                    <div className="flex items-center gap-2 re-card-menu">
                        <PriorityIcon priority={process.priority} size="sm" />
                        {canDrag && (isTouch ? (
                            <div className="relative" ref={menuRef}>
                                <button type="button" onClick={(e) => { e.stopPropagation(); setMenuOpen((v) => !v); }} className="p-1 -mr-1" aria-label="Mover para">
                                    <FaEllipsisV className="w-5 h-5 text-accent-ink" />
                                </button>
                                {menuOpen && (
                                    <div className="absolute right-0 top-8 bg-white rounded-lg shadow-lg border border-neutral-100 z-30 min-w-[190px] p-2">
                                        <p className="text-xs font-semibold text-neutral-600 px-2 py-1">Mover para:</p>
                                        {PRIORITY_ORDER.map((p) => (
                                            <button key={p} type="button" onClick={(e) => { e.stopPropagation(); setMenuOpen(false); onMove?.(process, p); }} className="w-full text-left px-2 py-2 text-sm text-neutral-800 hover:bg-primary/10 rounded-full flex items-center gap-2">
                                                <PriorityIcon priority={p} size="sm" /> {PRIORITY_META[p].label}
                                            </button>
                                        ))}
                                        {canClose && COMPLETED_TARGETS.map((t) => (
                                            <button key={t.type} type="button" onClick={(e) => { e.stopPropagation(); setMenuOpen(false); onMove?.(process, t.type); }} className="w-full text-left px-2 py-2 text-sm text-neutral-800 hover:bg-primary/10 rounded-full flex items-center gap-2">
                                                {t.type === "escriturado" && <FaStar className="w-4 h-4 text-accent-ink" />}
                                                {t.type === "recusado" && <FaTimes className="w-4 h-4 text-black" />}
                                                {t.type === "nao-qualificado" && <FaExclamationTriangle className="w-4 h-4 text-black" />}
                                                {t.label}
                                            </button>
                                        ))}
                                    </div>
                                )}
                            </div>
                        ) : (
                            <div draggable onDragStart={handleDragStart} onDragEnd={() => setDragging(false)} onClick={(e) => e.stopPropagation()} className="cursor-move" title="Arrastar para alterar prioridade ou estado">
                                <FaArrowsAlt className="w-5 h-5 text-accent-ink" />
                            </div>
                        ))}
                    </div>
                </div>

                <h3 className="text-black font-extrabold text-lg leading-tight mb-1">{process.ownerName}</h3>
                <p className="text-neutral-800 text-base mb-2">N° {process.number}</p>
                {/* De que lado está a pendência — o cartão do crédito também o diz. */}
                {process.pendingSide && (
                    <span className={`inline-block self-start text-xs font-bold uppercase tracking-wide px-2 py-0.5 rounded-full mb-2 ${process.pendingSide === "Proprietário" ? "bg-yellow-100 text-yellow-800" : process.pendingSide === "C" ? "bg-blue-100 text-blue-800" : "bg-neutral-50 text-neutral-800"}`}>
                        Pendência: {PENDING_SIDE_LABELS[process.pendingSide] || process.pendingSide}
                    </span>
                )}
                <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-neutral-600">
                    {process.ownerEmail && <span className="inline-flex items-center gap-1 min-w-0"><FaEnvelope className="w-3 h-3 text-accent-ink flex-shrink-0" /><span className="truncate">{process.ownerEmail}</span></span>}
                    <span className="inline-flex items-center gap-1"><FaCalendarAlt className="w-3 h-3 text-accent-ink" />{formatShortDate(process.issuedAt || process.createdAt)}</span>
                </div>
                {process.contractType && (
                    <span className={`absolute bottom-3 right-4 text-xs font-bold uppercase tracking-wide px-2 py-0.5 rounded-full ${process.contractType === "exclusivo" ? "bg-accent/15 text-accent-hover" : "bg-neutral-50 text-neutral-700"}`} title="Contrato de angariação">
                        {process.contractType === "exclusivo" ? "Exclusivo" : "Aberto"}
                    </span>
                )}
                <span className="sr-only">Prioridade {meta.label}</span>
            </div>

            <div className="bg-black text-white px-4 sm:px-5 py-3 min-h-[76px]">
                {house ? (
                    <>
                        <p className="font-bold text-base">{formatPrice(house.price)}</p>
                        <p className="text-sm text-neutral-100 truncate">{house.location}{house.city && !String(house.location || "").includes(house.city) ? `, ${house.city}` : ""}</p>
                        <div className="flex items-center justify-between gap-2 mt-1">
                            <span className="font-bold text-sm truncate">{house.propertyType}</span>
                            <span className="flex items-center gap-3 text-xs text-neutral-100 flex-shrink-0">
                                <span className="inline-flex items-center gap-1"><HouseIcon className="w-3 h-3" />{formatArea(house.area)}</span>
                                <span className="inline-flex items-center gap-1"><BedIcon className="w-3 h-3" />{formatRoomCount(house.bedrooms)}</span>
                                <span className="inline-flex items-center gap-1"><ShowerIcon className="w-3 h-3" />{formatRoomCount(house.bathrooms)}</span>
                            </span>
                        </div>
                    </>
                ) : (
                    <p className="text-sm text-neutral-600">Sem imóvel associado</p>
                )}
            </div>
        </div>
    );
}
