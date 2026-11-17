import { router } from "@inertiajs/react";
import { memo, useEffect, useRef, useState } from "react";
import * as SheetPrimitive from "@radix-ui/react-dialog";
import { Sheet, SheetPortal, SheetOverlay, SheetTitle } from "@/Components/ui/sheet";
import { FaStar, FaTimes, FaExclamationTriangle, FaHourglassEnd, FaTimes as FaClose } from "react-icons/fa";
import { PersonIcon } from "@/Components/Icons";
import PriorityIcon from "./PriorityIcon";
import { PRIORITY_META, PRIORITY_ORDER, COMPLETED_MENU } from "@/lib/realEstateProcess";

/**
 * Ícones dos grupos «Concluídas» (XD: estrela, triângulo, X).
 *
 * Dois tamanhos, como o [[PriorityIcon]] ao lado:
 *
 * - **md** — o quadrado pequeno do menu lateral, à largura das outras linhas.
 * - **lg** — o quadrado PREENCHE o cartão, que é como os alvos do arrastar
 *   («Arrasta o cartão se quiseres alterar a prioridade ou o estado») e as
 *   prioridades do hub já se desenham: a cor é o cartão, não uma caixinha lá
 *   dentro. Um `md` esticado dentro de um cartão branco dava caixa dentro de
 *   caixa — e, no «Escriturados», um quadrado branco sobre um cartão branco,
 *   que se lia como um erro de renderização.
 *
 * O «Expirados» acompanha o preto dos outros estados de fecho, em vez do
 * cinzento que tinha: na secção do arrastar os três estados que fecham um
 * processo são todos pretos e é o ícone que os distingue.
 */
export function CompletedIcon({ slug, size = "md", className = "" }) {
    const meta = {
        escriturados: { Icon: FaStar, bg: "bg-white shadow-sm", fg: "text-accent-ink" },
        "nao-qualificados": { Icon: FaExclamationTriangle, bg: "bg-black", fg: "text-white" },
        recusados: { Icon: FaTimes, bg: "bg-black", fg: "text-white" },
        expirados: { Icon: FaHourglassEnd, bg: "bg-black", fg: "text-white" },
    }[slug] || { Icon: FaHourglassEnd, bg: "bg-black", fg: "text-white" };

    const { Icon, bg, fg } = meta;

    const box = size === "lg"
        ? "w-full aspect-square rounded-2xl"
        : "w-8 h-8 rounded-lg flex-shrink-0";
    const glyph = size === "lg" ? "w-10 h-10 md:w-12 md:h-12" : "w-4 h-4";

    return (
        <div className={`${box} ${bg} flex items-center justify-center ${className}`}>
            <Icon className={`${glyph} ${fg}`} />
        </div>
    );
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
    // LF-100369 B6/B4 — no telemóvel é uma folha lateral (Radix Dialog): nome,
    // Tab preso, Esc e clique fora fecham, o foco volta ao botão que a abriu.
    // Só existe abaixo de `lg`; se o ecrã crescer com ela aberta (rodar um
    // tablet), fecha-se, senão ficava um diálogo modal invisível a bloquear a página.
    useEffect(() => {
        if (!menuOpen || typeof window === "undefined" || !window.matchMedia) return undefined;
        const lg = window.matchMedia("(min-width: 1024px)");
        const onChange = () => { if (lg.matches) setMenuOpen(false); };
        onChange();
        lg.addEventListener?.("change", onChange);
        return () => lg.removeEventListener?.("change", onChange);
    }, [menuOpen]);
    const openerRef = useRef(null);
    const [showMoreConsultants, setShowMoreConsultants] = useState(false);

    const go = (url) => {
        setMenuOpen(false);
        setTimeout(() => router.visit(url), 50);
    };

    const handleBack = () => {
        setMenuOpen(false);
        onBack ? onBack() : router.visit(route("real-estate.processes"));
    };

    const itemClass = (active) => `w-full flex items-center gap-3 p-2 rounded-lg transition-colors ${active ? "bg-primary/10 border-2 border-primary" : "hover:bg-neutral-50"}`;

    // Função, não componente: ver a nota no ProcessManagementSideMenu (identidade da subárvore).
    const content = (isMobile) => (
        <div className={`flex flex-col ${isMobile ? "h-full" : "bg-white rounded-2xl shadow-sm"}`}>
            <div className={`flex-1 ${isMobile ? "p-4 overflow-y-auto" : "p-4 sm:p-6"}`}>
                {!isMobile && <h2 className="text-primary font-bold text-lg sm:text-xl mb-6">Processos</h2>}

                <div className="mb-6">
                    <h3 className="text-accent-ink font-bold text-sm sm:text-base mb-3">Por prioridade</h3>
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
                    <h3 className="text-accent-ink font-bold text-sm sm:text-base mb-3">Por etapa</h3>
                    <div className="space-y-2">
                        {stages.map((stage) => (
                            <button key={stage.label} onClick={() => go(route("real-estate.process.stage", { stage: encodeURIComponent(stage.label) }))} className={itemClass(currentStage === stage.label)}>
                                <span className="bg-accent text-accent-foreground text-xs font-bold w-8 h-8 rounded-lg flex items-center justify-center flex-shrink-0">{stage.count}</span>
                                <span className={`text-black text-sm text-left ${currentStage === stage.label ? "font-bold" : ""}`}>{stage.label}</span>
                            </button>
                        ))}
                    </div>
                </div>

                {showConsultants && (
                    <div className="mb-6">
                        <h3 className="text-accent-ink font-bold text-sm sm:text-base mb-3">Por consultor</h3>
                        <div className="space-y-2">
                            {consultants.length === 0 && <p className="text-neutral-600 text-sm px-2 py-1">Sem processos ativos</p>}
                            {consultants.slice(0, showMoreConsultants ? consultants.length : 7).map((c) => (
                                <button key={c.id} onClick={() => go(route("real-estate.process.consultant", { userId: c.id }))} className={itemClass(currentConsultantId === c.id)}>
                                    <div className="bg-primary rounded-lg w-8 h-8 flex items-center justify-center flex-shrink-0"><PersonIcon className="w-5 h-5 text-white" /></div>
                                    <span className="text-black text-sm text-left">{c.name}{c.isMe && <span className="text-neutral-600"> (eu)</span>}</span>
                                </button>
                            ))}
                            {!showMoreConsultants && consultants.length > 7 && (
                                <button onClick={() => setShowMoreConsultants(true)} className="text-accent-ink text-sm font-medium hover:underline w-full text-left p-2">Ver mais</button>
                            )}
                        </div>
                    </div>
                )}

                <div className="mb-6">
                    <h3 className="text-accent-ink font-bold text-sm sm:text-base mb-3">Concluídas</h3>
                    <div className="space-y-2">
                        {COMPLETED_MENU.map((item) => (
                            <button key={item.slug} onClick={() => go(route("real-estate.process.completed", { status: item.slug }))} className={itemClass(currentCompleted === item.slug)}>
                                <CompletedIcon slug={item.slug} />
                                <span className="text-black text-sm">{item.label}{completed?.[item.slug] ? <span className="text-neutral-600"> ({completed[item.slug]})</span> : null}</span>
                            </button>
                        ))}
                    </div>
                </div>
            </div>

            <div className={`hidden lg:block pt-4 border-t border-neutral-100 flex-shrink-0 ${isMobile ? "p-4" : "p-4 sm:p-6"}`}>
                <button onClick={handleBack} className="text-primary font-bold text-base sm:text-lg hover:underline transition-colors">Voltar</button>
            </div>
        </div>
    );

    return (
        <>
            <Sheet open={menuOpen} onOpenChange={setMenuOpen}>
                <SheetPortal>
                    <SheetOverlay className="lg:hidden z-40 bg-neutral-900/50 motion-reduce:animate-none" />
                    <SheetPrimitive.Content
                        aria-describedby={undefined}
                        onOpenAutoFocus={() => { openerRef.current = document.activeElement; }}
                        onCloseAutoFocus={(e) => {
                            // Sem <DialogTrigger> o Radix mandava o foco para o <body>:
                            // devolve-o a quem abriu (o botão do menu / a miniatura).
                            const el = openerRef.current;
                            if (el && el.isConnected && typeof el.focus === "function") { e.preventDefault(); el.focus(); }
                        }}
                        className="lg:hidden fixed inset-y-0 left-0 z-40 w-full bg-white shadow-lg flex flex-col focus:outline-none motion-reduce:animate-none data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:duration-300 data-[state=open]:duration-300 data-[state=closed]:slide-out-to-left data-[state=open]:slide-in-from-left"
                    >
                        <div className="p-4 flex justify-between items-center border-b border-neutral-200 flex-shrink-0">
                            <SheetTitle className="text-primary font-bold text-lg">Processos de Imobiliário</SheetTitle>
                            <button type="button" onClick={() => setMenuOpen(false)} className="p-3 hover:bg-neutral-100 rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-accent" aria-label="Fechar menu"><FaClose className="w-5 h-5 text-neutral-700" /></button>
                        </div>
                        <div className="flex-1 overflow-hidden">{content(true)}</div>
                    </SheetPrimitive.Content>
                </SheetPortal>
            </Sheet>

            {/* Cresce com o conteúdo; só quando não cabe no ecrã é que faz scroll —
                e faz-o na própria coluna, com a barra visível, em vez de num
                interior de altura fixa que escondia as «Concluídas». */}
            <aside className="hidden lg:block w-72 xl:w-80 flex-shrink-0 sticky top-24 self-start max-h-[calc(100vh-7rem)] overflow-y-auto">{content(false)}</aside>
        </>
    );
}

export default memo(SideMenu);
