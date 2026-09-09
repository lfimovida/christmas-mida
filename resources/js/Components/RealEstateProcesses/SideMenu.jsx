import { router } from "@inertiajs/react";
import { memo, useState } from "react";
import { FaStar, FaTimes, FaExclamationTriangle, FaHourglassEnd, FaTimes as FaClose } from "react-icons/fa";
import { PersonIcon } from "@/Components/Icons";
import PriorityIcon from "./PriorityIcon";
import { PRIORITY_META, PRIORITY_ORDER, COMPLETED_MENU } from "@/lib/realEstateProcess";

/** Ícones dos grupos «Concluídas» (XD: estrela, triângulo, X). */
export function CompletedIcon({ slug, className = "w-8 h-8" }) {
    const base = `${className} rounded-lg flex items-center justify-center flex-shrink-0`;
    switch (slug) {
        case "escriturados":
            return <div className={`${base} bg-white shadow-below`}><FaStar className="w-4 h-4 text-accent" /></div>;
        case "nao-qualificados":
            return <div className={`${base} bg-black`}><FaExclamationTriangle className="w-4 h-4 text-white" /></div>;
        case "recusados":
            return <div className={`${base} bg-black`}><FaTimes className="w-4 h-4 text-white" /></div>;
        default:
            return <div className={`${base} bg-gray-700`}><FaHourglassEnd className="w-4 h-4 text-white" /></div>;
    }
}

/**
 * Barra lateral dos Processos de Imobiliário (XD ecrãs 48+): Por prioridade,
 * Por etapa (com contadores), Por consultor, Concluídas, Voltar. Mesma forma
 * do ProcessManagementSideMenu do crédito, sem a secção das gestoras.
 */
function SideMenu({
    stages = [], completed = {}, consultants = [], showConsultants = false,
    currentPriority = null, currentStage = null, currentCompleted = null, currentConsultantId = null,
    isMobileMenuOpen = false, setIsMobileMenuOpen = null, onBack = null,
}) {
    const [internalOpen, setInternalOpen] = useState(false);
    const menuOpen = setIsMobileMenuOpen ? isMobileMenuOpen : internalOpen;
    const setMenuOpen = setIsMobileMenuOpen || setInternalOpen;
    const [showMoreConsultants, setShowMoreConsultants] = useState(false);

    const go = (url) => {
        setMenuOpen(false);
        setTimeout(() => router.visit(url), 50);
    };

    const handleBack = () => {
        setMenuOpen(false);
        onBack ? onBack() : router.visit(route("real-estate.processes"));
    };

    const itemClass = (active) => `w-full flex items-center gap-3 p-2 rounded-lg transition-colors ${active ? "bg-primary/10 border-2 border-primary" : "hover:bg-gray-100"}`;

    // Função, não componente: ver a nota no ProcessManagementSideMenu (identidade da subárvore).
    const content = (isMobile) => (
        <div className={`flex flex-col ${isMobile ? "h-full" : "bg-white rounded-2xl shadow-below"}`}>
            <div className={`flex-1 ${isMobile ? "p-4 overflow-y-auto" : "p-4 sm:p-6"}`}>
                {!isMobile && <h2 className="text-primary font-bold text-lg sm:text-xl mb-6">Processos</h2>}

                <div className="mb-6">
                    <h3 className="text-accent font-bold text-sm sm:text-base mb-3">Por prioridade</h3>
                    <div className="space-y-2">
                        {PRIORITY_ORDER.map((p) => (
                            <button key={p} onClick={() => go(route("real-estate.process.priority", { priority: p }))} className={itemClass(currentPriority === p)}>
                                <PriorityIcon priority={p} size="md" />
                                <span className="text-black text-sm">{PRIORITY_META[p].label}</span>
                            </button>
                        ))}
                    </div>
                </div>

                <div className="mb-6">
                    <h3 className="text-accent font-bold text-sm sm:text-base mb-3">Por etapa</h3>
                    <div className="space-y-2">
                        {stages.map((stage) => (
                            <button key={stage.label} onClick={() => go(route("real-estate.process.stage", { stage: encodeURIComponent(stage.label) }))} className={itemClass(currentStage === stage.label)}>
                                <span className="bg-accent text-white text-xs font-bold w-8 h-8 rounded-lg flex items-center justify-center flex-shrink-0">{stage.count}</span>
                                <span className={`text-black text-sm text-left ${currentStage === stage.label ? "font-bold" : ""}`}>{stage.label}</span>
                            </button>
                        ))}
                    </div>
                </div>

                {showConsultants && (
                    <div className="mb-6">
                        <h3 className="text-accent font-bold text-sm sm:text-base mb-3">Por consultor</h3>
                        <div className="space-y-2">
                            {consultants.length === 0 && <p className="text-gray-400 text-sm px-2 py-1">Sem processos ativos</p>}
                            {consultants.slice(0, showMoreConsultants ? consultants.length : 7).map((c) => (
                                <button key={c.id} onClick={() => go(route("real-estate.process.consultant", { userId: c.id }))} className={itemClass(currentConsultantId === c.id)}>
                                    <div className="bg-primary rounded-lg w-8 h-8 flex items-center justify-center flex-shrink-0"><PersonIcon className="w-5 h-5 text-white" /></div>
                                    <span className="text-black text-sm text-left">{c.name}{c.isMe && <span className="text-gray-500"> (eu)</span>}</span>
                                </button>
                            ))}
                            {!showMoreConsultants && consultants.length > 7 && (
                                <button onClick={() => setShowMoreConsultants(true)} className="text-accent text-sm font-medium hover:underline w-full text-left p-2">Ver mais</button>
                            )}
                        </div>
                    </div>
                )}

                <div className="mb-6">
                    <h3 className="text-accent font-bold text-sm sm:text-base mb-3">Concluídas</h3>
                    <div className="space-y-2">
                        {COMPLETED_MENU.map((item) => (
                            <button key={item.slug} onClick={() => go(route("real-estate.process.completed", { status: item.slug }))} className={itemClass(currentCompleted === item.slug)}>
                                <CompletedIcon slug={item.slug} />
                                <span className="text-black text-sm">{item.label}{completed?.[item.slug] ? <span className="text-gray-500"> ({completed[item.slug]})</span> : null}</span>
                            </button>
                        ))}
                    </div>
                </div>
            </div>

            <div className={`hidden lg:block pt-4 border-t border-gray-200 flex-shrink-0 ${isMobile ? "p-4" : "p-4 sm:p-6"}`}>
                <button onClick={handleBack} className="text-primary font-bold text-base sm:text-lg hover:underline transition-colors">Voltar</button>
            </div>
        </div>
    );

    return (
        <>
            <div className={`lg:hidden fixed inset-0 z-40 transition-opacity duration-300 ${menuOpen ? "opacity-100 pointer-events-auto" : "opacity-0 pointer-events-none"}`}>
                <div className="fixed inset-0 bg-black/50" onClick={() => setMenuOpen(false)} />
                <div className={`absolute left-0 top-0 bottom-0 w-full bg-white shadow-xl flex flex-col transition-transform duration-300 ease-in-out ${menuOpen ? "translate-x-0" : "-translate-x-full"}`} onClick={(e) => e.stopPropagation()}>
                    <div className="p-4 flex justify-between items-center border-b flex-shrink-0">
                        <h2 className="text-primary font-bold text-lg">Processos de Imobiliário</h2>
                        <button onClick={() => setMenuOpen(false)} className="p-2 hover:bg-gray-100 rounded-lg" aria-label="Fechar menu"><FaClose className="w-5 h-5 text-gray-600" /></button>
                    </div>
                    <div className="flex-1 overflow-hidden">{content(true)}</div>
                </div>
            </div>

            {/* Cresce com o conteúdo; só quando não cabe no ecrã é que faz scroll —
                e faz-o na própria coluna, com a barra visível, em vez de num
                interior de altura fixa que escondia as «Concluídas». */}
            <aside className="hidden lg:block w-72 xl:w-80 flex-shrink-0 sticky top-24 self-start max-h-[calc(100vh-7rem)] overflow-y-auto">{content(false)}</aside>
        </>
    );
}

export default memo(SideMenu);
