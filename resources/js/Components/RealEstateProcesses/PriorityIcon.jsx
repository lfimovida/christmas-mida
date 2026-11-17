import { PRIORITY_META } from "@/lib/realEstateProcess";

/**
 * Ícone de prioridade do XD (ecrãs 47/48): quadrado colorido com três barras
 * brancas que se apagam à medida que a prioridade desce. `size` = "sm" (badge
 * do cartão), "md" (menu lateral), "lg" (cartões do hub e alvos do arrastar).
 */
export default function PriorityIcon({ priority = "media", size = "md", className = "" }) {
    const meta = PRIORITY_META[priority] || PRIORITY_META.media;
    const bars = { muito_alta: [1, 1, 1], alta: [0.55, 1, 1], media: [0.45, 0.7, 1], baixa: [0.35, 0.55, 1] }[priority] || [1, 1, 1];

    const box = { sm: "w-7 h-7 rounded-lg p-1.5 gap-0.5", md: "w-8 h-8 rounded-lg p-1.5 gap-0.5", lg: "w-full aspect-square rounded-2xl p-[22%] gap-[9%]" }[size];
    const bar = { sm: ["w-4 h-0.5", "w-3 h-0.5", "w-2 h-0.5"], md: ["w-5 h-1", "w-4 h-1", "w-3 h-1"], lg: ["w-full h-[14%]", "w-4/5 h-[14%]", "w-3/5 h-[14%]"] }[size];

    return (
        <div className={`${meta.bg} ${box} flex flex-col items-center justify-center ${className}`} title={meta.label} aria-label={`Prioridade ${meta.label}`}>
            {bars.map((opacity, i) => (
                <div key={i} className={`${bar[i]} bg-white rounded-full`} style={{ opacity }} />
            ))}
        </div>
    );
}
