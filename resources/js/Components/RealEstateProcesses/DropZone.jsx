import { FaStar, FaTimes, FaExclamationTriangle } from "react-icons/fa";
import PriorityIcon from "./PriorityIcon";
import { PRIORITY_META, COMPLETED_TARGETS } from "@/lib/realEstateProcess";

/**
 * Alvos do arrastar (XD ecrã 48): as 4 prioridades (verde → vermelho) e os 3
 * estados — Escriturado (estrela), Recusado (X), Não Qualificado (triângulo).
 * Os três últimos fecham o processo, por isso só aparecem a quem pode fechar.
 * Mesma mecânica do DropZone do crédito (dataTransfer text/plain com o cartão).
 */
function Target({ type, label, children, onDrop, onDragOver, isDraggingOver }) {
    const handleDrop = (e) => {
        e.preventDefault();
        const raw = e.dataTransfer.getData("text/plain");
        if (raw) {
            try { onDrop(JSON.parse(raw), type); } catch { /* cartão inválido */ }
        }
        onDragOver?.(false);
    };

    return (
        <div
            onDrop={handleDrop}
            onDragOver={(e) => { e.preventDefault(); e.dataTransfer.dropEffect = "move"; onDragOver?.(true); }}
            onDragLeave={() => onDragOver?.(false)}
            className={`flex flex-col items-center gap-2 transition-all ${isDraggingOver ? "scale-110" : ""}`}
            title={label}
        >
            <div className={`w-20 h-20 md:w-24 md:h-24 ${isDraggingOver ? "ring-4 ring-primary ring-offset-2 rounded-2xl" : ""}`}>{children}</div>
            <span className="text-xs text-neutral-700 text-center">{label}</span>
        </div>
    );
}

export default function DropZone({ onDrop, draggedOverZone, setDraggedOverZone, canClose = false, excludeType = null }) {
    const priorities = ["baixa", "media", "alta", "muito_alta"].filter((p) => p !== excludeType);

    return (
        <section className="mt-8 sm:mt-10 md:mt-12">
            <p className="text-neutral-700 text-base sm:text-lg text-left mb-6">Arrasta o cartão se quiseres alterar a prioridade ou o estado</p>
            <div className="flex flex-wrap gap-5 md:gap-8">
                {priorities.map((p) => (
                    <Target key={p} type={p} label={PRIORITY_META[p].label} onDrop={onDrop} onDragOver={(over) => setDraggedOverZone(over ? p : null)} isDraggingOver={draggedOverZone === p}>
                        <PriorityIcon priority={p} size="lg" />
                    </Target>
                ))}
                {canClose && COMPLETED_TARGETS.map((t) => (
                    <Target key={t.type} type={t.type} label={t.label} onDrop={onDrop} onDragOver={(over) => setDraggedOverZone(over ? t.type : null)} isDraggingOver={draggedOverZone === t.type}>
                        <div className={`w-full aspect-square rounded-2xl flex items-center justify-center ${t.type === "escriturado" ? "bg-white shadow-sm" : "bg-black"}`}>
                            {t.type === "escriturado" && <FaStar className="w-10 h-10 text-accent-ink" />}
                            {t.type === "recusado" && <FaTimes className="w-10 h-10 text-white" />}
                            {t.type === "nao-qualificado" && <FaExclamationTriangle className="w-10 h-10 text-white" />}
                        </div>
                    </Target>
                ))}
            </div>
        </section>
    );
}
