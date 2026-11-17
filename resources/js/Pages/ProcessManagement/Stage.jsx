import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router } from "@inertiajs/react";
import SearchInput from "@/Components/SearchInput";
import { PersonIcon } from "@/Components/Icons";
import CancelReasonModal from "@/Components/ProcessManagement/CancelReasonModal";
import { useState, useEffect, useRef } from "react";
import { FaBars, FaArrowsAlt, FaArrowLeft, FaEllipsisV, FaStar, FaTimes, FaExclamationTriangle } from "react-icons/fa";
import ProcessManagementSideMenu from "@/Components/ProcessManagement/ProcessManagementSideMenu";
import DropZone from "@/Components/ProcessManagement/DropZone";
import SortSelect, { sortConsultants } from "@/Components/ProcessManagement/SortSelect";
import ActiveListFilters from "@/Components/ProcessManagement/ActiveListFilters";
import { handleToast } from "@/Components/toast";
// LF-1374 — a navegação da área de crédito leva consigo o estreitamento do URL atual.
import { creditRoute } from "@/lib/creditListScope";
import { isLeavingFinalStage, leaveFinalStageMessage } from '@/Utils/finalStages';
import { pressable, PRESSABLE_FOCUS } from "@/lib/pressable";

// Priority Icon Components for Cards
function PriorityHighIconCard({ className = "" }) {
    return (
        <div className={`bg-primary rounded-lg p-2 flex flex-col items-center justify-center gap-1 ${className}`}>
            <div className="w-5 h-1 bg-white rounded-lg"></div>
            <div className="w-4 h-1 bg-white rounded-lg"></div>
            <div className="w-3 h-1 bg-white rounded-lg"></div>
        </div>
    );
}

function PriorityMediumIconCard({ className = "" }) {
    return (
        <div className={`bg-primary rounded-lg p-2 flex flex-col items-center justify-center gap-1 ${className}`}>
            <div className="w-5 h-1 bg-white/50 rounded-lg"></div>
            <div className="w-4 h-1 bg-white rounded-lg"></div>
            <div className="w-3 h-1 bg-white rounded-lg"></div>
        </div>
    );
}

function PriorityLowIconCard({ className = "" }) {
    return (
        <div className={`bg-primary rounded-lg p-2 flex flex-col items-center justify-center gap-1 ${className}`}>
            <div className="w-5 h-1 bg-white/50 rounded-lg"></div>
            <div className="w-4 h-1 bg-white/50 rounded-lg"></div>
            <div className="w-3 h-1 bg-white rounded-lg"></div>
        </div>
    );
}

// Icon components for mobile menu
function PriorityHighIconMenu({ className = "" }) {
    return (
        <div className={`bg-primary rounded-lg p-1.5 flex flex-col items-center justify-center gap-0.5 ${className}`}>
            <div className="w-3 h-0.5 bg-white rounded-lg"></div>
            <div className="w-2.5 h-0.5 bg-white rounded-lg"></div>
            <div className="w-2 h-0.5 bg-white rounded-lg"></div>
        </div>
    );
}

function PriorityMediumIconMenu({ className = "" }) {
    return (
        <div className={`bg-primary rounded-lg p-1.5 flex flex-col items-center justify-center gap-0.5 ${className}`}>
            <div className="w-3 h-0.5 bg-white/50 rounded-lg"></div>
            <div className="w-2.5 h-0.5 bg-white rounded-lg"></div>
            <div className="w-2 h-0.5 bg-white rounded-lg"></div>
        </div>
    );
}

function PriorityLowIconMenu({ className = "" }) {
    return (
        <div className={`bg-primary rounded-lg p-1.5 flex flex-col items-center justify-center gap-0.5 ${className}`}>
            <div className="w-3 h-0.5 bg-white/50 rounded-lg"></div>
            <div className="w-2.5 h-0.5 bg-white/50 rounded-lg"></div>
            <div className="w-2 h-0.5 bg-white rounded-lg"></div>
        </div>
    );
}

function EscrituradosIconMenu({ className = "" }) {
    return <FaStar className={`w-5 h-5 text-accent-ink ${className}`} />;
}

function DescontinuadosIconMenu({ className = "" }) {
    return <FaTimes className={`w-5 h-5 text-warning ${className}`} />;
}

function CanceladosIconMenu({ className = "" }) {
    return (
        <div className={`relative flex items-center justify-center ${className}`}>
            <FaExclamationTriangle className="w-5 h-5 text-warning" />
            <span className="absolute text-white font-bold text-xs leading-none">!</span>
        </div>
    );
}

// Consultant Card Component
function ConsultantCard({ consultant, onDragStart, onDragEnd, onMove, availableZones = [], canDrag = false }) {
    const [isDraggingLocal, setIsDraggingLocal] = useState(false);
    const [showMobileMenu, setShowMobileMenu] = useState(false);
    const [isMobile, setIsMobile] = useState(false);
    const [menuPosition, setMenuPosition] = useState({ top: 0, right: 0 });
    const [menuReady, setMenuReady] = useState(false);
    const menuRef = useRef(null);
    const buttonRef = useRef(null);

    // Detect if device is mobile/touch
    useEffect(() => {
        const checkMobile = () => {
            setIsMobile(window.innerWidth < 1024 || 'ontouchstart' in window);
        };
        checkMobile();
        window.addEventListener('resize', checkMobile);
        return () => window.removeEventListener('resize', checkMobile);
    }, []);

    // Update menu position on window resize when menu is open
    useEffect(() => {
        if (showMobileMenu && buttonRef.current) {
            const updatePosition = () => {
                if (buttonRef.current) {
                    const buttonRect = buttonRef.current.getBoundingClientRect();
                    setMenuPosition({
                        top: buttonRect.bottom + 8,
                        right: window.innerWidth - buttonRect.right
                    });
                }
            };

            window.addEventListener('resize', updatePosition);
            window.addEventListener('scroll', updatePosition, true);

            return () => {
                window.removeEventListener('resize', updatePosition);
                window.removeEventListener('scroll', updatePosition, true);
            };
        }
    }, [showMobileMenu]);

    // Close menu when clicking outside or scrolling
    useEffect(() => {
        const handleClickOutside = (event) => {
            // Don't close if clicking on the button (button handles its own toggle)
            if (buttonRef.current && buttonRef.current.contains(event.target)) {
                return;
            }
            // Close if clicking outside both button and menu
            if (menuRef.current && !menuRef.current.contains(event.target)) {
                setShowMobileMenu(false);
            }
        };

        const handleScroll = () => {
            setShowMobileMenu(false);
        };

        if (showMobileMenu) {
            // Use a small delay to let button click handler run first
            const timeoutId = setTimeout(() => {
                document.addEventListener('mousedown', handleClickOutside);
                document.addEventListener('touchstart', handleClickOutside);
            }, 0);
            window.addEventListener('scroll', handleScroll, true);

            return () => {
                clearTimeout(timeoutId);
                document.removeEventListener('mousedown', handleClickOutside);
                document.removeEventListener('touchstart', handleClickOutside);
                window.removeEventListener('scroll', handleScroll, true);
            };
        }
    }, [showMobileMenu]);

    const handleClick = (e) => {
        // Prevent navigation if we just finished dragging or if clicking menu
        if (isDraggingLocal || e.target.closest('.mobile-menu-container') || e.target.closest('.mobile-menu-dropdown')) {
            e.preventDefault();
            return;
        }
        // LF-1374 — a ida para o detalhe leva o estreitamento, senão o Voltar
        // lá de dentro não tem por onde o reconstruir e a volta cai no quadro
        // inteiro. `from`/`filter` já viajavam pela mesma razão: são a mesma
        // migalha de pão, uma para a PÁGINA e outra para as PESSOAS.
        router.visit(creditRoute('process.detail', {
            processId: consultant.processId,
            from: 'stage',
            filter: consultant.stage,
        }));
    };

    const handleMobileMenuClick = (e) => {
        e.stopPropagation();
        e.preventDefault();

        const willOpen = !showMobileMenu;

        if (willOpen && buttonRef.current) {
            // Calculate position before opening
            const buttonRect = buttonRef.current.getBoundingClientRect();
            setMenuPosition({
                top: buttonRect.bottom + 8, // 8px spacing below button
                right: window.innerWidth - buttonRect.right // Distance from right edge
            });
            // Open menu after position is set
            requestAnimationFrame(() => {
                setShowMobileMenu(true);
                setMenuReady(true);
            });
        } else {
            // Close menu
            setShowMobileMenu(false);
            setMenuReady(false);
        }
    };

    const handleMoveToZone = (zoneType) => {
        if (onMove) {
            onMove(consultant, zoneType);
        }
        setShowMobileMenu(false);
    };

    // Get the appropriate priority icon based on priority level (default to medium if not specified)
    const getPriorityIcon = () => {
        const priority = consultant.priority || "media";
        switch (priority) {
            case "alta":
                return <PriorityHighIconCard className="w-8 h-8" />;
            case "media":
                return <PriorityMediumIconCard className="w-8 h-8" />;
            case "baixa":
                return <PriorityLowIconCard className="w-8 h-8" />;
            default:
                return <PriorityMediumIconCard className="w-8 h-8" />;
        }
    };

    const handleDragStart = (e) => {
        e.stopPropagation(); // Prevent card click
        setIsDraggingLocal(true);
        e.dataTransfer.setData('text/plain', JSON.stringify(consultant));
        e.dataTransfer.effectAllowed = 'move';

        // Create a custom drag image from the card element
        const cardElement = e.currentTarget.closest('.consultant-card');
        if (cardElement) {
            const dragImage = cardElement.cloneNode(true);
            const cardRect = cardElement.getBoundingClientRect();
            dragImage.style.width = cardRect.width + 'px';
            dragImage.style.height = cardRect.height + 'px';
            dragImage.style.maxHeight = cardRect.height + 'px';
            dragImage.style.overflow = 'hidden';
            dragImage.style.opacity = '0.8';
            dragImage.style.position = 'absolute';
            dragImage.style.top = '-1000px';
            dragImage.style.left = '-1000px';
            dragImage.style.pointerEvents = 'none';
            dragImage.style.boxSizing = 'border-box';
            document.body.appendChild(dragImage);

            // Calculate offset relative to the card, not the icon
            const iconRect = e.currentTarget.getBoundingClientRect();
            const offsetX = iconRect.left - cardRect.left + (iconRect.width / 2);
            const offsetY = iconRect.top - cardRect.top + (iconRect.height / 2);

            e.dataTransfer.setDragImage(dragImage, offsetX, offsetY);
            setTimeout(() => document.body.removeChild(dragImage), 0);
        }

        if (onDragStart) onDragStart(e);
    };

    const handleDragEnd = (e) => {
        setIsDraggingLocal(false);
        if (onDragEnd) onDragEnd(e);
    };

    const handleIconClick = (e) => {
        e.stopPropagation(); // Prevent card click when clicking the drag icon
    };

    return (
        <div
            {...pressable(handleClick)}
            className={`consultant-card h-full flex flex-col rounded-2xl overflow-hidden cursor-pointer transition-all ${PRESSABLE_FOCUS} ${
                isDraggingLocal ? 'opacity-50 scale-95' : ''
            }`}
        >
            {/* Top Section - White Background with rounded top corners */}
            <div className="bg-white rounded-t-2xl p-4 sm:p-6 flex-1 flex flex-col">
                <div className="flex justify-between items-start mb-3">
                    <div className="bg-accent rounded-full w-8 h-8 sm:w-10 sm:h-10 flex items-center justify-center flex-shrink-0">
                        <PersonIcon className="w-5 h-5 sm:w-6 sm:h-6 text-accent-foreground" />
                    </div>
                    <div className="flex items-center gap-2 flex-shrink-0">
                        <div className="flex-shrink-0">
                            {getPriorityIcon()}
                        </div>
                        <div className="relative mobile-menu-container">
                            {isMobile ? (
                                <>
                                    <button
                                        ref={buttonRef}
                                        onClick={handleMobileMenuClick}
                                        className="flex-shrink-0 p-2 -mr-2 -mt-2"
                                        aria-label="Menu de opções"
                                    >
                                        <FaEllipsisV className="w-6 h-6 text-accent-ink" />
                                    </button>
                                    {showMobileMenu && menuReady && canDrag && availableZones.length > 0 && (
                                        <div
                                            ref={menuRef}
                                            className="mobile-menu-dropdown fixed bg-white rounded-lg shadow-lg border border-neutral-100 z-[9999] min-w-[200px] max-h-[300px] overflow-y-auto"
                                            style={{
                                                top: `${menuPosition.top}px`,
                                                right: `${menuPosition.right}px`
                                            }}
                                        >
                                            <div className="p-2">
                                                <p className="text-xs font-semibold text-neutral-600 px-2 py-1 mb-1">Mover para:</p>
                                                {availableZones.map((zone) => (
                                                    <button
                                                        key={zone.type}
                                                        onClick={() => handleMoveToZone(zone.type)}
                                                        className="w-full text-left px-3 py-2 text-sm text-neutral-800 hover:bg-primary/10 rounded-full transition-colors flex items-center gap-2"
                                                    >
                                                        <div className="flex-shrink-0">
                                                            {zone.type === "alta" || zone.type === "media" || zone.type === "baixa" ? (
                                                                <zone.Icon />
                                                            ) : (
                                                                <zone.Icon className="w-5 h-5" />
                                                            )}
                                                        </div>
                                                        <span className="capitalize">{zone.label || zone.type}</span>
                                                    </button>
                                                ))}
                                            </div>
                                        </div>
                                    )}
                                </>
                            ) : canDrag ? (
                                <div
                                    draggable
                                    onDragStart={handleDragStart}
                                    onDragEnd={handleDragEnd}
                                    onClick={handleIconClick}
                                    className="flex-shrink-0 cursor-move"
                                >
                                    <FaArrowsAlt className="w-6 h-6 text-accent-ink" />
                                </div>
                            ) : null}
                        </div>
                    </div>
                </div>

                <h3 className="text-primary font-extrabold text-base sm:text-lg mb-2">
                    {consultant.clientName}
                </h3>

                <p className="text-black text-sm mb-4">
                    <span className="font-bold">N°</span> GC {consultant.gcNumber}
                </p>
                {consultant.gcTeam && (
                    <span className="inline-block self-start text-xs font-bold px-2.5 py-0.5 rounded-full bg-purple-100 text-purple-700 mb-3 whitespace-nowrap">
                        GC: {consultant.gcTeam}
                    </span>
                )}
                {/* Counterpart of the badge above, in the amber that already means
                    "needs a gestora" in the banner and side menu. Without it, a card
                    with no badge reads as missing data rather than pending work. */}
                {consultant.gcUnassigned && (
                    <span className="inline-block self-start text-xs font-bold px-2.5 py-0.5 rounded-full bg-warning/15 text-warning mb-3 whitespace-nowrap">
                        Sem gestora
                    </span>
                )}

                <div className="flex items-center gap-3 mb-3">
                    <div className="flex gap-2">
                        <PersonIcon className="w-4 h-4 text-accent-ink" />
                        <span className="text-xs text-black">DE</span>
                    </div>
                    <div className="flex gap-2">
                        <PersonIcon className="w-4 h-4 text-accent-ink" />
                        <span className="text-xs text-black">DDJ</span>
                    </div>
                    <div className="flex gap-2">
                        <PersonIcon className="w-4 h-4 text-accent-ink" />
                        <span className="text-xs text-black">C</span>
                    </div>
                </div>

                <div className="text-sm text-black">
                    {consultant.responsibleBy ? (
                        <>
                            <span className="font-medium">{consultant.submittedBy === consultant.responsibleBy ? 'Responsável / Submetido por ' : 'Responsável '}</span>
                            <span>{consultant.responsibleBy}</span>
                        </>
                    ) : (
                        <>
                            <span className="font-medium">{consultant.submittedBy ? 'Submetido por ' : 'Submetido '}</span>
                            <span>{consultant.submittedBy || 'pelo próprio cliente, através do website'}</span>
                        </>
                    )}
                </div>
                {consultant.responsibleBy && consultant.submittedBy !== consultant.responsibleBy && (
                    <div className="text-sm text-black">
                        <span className="font-medium">{consultant.submittedBy ? 'Submetido por ' : 'Submetido '}</span>
                        <span>{consultant.submittedBy || 'pelo próprio cliente, através do website'}</span>
                    </div>
                )}
            </div>

            {/* Bottom Section - Blue Background with rounded bottom corners */}
            <div className="bg-primary rounded-b-2xl px-4 sm:px-6 py-3 min-h-[60px] sm:min-h-[64px] flex items-center">
                <p className="text-white text-sm leading-tight">
                    <span className="font-medium">Etapa: </span>
                    {consultant.stage}
                </p>
            </div>
        </div>
    );
}

export default function Stage({ auth, stage = "Novo", proposals = [], stages = [], issuers = [], showIssuers = true, creditManagers = [], showCreditManagers = false, unassignedCount = 0, canUseDragAndDrop = false, activeFilters = {} }) {
    // Decode the stage name from URL (handles spaces and special characters)
    const decodedStage = decodeURIComponent(stage);

    // Use real proposals from backend
    const initialConsultants = proposals.map(proposal => ({
        id: proposal.id,
        processId: proposal.processId,
        clientName: proposal.clientName,
        gcNumber: proposal.gcNumber,
        gcTeam: proposal.gcTeam,
        gcUnassigned: proposal.gcUnassigned,
        submittedBy: proposal.submittedBy,
        responsibleBy: proposal.responsibleBy,
        stage: proposal.stage,
        priority: proposal.priority,
        createdAt: proposal.createdAt,
    }));

    const [consultants, setConsultants] = useState(initialConsultants);
    const [allConsultants, setAllConsultants] = useState(initialConsultants); // Keep original list for filtering
    
    // Update consultants when proposals prop changes
    useEffect(() => {
        const updatedConsultants = proposals.map(proposal => ({
            id: proposal.id,
            processId: proposal.processId,
            clientName: proposal.clientName,
            gcNumber: proposal.gcNumber,
        gcTeam: proposal.gcTeam,
        gcUnassigned: proposal.gcUnassigned,
            submittedBy: proposal.submittedBy,
            responsibleBy: proposal.responsibleBy,
            stage: proposal.stage,
            priority: proposal.priority,
            createdAt: proposal.createdAt,
        }));
        setConsultants(updatedConsultants);
        setAllConsultants(updatedConsultants);
    }, [proposals]);
    const [searchQuery, setSearchQuery] = useState("");
    const [sortBy, setSortBy] = useState("");
    const [draggedOverZone, setDraggedOverZone] = useState(null);
    const [draggedCard, setDraggedCard] = useState(null);
    const [isMobileMenuOpen, setIsMobileMenuOpen] = useState(false);
    const [showAllCards, setShowAllCards] = useState(false);

    // Get stage counts and issuers from backend
    const stagesData = stages.map(s => ({ number: s.count, label: s.label }));
    const issuersData = issuers;

    const handleDragStart = (e) => {
        setDraggedCard(e.target);
    };

    const handleDragEnd = (e) => {
        setDraggedCard(null);
        setDraggedOverZone(null);
        // Small delay to prevent click event after drag
        setTimeout(() => {
            setDraggedCard(null);
        }, 100);
    };

    // Filter consultants based on search query
    const handleSearch = (query) => {
        setSearchQuery(query);
        const lowerQuery = query.toLowerCase().trim();

        if (!lowerQuery) {
            setConsultants(allConsultants);
            return;
        }

        const filtered = allConsultants.filter(consultant => {
            const clientName = (consultant.clientName || "").toLowerCase();
            const gcNumber = (consultant.gcNumber || "").toLowerCase().replace(/\s/g, "");
            const processId = (consultant.processId || "").toLowerCase().replace(/\s/g, "");
            const searchTerm = lowerQuery.replace(/\s/g, "");

            return clientName.includes(lowerQuery) ||
                   gcNumber.includes(searchTerm) ||
                   processId.includes(searchTerm);
        });

        setConsultants(filtered);
    };

    // Motivo obrigatório ao largar um processo em Cancelados/Descontinuados —
    // segue no email enviado ao cliente ("Esta ação deveu-se a ...").
    const [cancelModal, setCancelModal] = useState(null); // { consultant, stage }
    const [cancelReason, setCancelReason] = useState('');
    const [cancelSaving, setCancelSaving] = useState(false);
    // LF-100483: reenviar o email ao cliente mesmo que já tenha saído para esta etapa.
    const [cancelResend, setCancelResend] = useState(false);
    const closeCancelModal = () => { setCancelModal(null); setCancelReason(''); setCancelResend(false); };

    // LF-1133: a etapa mudou, mas o email ao cliente que ela dispara (aprovado /
    // escriturado / cancelado) pode não ter saído — o servidor di-lo no flash
    // 'warning'. O Kanban compunha «Processo movido» às cegas e o motivo
    // perdia-se (só o detalhe o lia).
    const movedToast = (page, stage) => {
        const warning = page?.props?.flash?.warning;
        if (warning) {
            handleToast({ message: `Processo movido para "${stage}", mas o email ao cliente não saiu`, description: warning, type: 'warning' });
        } else {
            // LF-100416: numa etapa que não mudou o servidor di-lo no flash 'success'.
            handleToast({ message: page?.props?.flash?.success || `Processo movido para "${stage}"`, type: 'success' });
        }
    };

    const patchStage = (consultant, newStage, extra = {}, callbacks = {}) => {
        // LF-100483: sair de uma etapa final pede confirmação (o servidor recusa sem ela).
        if (isLeavingFinalStage(consultant.stage, newStage)) {
            if (!window.confirm(leaveFinalStageMessage(consultant.stage))) {
                // Recusado: nada sai, mas quem chamou tem de repor o seu estado
                // (o modal do motivo ficava preso em «A guardar…»).
                callbacks.onDecline?.();
                callbacks.onFinish?.();
                return;
            }
            extra = { ...extra, confirm_leave_final: true };
        }
        router.patch(route('process.update-stage', { id: consultant.id }), {
            stage: newStage,
            ...extra,
        }, {
            preserveScroll: true,
            preserveState: false,
            onSuccess: (page) => movedToast(page, newStage),
            onError: (errors) => handleToast({ message: errors?.cancel_reason || errors?.stage || 'Falha ao mover o processo. Tenta novamente.', type: 'error' }),
            ...callbacks,
        });
    };

    const confirmCancelReason = () => {
        if (!cancelModal) return;
        setCancelSaving(true);
        // O modal só fecha no sucesso — num erro (permissões, validação) o
        // motivo escrito mantém-se para o utilizador corrigir e reenviar.
        patchStage(cancelModal.consultant, cancelModal.stage, {
            cancel_reason: cancelReason.trim(),
            ...(cancelResend ? { resend_client_email: true } : {}),
        }, {
            onSuccess: (page) => {
                movedToast(page, cancelModal.stage);
                closeCancelModal();
            },
            // Recusou sair da etapa final: fecha o modal (não houve mudança).
            onDecline: closeCancelModal,
            onFinish: () => setCancelSaving(false),
        });
    };

    const handleDrop = async (consultant, targetType) => {
        try {
            if (targetType === "alta" || targetType === "media" || targetType === "baixa") {
                const priorityLabel = { alta: 'Alta', media: 'Média', baixa: 'Baixa' }[targetType];
                await router.patch(route('process.update-priority', { id: consultant.id }), {
                    priority: targetType
                }, {
                    preserveScroll: true,
                    preserveState: false,
                    onSuccess: () => handleToast({ message: `Prioridade alterada para "${priorityLabel}"`, type: 'success' }),
                    onError: (errors) => handleToast({ message: errors?.priority || 'Falha ao alterar a prioridade.', type: 'error' }),
                });
            } else {
                // Update stage
                const stageMap = {
                    "escriturados": "Escriturado",
                    "descontinuados": "Descontinuado",
                    "cancelados": "Cancelado"
                };
                const newStage = stageMap[targetType] || targetType;
                
                if (newStage === 'Cancelado' || newStage === 'Descontinuado') {
                    setCancelReason('');
                    setCancelResend(false);
                    setCancelModal({ consultant, stage: newStage });
                    return;
                }

                await patchStage(consultant, newStage);
            }
        } catch (error) {
            console.error('Error updating proposal:', error?.message);
            handleToast({ message: 'Erro inesperado ao mover o processo.', type: 'error' });
        }
    };

    // Handle move from mobile menu (same as handleDrop)
    const handleMove = async (consultant, targetType) => {
        await handleDrop(consultant, targetType);
    };

    // Apply the selected ordering on top of the (already search-filtered) list
    const displayedConsultants = sortConsultants(consultants, sortBy);

    // Available zones for mobile menu (all priorities and completed statuses)
    const availableZones = [
        { type: "alta", label: "Alta Prioridade", Icon: PriorityHighIconMenu },
        { type: "media", label: "Média Prioridade", Icon: PriorityMediumIconMenu },
        { type: "baixa", label: "Baixa Prioridade", Icon: PriorityLowIconMenu },
        { type: "escriturados", label: "Escriturados", Icon: EscrituradosIconMenu },
        { type: "descontinuados", label: "Descontinuados", Icon: DescontinuadosIconMenu },
        { type: "cancelados", label: "Cancelados", Icon: CanceladosIconMenu },
    ];

    return (
        <AuthenticatedLayout
            bgColor="bg-secondary"
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                    Etapa {decodedStage}
                </h2>
            }
        >
            <Head title={`Etapa ${decodedStage}`} />
            <div className="pt-6 sm:pt-8 md:pt-12 bg-secondary min-h-screen">
                <div className="flex flex-col lg:flex-row gap-6 lg:gap-8 px-2 sm:px-6 md:px-12 lg:px-6 xl:px-12">
                    {/* Side Menu */}
                    <ProcessManagementSideMenu
                        currentStage={decodedStage}
                        stages={stagesData}
                        issuers={issuersData}
                        isMobileMenuOpen={isMobileMenuOpen}
                        setIsMobileMenuOpen={setIsMobileMenuOpen}
                        showIssuers={showIssuers}
                        creditManagers={creditManagers}
                        showCreditManagers={showCreditManagers}
                        unassignedCount={unassignedCount}
                    />

                    {/* Main Content */}
                    <div className="flex-1 min-w-0">
                        {/* Header Section */}
                        <section className="flex justify-center mb-6 sm:mb-8">
                            <div className="w-full">
                                {/* Mobile Layout (<=1023px): Stage + Menu Button on top, Search below */}
                                <div className="lg:hidden flex flex-col gap-4">
                                    {/* Top Row: Back Button + Menu Button */}
                                    <div className="flex justify-between items-center">
                                        <button
                                            onClick={() => router.visit(creditRoute('processes'))}
                                            className="flex items-center gap-2 text-primary font-bold text-base hover:underline transition-colors"
                                        >
                                            <FaArrowLeft className="w-4 h-4" />
                                            Voltar
                                        </button>
                                        <button
                                            onClick={() => setIsMobileMenuOpen(true)}
                                            className="bg-white rounded-lg p-3 shadow-sm hover:shadow-lg transition-shadow flex-shrink-0"
                                            aria-label="Abrir menu"
                                        >
                                            <FaBars className="w-6 h-6 text-accent-ink" />
                                        </button>
                                    </div>
                                    {/* Stage Title */}
                                    <div className="flex flex-col">
                                        <span className="uppercase font-black text-2xl sm:text-3xl text-primary">
                                            ETAPA
                                        </span>
                                        <span className="uppercase font-black text-xl sm:text-2xl text-accent-ink mt-1">
                                            {decodedStage.toUpperCase()}
                                        </span>
                                    </div>
                                    {/* Search Bar + Sort Below */}
                                    <div className="w-full flex flex-col gap-3">
                                        <SearchInput placeholder="Nome do cliente ou GC..." onSearch={handleSearch} />
                                        <SortSelect value={sortBy} onChange={setSortBy} className="self-start" />
                                        <ActiveListFilters filters={activeFilters} />
                                    </div>
                                </div>

                                {/* Desktop Layout (>1023px): Stage + Search side by side */}
                                <div className="hidden lg:flex flex-row justify-between items-start gap-4">
                                    <div className="flex flex-col">
                                        <h1 className="uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-primary">
                                            ETAPA
                                        </h1>
                                        <span className="uppercase font-black text-xl sm:text-2xl md:text-3xl lg:text-4xl text-accent-ink mt-1">
                                            {decodedStage.toUpperCase()}
                                        </span>
                                    </div>
                                    {/* The chips go BELOW the controls, never between
                                        them: they are a sentence of variable length
                                        ("3 diretores de equipa" + the teams note), and
                                        inline they pushed the search box around and read
                                        as a third input. Same shape as Completed.jsx. */}
                                    <div className="flex flex-col items-end gap-3">
                                        <div className="flex items-center gap-3">
                                            <SortSelect value={sortBy} onChange={setSortBy} />
                                            <SearchInput placeholder="Nome do cliente ou GC..." onSearch={handleSearch} />
                                        </div>
                                        <ActiveListFilters filters={activeFilters} />
                                    </div>
                                </div>
                            </div>
                        </section>

                        {/* Consultants Cards Grid */}
                        <section className="mt-8 sm:mt-10 md:mt-12">
                            {displayedConsultants.length > 0 ? (
                                <>
                                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 sm:gap-6 items-stretch">
                                        {(showAllCards ? displayedConsultants : displayedConsultants.slice(0, 9)).map((consultant) => (
                                            <ConsultantCard
                                                key={consultant.id}
                                                consultant={consultant}
                                                onDragStart={handleDragStart}
                                                onDragEnd={handleDragEnd}
                                                onMove={handleMove}
                                                availableZones={availableZones}
                                                canDrag={canUseDragAndDrop}
                                            />
                                        ))}
                                    </div>
                                    {!showAllCards && displayedConsultants.length > 9 && (
                                        <div className="mt-6 sm:mt-8 flex justify-center lg:justify-start">
                                            <button
                                                onClick={() => setShowAllCards(true)}
                                                className="text-accent-ink font-bold text-base sm:text-lg hover:underline transition-colors"
                                            >
                                                Ver mais
                                            </button>
                                        </div>
                                    )}
                                </>
                            ) : (
                                <div className="flex flex-col items-center justify-center py-12 sm:py-16 md:py-20">
                                    <div className="bg-white rounded-2xl p-8 sm:p-10 md:p-12 shadow-sm max-w-md w-full text-center">
                                        <PersonIcon className="w-16 h-16 sm:w-20 sm:h-20 md:w-24 md:h-24 text-neutral-600 mx-auto mb-4 sm:mb-6" />
                                        <h3 className="text-primary font-bold text-lg sm:text-xl md:text-2xl mb-2 sm:mb-3">
                                            {searchQuery ? 'Sem resultados' : 'Nenhum cliente encontrado'}
                                        </h3>
                                        <p className="text-neutral-700 text-sm sm:text-base">
                                            {searchQuery
                                                ? `Nenhum processo desta lista corresponde a «${searchQuery}».`
                                                : <>Não há clientes na etapa "{decodedStage}" no momento.</>}
                                        </p>
                                    </div>
                                </div>
                            )}
                        </section>

                        {/* Drag and Drop Instructions - Hidden on mobile (< md), using mobile menu instead */}
                        {canUseDragAndDrop && (
                            <div className="hidden lg:block">
                                <DropZone
                                    onDrop={handleDrop}
                                    draggedOverZone={draggedOverZone}
                                    setDraggedOverZone={setDraggedOverZone}
                                />
                            </div>
                        )}
                    </div>
                </div>
            </div>
            <CancelReasonModal
                open={!!cancelModal}
                status={cancelModal?.stage}
                value={cancelReason}
                onChange={setCancelReason}
                onConfirm={confirmCancelReason}
                onClose={closeCancelModal}
                resendClientEmail={cancelResend}
                onResendClientEmailChange={setCancelResend}
                saving={cancelSaving}
            />
        </AuthenticatedLayout>
    );
}

