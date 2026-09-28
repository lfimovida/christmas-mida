import { FaStar, FaTimes, FaExclamationTriangle } from "react-icons/fa";
import { usePage } from "@inertiajs/react";

// Priority Icon Components for Drop Zones
function PriorityHighIcon({ className = "" }) {
    return (
        <div className={`flex flex-col items-center justify-center space-y-1.5 ${className}`}>
            <div className="w-16 h-3 bg-primary rounded-lg"></div>
            <div className="w-14 h-3 bg-primary rounded-lg"></div>
            <div className="w-12 h-3 bg-primary rounded-lg"></div>
        </div>
    );
}

function PriorityMediumIcon({ className = "" }) {
    return (
        <div className={`flex flex-col items-center justify-center space-y-1.5 ${className}`}>
            <div className="w-16 h-3 bg-primary-light rounded-lg"></div>
            <div className="w-14 h-3 bg-primary rounded-lg"></div>
            <div className="w-12 h-3 bg-primary rounded-lg"></div>
        </div>
    );
}

function PriorityLowIcon({ className = "" }) {
    return (
        <div className={`flex flex-col items-center justify-center space-y-1.5 ${className}`}>
            <div className="w-16 h-3 bg-primary-light rounded-lg"></div>
            <div className="w-14 h-3 bg-primary-light rounded-lg"></div>
            <div className="w-12 h-3 bg-primary rounded-lg"></div>
        </div>
    );
}

// Completed Status Icon Components
function EscrituradosIcon({ className = "" }) {
    return <FaStar className={`w-12 h-12 sm:w-14 sm:h-14 md:w-16 md:h-16 text-accent-ink ${className}`} />;
}

function DescontinuadosIcon({ className = "" }) {
    return <FaTimes className={`w-12 h-12 sm:w-14 sm:h-14 md:w-16 md:h-16 text-accent-ink ${className}`} />;
}

function CanceladosIcon({ className = "" }) {
    return (
        <div className={`relative flex items-center justify-center ${className}`}>
            <FaExclamationTriangle className="w-12 h-12 sm:w-14 sm:h-14 md:w-16 md:h-16 text-accent-ink" />
            <span className="absolute text-white font-bold text-lg sm:text-xl leading-none">
                !
            </span>
        </div>
    );
}

// Drop Zone Icon Component
function DropZoneIcon({ Icon, type, onDrop, onDragOver, isDraggingOver }) {
    const handleDrop = (e) => {
        e.preventDefault();
        const consultantData = e.dataTransfer.getData('text/plain');
        if (consultantData) {
            const consultant = JSON.parse(consultantData);
            onDrop(consultant, type);
        }
        if (onDragOver) {
            onDragOver(false);
        }
    };

    const handleDragOver = (e) => {
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
        if (onDragOver) {
            onDragOver(true);
        }
    };

    const handleDragLeave = () => {
        if (onDragOver) {
            onDragOver(false);
        }
    };

    return (
        <div
            onDrop={handleDrop}
            onDragOver={handleDragOver}
            onDragLeave={handleDragLeave}
            className={`bg-white rounded-lg p-4 sm:p-6 md:p-8 flex items-center justify-center transition-all ${
                isDraggingOver
                    ? 'ring-2 ring-primary ring-offset-2 scale-105'
                    : ''
            }`}
        >
            <Icon className="w-12 h-12 sm:w-16 sm:h-16 md:w-20 md:h-20 lg:w-24 lg:h-24" />
        </div>
    );
}

export default function DropZone({ onDrop, draggedOverZone, setDraggedOverZone, excludeType = null }) {
    const { url } = usePage();
    const isPriorityRoute = url.includes('/prioridade');

    const dropZones = [
        { type: "alta", Icon: PriorityHighIcon },
        { type: "media", Icon: PriorityMediumIcon },
        { type: "baixa", Icon: PriorityLowIcon },
        { type: "escriturados", Icon: EscrituradosIcon },
        { type: "descontinuados", Icon: DescontinuadosIcon },
        { type: "cancelados", Icon: CanceladosIcon },
    ];

    // Filter out the excluded type (e.g., don't show "alta" drop zone on "alta" priority page)
    const filteredDropZones = dropZones.filter(zone => zone.type !== excludeType);

    // Determine grid columns based on route
    const gridColsClass = isPriorityRoute
        ? "grid grid-cols-2 sm:grid-cols-3 md:grid-cols-5 gap-4 sm:gap-6 md:gap-8"
        : "grid grid-cols-2 sm:grid-cols-3 md:grid-cols-6 gap-4 sm:gap-6 md:gap-8";

    return (
        <section className="mt-8 sm:mt-10 md:mt-12">
            <p className="text-neutral-700 text-base sm:text-lg md:text-xl text-left mb-6 sm:mb-8">
                Arrasta o cartão se quiseres alterar a prioridade ou o estado
            </p>

            {/* Drop Zones Grid */}
            <div className={gridColsClass}>
                {filteredDropZones.map((zone) => (
                    <DropZoneIcon
                        key={zone.type}
                        Icon={zone.Icon}
                        type={zone.type}
                        onDrop={onDrop}
                        onDragOver={(isOver) => setDraggedOverZone(isOver ? zone.type : null)}
                        isDraggingOver={draggedOverZone === zone.type}
                    />
                ))}
            </div>
        </section>
    );
}

