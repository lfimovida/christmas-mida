import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router } from "@inertiajs/react";
import SearchInput from "@/Components/SearchInput";
import { PersonIcon } from "@/Components/Icons";
import { useState } from "react";
import { FaBars, FaArrowsAlt, FaArrowLeft } from "react-icons/fa";
import ProcessManagementSideMenu from "@/Components/ProcessManagement/ProcessManagementSideMenu";
import DropZone from "@/Components/ProcessManagement/DropZone";

// Priority Icon Components for Cards
function PriorityHighIconCard({ className = "" }) {
    return (
        <div className={`bg-lf-blue rounded-lg p-2 flex flex-col items-center justify-center gap-1 ${className}`}>
            <div className="w-5 h-1 bg-white rounded"></div>
            <div className="w-4 h-1 bg-white rounded"></div>
            <div className="w-3 h-1 bg-white rounded"></div>
        </div>
    );
}

function PriorityMediumIconCard({ className = "" }) {
    return (
        <div className={`bg-lf-blue rounded-lg p-2 flex flex-col items-center justify-center gap-1 ${className}`}>
            <div className="w-5 h-1 bg-white/50 rounded"></div>
            <div className="w-4 h-1 bg-white rounded"></div>
            <div className="w-3 h-1 bg-white rounded"></div>
        </div>
    );
}

function PriorityLowIconCard({ className = "" }) {
    return (
        <div className={`bg-lf-blue rounded-lg p-2 flex flex-col items-center justify-center gap-1 ${className}`}>
            <div className="w-5 h-1 bg-white/50 rounded"></div>
            <div className="w-4 h-1 bg-white/50 rounded"></div>
            <div className="w-3 h-1 bg-white rounded"></div>
        </div>
    );
}

// Consultant Card Component
function ConsultantCard({ consultant, priority, onDragStart, onDragEnd }) {
    const [isDraggingLocal, setIsDraggingLocal] = useState(false);

    const handleClick = (e) => {
        // Prevent navigation if we just finished dragging
        if (isDraggingLocal) {
            e.preventDefault();
            return;
        }
        const url = route('process.detail', { processId: consultant.processId });
        router.visit(`${url}?from=priority&filter=${encodeURIComponent(priority)}`);
    };

    // Get the appropriate priority icon based on priority level
    const getPriorityIcon = () => {
        switch (priority) {
            case "alta":
                return <PriorityHighIconCard className="w-8 h-8" />;
            case "media":
                return <PriorityMediumIconCard className="w-8 h-8" />;
            case "baixa":
                return <PriorityLowIconCard className="w-8 h-8" />;
            default:
                return <PriorityHighIconCard className="w-8 h-8" />;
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
            onClick={handleClick}
            className={`consultant-card h-full flex flex-col rounded-2xl overflow-hidden cursor-pointer transition-all ${
                isDraggingLocal ? 'opacity-50 scale-95' : ''
            }`}
        >
            {/* Top Section - White Background with rounded top corners */}
            <div className="bg-white rounded-t-2xl p-4 sm:p-6 flex-1 flex flex-col">
                <div className="flex justify-between items-start mb-3">
                    <div className="bg-lf-orange rounded-full w-8 h-8 sm:w-10 sm:h-10 flex items-center justify-center flex-shrink-0">
                        <PersonIcon className="w-5 h-5 sm:w-6 sm:h-6 text-white" />
                    </div>
                    <div
                        draggable
                        onDragStart={handleDragStart}
                        onDragEnd={handleDragEnd}
                        onClick={handleIconClick}
                        className="flex-shrink-0 cursor-move"
                    >
                        <FaArrowsAlt className="w-6 h-6 text-lf-blue" />
                    </div>
                </div>

                <h3 className="text-lf-blue font-extrabold text-base sm:text-lg mb-2">
                    {consultant.clientName}
                </h3>

                <p className="text-black text-sm mb-4">
                    <span className="font-bold">N°</span> GC {consultant.gcNumber}
                </p>

                <div className="flex items-center gap-3 mb-3">
                    <div className="flex gap-2">
                        <PersonIcon className="w-4 h-4 text-lf-orange" />
                        <span className="text-xs text-black">DE</span>
                    </div>
                    <div className="flex gap-2">
                        <PersonIcon className="w-4 h-4 text-lf-orange" />
                        <span className="text-xs text-black">DDJ</span>
                    </div>
                    <div className="flex gap-2">
                        <PersonIcon className="w-4 h-4 text-lf-orange" />
                        <span className="text-xs text-black">C</span>
                    </div>
                </div>

                <div className="text-sm text-black">
                    <span className="font-medium">Submetido por </span>
                    <span>{consultant.submittedBy}</span>
                </div>
            </div>

            {/* Bottom Section - Blue Background with rounded bottom corners */}
            <div className="bg-lf-blue rounded-b-2xl px-4 sm:px-6 py-3 min-h-[60px] sm:min-h-[64px] flex items-center">
                <p className="text-white text-sm leading-tight">
                    <span className="font-medium">Etapa: </span>
                    {consultant.stage}
                </p>
            </div>
        </div>
    );
}

export default function Priority({ auth, priority = "alta" }) {
    // Dummy data for consultants
    const clientNames = [
        "Ana Rodrigues",
        "Carlos Mendes",
        "Sofia Almeida",
        "Miguel Costa",
        "Rita Ferreira",
        "Pedro Santos",
        "Mariana Oliveira",
        "João Pereira",
        "Catarina Silva",
        "Luís Martins",
        "Beatriz Sousa",
        "Francisco Gomes"
    ];

    const initialConsultants = [
        {
            id: 1,
            processId: "12345678",
            clientName: clientNames[0],
            gcNumber: "1234 5678",
            submittedBy: "Nome do Consultor",
            stage: "Banco Selecionado"
        },
        {
            id: 2,
            processId: "25443246",
            clientName: clientNames[1],
            gcNumber: "2544 3246",
            submittedBy: "Nome do Consultor",
            stage: "Documentos Submetidos"
        },
        {
            id: 3,
            processId: "89475896",
            clientName: clientNames[2],
            gcNumber: "8947 5896",
            submittedBy: "Nome do Consultor",
            stage: "Banco Selecionado"
        },
        {
            id: 4,
            processId: "76849856",
            clientName: clientNames[3],
            gcNumber: "7684 9856",
            submittedBy: "Nome do Consultor",
            stage: "Simulação de Bancos Enviadas"
        },
        {
            id: 5,
            processId: "79452568",
            clientName: clientNames[4],
            gcNumber: "7945 2568",
            submittedBy: "Nome do Consultor",
            stage: "Documentos Submetidos"
        },
        {
            id: 6,
            processId: "25463589",
            clientName: clientNames[5],
            gcNumber: "2546 3589",
            submittedBy: "Nome do Consultor",
            stage: "Banco Selecionado"
        }
    ];

    const [consultants, setConsultants] = useState(initialConsultants);
    const [allConsultants, setAllConsultants] = useState(initialConsultants); // Keep original list for filtering
    const [searchQuery, setSearchQuery] = useState("");
    const [draggedOverZone, setDraggedOverZone] = useState(null);
    const [draggedCard, setDraggedCard] = useState(null);
    const [isMobileMenuOpen, setIsMobileMenuOpen] = useState(false);
    const [showAllCards, setShowAllCards] = useState(false);

    // Dummy data for side menu
    const defaultStages = [
        { number: 3, label: "Novo" },
        { number: 12, label: "RGPD Submetido" },
        { number: 8, label: "Documentos Submetidos" },
        { number: 8, label: "Simulação de Bancos Enviada" },
        { number: 3, label: "Banco Selecionado" },
        { number: 3, label: "Crédito Aprovado" },
        { number: 1, label: "Escrituras Agendada" },
    ];

    const defaultIssuers = [
        "João Silva",
        "Maria Santos",
        "Pedro Costa",
        "Ana Oliveira",
        "Carlos Ferreira",
        "Sofia Rodrigues",
        "Miguel Alves",
        "Rita Martins",
        "Luís Pereira",
        "Catarina Sousa",
    ];

    const priorityLabels = {
        alta: "ALTA",
        media: "MÉDIA",
        baixa: "BAIXA"
    };

    const priorityLabel = priorityLabels[priority] || priorityLabels.alta;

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

    const handleDrop = (consultant, targetType) => {
        // Remove consultant from current list
        setConsultants(prev => prev.filter(c => c.id !== consultant.id));
        // Also update allConsultants to keep it in sync
        setAllConsultants(prev => prev.filter(c => c.id !== consultant.id));

        // In a real app, you would make an API call here to update the priority/status
        console.log(`Moving consultant ${consultant.clientName} to ${targetType}`);

        // For demo purposes, we just remove it from the list
        // In production, you'd navigate to the new priority page or update the status
    };

    return (
        <AuthenticatedLayout
            bgColor="bg-lf-gray"
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                    Prioridade {priorityLabel}
                </h2>
            }
        >
            <Head title={`Prioridade ${priorityLabel}`} />
            <div className="pt-6 sm:pt-8 md:pt-12 bg-lf-gray min-h-screen">
                <div className="flex flex-col lg:flex-row gap-6 lg:gap-8 px-2 sm:px-6 md:px-12 lg:px-6 xl:px-12">
                    {/* Side Menu */}
                    <ProcessManagementSideMenu
                        currentPriority={priority}
                        stages={defaultStages}
                        issuers={defaultIssuers}
                        isMobileMenuOpen={isMobileMenuOpen}
                        setIsMobileMenuOpen={setIsMobileMenuOpen}
                    />

                    {/* Main Content */}
                    <div className="flex-1 min-w-0">
                        {/* Header Section */}
                        <section className="flex justify-center mb-6 sm:mb-8">
                            <div className="w-full">
                                {/* Mobile Layout (<=1023px): Priority + Menu Button on top, Search below */}
                                <div className="lg:hidden flex flex-col gap-4">
                                    {/* Top Row: Back Button + Menu Button */}
                                    <div className="flex justify-between items-center">
                                        <button
                                            onClick={() => router.visit(route('processes'))}
                                            className="flex items-center gap-2 text-lf-blue font-bold text-base hover:underline transition-colors"
                                        >
                                            <FaArrowLeft className="w-4 h-4" />
                                            Voltar
                                        </button>
                                        <button
                                            onClick={() => setIsMobileMenuOpen(true)}
                                            className="bg-white rounded-lg p-3 shadow-below hover:shadow-lg transition-shadow flex-shrink-0"
                                            aria-label="Abrir menu"
                                        >
                                            <FaBars className="w-6 h-6 text-lf-blue" />
                                        </button>
                                    </div>
                                    {/* Priority Title */}
                                    <div className="flex flex-col">
                                        <span className="uppercase font-black text-2xl sm:text-3xl text-lf-blue">
                                            PRIORIDADE
                                        </span>
                                        <span className="uppercase font-black text-xl sm:text-2xl text-lf-orange mt-1">
                                            {priorityLabel}
                                        </span>
                                    </div>
                                    {/* Search Bar Below */}
                                    <div className="w-full">
                                        <SearchInput placeholder="Nome do cliente ou GC..." onSearch={handleSearch} />
                                    </div>
                                </div>

                                {/* Desktop Layout (>1023px): Priority + Search side by side */}
                                <div className="hidden lg:flex flex-row justify-between items-start gap-4">
                                    <div className="flex flex-col">
                                        <span className="uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-lf-blue">
                                            PRIORIDADE
                                        </span>
                                        <span className="uppercase font-black text-xl sm:text-2xl md:text-3xl lg:text-4xl text-lf-orange mt-1">
                                            {priorityLabel}
                                        </span>
                                    </div>
                                    <div className="w-auto">
                                        <SearchInput placeholder="Nome do cliente ou GC..." onSearch={handleSearch} />
                                    </div>
                                </div>
                            </div>
                        </section>

                        {/* Consultants Cards Grid */}
                        <section className="mt-8 sm:mt-10 md:mt-12">
                            {consultants.length > 0 ? (
                                <>
                                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 sm:gap-6 items-stretch">
                                        {(showAllCards ? consultants : consultants.slice(0, 9)).map((consultant) => (
                                            <ConsultantCard
                                                key={consultant.id}
                                                consultant={consultant}
                                                priority={priority}
                                                onDragStart={handleDragStart}
                                                onDragEnd={handleDragEnd}
                                            />
                                        ))}
                                    </div>
                                    {!showAllCards && consultants.length > 9 && (
                                        <div className="mt-6 sm:mt-8 flex justify-center lg:justify-start">
                                            <button
                                                onClick={() => setShowAllCards(true)}
                                                className="text-lf-orange font-bold text-base sm:text-lg hover:underline transition-colors"
                                            >
                                                Ver mais
                                            </button>
                                        </div>
                                    )}
                                </>
                            ) : (
                                <div className="flex flex-col items-center justify-center py-12 sm:py-16 md:py-20">
                                    <div className="bg-white rounded-2xl p-8 sm:p-10 md:p-12 shadow-below max-w-md w-full text-center">
                                        <PersonIcon className="w-16 h-16 sm:w-20 sm:h-20 md:w-24 md:h-24 text-gray-300 mx-auto mb-4 sm:mb-6" />
                                        <h3 className="text-lf-blue font-bold text-lg sm:text-xl md:text-2xl mb-2 sm:mb-3">
                                            Nenhum cliente encontrado
                                        </h3>
                                        <p className="text-gray-600 text-sm sm:text-base">
                                            Não há clientes com prioridade {priorityLabel.toLowerCase()} no momento.
                                        </p>
                                    </div>
                                </div>
                            )}
                        </section>

                        {/* Drag and Drop Instructions */}
                        <DropZone
                            onDrop={handleDrop}
                            draggedOverZone={draggedOverZone}
                            setDraggedOverZone={setDraggedOverZone}
                            excludeType={priority}
                        />
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

