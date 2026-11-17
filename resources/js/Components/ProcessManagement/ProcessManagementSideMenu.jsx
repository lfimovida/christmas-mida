import { router } from "@inertiajs/react";
import { PersonIcon } from "@/Components/Icons";
// LF-1374 — cada navegação interna leva consigo o estreitamento do URL atual.
import { creditRoute } from "@/lib/creditListScope";
import { FaStar, FaTimes, FaExclamationTriangle, FaBan } from "react-icons/fa";
import { useState, useEffect, useRef, memo, useMemo } from "react";
import { FaTimes as FaClose } from "react-icons/fa";
import * as SheetPrimitive from "@radix-ui/react-dialog";
import { Sheet, SheetPortal, SheetOverlay, SheetTitle } from "@/Components/ui/sheet";

// Priority Icon Components
function PriorityHighIcon({ className = "" }) {
    return (
        <div className={`bg-primary rounded-lg p-2 flex flex-col items-center justify-center gap-1 ${className}`}>
            <div className="w-5 h-1 bg-white rounded-lg"></div>
            <div className="w-4 h-1 bg-white rounded-lg"></div>
            <div className="w-3 h-1 bg-white rounded-lg"></div>
        </div>
    );
}

function PriorityMediumIcon({ className = "" }) {
    return (
        <div className={`bg-primary rounded-lg p-2 flex flex-col items-center justify-center gap-1 ${className}`}>
            <div className="w-5 h-1 bg-white/50 rounded-lg"></div>
            <div className="w-4 h-1 bg-white rounded-lg"></div>
            <div className="w-3 h-1 bg-white rounded-lg"></div>
        </div>
    );
}

function PriorityLowIcon({ className = "" }) {
    return (
        <div className={`bg-primary rounded-lg p-2 flex flex-col items-center justify-center gap-1 ${className}`}>
            <div className="w-5 h-1 bg-white/50 rounded-lg"></div>
            <div className="w-4 h-1 bg-white/50 rounded-lg"></div>
            <div className="w-3 h-1 bg-white rounded-lg"></div>
        </div>
    );
}

// Completed Status Icon Components
function EscrituradosIcon({ className = "" }) {
    return <FaStar className={`w-6 h-6 text-accent-ink ${className}`} />;
}

function DescontinuadosIcon({ className = "" }) {
    return <FaTimes className={`w-6 h-6 text-accent-ink ${className}`} />;
}

function CanceladosIcon({ className = "" }) {
    return (
        <div className={`relative flex items-center justify-center ${className}`}>
            <FaExclamationTriangle className="w-6 h-6 text-accent-ink" />
            <span className="absolute text-white font-bold text-xs leading-none">
                !
            </span>
        </div>
    );
}

function RecusadosRgpdIcon({ className = "" }) {
    return <FaBan className={`w-6 h-6 text-warning ${className}`} />;
}

/**
 * ProcessManagementSideMenu Component
 *
 * Component optimized with React.memo to prevent unnecessary re-renders.
 * See arePropsEqual() function below for details on the comparison logic.
 *
 * Computed values are memoized with useMemo to avoid unnecessary recalculations.
 */
function ProcessManagementSideMenu({
    stages = null,
    issuers = null,
    currentPriority = null,
    currentStage = null,
    currentCompleted = null,
    currentIssuerId = null,
    creditManagers = null,
    currentCreditManagerId = null,
    unassignedCount = 0,
    currentUnassigned = false,
    onBack,
    isMobileMenuOpen = false,
    setIsMobileMenuOpen = null,
    showIssuers = true,
    showCreditManagers = false
}) {
    const [internalMobileMenuOpen, setInternalMobileMenuOpen] = useState(false);
    const menuOpen = setIsMobileMenuOpen ? isMobileMenuOpen : internalMobileMenuOpen;
    const setMenuOpen = setIsMobileMenuOpen || setInternalMobileMenuOpen;
    // LF-100369 B4 — o menu do telemóvel é uma folha lateral (Radix Dialog):
    // nome, Tab preso, Esc e clique fora fecham, o foco volta ao botão que o
    // abriu. Só existe abaixo de `lg`; se o ecrã crescer com ele aberto (rodar um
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
    const [showMorePriority, setShowMorePriority] = useState(false);
    const [showMoreStage, setShowMoreStage] = useState(false);
    const [showMoreIssuer, setShowMoreIssuer] = useState(false);
    const [showMoreCreditManager, setShowMoreCreditManager] = useState(false);
    const [showMoreCompleted, setShowMoreCompleted] = useState(false);

    // Refs for selected items to enable auto-scroll
    const priorityRef = useRef(null);
    const stageRef = useRef(null);
    const completedRef = useRef(null);
    const issuerRef = useRef(null);
    const creditManagerRef = useRef(null);
    const scrollContainerRef = useRef(null);
    // Última seleção para que se rolou — ver o efeito de auto-scroll abaixo.
    const lastScrollKeyRef = useRef(null);

    // Fallback data — only used if the backend doesn't pass stages. The
    // controller now always sends data (and already filters out "Novo" /
    // "RGPD Submetido" when their count is 0), so this fallback should never
    // render in practice. We omit those two here too to stay consistent.
    const defaultStages = [
        { number: 0, label: "RGPD enviado" },
        { number: 0, label: "Documentos requisitados" },
        { number: 0, label: "Documentos em validação" },
        { number: 0, label: "Documentos Aprovados" },
        { number: 0, label: "Simulação banco" },
        { number: 0, label: "Simulação de Bancos Enviada" },
        { number: 0, label: "Banco Selecionado" },
        { number: 0, label: "Crédito Aprovado" },
        { number: 0, label: "Escrituras Agendada" },
    ];

    const defaultIssuers = [];

    // Memoize computed values to prevent recalculation on every render
    const stagesData = useMemo(() => stages && stages.length > 0 ? stages : defaultStages, [stages]);
    const issuersData = useMemo(() => issuers && issuers.length > 0 ? issuers : defaultIssuers, [issuers]);
    const creditManagersData = useMemo(() => creditManagers && creditManagers.length > 0 ? creditManagers : [], [creditManagers]);

    const priorities = useMemo(() => [
        { value: "alta", label: "Alta", Icon: PriorityHighIcon },
        { value: "media", label: "Média", Icon: PriorityMediumIcon },
        { value: "baixa", label: "Baixa", Icon: PriorityLowIcon },
    ], []);

    const completedItems = useMemo(() => [
        { value: "escriturados", label: "Escriturados", Icon: EscrituradosIcon },
        { value: "descontinuados", label: "Descontinuados", Icon: DescontinuadosIcon },
        { value: "cancelados", label: "Cancelados", Icon: CanceladosIcon },
        { value: "recusados-rgpd", label: "Recusados RGPD", Icon: RecusadosRgpdIcon },
    ], []);

    // A etapa marcada passou a ser a etapa DO PROCESSO aberto (LF-1087), e pode
    // estar escondida atrás do "Ver mais": com "Novo" e "RGPD Submetido" fora da
    // lista, "Crédito Aprovado" e "Escrituras Agendada" caem depois dos
    // primeiros 7. Expandir não pode depender de esta ser a secção que ganha o
    // auto-scroll abaixo — entrando num processo a partir de "Por prioridade",
    // quem ganha o scroll é a prioridade, e a etapa ficaria marcada num sítio que
    // não se vê. Daí ser um efeito à parte.
    useEffect(() => {
        if (!currentStage || showMoreStage) return;
        if (stagesData.findIndex((s) => s.label === currentStage) >= 7) {
            setShowMoreStage(true);
        }
    }, [currentStage, stagesData, showMoreStage]);

    // Auto-scroll to selected item when it changes
    useEffect(() => {
        // Only run auto-scroll if menu is open (for mobile) or always for desktop
        // For desktop, the menu is always visible, so we can always scroll
        // For mobile, only scroll if the menu is actually open
        const isDesktop = window.innerWidth >= 1024;
        if (!isDesktop && !menuOpen) {
            return; // Don't scroll if mobile menu is closed
        }

        // "When it changes" tem de querer dizer mesmo isso (LF-1087). As
        // contagens deste menu passaram a atualizar-se sozinhas em fundo, e como
        // `stagesData` está nas dependências, qualquer processo visível que se
        // mexa — em qualquer lado — voltava a correr este efeito e re-centrava o
        // menu por baixo de quem estava a ler. O destino do scroll é a SELEÇÃO,
        // não os dados: se ela não mudou, não há para onde rolar.
        const scrollKey = [
            currentPriority, currentStage, currentCompleted, currentIssuerId, currentCreditManagerId,
            menuOpen, showMorePriority, showMoreStage, showMoreCompleted, showMoreIssuer, showMoreCreditManager,
        ].join('|');
        const scrollKeyUnchanged = lastScrollKeyRef.current === scrollKey;
        lastScrollKeyRef.current = scrollKey;

        let selectedRef = null;
        let shouldExpand = false;

        if (currentPriority) {
            selectedRef = priorityRef;
            // Check if selected priority is beyond the initial 7 items
            const selectedIndex = priorities.findIndex(p => p.value === currentPriority);
            if (selectedIndex >= 7 && !showMorePriority) {
                setShowMorePriority(true);
                shouldExpand = true;
            }
        } else if (currentStage) {
            selectedRef = stageRef;
            // Check if selected stage is beyond the initial 7 items
            const selectedIndex = stagesData.findIndex(s => s.label === currentStage);
            if (selectedIndex >= 7 && !showMoreStage) {
                setShowMoreStage(true);
                shouldExpand = true;
            }
        } else if (currentCompleted) {
            selectedRef = completedRef;
            // Check if selected completed item is beyond the initial 7 items
            const selectedIndex = completedItems.findIndex(c => c.value === currentCompleted);
            if (selectedIndex >= 7 && !showMoreCompleted) {
                setShowMoreCompleted(true);
                shouldExpand = true;
            }
        } else if (currentIssuerId) {
            selectedRef = issuerRef;
            // Check if selected issuer is beyond the initial 7 items
            const selectedIndex = issuersData.findIndex(i => i.id === currentIssuerId);
            if (selectedIndex >= 7 && !showMoreIssuer) {
                setShowMoreIssuer(true);
                shouldExpand = true;
            }
        } else if (currentCreditManagerId) {
            selectedRef = creditManagerRef;
            // Check if selected credit manager is beyond the initial 7 items
            const selectedIndex = creditManagersData.findIndex(gc => gc.id === currentCreditManagerId);
            if (selectedIndex >= 7 && !showMoreCreditManager) {
                setShowMoreCreditManager(true);
                shouldExpand = true;
            }
        }

        // If we expanded a section, wait a bit longer for DOM to update
        const delay = shouldExpand ? 200 : 100;

        // Só os `setShowMore*` acima é que têm de correr sempre (são idempotentes
        // e mantêm a etapa marcada visível). Rolar, não: sem seleção nova seria
        // roubar o scroll à utilizadora.
        if (scrollKeyUnchanged && !shouldExpand) {
            return;
        }

        if (selectedRef?.current && scrollContainerRef.current) {
            const timeoutId = setTimeout(() => {
                const container = scrollContainerRef.current;
                const element = selectedRef.current;

                // Double-check that elements still exist and menu is still open (for mobile)
                if (!container || !element) return;
                if (!isDesktop && !menuOpen) return;

                // Calculate the position relative to the container
                const containerRect = container.getBoundingClientRect();
                const elementRect = element.getBoundingClientRect();

                // Only proceed if container is actually visible
                if (containerRect.width === 0 || containerRect.height === 0) return;

                // Calculate the scroll position needed to center the element
                const scrollTop = container.scrollTop;
                const elementTop = elementRect.top - containerRect.top + scrollTop;
                const containerHeight = container.clientHeight;
                const elementHeight = elementRect.height;

                // Center the element vertically in the container
                const targetScrollTop = elementTop - (containerHeight / 2) + (elementHeight / 2);

                // Smooth scroll only within the container
                container.scrollTo({
                    top: targetScrollTop,
                    behavior: 'smooth'
                });
            }, delay);

            // Cleanup timeout on unmount or dependency change
            return () => clearTimeout(timeoutId);
        }
    }, [currentPriority, currentStage, currentCompleted, currentIssuerId, currentCreditManagerId, showMorePriority, showMoreStage, showMoreIssuer, showMoreCreditManager, showMoreCompleted, priorities, stagesData, completedItems, issuersData, creditManagersData, menuOpen]);

    const handlePriorityClick = (priority) => {
        // Close menu first to prevent any scroll issues
        setMenuOpen(false);
        // Small delay to ensure menu closes before navigation
        setTimeout(() => {
            router.visit(creditRoute('process.priority', { priority }));
        }, 50);
    };

    const handleStageClick = (stageLabel) => {
        // Close menu first to prevent any scroll issues
        setMenuOpen(false);
        // URL encode the stage name to handle spaces and special characters
        const encodedStage = encodeURIComponent(stageLabel);
        // Small delay to ensure menu closes before navigation
        setTimeout(() => {
            router.visit(creditRoute('process.stage', { stage: encodedStage }));
        }, 50);
    };

    const handleCompletedClick = (completedStatus) => {
        // Close menu first to prevent any scroll issues
        setMenuOpen(false);
        // Small delay to ensure menu closes before navigation
        setTimeout(() => {
            router.visit(creditRoute('process.completed', { status: completedStatus }));
        }, 50);
    };

    const handleIssuerClick = (issuerId) => {
        // Close menu first to prevent any scroll issues
        setMenuOpen(false);
        // Small delay to ensure menu closes before navigation
        setTimeout(() => {
            router.visit(creditRoute('process.issuer', { issuerId }));
        }, 50);
    };

    const handleUnassignedClick = () => {
        // Close menu first to prevent any scroll issues
        setMenuOpen(false);
        // Small delay to ensure menu closes before navigation
        setTimeout(() => {
            router.visit(creditRoute('process.credit-manager.unassigned'));
        }, 50);
    };

    const handleCreditManagerClick = (gcId) => {
        // Close menu first to prevent any scroll issues
        setMenuOpen(false);
        // Small delay to ensure menu closes before navigation
        setTimeout(() => {
            router.visit(creditRoute('process.credit-manager', { gcId }));
        }, 50);
    };

    const handleBack = () => {
        if (onBack) {
            onBack();
        } else {
            router.visit(creditRoute('processes'));
        }
        setMenuOpen(false);
    };

    // NÃO transformar isto num componente usado como <MenuContent/>: sendo
    // declarado aqui dentro, a sua identidade muda a cada render, o React trata-o
    // como outro TIPO de componente e desmonta/remonta a árvore toda do menu —
    // levando com ela a posição de scroll da utilizadora. Enquanto o menu quase
    // nunca re-renderizava dentro de um processo isto não se via; com as
    // contagens a atualizarem-se sozinhas (LF-1087), passou a ver-se a cada
    // mexida em qualquer processo visível. Chamado como função, o JSX que devolve
    // pertence a este componente e a subárvore mantém a identidade.
    const MenuContent = ({ isMobile = false }) => (
        <div className={`flex flex-col ${isMobile ? 'h-full' : 'max-h-[calc(100vh-8rem)] bg-white rounded-2xl shadow-sm'}`}>
            {/* Scrollable Content */}
            <div ref={scrollContainerRef} className={`flex-1 overflow-y-auto ${isMobile ? 'p-4' : 'p-4 sm:p-6'}`}>
                {/* Title - Only show on desktop */}
                {!isMobile && (
                    <h2 className="text-primary font-bold text-lg sm:text-xl mb-6">
                        Processos de Crédito
                    </h2>
                )}

                {/* Processes still awaiting a Gestor(a) de Crédito — first in the menu,
                    above every "browse by ..." section, because it is the only entry
                    that asks for a decision rather than offering a way to look around.
                    Mirrors the banner on the index page: present only when there is
                    something to triage, absent otherwise, so the menu never reorders
                    itself — either it is at the top, or it is not there at all.

                    The heading names the missing thing rather than saying "por
                    atribuir": processes also get a Responsável assigned, so an
                    unqualified "atribuir" is ambiguous about which one is outstanding. */}
                {showCreditManagers && unassignedCount > 0 && (
                    <div className="mb-6">
                        <h3 className="text-accent-ink font-bold text-sm sm:text-base mb-3 uppercase">
                            Sem Gestor(a) de Crédito
                        </h3>
                        {/* In this menu a border means "selected" — every other section
                            uses border-2 border-primary for the active item and nothing
                            otherwise. So the resting state here is fill-only: it still
                            stands out as a warning, without borrowing the vocabulary of
                            selection and competing with the genuinely active entry. */}
                        <button
                            onClick={handleUnassignedClick}
                            className={`w-full flex items-center gap-3 p-2 rounded-lg transition-colors ${
                                currentUnassigned
                                    ? 'bg-warning/20 border-2 border-primary'
                                    : 'bg-warning/10 hover:bg-warning/20'
                            }`}
                        >
                            <div className="bg-warning rounded-lg w-8 h-8 flex items-center justify-center flex-shrink-0">
                                <FaExclamationTriangle className="w-4 h-4 text-white" />
                            </div>
                            <span className="text-black text-sm text-left font-bold">
                                Processos sem gestora
                                <span className="ml-1 text-warning">({unassignedCount})</span>
                            </span>
                        </button>
                    </div>
                )}

                {/* Por Prioridade */}
                <div className="mb-6">
                    <h3 className="text-accent-ink font-bold text-sm sm:text-base mb-3 uppercase">
                        Por prioridade
                    </h3>
                    <div className="space-y-2">
                        {priorities.slice(0, showMorePriority ? priorities.length : 7).map((priority) => (
                            <button
                                key={priority.value}
                                ref={currentPriority === priority.value ? priorityRef : null}
                                onClick={() => handlePriorityClick(priority.value)}
                                className={`w-full flex items-center gap-3 p-2 rounded-lg transition-colors ${
                                    currentPriority === priority.value
                                        ? 'bg-primary/10 border-2 border-primary'
                                        : 'hover:bg-neutral-50'
                                }`}
                            >
                                <priority.Icon className="w-8 h-8 flex-shrink-0" />
                                <span className="text-black text-sm">{priority.label}</span>
                            </button>
                        ))}
                        {!showMorePriority && priorities.length > 7 && (
                            <button
                                onClick={() => setShowMorePriority(true)}
                                className="text-primary text-sm font-medium hover:underline w-full text-left p-2"
                            >
                                Ver mais
                            </button>
                        )}
                    </div>
                </div>

                {/* Por Etapa */}
                <div className="mb-6">
                    <h3 className="text-accent-ink font-bold text-sm sm:text-base mb-3 uppercase">
                        Por etapa
                    </h3>
                    <div className="space-y-2">
                        {stagesData.slice(0, showMoreStage ? stagesData.length : 7).map((stage, index) => (
                            <button
                                key={index}
                                ref={currentStage === stage.label ? stageRef : null}
                                onClick={() => handleStageClick(stage.label)}
                                className={`w-full flex items-center gap-3 p-2 rounded-lg transition-colors ${
                                    currentStage === stage.label
                                        ? 'bg-primary/10 border-2 border-primary'
                                        : 'hover:bg-neutral-50'
                                }`}
                            >
                                <span className="bg-primary text-white text-xs font-bold w-8 h-8 rounded-lg flex items-center justify-center flex-shrink-0">
                                    {stage.number}
                                </span>
                                <span className="text-black text-sm text-left">{stage.label}</span>
                            </button>
                        ))}
                        {!showMoreStage && stagesData.length > 7 && (
                            <button
                                onClick={() => setShowMoreStage(true)}
                                className="text-primary text-sm font-medium hover:underline w-full text-left p-2"
                            >
                                Ver mais
                            </button>
                        )}
                    </div>
                </div>

                {/* Por Consultor — quem tem o processo em mãos (o Responsável,
                    ou quem o submeteu quando ainda não há responsável definido).
                    Escondido para Consultores, que só veem os seus. */}
                {showIssuers && (
                    <div className="mb-6">
                        <h3 className="text-accent-ink font-bold text-sm sm:text-base mb-3 uppercase">
                            Por Consultor
                        </h3>
                        <div className="space-y-2">
                            {issuersData.slice(0, showMoreIssuer ? issuersData.length : 7).map((issuer) => (
                                <button
                                    key={issuer.id}
                                    ref={currentIssuerId === issuer.id ? issuerRef : null}
                                    onClick={() => handleIssuerClick(issuer.id)}
                                    className={`w-full flex items-center gap-3 p-2 rounded-lg transition-colors ${
                                        currentIssuerId === issuer.id
                                            ? 'bg-primary/10 border-2 border-primary'
                                            : 'hover:bg-neutral-50'
                                    }`}
                                >
                                    <div className="bg-primary rounded-lg w-8 h-8 flex items-center justify-center flex-shrink-0">
                                        <PersonIcon className="w-5 h-5 text-white" />
                                    </div>
                                    <span className="text-black text-sm text-left">
                                        {issuer.name}{issuer.isMe && <span className="text-neutral-600"> (eu)</span>}
                                    </span>
                                </button>
                            ))}
                            {!showMoreIssuer && issuersData.length > 7 && (
                                <button
                                    onClick={() => setShowMoreIssuer(true)}
                                    className="text-primary text-sm font-medium hover:underline w-full text-left p-2"
                                >
                                    Ver mais
                                </button>
                            )}
                        </div>
                    </div>
                )}


                {/* Por Gestor(a) de Crédito (LF-148) — CEO and Super Gestor(a) only */}
                {showCreditManagers && (
                    <div className="mb-6">
                        <h3 className="text-accent-ink font-bold text-sm sm:text-base mb-3 uppercase">
                            Por Gestor(a) de Crédito
                        </h3>
                        <div className="space-y-2">
                            {creditManagersData.length === 0 && (
                                <p className="text-neutral-600 text-sm px-2 py-1">Nenhum processo delegado</p>
                            )}
                            {creditManagersData.slice(0, showMoreCreditManager ? creditManagersData.length : 7).map((gc) => (
                                <button
                                    key={gc.id}
                                    ref={currentCreditManagerId === gc.id ? creditManagerRef : null}
                                    onClick={() => handleCreditManagerClick(gc.id)}
                                    className={`w-full flex items-center gap-3 p-2 rounded-lg transition-colors ${
                                        currentCreditManagerId === gc.id
                                            ? 'bg-primary/10 border-2 border-primary'
                                            : 'hover:bg-neutral-50'
                                    }`}
                                >
                                    <div className={`rounded-lg w-8 h-8 flex items-center justify-center flex-shrink-0 ${gc.isSuper ? 'bg-neutral-400' : 'bg-primary'}`}>
                                        <PersonIcon className="w-5 h-5 text-white" />
                                    </div>
                                    <span className="text-black text-sm text-left">
                                        {gc.name}{gc.isMe && <span className="text-neutral-600"> (eu)</span>}
                                        {gc.isSuper && (
                                            <span className="block text-neutral-600 text-xs">Super Gestor(a) de Crédito</span>
                                        )}
                                    </span>
                                </button>
                            ))}
                            {!showMoreCreditManager && creditManagersData.length > 7 && (
                                <button
                                    onClick={() => setShowMoreCreditManager(true)}
                                    className="text-primary text-sm font-medium hover:underline w-full text-left p-2"
                                >
                                    Ver mais
                                </button>
                            )}
                        </div>
                    </div>
                )}

                {/* CONCLUÍDOS */}
                <div className="mb-6">
                    <h3 className="text-accent-ink font-bold text-sm sm:text-base mb-3 uppercase">
                        CONCLUÍDOS
                    </h3>
                    <div className="space-y-2">
                        {completedItems.slice(0, showMoreCompleted ? completedItems.length : 7).map((item) => (
                            <button
                                key={item.value}
                                ref={currentCompleted === item.value ? completedRef : null}
                                onClick={() => handleCompletedClick(item.value)}
                                className={`w-full flex items-center gap-3 p-2 rounded-lg transition-colors ${
                                    currentCompleted === item.value
                                        ? 'bg-primary/10 border-2 border-primary'
                                        : 'hover:bg-neutral-50'
                                }`}
                            >
                                <item.Icon />
                                <span className="text-black text-sm">{item.label}</span>
                            </button>
                        ))}
                        {!showMoreCompleted && completedItems.length > 7 && (
                            <button
                                onClick={() => setShowMoreCompleted(true)}
                                className="text-primary text-sm font-medium hover:underline w-full text-left p-2"
                            >
                                Ver mais
                            </button>
                        )}
                    </div>
                </div>
            </div>

            {/* Voltar Button - Only visible on desktop */}
            <div className={`hidden lg:block pt-4 border-t border-neutral-100 flex-shrink-0 ${isMobile ? 'p-4' : 'p-4 sm:p-6'}`}>
                <button
                    onClick={handleBack}
                    className="text-primary font-bold text-base sm:text-lg hover:underline transition-colors"
                >
                    Voltar
                </button>
            </div>
        </div>
    );

    return (
        <>
            {/* Mobile Menu Button - Will be rendered by parent component */}

            {/* Mobile Menu — folha lateral (ver o efeito lá em cima). Só se
                monta aberta; o painel de secretária abaixo não muda. */}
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
                            <SheetTitle className="text-primary font-bold text-lg">Processos de Crédito</SheetTitle>
                            <button
                                type="button"
                                onClick={() => setMenuOpen(false)}
                                aria-label="Fechar menu"
                                className="p-3 hover:bg-neutral-100 rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                            >
                                <FaClose className="w-5 h-5 text-neutral-700" />
                            </button>
                        </div>
                        <div className="flex-1 overflow-hidden">
                            {MenuContent({ isMobile: true })}
                        </div>
                    </SheetPrimitive.Content>
                </SheetPortal>
            </Sheet>

            {/* Desktop Side Menu */}
            <aside className="hidden lg:block w-80 xl:w-96 flex-shrink-0 sticky top-24 self-start">
                {MenuContent({ isMobile: false })}
            </aside>
        </>
    );
}

/**
 * Custom comparison function for React.memo to prevent unnecessary re-renders.
 *
 * PROBLEM SOLVED:
 * The component was being re-rendered after every page event (clicks, drag, etc.),
 * even when relevant props didn't change. This caused:
 * - Unwanted auto-scroll
 * - Loss of scroll position
 * - Performance degradation
 *
 * SOLUTION:
 * We use React.memo with a custom comparison function that only allows
 * re-render when truly relevant props change:
 * - Selected item (currentPriority, currentStage, currentCompleted, currentIssuerId)
 * - Stages/issuers arrays (content comparison)
 * - Mobile menu state
 *
 * The component now only re-renders when:
 * 1. Navigation to a different page (selected item changes)
 * 2. Stages/issuers data actually changes
 * 3. Mobile menu state changes
 *
 * Does NOT re-render when:
 * - Event listeners are triggered on the page
 * - Drag and drop occurs
 * - Other events that don't affect relevant props
 *
 * @param {Object} prevProps - Previous props
 * @param {Object} nextProps - New props
 * @returns {boolean} true if props are equal (skip re-render), false if different (re-render)
 */
function arePropsEqual(prevProps, nextProps) {
    // Check if selected items changed (these should trigger re-render)
    if (prevProps.currentPriority !== nextProps.currentPriority) return false;
    if (prevProps.currentStage !== nextProps.currentStage) return false;
    if (prevProps.currentCompleted !== nextProps.currentCompleted) return false;
    if (prevProps.currentIssuerId !== nextProps.currentIssuerId) return false;
    if (prevProps.currentCreditManagerId !== nextProps.currentCreditManagerId) return false;
    if (prevProps.showCreditManagers !== nextProps.showCreditManagers) return false;
    if (prevProps.currentUnassigned !== nextProps.currentUnassigned) return false;
    if (prevProps.unassignedCount !== nextProps.unassignedCount) return false;

    // Check if mobile menu state changed
    if (prevProps.isMobileMenuOpen !== nextProps.isMobileMenuOpen) return false;

    // Check if stages array changed (compare by reference and length)
    if (prevProps.stages !== nextProps.stages) {
        // If both are null/undefined, they're equal
        if (!prevProps.stages && !nextProps.stages) {
            // Continue checking
        } else if (!prevProps.stages || !nextProps.stages) {
            return false; // One is null, other isn't
        } else if (prevProps.stages.length !== nextProps.stages.length) {
            return false; // Different lengths
        } else {
            // Check if any stage label changed
            for (let i = 0; i < prevProps.stages.length; i++) {
                if (prevProps.stages[i]?.label !== nextProps.stages[i]?.label ||
                    prevProps.stages[i]?.number !== nextProps.stages[i]?.number) {
                    return false;
                }
            }
        }
    }

    // Check if issuers array changed
    if (prevProps.issuers !== nextProps.issuers) {
        // If both are null/undefined, they're equal
        if (!prevProps.issuers && !nextProps.issuers) {
            // Continue checking
        } else if (!prevProps.issuers || !nextProps.issuers) {
            return false; // One is null, other isn't
        } else if (prevProps.issuers.length !== nextProps.issuers.length) {
            return false; // Different lengths
        } else {
            // Check if any issuer changed
            for (let i = 0; i < prevProps.issuers.length; i++) {
                if (prevProps.issuers[i]?.id !== nextProps.issuers[i]?.id ||
                    prevProps.issuers[i]?.name !== nextProps.issuers[i]?.name) {
                    return false;
                }
            }
        }
    }

    // Check if creditManagers array changed
    if (prevProps.creditManagers !== nextProps.creditManagers) {
        // If both are null/undefined, they're equal
        if (!prevProps.creditManagers && !nextProps.creditManagers) {
            // Continue checking
        } else if (!prevProps.creditManagers || !nextProps.creditManagers) {
            return false; // One is null, other isn't
        } else if (prevProps.creditManagers.length !== nextProps.creditManagers.length) {
            return false; // Different lengths
        } else {
            // Check if any credit manager changed
            for (let i = 0; i < prevProps.creditManagers.length; i++) {
                if (prevProps.creditManagers[i]?.id !== nextProps.creditManagers[i]?.id ||
                    prevProps.creditManagers[i]?.name !== nextProps.creditManagers[i]?.name) {
                    return false;
                }
            }
        }
    }

    // Check if setIsMobileMenuOpen function reference changed
    if (prevProps.setIsMobileMenuOpen !== nextProps.setIsMobileMenuOpen) return false;

    // Check if onBack function reference changed
    if (prevProps.onBack !== nextProps.onBack) return false;

    // All important props are equal, skip re-render
    return true;
}

export default memo(ProcessManagementSideMenu, arePropsEqual);

