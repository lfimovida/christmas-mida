import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router } from "@inertiajs/react";
import SearchInput from "@/Components/SearchInput";
import { PersonIcon } from "@/Components/Icons";
import CancelReasonModal from "@/Components/ProcessManagement/CancelReasonModal";
import { useState, useEffect, useRef, useMemo } from "react";
import { FaBars, FaArrowsAlt, FaArrowLeft, FaEllipsisV, FaStar, FaTimes, FaExclamationTriangle, FaFolder, FaFolderOpen, FaChevronDown, FaChevronRight } from "react-icons/fa";
import ProcessManagementSideMenu from "@/Components/ProcessManagement/ProcessManagementSideMenu";
import DropZone from "@/Components/ProcessManagement/DropZone";
import SortSelect, { sortConsultants } from "@/Components/ProcessManagement/SortSelect";
import StatusSelect from "@/Components/ProcessManagement/StatusSelect";
import ActiveListFilters from "@/Components/ProcessManagement/ActiveListFilters";
import { handleToast } from "@/Components/toast";
import { flashToastPayload } from "@/lib/flashToast";
// LF-1374 — a navegação da área de crédito leva consigo o estreitamento do URL atual.
import { creditRoute } from "@/lib/creditListScope";
import { isLeavingFinalStage, leaveFinalStageMessage } from '@/Utils/finalStages';
import { pressable, PRESSABLE_FOCUS } from "@/lib/pressable";

const MONTH_NAMES = [
    'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho',
    'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro',
];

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
        // Convert status label back to route value
        const statusToRoute = {
            "Escriturados": "escriturados",
            "Descontinuados": "descontinuados",
            "Cancelados": "cancelados",
            "Recusados RGPD": "recusados-rgpd",
        };
        const routeStatus = statusToRoute[consultant.status] || consultant.status.toLowerCase();
        // LF-1374 — a ida para o detalhe leva o estreitamento, senão o Voltar
        // lá de dentro não tem por onde o reconstruir e a volta cai no quadro
        // inteiro. `from`/`filter` já viajavam pela mesma razão: são a mesma
        // migalha de pão, uma para a PÁGINA e outra para as PESSOAS.
        router.visit(creditRoute('process.detail', {
            processId: consultant.processId,
            from: 'completed',
            filter: routeStatus,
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
                    <span className="font-medium">{consultant.submittedBy ? 'Submetido por ' : 'Submetido '}</span>
                    <span>{consultant.submittedBy || 'pelo próprio cliente, através do website'}</span>
                </div>
            </div>

            {/* Bottom Section - Blue Background with rounded bottom corners */}
            <div className="bg-primary rounded-b-2xl px-4 sm:px-6 py-3 min-h-[60px] sm:min-h-[64px] flex items-center">
                <p className="text-white text-sm leading-tight">
                    <span className="font-medium">Status: </span>
                    {consultant.status}
                </p>
            </div>
        </div>
    );
}

export default function Completed({ auth, status = "escriturados", proposals = [], stages = [], issuers = [], showIssuers = true, creditManagers = [], showCreditManagers = false, unassignedCount = 0, canUseDragAndDrop = false, activeFilters = {} }) {
    // Status labels mapping
    const statusLabels = {
        "escriturados": "Escriturados",
        "descontinuados": "Descontinuados",
        "cancelados": "Cancelados",
        "recusados-rgpd": "Recusados RGPD",
    };

    const statusLabel = statusLabels[status] || status;


    // Transform proposals from backend to consultant format
    const toConsultant = (proposal) => ({
        id: proposal.id,
        processId: proposal.processId,
        clientName: proposal.clientName,
        gcNumber: proposal.gcNumber,
        gcTeam: proposal.gcTeam,
        gcUnassigned: proposal.gcUnassigned,
        submittedBy: proposal.submittedBy,
        status: statusLabel,
        // LF-100483: a etapa real — é dela que depende a confirmação ao sair de uma etapa final.
        stage: proposal.stage,
        priority: proposal.priority,
        escrituradoDate: proposal.escrituradoDate,
        createdAt: proposal.createdAt,
    });

    const initialConsultants = proposals.map(toConsultant);

    const [consultants, setConsultants] = useState(initialConsultants);
    const [allConsultants, setAllConsultants] = useState(initialConsultants); // Keep original list for filtering

    // Update consultants when proposals prop changes
    useEffect(() => {
        const updatedConsultants = proposals.map(toConsultant);
        setConsultants(updatedConsultants);
        setAllConsultants(updatedConsultants);
    }, [proposals, statusLabel]);

    // Group escriturados into monthly folders (by the month they were escriturado).
    const [closedMonths, setClosedMonths] = useState(new Set());
    const toggleMonth = (key) => {
        setClosedMonths(prev => {
            const next = new Set(prev);
            next.has(key) ? next.delete(key) : next.add(key);
            return next;
        });
    };

    const [searchQuery, setSearchQuery] = useState("");
    const [sortBy, setSortBy] = useState("");
    const [draggedOverZone, setDraggedOverZone] = useState(null);
    const [draggedCard, setDraggedCard] = useState(null);
    const [isMobileMenuOpen, setIsMobileMenuOpen] = useState(false);
    const [showAllCards, setShowAllCards] = useState(false);

    const monthFolders = useMemo(() => {
        const map = new Map();
        // Agrupa a partir da lista JA ORDENADA: as pastas mantem-se do mes mais
        // recente para o mais antigo (sao um arquivo, nao um criterio de ordem),
        // e a ordenacao escolhida aplica-se aos cartoes dentro de cada pasta.
        // Antes agrupava a partir de `consultants` em bruto, por isso a
        // dropdown "Ordenar por..." nao tinha qualquer efeito neste ecra.
        sortConsultants(consultants, sortBy).forEach((c) => {
            let key = 'sem-data';
            if (c.escrituradoDate) {
                const d = new Date(c.escrituradoDate);
                if (!isNaN(d.getTime())) {
                    key = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
                }
            }
            if (!map.has(key)) map.set(key, []);
            map.get(key).push(c);
        });

        const keys = Array.from(map.keys()).sort((a, b) => {
            if (a === 'sem-data') return 1;
            if (b === 'sem-data') return -1;
            return b.localeCompare(a); // most recent month first
        });

        return keys.map((key) => {
            let label = 'Sem data';
            if (key !== 'sem-data') {
                const [year, month] = key.split('-');
                label = `${MONTH_NAMES[parseInt(month, 10) - 1] ?? ''} ${year}`;
            }
            return { key, label, items: map.get(key) };
        });
    }, [consultants, sortBy]);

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
            // LF-1133/LF-100416: o servidor avisa no flash 'warning' quando o
            // email ao cliente não saiu (falhou ou o tipo está desligado) — o
            // toast verde composto aqui às cegas escondia-o.
            onSuccess: (page) => handleToast(flashToastPayload(page, `Processo movido para "${newStage}"`)),
            onError: (errors) => handleToast({ message: errors?.cancel_reason || errors?.stage || 'Falha ao mover o processo.', type: 'error' }),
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
                handleToast(flashToastPayload(page, `Processo movido para "${cancelModal.stage}"`));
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
                const stageMap = {
                    "escriturados": "Escriturado",
                    "descontinuados": "Descontinuado",
                    "cancelados": "Cancelado",
                    "recusados-rgpd": "Recusado RGPD",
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

    // Available zones for mobile menu (exclude current status)
    const availableZones = [
        { type: "alta", label: "Alta Prioridade", Icon: PriorityHighIconMenu },
        { type: "media", label: "Média Prioridade", Icon: PriorityMediumIconMenu },
        { type: "baixa", label: "Baixa Prioridade", Icon: PriorityLowIconMenu },
        ...(status !== "escriturados" ? [{ type: "escriturados", label: "Escriturados", Icon: EscrituradosIconMenu }] : []),
        ...(status !== "descontinuados" ? [{ type: "descontinuados", label: "Descontinuados", Icon: DescontinuadosIconMenu }] : []),
        ...(status !== "cancelados" ? [{ type: "cancelados", label: "Cancelados", Icon: CanceladosIconMenu }] : []),
    ];

    const renderCard = (consultant) => (
        <ConsultantCard
            key={consultant.id}
            consultant={consultant}
            onDragStart={handleDragStart}
            onDragEnd={handleDragEnd}
            onMove={handleMove}
            availableZones={availableZones}
            canDrag={canUseDragAndDrop}
        />
    );

    return (
        <AuthenticatedLayout
            bgColor="bg-secondary"
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                    {statusLabel}
                </h2>
            }
        >
            <Head title={statusLabel} />
            <div className="pt-6 sm:pt-8 md:pt-12 bg-secondary min-h-screen">
                <div className="flex flex-col lg:flex-row gap-6 lg:gap-8 px-2 sm:px-6 md:px-12 lg:px-6 xl:px-12">
                    {/* Side Menu */}
                    <ProcessManagementSideMenu
                        stages={stagesData}
                        issuers={issuersData}
                        currentCompleted={status}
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
                                {/* Mobile Layout (<=1023px): Status + Menu Button on top, Search below */}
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
                                    {/* Status Title */}
                                    <div className="flex flex-col">
                                        <span className="uppercase font-black text-2xl sm:text-3xl text-primary">
                                            CONCLUÍDOS
                                        </span>
                                        <span className="uppercase font-black text-xl sm:text-2xl text-accent-ink mt-1">
                                            {statusLabel.toUpperCase()}
                                        </span>
                                    </div>
                                    {/* Search Bar + Sort Below */}
                                    <div className="w-full flex flex-col gap-3">
                                        <SearchInput placeholder="Nome do cliente ou GC..." onSearch={handleSearch} />
                                        <div className="flex flex-wrap gap-2">
                                            <SortSelect value={sortBy} onChange={setSortBy} />
                                            <StatusSelect value={status} />
                                        </div>
                                        <ActiveListFilters filters={activeFilters} />
                                    </div>
                                </div>

                                {/* Desktop Layout (>1023px): Status + Search side by side */}
                                <div className="hidden lg:flex flex-row justify-between items-start gap-4">
                                    <div className="flex flex-col">
                                        <h1 className="uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-primary">
                                            CONCLUÍDOS
                                        </h1>
                                        <span className="uppercase font-black text-xl sm:text-2xl md:text-3xl lg:text-4xl text-accent-ink mt-1">
                                            {statusLabel.toUpperCase()}
                                        </span>
                                    </div>
                                    <div className="flex flex-col items-end gap-3">
                                        <div className="flex items-center gap-3">
                                            <StatusSelect value={status} />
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
                            {status === "escriturados" && displayedConsultants.length > 0 ? (
                                <div className="space-y-8">
                                    {monthFolders.map((folder) => {
                                        const isOpen = !closedMonths.has(folder.key);
                                        return (
                                            <div key={folder.key}>
                                                <button
                                                    type="button"
                                                    onClick={() => toggleMonth(folder.key)}
                                                    className="flex items-center gap-3 mb-4"
                                                >
                                                    {isOpen ? <FaChevronDown className="w-4 h-4 text-accent-ink" /> : <FaChevronRight className="w-4 h-4 text-accent-ink" />}
                                                    {isOpen ? <FaFolderOpen className="w-6 h-6 text-accent-ink" /> : <FaFolder className="w-6 h-6 text-accent-ink" />}
                                                    <span className="font-black text-lg sm:text-xl text-primary">{folder.label}</span>
                                                    <span className="text-sm font-semibold text-accent-ink">
                                                        {folder.items.length} {folder.items.length === 1 ? 'processo' : 'processos'}
                                                    </span>
                                                </button>
                                                {isOpen && (
                                                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 sm:gap-6 items-stretch">
                                                        {folder.items.map(renderCard)}
                                                    </div>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            ) : displayedConsultants.length > 0 ? (
                                <>
                                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 sm:gap-6 items-stretch">
                                        {(showAllCards ? displayedConsultants : displayedConsultants.slice(0, 9)).map(renderCard)}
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
                                                : <>Não há clientes com status "{statusLabel}" no momento.</>}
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
                                    excludeType={status}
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

